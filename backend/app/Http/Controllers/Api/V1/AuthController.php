<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BillingReviewItem;
use App\Models\IdType;
use App\Models\PolicyAcceptance;
use App\Models\User;
use App\Models\UserIdDocument;
use App\Models\UserSession;
use App\Models\WalletReservation;
use App\Services\Accounts\ApplicationService;
use App\Services\Accounts\OtpService;
use App\Services\Wallet\WalletService;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function __construct(private readonly ApplicationService $applications, private readonly OtpService $otp, private readonly WalletService $wallet) {}

    /** Public configuration for signup (ID types, policy versions, recharge settings). */
    public function config()
    {
        return response()->json([
            'id_types' => IdType::where('active', true)->orderBy('sort_order')->get()->map(fn ($t) => [
                'code' => $t->code, 'name' => $t->name, 'number_required' => $t->number_required,
                'number_pattern' => $t->number_pattern, 'number_hint' => $t->number_hint, 'document_requirement' => $t->document_requirement,
            ]),
            'policies' => ['terms_version' => config('eagleeye.policies.terms_version'), 'privacy_version' => config('eagleeye.policies.privacy_version'), 'terms_url' => url('/legal/terms'), 'privacy_url' => url('/legal/privacy')],
            'otp' => ['length' => config('eagleeye.otp.length'), 'resend_cooldown_seconds' => config('eagleeye.otp.resend_cooldown_seconds')],
            'documents' => ['max_kb' => config('eagleeye.documents.max_kb'), 'types' => config('eagleeye.documents.mimes')],
            'recharge' => [
                'web_url' => url('/wallet'),
                'mobile_checkout_enabled' => config('eagleeye.recharge.mobile_checkout_enabled'),
            ],
            'registrations_open' => (bool) \App\Support\GeneralSettings::get('registrations_open'),
            'notice' => \App\Support\GeneralSettings::get('customer_notice') ?: null,
            'support' => ['email' => \App\Support\GeneralSettings::get('support_email') ?: null, 'phone' => \App\Support\GeneralSettings::get('support_phone') ?: null],
        ]);
    }

    public function register(Request $request)
    {
        if (! \App\Support\GeneralSettings::get('registrations_open')) {
            throw new \App\Support\ApiError('registrations_closed', (string) \App\Support\GeneralSettings::get('registrations_closed_message'), 403);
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

        return response()->json($this->authPayload($user, $request, 'app'), 201);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $user = $this->findByIdentifier($data['identifier']);
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw new ApiError('invalid_credentials', 'The email, mobile or password is incorrect.', 401);
        }

        return response()->json($this->authPayload($user, $request, 'app'));
    }

    public function logout(Request $request)
    {
        $token = $request->user()->currentAccessToken();
        if ($token && method_exists($token, 'delete')) {
            UserSession::where('token_id', $token->id)->update(['revoked_at' => now()]);
            $token->delete();
        }

        return response()->noContent();
    }

    public function me(Request $request)
    {
        return response()->json(['user' => $this->presentUser($request->user())]);
    }

    public function sessions(Request $request)
    {
        $current = $request->user()->currentAccessToken();

        return response()->json(['data' => UserSession::where('user_id', $request->user()->id)->whereNull('revoked_at')->latest()->get()->map(fn ($s) => [
            'id' => $s->id, 'client' => $s->client, 'device_name' => $s->device_name, 'ip_address' => $s->ip_address,
            'created_at' => $s->created_at?->toIso8601String(), 'last_seen_at' => $s->last_seen_at?->toIso8601String(),
            'current' => $current && isset($current->id) && $s->token_id === $current->id,
        ])]);
    }

    public function revokeSession(Request $request, int $id)
    {
        $session = UserSession::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
        $request->user()->tokens()->whereKey($session->token_id)->delete();
        $session->update(['revoked_at' => now()]);

        return response()->noContent();
    }

    public function revokeOtherSessions(Request $request)
    {
        $current = $request->user()->currentAccessToken();
        $currentId = $current && isset($current->id) ? $current->id : null;
        $request->user()->tokens()->when($currentId, fn ($q) => $q->whereKeyNot($currentId))->delete();
        UserSession::where('user_id', $request->user()->id)->when($currentId, fn ($q) => $q->where('token_id', '!=', $currentId))->whereNull('revoked_at')->update(['revoked_at' => now()]);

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
        $user->tokens()->delete();
        UserSession::where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        Audit::record('account.password_reset', $user, [], $user);

        return response()->json(['message' => 'Password updated. Sign in with your new password.']);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password:sanctum'],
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
        $request->validate(['password' => ['required', 'current_password:sanctum'], 'confirm' => ['accepted']]);
        $user = $request->user();
        if (WalletReservation::where('user_id', $user->id)->where('status', 'active')->exists()) {
            throw new ApiError('checks_in_progress', 'Wait for your running checks to finish before deleting your account.', 409);
        }

        DB::transaction(function () use ($user) {
            $balance = $this->wallet->forUser($user)->fresh()->availablePaise();
            if ($balance > 0) {
                BillingReviewItem::create(['user_id' => $user->id, 'kind' => 'closed_account_balance', 'amount_paise' => $balance, 'description' => 'Account deleted with remaining wallet balance; arrange a refund.', 'subject_type' => 'user', 'subject_id' => $user->id]);
            }
            UserIdDocument::where('user_id', $user->id)->update(['purge_after' => now()]);
            $user->tokens()->delete();
            UserSession::where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            // Financial and audit records are retained under their own rules; contact data is anonymised.
            $user->forceFill([
                'name' => 'Deleted user', 'email' => 'deleted+'.$user->id.'@invalid.eagleeye', 'mobile' => '+000'.str_pad((string) $user->id, 9, '0', STR_PAD_LEFT),
                'deletion_requested_at' => now(), 'password' => bin2hex(random_bytes(16)),
            ])->save();
            $user->delete();
        });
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

    private function authPayload(User $user, Request $request, string $client): array
    {
        $device = $request->input('device_name') ?: ($client === 'app' ? 'EagleEye app' : 'Web');
        $token = $user->createToken($client.':'.mb_substr($device, 0, 80));
        UserSession::create([
            'user_id' => $user->id, 'token_id' => $token->accessToken->id, 'client' => $client, 'device_name' => $device,
            'ip_address' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 250), 'last_seen_at' => now(),
        ]);

        return ['token' => $token->plainTextToken, 'token_type' => 'Bearer', 'user' => $this->presentUser($user)];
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
