<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AppSetting;
use App\Services\Payments\LiveRazorpayGateway;
use App\Services\Payments\RazorpayGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Super admin settings: Razorpay keys and webhook secret, recharge limits, sign-ups. */
class AdminSettingsTest extends TestCase
{
    private function payments(array $over = []): array
    {
        return array_merge(['mode' => 'live', 'key_id' => 'rzp_test_Dummy123', 'min_rupees' => 200, 'max_rupees' => 50000, 'presets_rupees' => '500, 1000, 99, 2500',
            'pending_expiry_hours' => 24, 'secrets' => ['key_secret' => 'dummy-secret', 'webhook_secret' => 'dummy-webhook']], $over);
    }

    public function test_razorpay_keys_are_saved_encrypted_and_used(): void
    {
        $this->withoutVite();
        $this->actingAsAdmin(Admin::ROLE_BILLING);
        $this->get('/admin/settings/payments')->assertForbidden();

        $this->actingAsAdmin();
        $this->post('/admin/settings/payments', $this->payments())->assertSessionHasNoErrors();
        $raw = json_encode(AppSetting::find('payments')->value);
        $this->assertStringNotContainsString('dummy-secret', $raw);
        $this->assertStringNotContainsString('dummy-webhook', $raw);

        $this->assertSame('live', config('services.razorpay.mode'));
        $this->assertSame('dummy-webhook', config('services.razorpay.webhook_secret'));
        $this->assertSame(20000, config('eagleeye.recharge.min_paise'));
        $this->assertSame([50000, 100000, 250000], config('eagleeye.recharge.presets_paise'), 'amounts below the minimum are dropped');
        $this->assertInstanceOf(LiveRazorpayGateway::class, app(RazorpayGateway::class));

        $this->get('/admin/settings/payments')->assertInertia(fn ($p) => $p
            ->where('settings.key_id', 'rzp_test_Dummy123')->where('settings.saved_secrets', ['key_secret', 'webhook_secret'])
            ->missing('settings.key_secret')->where('settings.webhook_url', url('/api/v1/webhooks/razorpay')));

        Http::fake(['api.razorpay.com/*' => Http::response(['items' => []])]);
        $this->post('/admin/settings/payments/test')->assertSessionHas('success');
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('rzp_test_Dummy123:dummy-secret')));
    }

    public function test_bad_keys_are_refused(): void
    {
        $this->actingAsAdmin();
        $this->post('/admin/settings/payments', $this->payments(['key_id' => 'abc']))->assertSessionHasErrors('key_id');
        $this->post('/admin/settings/payments', $this->payments(['max_rupees' => 100]))->assertSessionHasErrors('max_rupees');
        config(['services.razorpay.key_secret' => null]);
        $this->post('/admin/settings/payments', $this->payments(['secrets' => []]))->assertSessionHasErrors('secrets.key_secret');
    }

    public function test_closing_sign_ups_blocks_registration_and_notice_reaches_customers(): void
    {
        $this->actingAsAdmin();
        $this->post('/admin/settings/general', ['registrations_open' => false, 'registrations_closed_message' => 'Paused for maintenance.', 'customer_notice' => 'Vehicle checks are slow today.', 'support_email' => 'help@example.test'])->assertSessionHasNoErrors();

        $this->app['auth']->forgetGuards();
        $page = $this->withoutVite()->get('/register')->assertOk()->viewData('page')['props'];
        $this->assertFalse($page['open']);
        $this->assertSame('Paused for maintenance.', $page['closed_message']);
        $this->assertSame('Vehicle checks are slow today.', $page['app']['notice']);
        $this->post('/register', ['name' => 'Test Person', 'email' => 'new@example.test', 'mobile' => '+919800000009', 'password' => 'Password123'])
            ->assertSessionHasErrors(['name' => 'Paused for maintenance.']);
        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
    }
}
