<?php

namespace Tests\Feature;

use App\Models\Admin;
use Tests\TestCase;

class AdminTeamTest extends TestCase
{
    public function test_super_admin_manages_staff_safely(): void
    {
        $this->withoutVite();
        $this->actingAsAdmin(Admin::ROLE_BILLING);
        $this->get('/admin/team')->assertForbidden();

        $me = $this->actingAsAdmin();
        $this->get('/admin/team')->assertOk();
        $this->post('/admin/team', ['name' => 'New Reviewer', 'email' => 'Reviewer@Example.test', 'role' => Admin::ROLE_REVIEWER])->assertSessionHasNoErrors()->assertSessionHas('generated_password');
        $staff = Admin::where('email', 'reviewer@example.test')->firstOrFail();
        $this->assertSame(Admin::ROLE_REVIEWER, $staff->role);

        $this->put("/admin/team/{$staff->id}", ['role' => Admin::ROLE_BILLING, 'active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($staff->fresh()->active);

        $staff->forceFill(['mfa_confirmed_at' => now(), 'mfa_secret' => 'x'])->save();
        $this->post("/admin/team/{$staff->id}/mfa-reset")->assertSessionHasNoErrors();
        $this->assertNull($staff->fresh()->mfa_confirmed_at);

        // Never lock everyone out.
        $this->put("/admin/team/{$me->id}", ['role' => Admin::ROLE_BILLING, 'active' => true])->assertSessionHasErrors('team');
        Admin::where('role', Admin::ROLE_SUPER)->where('id', '!=', $me->id)->update(['active' => false]);
        $other = Admin::create(['name' => 'Other Super', 'email' => 'other@example.test', 'role' => Admin::ROLE_SUPER, 'password' => 'x', 'active' => false]);
        $this->put("/admin/team/{$other->id}", ['role' => Admin::ROLE_SUPER, 'active' => true])->assertSessionHasNoErrors();
        $this->put("/admin/team/{$other->id}", ['role' => Admin::ROLE_SUPER, 'active' => false])->assertSessionHasNoErrors();
    }

    public function test_last_super_admin_cannot_be_removed_by_another_path(): void
    {
        $me = $this->actingAsAdmin();
        Admin::where('role', Admin::ROLE_SUPER)->where('id', '!=', $me->id)->update(['active' => false]);
        $me->forceFill(['active' => true])->save();
        // Only $me is an active super admin; demoting $me is refused (own account) and no other super exists.
        $this->assertSame(1, Admin::where('role', Admin::ROLE_SUPER)->where('active', true)->count());
        $this->put("/admin/team/{$me->id}", ['role' => Admin::ROLE_SUPER, 'active' => false])->assertSessionHasErrors('team');
    }
}
