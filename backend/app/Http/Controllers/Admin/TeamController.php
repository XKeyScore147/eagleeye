<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

/** Super admin: staff accounts, roles, deactivation, password and MFA resets. */
class TeamController extends Controller
{
    public const ROLES = [
        Admin::ROLE_SUPER => ['Super admin', 'Everything, including settings, team and deleting customers.'],
        Admin::ROLE_REVIEWER => ['Account reviewer', 'Approves sign-ups, views ID documents, suspends accounts, approves contact details.'],
        Admin::ROLE_API_MANAGER => ['API manager', 'API Builder, provider credentials, check activity.'],
        Admin::ROLE_BILLING => ['Billing admin', 'Payments, refunds, wallet credits, client prices, Profit & Loss.'],
    ];

    public function index(Request $request)
    {
        return Inertia::render('Admin/Settings/Team', [
            'admins' => Admin::orderByDesc('active')->orderBy('name')->get()->map(fn (Admin $a) => [
                'id' => $a->id, 'name' => $a->name, 'email' => $a->email, 'role' => $a->role, 'active' => $a->active,
                'mfa' => (bool) $a->mfa_confirmed_at, 'last_login_at' => $a->last_login_at?->toIso8601String(), 'me' => $a->id === $request->user('admin')->id,
            ]),
            'roles' => collect(self::ROLES)->map(fn ($v, $k) => ['value' => $k, 'label' => $v[0], 'description' => $v[1]])->values(),
            'mfa_required' => (bool) config('eagleeye.admin.mfa_required'),
        ]);
    }

    public function store(Request $request)
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:admins,email'],
            'role' => ['required', Rule::in(array_keys(self::ROLES))],
            'password' => ['nullable', Password::min(12)->letters()->numbers()],
        ]);
        $password = ($data['password'] ?? null) ?: Str::password(16, symbols: false);
        $admin = Admin::create(['name' => $data['name'], 'email' => $data['email'], 'role' => $data['role'], 'password' => $password, 'active' => true]);
        Audit::record('admin.created', $admin, ['role' => $data['role']]);

        return back()->with('success', "{$admin->name} added. They set up two-factor sign-in the first time they sign in.")
            ->with('generated_password', ($data['password'] ?? null) ? null : $password);
    }

    public function update(Request $request, Admin $admin)
    {
        $data = $request->validate(['role' => ['required', Rule::in(array_keys(self::ROLES))], 'active' => ['required', 'boolean']]);
        $me = $request->user('admin');
        if ($admin->id === $me->id && ($data['role'] !== $admin->role || ! $data['active'])) {
            return back()->withErrors(['team' => 'You cannot change your own role or deactivate yourself. Ask another super admin.']);
        }
        $losingSuper = $admin->role === Admin::ROLE_SUPER && $admin->active && ($data['role'] !== Admin::ROLE_SUPER || ! $data['active']);
        if ($losingSuper && Admin::where('role', Admin::ROLE_SUPER)->where('active', true)->count() <= 1) {
            return back()->withErrors(['team' => 'Keep at least one active super admin.']);
        }
        $before = $admin->only(['role', 'active']);
        $admin->forceFill($data + ($data['active'] ? [] : ['remember_token' => Str::random(60)]))->save();
        Audit::record('admin.updated', $admin, ['before' => $before, 'after' => $data]);

        return back()->with('success', 'Staff account updated.');
    }

    public function resetPassword(Request $request, Admin $admin)
    {
        $password = Str::password(16, symbols: false);
        $admin->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        Audit::record('admin.password_reset', $admin);

        return back()->with('success', "New password set for {$admin->name}.")->with('generated_password', $password);
    }

    /** For a lost phone: they set up two-factor sign-in again at their next sign-in. */
    public function resetMfa(Request $request, Admin $admin)
    {
        if ($admin->id === $request->user('admin')->id) {
            return back()->withErrors(['team' => 'Ask another super admin to reset your own two-factor sign-in.']);
        }
        $admin->forceFill(['mfa_secret' => null, 'mfa_confirmed_at' => null])->save();
        Audit::record('admin.mfa_reset', $admin);

        return back()->with('success', "Two-factor sign-in reset for {$admin->name}. They set it up again when they next sign in.");
    }
}
