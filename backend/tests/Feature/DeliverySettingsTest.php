<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AppSetting;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Super admin sets how OTPs go out: SMTP for email, WhatsApp or SMS for mobile. */
class DeliverySettingsTest extends TestCase
{
    private function base(array $over = []): array
    {
        return array_merge(['email_driver' => 'log', 'mobile_driver' => 'log'], $over);
    }

    public function test_only_super_admin_can_open_it_and_secrets_never_come_back(): void
    {
        $this->withoutVite();
        $this->actingAsAdmin(Admin::ROLE_BILLING);
        $this->get('/admin/delivery')->assertForbidden();

        $this->actingAsAdmin();
        $this->post('/admin/delivery', $this->base([
            'mobile_driver' => 'whatsapp_cloud', 'whatsapp_phone_number_id' => '1234567890', 'whatsapp_template' => 'eagleeye_otp', 'whatsapp_language' => 'en',
            'secrets' => ['whatsapp_token' => 'dummy-token-value'],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $raw = json_encode(AppSetting::find('delivery')->value);
        $this->assertStringNotContainsString('dummy-token-value', $raw, 'stored encrypted');
        $this->get('/admin/delivery')->assertOk()->assertInertia(fn ($p) => $p
            ->where('settings.mobile_driver', 'whatsapp_cloud')
            ->where('settings.saved_secrets', ['whatsapp_token'])
            ->missing('settings.whatsapp_token'));

        // Saving again with a blank token keeps the saved one.
        $this->post('/admin/delivery', $this->base(['mobile_driver' => 'whatsapp_cloud', 'whatsapp_phone_number_id' => '1234567890', 'whatsapp_template' => 'eagleeye_otp', 'secrets' => ['whatsapp_token' => '']]))->assertSessionHasNoErrors();
        $this->get('/admin/delivery')->assertInertia(fn ($p) => $p->where('settings.saved_secrets', ['whatsapp_token']));
    }

    public function test_mobile_otp_goes_by_whatsapp_template_with_the_code(): void
    {
        $this->actingAsAdmin();
        $this->post('/admin/delivery', $this->base([
            'mobile_driver' => 'whatsapp_cloud', 'whatsapp_phone_number_id' => '1234567890', 'whatsapp_template' => 'eagleeye_otp', 'whatsapp_language' => 'en',
            'secrets' => ['whatsapp_token' => 'dummy-token-value'],
        ]))->assertSessionHasNoErrors();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEST']]])]);

        app(NotificationService::class)->notify(null, 'otp_signup', ['sms'], ['code' => '482913', 'minutes' => 10], smsTo: '+919800000001');

        Http::assertSent(fn ($r) => str_contains($r->url(), '/1234567890/messages')
            && $r->hasHeader('Authorization', 'Bearer dummy-token-value')
            && $r['to'] === '919800000001' && $r['template']['name'] === 'eagleeye_otp'
            && $r['template']['components'][0]['parameters'][0]['text'] === '482913');
        $this->assertDatabaseHas('notification_deliveries', ['channel' => 'sms', 'driver' => 'whatsapp_cloud', 'status' => 'sent', 'provider_message_id' => 'wamid.TEST']);
    }

    public function test_any_http_provider_gets_the_code_in_its_body_and_failures_are_recorded(): void
    {
        $this->actingAsAdmin();
        $this->post('/admin/delivery', $this->base([
            'mobile_driver' => 'sms_http', 'http_url' => 'https://sms.example.test/send', 'http_method' => 'POST', 'http_auth_header' => 'authkey',
            'http_body_template' => '{"mobiles":"{{to_digits}}","otp":"{{code}}"}', 'secrets' => ['http_auth_value' => 'dummy-key'],
        ]))->assertSessionHasNoErrors();
        Http::fake(['sms.example.test/*' => Http::sequence()->push(['id' => 'm1'])->push('down', 503)]);

        $this->post('/admin/delivery/test', ['channel' => 'mobile', 'to' => '+919800000001'])->assertSessionHas('success');
        Http::assertSent(fn ($r) => $r->hasHeader('authkey', 'dummy-key') && $r['mobiles'] === '919800000001' && $r['otp'] === '123456');
        $this->post('/admin/delivery/test', ['channel' => 'mobile', 'to' => '+919800000001'])->assertSessionHasErrors('test_mobile');
    }

    public function test_smtp_needs_host_and_from_address(): void
    {
        $this->actingAsAdmin();
        $this->post('/admin/delivery', $this->base(['email_driver' => 'smtp']))->assertSessionHasErrors(['smtp_host', 'from_address']);
        $this->post('/admin/delivery', $this->base(['email_driver' => 'smtp', 'smtp_host' => 'smtp.example.test', 'smtp_port' => 587, 'smtp_encryption' => 'tls', 'from_address' => 'noreply@example.test', 'secrets' => ['smtp_password' => 'pw']]))->assertSessionHasNoErrors();
        // No SMTP server in tests: the test send reports the failure instead of crashing.
        $this->post('/admin/delivery/test', ['channel' => 'email', 'to' => 'someone@example.test'])->assertSessionHasErrors('test_email');
    }
}
