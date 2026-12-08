<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AppSetting;
use App\Services\Accounts\StaffTwoFactor;
use App\Services\Notifications\EmailSender;
use App\Services\Notifications\SmsSender;
use Tests\TestCase;

class StaffTwoFactorTest extends TestCase
{
    /** @var array<int, array{to: string, body: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $sent = &$this->sent;
        $fake = new class($sent) implements EmailSender, SmsSender {
            public function __construct(private array &$sent) {}

            public function send(string $to, string $subject, string|array $body = '', array $vars = []): array
            {
                $this->sent[] = ['to' => $to, 'body' => is_string($body) && $body !== '' ? $body : $subject];

                return ['ok' => true];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(EmailSender::class, $fake);
        $this->app->instance(SmsSender::class, $fake);
    }

    private function lastCode(): string
    {
        preg_match('/\b(\d{6})\b/', end($this->sent)['body'], $m);

        return $m[1];
    }

    private function staff(): Admin
    {
        return Admin::create(['name' => 'Rev', 'email' => 'rev@example.test', 'role' => Admin::ROLE_REVIEWER, 'password' => 'Password123', 'active' => true]);
    }

    private function signIn(Admin $admin): void
    {
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'Password123']);
    }

    public function test_off_mode_skips_two_factor(): void
    {
        app(StaffTwoFactor::class)->setMode('off');
        $this->signIn($this->staff());
        $this->get('/admin')->assertOk();
    }

    public function test_email_mode_sends_and_checks_a_code(): void
    {
        app(StaffTwoFactor::class)->setMode('email');
        $this->signIn($this->staff());
        $this->get('/admin')->assertRedirect(route('admin.mfa.challenge'));
        $this->get('/admin/mfa')->assertOk();

        $this->postJson('/admin/mfa/send')->assertOk()->assertJsonPath('data.channel', 'email');
        $this->assertSame('rev@example.test', end($this->sent)['to']);
        $this->postJson('/admin/mfa/send')->assertStatus(429); // cooldown

        $this->post('/admin/mfa', ['code' => '000000' === $this->lastCode() ? '111111' : '000000'])->assertSessionHasErrors('code');
        $this->post('/admin/mfa', ['code' => $this->lastCode()])->assertSessionHasNoErrors();
        $this->get('/admin')->assertOk();
    }

    public function test_whatsapp_mode_uses_mobile_and_falls_back_to_email(): void
    {
        app(StaffTwoFactor::class)->setMode('whatsapp');
        $staff = $this->staff();
        $this->signIn($staff);
        $this->postJson('/admin/mfa/send')->assertOk()->assertJsonPath('data.channel', 'email');

        $staff->forceFill(['mobile' => '+919876500000'])->save();
        auth('admin')->user()?->refresh(); // tests reuse the guard's user object between requests
        $this->travel(1)->minutes();
        $this->postJson('/admin/mfa/send')->assertOk()->assertJsonPath('data.channel', 'whatsapp');
        $this->assertSame('+919876500000', end($this->sent)['to']);
    }

    public function test_authenticator_mode_still_needs_setup(): void
    {
        app(StaffTwoFactor::class)->setMode('authenticator');
        $this->signIn($this->staff());
        $this->get('/admin')->assertRedirect(route('admin.mfa.setup'));
    }

    public function test_only_super_admin_changes_mode_and_codes_need_a_test(): void
    {
        $this->actingAsAdmin(Admin::ROLE_BILLING);
        $this->post('/admin/team/two-factor', ['mode' => 'off'])->assertForbidden();

        $me = $this->actingAsAdmin();
        $tf = app(StaffTwoFactor::class);

        $this->post('/admin/team/two-factor', ['mode' => 'email', 'code' => '123456'])->assertSessionHasErrors('code');
        $this->assertSame('authenticator', $tf->mode());

        $this->postJson('/admin/team/two-factor/test', ['mode' => 'whatsapp'])->assertStatus(422)->assertJsonPath('error.code', 'no_mobile');
        $this->postJson('/admin/team/two-factor/test', ['mode' => 'email'])->assertOk();
        $this->assertSame($me->email, end($this->sent)['to']);
        $this->post('/admin/team/two-factor', ['mode' => 'email', 'code' => $this->lastCode()])->assertSessionHasNoErrors();
        $this->assertSame('email', AppSetting::get('admin_2fa_mode'));
        $this->get('/admin')->assertOk(); // the person switching isn't locked out

        $this->post('/admin/team/two-factor', ['mode' => 'off'])->assertSessionHasNoErrors();
        $this->assertSame('off', $tf->mode());

        $this->put("/admin/team/{$me->id}/mobile", ['mobile' => 'abc'])->assertSessionHasErrors('mobile');
        $this->put("/admin/team/{$me->id}/mobile", ['mobile' => '98765 00000'])->assertSessionHasNoErrors();
        $this->assertSame('+919876500000', $me->fresh()->mobile);
    }

    public function test_server_command_switches_mode(): void
    {
        $this->artisan('eagleeye:staff-2fa off')->assertExitCode(0);
        $this->assertSame('off', app(StaffTwoFactor::class)->mode());
        $this->artisan('eagleeye:staff-2fa sms')->assertExitCode(1);
        $this->artisan('eagleeye:staff-2fa')->expectsOutput('Staff two-factor sign-in: off')->assertExitCode(0);
    }
}
