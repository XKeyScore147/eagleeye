<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Admins must enrol in and pass TOTP MFA each session before reaching the panel. */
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
        if (! config('eagleeye.admin.mfa_required')) {
            return $next($request);
        }
        if (! $admin->mfa_confirmed_at) {
            return redirect()->route('admin.mfa.setup');
        }
        if ($request->session()->get('admin_mfa_passed') !== $admin->id) {
            return redirect()->route('admin.mfa.challenge');
        }

        return $next($request);
    }
}
