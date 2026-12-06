<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Services\Notifications\EmailSender;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\SmsSender;
use App\Support\Audit;
use Illuminate\Http\Request;
use Inertia\Inertia;

class NotificationController extends Controller
{
    public function index(NotificationService $svc)
    {
        $templates = [];
        foreach (NotificationService::DEFAULTS as $key => $channels) {
            foreach (array_keys($channels) as $channel) {
                $t = $svc->template($key, $channel);
                $templates[] = ['key' => $key, 'channel' => $channel, 'subject' => $t['subject'], 'body' => $t['body'], 'enabled' => $t['enabled'],
                    'customised' => NotificationTemplate::where('key', $key)->where('channel', $channel)->exists()];
            }
        }

        return Inertia::render('Admin/Notifications/Index', [
            'templates' => $templates,
            'deliveries' => NotificationDelivery::latest('id')->limit(100)->get(),
            'drivers' => ['sms' => app(SmsSender::class)->name(), 'email' => app(EmailSender::class)->name(), 'notify_on_rejection' => config('eagleeye.notifications.notify_on_rejection')],
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'key' => ['required', 'in:'.implode(',', array_keys(NotificationService::DEFAULTS))],
            'channel' => ['required', 'in:email,sms'],
            'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:2000'],
            'enabled' => ['boolean'],
        ]);
        if (str_starts_with($data['key'], 'otp_') && ! str_contains($data['body'], '{{code}}')) {
            return back()->withErrors(['body' => 'OTP templates must include {{code}}.']);
        }
        if (str_starts_with($data['key'], 'otp_') && ! ($data['enabled'] ?? true)) {
            return back()->withErrors(['enabled' => 'OTP templates cannot be disabled.']);
        }
        NotificationTemplate::updateOrCreate(['key' => $data['key'], 'channel' => $data['channel']], $data);
        Audit::record('notifications.template_saved', null, ['key' => $data['key'], 'channel' => $data['channel']]);

        return back()->with('success', 'Template saved.');
    }
}
