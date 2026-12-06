<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Support\Audit;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AuthController extends Controller
{
    public function showLogin()
    {
        return Inertia::render('Admin/Auth/Login');
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        if (! Auth::guard('admin')->attempt($data + ['active' => true])) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match an active staff account.']);
        }
        $request->session()->regenerate();
        $request->session()->forget('admin_mfa_passed');
        $admin = Auth::guard('admin')->user();
        $admin->update(['last_login_at' => now()]);
        Audit::record('admin.login', $admin, [], $admin);

        return redirect()->intended('/admin');
    }

    public function logout(Request $request)
    {
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }

    public function showSetup(Request $request)
    {
        $admin = $request->user('admin');
        if ($admin->mfa_confirmed_at) {
            return redirect()->route('admin.mfa.challenge');
        }
        $secret = $request->session()->get('mfa_setup_secret') ?? tap(Totp::generateSecret(), fn ($s) => $request->session()->put('mfa_setup_secret', $s));

        return Inertia::render('Admin/Auth/MfaSetup', ['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $admin->email)]);
    }

    public function confirmSetup(Request $request)
    {
        $admin = $request->user('admin');
        $code = $request->validate(['code' => ['required', 'string']])['code'];
        $secret = $request->session()->get('mfa_setup_secret');
        if (! $secret || ! Totp::verify($secret, $code)) {
            throw ValidationException::withMessages(['code' => 'That code is not valid. Check your authenticator app and try again.']);
        }
        $admin->update(['mfa_secret' => $secret, 'mfa_confirmed_at' => now()]);
        $request->session()->forget('mfa_setup_secret');
        $request->session()->put('admin_mfa_passed', $admin->id);
        Audit::record('admin.mfa_enrolled', $admin, [], $admin);

        return redirect('/admin');
    }

    public function showChallenge(Request $request)
    {
        if (! $request->user('admin')->mfa_confirmed_at) {
            return redirect()->route('admin.mfa.setup');
        }

        return Inertia::render('Admin/Auth/MfaChallenge');
    }

    public function challenge(Request $request)
    {
        $admin = $request->user('admin');
        $code = $request->validate(['code' => ['required', 'string']])['code'];
        if (! $admin->mfa_secret || ! Totp::verify($admin->mfa_secret, $code)) {
            Audit::record('admin.mfa_failed', $admin, [], $admin);
            throw ValidationException::withMessages(['code' => 'That code is not valid.']);
        }
        $request->session()->regenerate();
        $request->session()->put('admin_mfa_passed', $admin->id);

        return redirect()->intended('/admin');
    }
}
