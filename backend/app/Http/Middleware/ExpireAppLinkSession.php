<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Ends portal sessions that should no longer be signed in: one started from an app link after
 * 15 minutes, and any started before an admin chose "Sign out everywhere" or changed the password.
 */
class ExpireAppLinkSession
{
    public function handle(Request $request, Closure $next)
    {
        $until = $request->session()->get('app_link_expires_at');
        $revokedAt = $request->user('web')?->sessions_revoked_at?->getTimestamp();
        if ($revokedAt && (int) $request->session()->get('signed_in_at', 0) < $revokedAt) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['error' => ['code' => 'unauthenticated', 'message' => 'Sign in to continue.']], 401)
                : redirect('/login')->with('error', 'You were signed out. Sign in again to continue.');
        }
        if ($until && now()->getTimestamp() > $until) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->with('error', 'For your security, sessions opened from the app end after 15 minutes. Sign in to continue.');
        }

        return $next($request);
    }
}
