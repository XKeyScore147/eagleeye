<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Notifications\DeliverySettings;
use App\Services\Notifications\EmailSender;
use App\Services\Notifications\SmsSender;
use App\Support\Audit;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Super admin: how OTPs and emails are sent (SMTP; WhatsApp or SMS API). */
class DeliveryController extends Controller
{
    public function index(DeliverySettings $settings)
    {
        return Inertia::render('Admin/Notifications/Delivery', ['settings' => $settings->forDisplay()]);
    }

    public function save(Request $request, DeliverySettings $settings)
    {
        $data = $request->validate([
            'email_driver' => ['required', 'in:log,env,smtp'],
            'smtp_host' => ['nullable', 'required_if:email_driver,smtp', 'string', 'max:190', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'smtp_port' => ['nullable', 'required_if:email_driver,smtp', 'integer', 'between:1,65535'],
            'smtp_encryption' => ['nullable', 'in:tls,ssl,none'],
            'smtp_username' => ['nullable', 'string', 'max:190'],
            'from_address' => ['nullable', 'required_if:email_driver,smtp', 'email', 'max:190'],
            'from_name' => ['nullable', 'string', 'max:100'],
            'mobile_driver' => ['required', 'in:log,whatsapp_cloud,whatsapp_http,sms_http'],
            'whatsapp_phone_number_id' => ['nullable', 'required_if:mobile_driver,whatsapp_cloud', 'string', 'max:40', 'regex:/^\d+$/'],
            'whatsapp_template' => ['nullable', 'required_if:mobile_driver,whatsapp_cloud', 'string', 'max:100', 'regex:/^[a-z0-9_]+$/'],
            'whatsapp_language' => ['nullable', 'string', 'max:10'],
            'whatsapp_api_version' => ['nullable', 'regex:/^v\d+\.\d+$/'],
            'http_url' => ['nullable', 'required_if:mobile_driver,whatsapp_http,sms_http', 'url:https', 'max:500'],
            'http_method' => ['nullable', 'in:POST,PUT,GET'],
            'http_auth_header' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9\-]+$/'],
            'http_body_template' => ['nullable', 'required_if:mobile_driver,whatsapp_http,sms_http', 'string', 'max:2000'],
            'secrets' => ['array'],
            'secrets.*' => ['nullable', 'string', 'max:2000'],
            'clear' => ['array'],
            'clear.*' => ['in:'.implode(',', DeliverySettings::SECRETS)],
        ], [
            'whatsapp_template.regex' => 'Use the template name exactly as in WhatsApp Manager (lowercase letters, numbers, underscores).',
            'smtp_host.regex' => 'Enter a host name such as smtp.gmail.com.',
        ]);
        $values = array_map(fn ($v) => $v ?? '', array_diff_key($data, array_flip(['secrets', 'clear'])));
        $settings->save($values, $data['secrets'] ?? [], $data['clear'] ?? []);
        Audit::record('notifications.delivery_saved', null, [
            'email_driver' => $data['email_driver'], 'mobile_driver' => $data['mobile_driver'],
            'secrets_changed' => array_keys(array_filter($data['secrets'] ?? [], fn ($v) => $v !== null && $v !== '')),
        ]);

        return back()->with('success', 'Delivery settings saved.');
    }

    /** Sends a test message with the saved settings. */
    public function test(Request $request, EmailSender $email, SmsSender $mobile)
    {
        $data = $request->validate([
            'channel' => ['required', 'in:email,mobile'],
            'to' => ['required', 'string', 'max:190', $request->input('channel') === 'email' ? 'email' : 'regex:/^\+\d{8,15}$/'],
        ], ['to.regex' => 'Enter the mobile number with country code, e.g. +919876543210.']);
        $result = $data['channel'] === 'email'
            ? $email->send($data['to'], 'EagleEye test email', 'This is a test from EagleEye. Email delivery works.')
            : $mobile->send($data['to'], 'EagleEye code 123456 (test). Do not share.', ['code' => '123456', 'minutes' => 10]);
        Audit::record('notifications.delivery_tested', null, ['channel' => $data['channel'], 'ok' => $result['ok']]);

        return $result['ok']
            ? back()->with('success', "Test sent with {$this->label($data['channel'] === 'email' ? $email->name() : $mobile->name())}. Check the ".($data['channel'] === 'email' ? 'inbox (and spam).' : 'phone.'))
            : back()->withErrors(['test_'.$data['channel'] => 'Not sent: '.($result['error'] ?? 'unknown error')]);
    }

    private function label(string $driver): string
    {
        return ['log' => 'the log (not delivered)', 'mail' => 'the .env mailer', 'smtp' => 'SMTP', 'whatsapp_cloud' => 'WhatsApp Cloud API', 'whatsapp_http' => 'your WhatsApp API', 'sms_http' => 'your SMS API'][$driver] ?? $driver;
    }
}
