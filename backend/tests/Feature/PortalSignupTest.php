<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\GeneralSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sign-up and onboarding in the web portal (the installable app). */
class PortalSignupTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'Riya Test', 'email' => 'Riya.Test@Example.test', 'mobile' => '98765 00011', 'password' => 'Password123',
            'accept_terms' => true, 'terms_version' => config('eagleeye.policies.terms_version'), 'privacy_version' => config('eagleeye.policies.privacy_version'),
        ], $over);
    }

    public function test_register_signs_in_and_opens_onboarding(): void
    {
        $this->get('/register')->assertOk()->assertInertia(fn ($p) => $p->where('open', true));
        $this->post('/register', $this->payload())->assertRedirect('/onboarding');
        $user = User::where('email', 'riya.test@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame('+919876500011', $user->mobile);
        $this->assertSame(User::STATUS_INCOMPLETE, $user->status);

        $this->get('/onboarding')->assertOk()->assertInertia(fn ($p) => $p
            ->where('application.status', 'incomplete')->has('id_types')->has('contacts.email')->has('contacts.sms'));
        // The onboarding steps use the customer API on the browser session.
        $this->getJson('/portal-api/v1/auth/otp/status')->assertOk()->assertJsonPath('email.verified', false);
    }

    public function test_register_validates(): void
    {
        $this->from('/register')->post('/register', $this->payload(['password' => 'short', 'accept_terms' => false]))
            ->assertRedirect('/register')->assertSessionHasErrors(['password', 'accept_terms']);
        $this->assertGuest('web');
    }

    public function test_register_respects_paused_signups(): void
    {
        GeneralSettings::save(['registrations_open' => false, 'registrations_closed_message' => 'Back soon']);
        $this->get('/register')->assertInertia(fn ($p) => $p->where('open', false)->where('closed_message', 'Back soon'));
        $this->post('/register', $this->payload())->assertSessionHasErrors('name');
        $this->assertDatabaseMissing('users', ['email' => 'riya.test@example.test']);
    }

    public function test_login_sends_unfinished_signups_to_onboarding_and_approved_home(): void
    {
        $u = User::factory()->create(['status' => User::STATUS_INCOMPLETE, 'mobile' => '+919800000501', 'password' => 'Password123']);
        $this->post('/login', ['identifier' => $u->email, 'password' => 'Password123'])->assertRedirect('/onboarding');
        $this->post('/logout');

        $a = $this->approvedUser(0);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $a->update(['email' => 'approved.portal@example.test']);
        $this->post('/login', ['identifier' => $a->email, 'password' => 'Password123'])->assertRedirect('/');
        $this->get('/onboarding')->assertRedirect('/');
    }

    public function test_forgot_password_page_is_public(): void
    {
        $this->get('/forgot-password')->assertOk()->assertSee('Portal\/ForgotPassword', false);
    }
}
