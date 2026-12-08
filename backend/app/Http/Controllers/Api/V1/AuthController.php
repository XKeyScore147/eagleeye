<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PolicyAcceptance;
use App\Models\User;
use App\Models\WalletReservation;
use App\Services\Accounts\AccountClosure;
use App\Services\Accounts\ApplicationService;
use App\Services\Accounts\OtpService;
use App\Services\Wallet\WalletService;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\GeneralSettings;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function __construct(private readonly ApplicationService $applications, private readonly OtpService $otp, private readonly WalletService $wallet) {}

    /** Validates and creates a new account (used by the portal sign-up). */
    public function createAccount(Request $request): User
    {
        if (! GeneralSettings::get('registrations_open')) {
            throw new ApiError('registrations_closed', (string) GeneralSettings::get('registrations_closed_message'), 403);
        }
        $request->merge(['mobile' => Phone::normalize($request->input('mobile')) ?? $request->input('mobile'), 'email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:users,email'],
            'mobile' => ['required', 'regex:/^\+\d{8,15}$/', 'unique:users,mobile'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
            'accept_terms' => ['accepted'],
            'terms_version' => ['required', 'string', 'in:'.config('eagleeye.policies.terms_version')],
            'privacy_version' => ['required', 'string', 'in:'.config('eagleeye.policies.privacy_version')],
            'device_name' => ['nullable', 'string', 'max:100'],
        ], [
            'mobile.regex' => 'Enter a valid mobile number.',
            'email.unique' => 'An account with this email already exists.',
            'mobile.unique' => 'An account with this mobile number already exists.',
            'terms_version.in' => 'The terms were updated. Review and accept the latest version.',
            'privacy_version.in' => 'The privacy policy was updated. Review and accept the latest version.',
        ]);

        $user = DB::transaction(function () use ($data, $request) {
            $user = User::create([
                'name' => $data['name'], 'email' => $data['email'], 'mobile' => $data['mobile'],
                'password' => $data['password'], 'status' => User::STATUS_INCOMPLETE, 'status_changed_at' => now(),
            ]);
            $this->wallet->forUser($user);
            $this->applications->forUser($user);
            foreach (['terms' => $data['terms_version'], 'privacy' => $data['privacy_version']] as $policy => $version) {
                PolicyAcceptance::create(['user_id' => $user->id, 'policy' => $policy, 'version' => $version, 'ip_address' => $request->ip(), 'accepted_at' => now()]);
            }

            return $user;
        });
        Audit::record('account.registered', $user, [], $user);

        return $user;
    }

    /** Signs out every other browser: sessions that started before now are ended by EnsureSessionNotRevoked. */
    public function revokeOtherSessions(Request $request)
    {
        $now = now();
        $request->user()->forceFill(['sessions_revoked_at' => $now])->save();
        if ($request->hasSession()) {
            $request->session()->put('signed_in_at', $now->getTimestamp());
        }

        return response()->noContent();
    }

    public function forgotPassword(Request $request)
    {
        $data = $request->validate(['identifier' => ['required', 'string', 'max:190']]);
        $user = $this->findByIdentifier($data['identifier']);
        $channel = str_contains($data['identifier'], '@') ? 'email' : 'sms';
        if ($user) {
            try {
                $this->otp->send($user, $channel, 'password_reset');
            } catch (ApiError $e) {
                if ($e->status === 429) {
                    throw $e;
                }
            }
        }

        // Same response whether or not the account exists.
        return response()->json(['message' => 'If an account matches, a reset code has been sent.', 'channel' => $channel], 202);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'identifier' => ['required', 'string'],
            'code' => ['required', 'string', 'max:10'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
        ]);
        $user = $this->findByIdentifier($data['identifier']) ?? throw new ApiError('otp_invalid', 'Incorrect code.', 422);
        $this->otp->verify($user, str_contains($data['identifier'], '@') ? 'email' : 'sms', $data['code'], 'password_reset');
        $user->update(['password' => $data['password']]);
        $user->forceFill(['sessions_revoked_at' => now()])->save();
        Audit::record('account.password_reset', $user, [], $user);

        return response()->json(['message' => 'Password updated. Sign in with your new password.']);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers(), 'different:current_password'],
        ]);
        $request->user()->update(['password' => $data['password']]);
        $this->revokeOtherSessions($request);
        Audit::record('account.password_changed', $request->user());

        return response()->json(['message' => 'Password updated.']);
    }

    /**
     * Change email or mobile. During signup the destination is replaced directly and its
     * verification reset. For an existing account the new destination must be proven first.
     */
    public function requestContactChange(Request $request)
    {
        $user = $request->user();
        $channel = $request->validate(['channel' => ['required', 'in:email,sms']])['channel'];
        $destination = $this->validatedDestination($request, $channel, $user);

        if (in_array($user->status, [User::STATUS_INCOMPLETE, User::STATUS_MORE_INFO], true)) {
            $user->forceFill([$channel === 'email' ? 'email' : 'mobile' => $destination])->save();
            $this->otp->invalidateChannel($user, $channel);
            Audit::record('account.contact_changed', $user, ['channel' => $channel, 'during' => 'signup'], $user);

            return response()->json(['user' => $this->presentUser($user->fresh()), 'otp' => $this->otp->send($user->fresh(), $channel)]);
        }

        return response()->json(['otp' => $this->otp->send($user, $channel, 'contact_change', $destination)], 202);
    }

    public function verifyContactChange(Request $request)
    {
        $user = $request->user();
        $data = $request->validate(['channel' => ['required', 'in:email,sms'], 'code' => ['required', 'string', 'max:10']]);
        $destination = $this->otp->verify($user, $data['channel'], $data['code'], 'contact_change');
        $column = $data['channel'] === 'email' ? 'email' : 'mobile';
        if (User::withTrashed()->where($column, $destination)->whereKeyNot($user->id)->exists()) {
            throw new ApiError('contact_taken', 'This contact is already used by another account.', 409);
        }
        $user->forceFill([$column => $destination, $column === 'email' ? 'email_verified_at' : 'mobile_verified_at' => now()])->save();
        Audit::record('account.contact_changed', $user, ['channel' => $data['channel']], $user);

        return response()->json(['user' => $this->presentUser($user->fresh())]);
    }

    public function deleteAccount(Request $request)
    {
        $request->validate(['password' => ['required', 'current_password:web'], 'confirm' => ['accepted']]);
        $user = $request->user();
        if (WalletReservation::where('user_id', $user->id)->where('status', 'active')->exists()) {
            throw new ApiError('checks_in_progress', 'Wait for your running checks to finish before deleting your account.', 409);
        }

        app(AccountClosure::class)->close($user, 'customer', $request->input('reason'));
        Audit::record('account.deleted', $user, [], $user);

        return response()->noContent();
    }

    private function validatedDestination(Request $request, string $channel, User $user): string
    {
        if ($channel === 'email') {
            $request->merge(['destination' => mb_strtolower(trim((string) $request->input('destination')))]);
            $value = $request->validate(['destination' => ['required', 'email:rfc', 'max:190', 'unique:users,email,'.$user->id]], ['destination.unique' => 'This email is already in use.'])['destination'];
        } else {
            $request->merge(['destination' => Phone::normalize($request->input('destination')) ?? 'invalid']);
            $value = $request->validate(['destination' => ['required', 'regex:/^\+\d{8,15}$/', 'unique:users,mobile,'.$user->id]], ['destination.regex' => 'Enter a valid mobile number.', 'destination.unique' => 'This mobile number is already in use.'])['destination'];
        }
        if ($value === ($channel === 'email' ? $user->email : $user->mobile)) {
            throw new ApiError('validation_failed', 'Check the highlighted fields.', 422, ['fields' => ['destination' => ['This is already your current contact.']]]);
        }

        return $value;
    }

    private function findByIdentifier(string $identifier): ?User
    {
        $identifier = trim($identifier);
        if (str_contains($identifier, '@')) {
            return User::where('email', mb_strtolower($identifier))->first();
        }
        $mobile = Phone::normalize($identifier);

        return $mobile ? User::where('mobile', $mobile)->first() : null;
    }

    public function presentUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'mobile' => $user->mobile,
            'email_masked' => $user->email,
            'mobile_masked' => $user->mobile,
            'email_verified' => $user->email_verified_at !== null,
            'mobile_verified' => $user->mobile_verified_at !== null,
            'status' => $user->status,
            'status_label' => ApplicationService::statusLabel($user->status),
            'can_run_checks' => $user->isApproved(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
