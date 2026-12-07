<?php

namespace App\Http\Middleware;

use App\Services\Accounts\ApplicationService;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        $admin = $request->user('admin');
        $user = $request->is('admin', 'admin/*') ? null : $request->user('web');

        return array_merge(parent::share($request), [
            'app' => ['name' => 'EagleEye', 'razorpay_mode' => config('services.razorpay.mode'), 'environment' => app()->environment(), 'verification_environment' => $admin ? config('eagleeye.verification.environment') : null,
                'notice' => \App\Support\GeneralSettings::get('customer_notice') ?: null,
                'support' => ['email' => \App\Support\GeneralSettings::get('support_email') ?: null, 'phone' => \App\Support\GeneralSettings::get('support_phone') ?: null]],
            'admin' => $admin ? [
                'id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email, 'role' => $admin->role,
                'permissions' => $admin->permissions(),
            ] : null,
            'user' => $user ? [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'status' => $user->status,
                'status_label' => ApplicationService::statusLabel($user->status),
            ] : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // A password the admin generated for a customer or staff member, shown once.
                'generated_password' => fn () => $request->user('admin') ? $request->session()->get('generated_password') : null,
            ],
        ]);
    }
}
