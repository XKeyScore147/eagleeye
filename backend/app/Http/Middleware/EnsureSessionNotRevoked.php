<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Ends portal sessions that started before the customer's sessions were revoked: an admin chose
 * "Sign out everywhere", the password was reset, or the customer signed out their other devices.
 */
class EnsureSessionNotRevoked
{
    public function handle(Request $request, Closure $next)
    {
        $revokedAt = $request->user('web')?->sessions_revoked_at?->getTimestamp();
        if ($revokedAt && (int) $request->session()->get('signed_in_at', 0) < $revokedAt) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['error' => ['code' => 'unauthenticated', 'message' => 'Sign in to continue.']], 401)
                : redirect('/login')->with('error', 'You were signed out. Sign in again to continue.');
        }

        return $next($request);
    }
}
