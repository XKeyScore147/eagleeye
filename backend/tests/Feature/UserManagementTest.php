<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Super admin user management: create, edit contacts, approve contacts by hand, passwords, sign-out, delete. */
class UserManagementTest extends TestCase
{
    public function test_super_admin_creates_an_approved_customer_with_a_generated_password(): void
    {
        $this->actingAsAdmin(Admin::ROLE_REVIEWER);
        $this->post('/admin/users', ['name' => 'Test Customer', 'email' => 'c1@example.test', 'mobile' => '+919800000101'])->assertForbidden();

        $this->actingAsAdmin();
        $res = $this->post('/admin/users', ['name' => 'Test Customer', 'email' => 'C1@Example.test', 'mobile' => '+919800000101', 'approve' => true, 'contacts_verified' => true]);
        $user = User::where('email', 'c1@example.test')->firstOrFail();
        $res->assertRedirect("/admin/users/{$user->id}")->assertSessionHas('generated_password');
        $this->assertSame(User::STATUS_APPROVED, $user->status);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check(session('generated_password'), $user->password));

        // The customer can sign in to the app with it.
        $this->postJson('/api/v1/auth/login', ['identifier' => 'c1@example.test', 'password' => session('generated_password'), 'device_name' => 'test'])->assertOk();
    }

    public function test_editing_contacts_and_manual_verification(): void
    {
        $user = $this->approvedUser(0);
        $this->actingAsAdmin();
        $this->put("/admin/users/{$user->id}/profile", ['name' => 'New Name', 'email' => 'changed@example.test', 'mobile' => $user->mobile, 'mark_verified' => false])->assertSessionHasNoErrors();
        $user->refresh();
        $this->assertSame('changed@example.test', $user->email);
        $this->assertNull($user->email_verified_at, 'changed and not confirmed');
        $this->assertNotNull($user->mobile_verified_at, 'unchanged stays verified');

        $this->post("/admin/users/{$user->id}/verify-contact", ['field' => 'both', 'verified' => true])->assertSessionHasNoErrors();
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertTrue(AuditEvent::where('user_id', $user->id)->where('action', 'user.contact_verified_by_admin')->exists());

        // Reviewers can approve contacts too (on the approval page).
        $this->actingAsAdmin(Admin::ROLE_REVIEWER);
        $this->post("/admin/users/{$user->id}/verify-contact", ['field' => 'mobile', 'verified' => false])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->mobile_verified_at);

        $other = $this->approvedUser(0, ['email' => 'taken@example.test']);
        $this->actingAsAdmin();
        $this->put("/admin/users/{$user->id}/profile", ['name' => 'X Y', 'email' => $other->email, 'mobile' => $user->mobile])->assertSessionHasErrors('email');
    }

    public function test_password_reset_and_sign_out_end_app_and_web_sessions(): void
    {
        $this->withoutVite();
        $user = $this->approvedUser(0);
        $token = $user->createToken('app:test')->plainTextToken;

        $this->actingAs($user, 'web')->withSession(['signed_in_at' => now()->subMinute()->getTimestamp()])->get('/wallet')->assertOk();
        $this->travel(1)->seconds();

        $this->actingAsAdmin();
        $this->post("/admin/users/{$user->id}/password", ['password' => 'NewPass1234', 'sign_out' => true])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('NewPass1234', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->actingAs($user->fresh(), 'web')->withSession(['signed_in_at' => now()->subMinute()->getTimestamp()])->get('/wallet')->assertRedirect('/login');
    }

    public function test_force_approve_and_delete(): void
    {
        $user = User::factory()->create(['status' => User::STATUS_INCOMPLETE, 'mobile' => '+919800000202']);
        $this->actingAsAdmin();
        $this->post("/admin/users/{$user->id}/status", ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(User::STATUS_APPROVED, $user->fresh()->status);

        $this->delete("/admin/users/{$user->id}", ['confirm_email' => 'wrong@example.test'])->assertSessionHasErrors('confirm_email');
        $this->delete("/admin/users/{$user->id}", ['confirm_email' => $user->email])->assertRedirect('/admin/users');
        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertSame('Deleted user', User::withTrashed()->find($user->id)->name);
    }

    public function test_export_is_csv_and_safe(): void
    {
        $this->approvedUser(0)->update(['name' => '=HYPERLINK("x")']);
        $this->actingAsAdmin();
        $csv = $this->get('/admin/users/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('ID,Name,Email', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }
}
