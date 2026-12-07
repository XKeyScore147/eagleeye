<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** A browser session started from an app link lasts 15 minutes. */
class ExpireAppLinkSession
{
    public function handle(Request $request, Closure $next)
    {
        $until = $request->session()->get('app_link_expires_at');
        if ($until && now()->getTimestamp() > $until) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->with('error', 'For your security, sessions opened from the app end after 15 minutes. Sign in to continue.');
        }

        return $next($request);
    }
}
