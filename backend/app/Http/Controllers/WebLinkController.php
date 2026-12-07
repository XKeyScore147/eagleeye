<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Opens the web portal from the app already signed in (for example to recharge).
 * The app asks for a link; it works once, within 15 minutes, and the browser session it
 * starts also ends after 15 minutes.
 */
class WebLinkController extends Controller
{
    public const MINUTES = 15;
    public const PAGES = ['/wallet', '/', '/checks', '/account'];

    /** API (signed-in app user). */
    public function issue(Request $request)
    {
        $data = $request->validate(['page' => ['nullable', 'in:'.implode(',', self::PAGES)]]);
        $token = Str::random(64);
        Cache::put('weblink:'.hash('sha256', $token), ['user_id' => $request->user()->id, 'page' => $data['page'] ?? '/wallet'], now()->addMinutes(self::MINUTES));

        return response()->json(['data' => ['url' => url('/auth/app-link/'.$token), 'expires_in_seconds' => self::MINUTES * 60]]);
    }

    /** Web: the browser opens this. */
    public function consume(Request $request, string $token)
    {
        // pull = read and delete, so the link works only once.
        $entry = strlen($token) === 64 ? Cache::pull('weblink:'.hash('sha256', $token)) : null;
        $user = $entry ? User::find($entry['user_id']) : null;
        if (! $user || $user->status === User::STATUS_SUSPENDED || $user->trashed()) {
            return redirect('/login')->with('error', 'That link has expired or was already used. Sign in to continue, or open it again from the app.');
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('signed_in_at', now()->getTimestamp());
        $request->session()->put('app_link_expires_at', now()->addMinutes(self::MINUTES)->getTimestamp());
        Audit::record('auth.app_link_used', $user, ['page' => $entry['page']]);

        return redirect($entry['page']);
    }
}
