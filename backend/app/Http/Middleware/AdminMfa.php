<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Staff pass the two-factor step a super admin chose (none, emailed/WhatsApp code, or authenticator app) once per session. */
class AdminMfa
{
    public function handle(Request $request, Closure $next)
    {
        $admin = $request->user('admin');
        if (! $admin) {
            return redirect()->route('admin.login');
        }
        if (! $admin->active) {
            auth('admin')->logout();

            return redirect()->route('admin.login');
        }
        $mode = app(\App\Services\Accounts\StaffTwoFactor::class)->mode();
        if ($mode === 'off' || $request->session()->get('admin_mfa_passed') === $admin->id) {
            return $next($request);
        }
        if ($mode === 'authenticator' && ! $admin->mfa_confirmed_at) {
            return redirect()->route('admin.mfa.setup');
        }
        return redirect()->route('admin.mfa.challenge');
    }
}
