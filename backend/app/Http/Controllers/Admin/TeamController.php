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
use App\Services\Accounts\StaffTwoFactor;
use App\Support\ApiError;
use App\Support\Phone;
use Illuminate\Validation\ValidationException;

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
                'id' => $a->id, 'name' => $a->name, 'email' => $a->email, 'mobile' => $a->mobile, 'role' => $a->role, 'active' => $a->active,
                'mfa' => (bool) $a->mfa_confirmed_at, 'last_login_at' => $a->last_login_at?->toIso8601String(), 'me' => $a->id === $request->user('admin')->id,
            ]),
            'roles' => collect(self::ROLES)->map(fn ($v, $k) => ['value' => $k, 'label' => $v[0], 'description' => $v[1]])->values(),
            'two_factor' => [
                'mode' => ($tf = app(StaffTwoFactor::class))->mode(),
                'can_change' => $request->user('admin')->role === Admin::ROLE_SUPER,
                'email_problem' => $tf->deliveryProblem('email'),
                'whatsapp_problem' => $tf->deliveryProblem('whatsapp'),
                'my_mobile' => $request->user('admin')->mobile,
            ],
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
            'mobile' => ['nullable', 'string', 'max:20'],
        ]);
        $data['mobile'] = $this->mobile($data['mobile'] ?? null);
        $password = ($data['password'] ?? null) ?: Str::password(16, symbols: false);
        $admin = Admin::create(['name' => $data['name'], 'email' => $data['email'], 'mobile' => $data['mobile'], 'role' => $data['role'], 'password' => $password, 'active' => true]);
        Audit::record('admin.created', $admin, ['role' => $data['role']]);

        return back()->with('success', "{$admin->name} added.")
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

    /** A staff member's mobile, used for WhatsApp sign-in codes. Super admins may set anyone's, including their own. */
    public function updateMobile(Request $request, Admin $admin)
    {
        $data = $request->validate(['mobile' => ['nullable', 'string', 'max:20']]);
        $mobile = $this->mobile($data['mobile'] ?? null);
        $admin->forceFill(['mobile' => $mobile])->save();
        Audit::record('admin.mobile_updated', $admin, ['set' => $mobile !== null]);

        return back()->with('success', $mobile ? "Mobile saved for {$admin->name}." : "Mobile removed for {$admin->name}.");
    }

    /** Send the super admin a code on the channel they are about to switch staff sign-in to. */
    public function testTwoFactor(Request $request, StaffTwoFactor $twoFactor)
    {
        $me = $this->superAdmin($request);
        $mode = $request->validate(['mode' => ['required', Rule::in(['email', 'whatsapp'])]])['mode'];
        if ($mode === 'whatsapp' && ! $me->mobile) {
            return response()->json(['error' => ['code' => 'no_mobile', 'message' => 'Add your own mobile number first (Mobile button on your row), so the test code can reach you on WhatsApp.']], 422);
        }
        try {
            return response()->json(['data' => $twoFactor->send($me, $mode)]);
        } catch (ApiError $e) {
            return $e->toJsonResponse();
        }
    }

    /** Change how staff prove it's them at sign-in. Switching to codes needs a code the super admin just received. */
    public function saveTwoFactor(Request $request, StaffTwoFactor $twoFactor)
    {
        $me = $this->superAdmin($request);
        $data = $request->validate(['mode' => ['required', Rule::in(StaffTwoFactor::MODES)], 'code' => ['nullable', 'string', 'max:12']]);
        $before = $twoFactor->mode();
        if ($twoFactor->usesCodes($data['mode'])) {
            if ($problem = $twoFactor->deliveryProblem($data['mode'] === 'whatsapp' && $me->mobile ? 'whatsapp' : 'email')) {
                throw ValidationException::withMessages(['code' => $problem]);
            }
            try {
                $twoFactor->verify($me, (string) ($data['code'] ?? ''));
            } catch (ApiError $e) {
                throw ValidationException::withMessages(['code' => $e->getMessage().' Send a test code and enter it to confirm delivery works.']);
            }
        }
        $twoFactor->setMode($data['mode']);
        $request->session()->put('admin_mfa_passed', $me->id); // don't lock out the person making the change
        Audit::record('admin.two_factor_changed', null, ['from' => $before, 'to' => $data['mode']], $me);

        return back()->with('success', match ($data['mode']) {
            'off' => 'Two-factor sign-in is off. Staff sign in with their password only.',
            'email' => 'Staff now get a sign-in code by email.',
            'whatsapp' => 'Staff now get a sign-in code on WhatsApp (by email if they have no mobile).',
            'authenticator' => 'Staff now use an authenticator app. Those without one set it up at their next sign-in.',
        });
    }

    private function superAdmin(Request $request): Admin
    {
        $me = $request->user('admin');
        abort_unless($me->role === Admin::ROLE_SUPER, 403, 'Only a super admin can change staff sign-in security.');

        return $me;
    }

    private function mobile(?string $input): ?string
    {
        if ($input === null || trim($input) === '') {
            return null;
        }
        $mobile = Phone::normalize($input);
        if (! $mobile) {
            throw ValidationException::withMessages(['mobile' => 'Enter a valid mobile number, e.g. 98765 43210 or +91 98765 43210.']);
        }

        return $mobile;
    }
}
