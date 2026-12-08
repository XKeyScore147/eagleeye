<?php

namespace Tests\Feature;

use App\Models\OtpChallenge;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Acceptance criteria 1 and 2. */
class RegistrationApprovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['eagleeye.otp.fixed_code_for_local' => '424242']);
        Storage::fake('private');
    }

    /** Signs up through the portal; the test client keeps the new browser session. */
    private function register(): array
    {
        $this->post('/register', [
            'name' => 'Asha Rao', 'email' => 'Asha@Example.com', 'mobile' => '98765 12345', 'password' => 'Str0ngPassword',
            'accept_terms' => true, 'terms_version' => config('eagleeye.policies.terms_version'), 'privacy_version' => config('eagleeye.policies.privacy_version'),
        ])->assertSessionHasNoErrors()->assertRedirect('/onboarding');
        $user = User::where('email', 'asha@example.com')->firstOrFail();
        $this->assertSame(['incomplete', '+919876512345'], [$user->status, $user->mobile]);

        return ['user' => $user];
    }

    public function test_full_signup_reaches_the_manual_approval_queue(): void
    {
        ['user' => $user] = $this->register();
        $auth = [];

        $this->withHeaders($auth)->postJson('/portal-api/v1/me/application/submit')->assertStatus(422)->assertJsonPath('error.code', 'application_incomplete');

        $this->withHeaders($auth)->patchJson('/portal-api/v1/me/application', ['id_type' => 'pan', 'id_number' => 'abcde 1234f', 'intended_use' => 'Screening tenants for two flats I rent out.'])
            ->assertOk()->assertJsonPath('details.id_number_masked', 'ABCDE1234F');
        $this->withHeaders($auth)->post('/portal-api/v1/me/application/documents', ['document' => UploadedFile::fake()->image('pan.jpg', 800, 500), 'side' => 'front'], ['Accept' => 'application/json'])->assertCreated();

        // Email OTP verifies only email.
        $this->withHeaders($auth)->postJson('/portal-api/v1/auth/otp/send', ['channel' => 'email'])->assertOk()->assertJsonPath('destination', 'as••@example.com');
        $this->withHeaders($auth)->postJson('/portal-api/v1/auth/otp/verify', ['channel' => 'sms', 'code' => '424242'])->assertStatus(422)->assertJsonPath('error.code', 'otp_not_found');
        $this->withHeaders($auth)->postJson('/portal-api/v1/auth/otp/verify', ['channel' => 'email', 'code' => '000000'])->assertStatus(422)->assertJsonPath('error.code', 'otp_invalid');
        $this->withHeaders($auth)->postJson('/portal-api/v1/auth/otp/verify', ['channel' => 'email', 'code' => '424242'])->assertOk()
            ->assertJsonPath('contacts.email.verified', true)->assertJsonPath('contacts.sms.verified', false);

        $this->withHeaders($auth)->postJson('/portal-api/v1/me/application/submit')->assertStatus(422)->assertJsonPath('error.details.missing', ['mobile']);

        $this->withHeaders($auth)->postJson('/portal-api/v1/auth/otp/send', ['channel' => 'sms'])->assertOk();
        $this->withHeaders($auth)->postJson('/portal-api/v1/auth/otp/verify', ['channel' => 'sms', 'code' => '424242'])->assertOk()->assertJsonPath('contacts.sms.verified', true);

        $this->withHeaders($auth)->postJson('/portal-api/v1/me/application/submit')->assertOk()->assertJsonPath('status', 'pending_approval');
        $this->assertSame(User::STATUS_PENDING, $user->fresh()->status);

        // Pending users see their status but cannot run checks.
        $this->withHeaders($auth)->getJson('/portal-api/v1/me/application')->assertJsonPath('status_label', 'Pending Approval')->assertJsonPath('timeline.0.label', 'Account created');
        $this->withHeaders($auth)->getJson('/portal-api/v1/checks')->assertStatus(403)->assertJsonPath('error.code', 'account_not_approved');

        // It is in the reviewer's queue.
        $this->actingAsAdmin(\App\Models\Admin::ROLE_REVIEWER);
        $this->withoutVite()->get('/admin/approvals')->assertOk()->assertSee('Asha Rao');
    }

    public function test_otp_limits_cooldown_attempts_and_expiry(): void
    {
        ['user' => $user] = $this->register();
        $this->actingAsUser($user);

        $this->postJson('/portal-api/v1/auth/otp/send', ['channel' => 'sms'])->assertOk();
        $this->postJson('/portal-api/v1/auth/otp/send', ['channel' => 'sms'])->assertStatus(429)->assertJsonPath('error.code', 'otp_cooldown');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/portal-api/v1/auth/otp/verify', ['channel' => 'sms', 'code' => '111111'])->assertStatus($i < 4 ? 422 : 422);
        }
        $this->postJson('/portal-api/v1/auth/otp/verify', ['channel' => 'sms', 'code' => '424242'])->assertStatus(429)->assertJsonPath('error.code', 'otp_attempts_exceeded');

        $this->travel(2)->minutes();
        $this->postJson('/portal-api/v1/auth/otp/send', ['channel' => 'sms'])->assertOk();
        $this->travel(11)->minutes();
        $this->postJson('/portal-api/v1/auth/otp/verify', ['channel' => 'sms', 'code' => '424242'])->assertStatus(422)->assertJsonPath('error.code', 'otp_expired');
        $this->assertNull($user->fresh()->mobile_verified_at);
        $this->assertSame(0, OtpChallenge::where('code_hash', '424242')->count(), 'codes are never stored in plain text');
    }

    public function test_changing_a_destination_invalidates_its_verification(): void
    {
        ['user' => $user] = $this->register();
        $this->actingAsUser($user);
        $this->postJson('/portal-api/v1/auth/otp/send', ['channel' => 'email'])->assertOk();
        $this->postJson('/portal-api/v1/auth/otp/verify', ['channel' => 'email', 'code' => '424242'])->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);

        $this->travel(2)->minutes();
        $this->postJson('/portal-api/v1/me/contact-change', ['channel' => 'email', 'destination' => 'asha.new@example.com'])->assertOk()->assertJsonPath('user.email_verified', false);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->postJson('/portal-api/v1/auth/otp/verify', ['channel' => 'email', 'code' => '424242'])->assertOk();
        $this->assertSame('asha.new@example.com', $user->fresh()->email);
    }

    public function test_reviewer_actions_and_more_information_loop(): void
    {
        $user = User::where('email', 'pending@eagleeye.local')->first();
        $this->actingAsAdmin(\App\Models\Admin::ROLE_REVIEWER);
        $this->withoutVite();

        $this->post("/admin/approvals/{$user->id}/decision", ['action' => 'request_info', 'reason' => 'The ID photo is blurred. Upload a clearer copy.', 'internal_note' => 'Possible glare.', 'requested_fields' => ['document']])->assertRedirect();
        $this->assertSame(User::STATUS_MORE_INFO, $user->fresh()->status);

        $this->actingAsUser($user->fresh());
        $app = $this->getJson('/portal-api/v1/me/application')->assertOk()
            ->assertJsonPath('status', 'more_info_required')
            ->assertJsonPath('requested_fields', ['document'])
            ->assertJsonPath('reviewer_message', 'The ID photo is blurred. Upload a clearer copy.');
        $this->assertStringNotContainsString('glare', $app->getContent(), 'internal notes stay private');

        Storage::fake('private');
        $this->post('/portal-api/v1/me/application/documents', ['document' => UploadedFile::fake()->image('pan2.png')], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson('/portal-api/v1/me/application/submit')->assertOk()->assertJsonPath('status', 'pending_approval');

        $this->actingAsAdmin(\App\Models\Admin::ROLE_REVIEWER);
        $this->post("/admin/approvals/{$user->id}/decision", ['action' => 'approve'])->assertRedirect();
        $this->assertSame(User::STATUS_APPROVED, $user->fresh()->status);
        $this->assertDatabaseHas('notification_deliveries', ['user_id' => $user->id, 'template_key' => 'application_approved', 'channel' => 'sms']);
        $this->assertDatabaseHas('notification_deliveries', ['user_id' => $user->id, 'template_key' => 'application_more_info', 'channel' => 'email']);
        $this->assertDatabaseHas('audit_events', ['action' => 'application.approve', 'user_id' => $user->id]);
    }

    public function test_approved_users_only_see_checks_enabled_for_them(): void
    {
        $user = $this->approvedUser();
        $din = \App\Models\VerificationCheck::where('slug', 'din-verification')->first();
        $rc = \App\Models\VerificationCheck::where('slug', 'rc-verification')->first();
        $din->update(['access_policy' => 'grant']);
        \App\Models\UserCheckRule::create(['user_id' => $user->id, 'verification_check_id' => $rc->id, 'granted' => false]);

        $this->actingAsUser($user);
        $slugs = collect($this->getJson('/portal-api/v1/checks')->assertOk()->json('data'))->pluck('slug')->all();
        $this->assertSame(['pan-verification'], $slugs);
        $this->runCheck($user, 'din-verification', ['din' => '01234567'])->assertStatus(404)->assertJsonPath('error.code', 'check_unavailable');

        \App\Models\UserCheckRule::create(['user_id' => $user->id, 'verification_check_id' => $din->id, 'granted' => true, 'price_override_paise' => 700]);
        $this->getJson('/portal-api/v1/checks/din-verification')->assertOk()->assertJsonPath('data.price.paise', 700)->assertJsonPath('data.action_label', 'Run check for ₹7.00');
    }

    public function test_suspended_users_keep_history_but_cannot_run_or_recharge(): void
    {
        $user = $this->approvedUser(10000);
        $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'])->assertCreated();
        $this->actingAsAdmin(\App\Models\Admin::ROLE_REVIEWER);
        $this->withoutVite()->post("/admin/approvals/{$user->id}/decision", ['action' => 'suspend', 'reason' => 'Unusual activity under investigation.'])->assertRedirect();

        $this->actingAsUser($user->fresh());
        $this->getJson('/portal-api/v1/wallet/transactions')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/portal-api/v1/runs')->assertOk()->assertJsonCount(1, 'data');
        $this->runCheck($user->fresh(), 'pan-verification', ['pan' => 'ABCDE1234F'])->assertStatus(403)->assertJsonPath('error.code', 'account_suspended');
        $this->postJson('/portal-api/v1/web/recharges', ['amount_paise' => 50000])->assertStatus(403)->assertJsonPath('error.code', 'account_suspended');
    }

    public function test_password_recovery_and_session_revocation(): void
    {
        ['user' => $user] = $this->register();
        $this->travel(1)->seconds();
        $this->postJson('/api/v1/auth/password/forgot', ['identifier' => 'asha@example.com'])->assertStatus(202);
        $this->postJson('/api/v1/auth/password/forgot', ['identifier' => 'nobody@example.com'])->assertStatus(202);
        $this->postJson('/api/v1/auth/password/reset', ['identifier' => 'asha@example.com', 'code' => '424242', 'password' => 'NewPassw0rd123'])->assertOk();
        $this->assertNotNull($user->fresh()->sessions_revoked_at);

        // The browser that was signed in before the reset is signed out (fresh request, fresh user).
        $this->actingAs($user->fresh(), 'web')->withSession(['signed_in_at' => now()->subSecond()->getTimestamp()]);
        $this->getJson('/portal-api/v1/me/application')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->post('/login', ['identifier' => 'asha@example.com', 'password' => 'Str0ngPassword'])->assertSessionHasErrors('identifier');
        $this->post('/login', ['identifier' => '+91 98765 12345', 'password' => 'NewPassw0rd123'])->assertSessionHasNoErrors()->assertRedirect('/onboarding');
    }
}
