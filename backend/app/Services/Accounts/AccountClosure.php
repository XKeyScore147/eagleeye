<?php

namespace App\Services\Accounts;

use App\Models\BillingReviewItem;
use App\Models\User;
use App\Models\UserSession;
use App\Services\Wallet\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closing an account keeps everything: profile, ID documents, wallet ledger, checks and audit history.
 * The customer is signed out and can no longer sign in; their email and mobile are moved to
 * deleted_email / deleted_mobile so the same person can open a new account later.
 */
class AccountClosure
{
    public function __construct(private readonly WalletService $wallet) {}

    public function close(User $user, string $deletedBy, ?string $reason = null): int
    {
        return DB::transaction(function () use ($user, $deletedBy, $reason) {
            $balance = $this->wallet->forUser($user)->fresh()->availablePaise();
            if ($balance > 0) {
                BillingReviewItem::create(['user_id' => $user->id, 'kind' => 'closed_account_balance', 'amount_paise' => $balance,
                    'description' => 'Account deleted with remaining wallet balance; arrange a refund.', 'subject_type' => 'user', 'subject_id' => $user->id]);
            }
            $user->tokens()->delete();
            UserSession::where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->forceFill([
                'deleted_email' => $user->email, 'deleted_mobile' => $user->mobile,
                'email' => 'deleted+'.$user->id.'@invalid.eagleeye', 'mobile' => '+000'.str_pad((string) $user->id, 9, '0', STR_PAD_LEFT),
                'deleted_by' => $deletedBy, 'deletion_reason' => $reason,
                'deletion_requested_at' => now(), 'password' => bin2hex(random_bytes(16)),
            ])->save();
            $user->delete();

            return $balance;
        });
    }

    /** Re-opens a deleted account with its original email and mobile, if no other account uses them now. */
    public function restore(User $user): void
    {
        $taken = [];
        if ($user->deleted_email && User::where('email', $user->deleted_email)->exists()) {
            $taken['email'] = 'Another account now uses '.$user->deleted_email.'.';
        }
        if ($user->deleted_mobile && User::where('mobile', $user->deleted_mobile)->exists()) {
            $taken['mobile'] = 'Another account now uses '.$user->deleted_mobile.'.';
        }
        if ($taken) {
            throw ValidationException::withMessages(['restore' => implode(' ', $taken).' Delete or change that account first.']);
        }
        DB::transaction(function () use ($user) {
            $user->forceFill([
                'email' => $user->deleted_email ?? $user->email, 'mobile' => $user->deleted_mobile ?? $user->mobile,
                'deleted_email' => null, 'deleted_mobile' => null, 'deleted_by' => null, 'deletion_reason' => null, 'deletion_requested_at' => null,
            ])->save();
            $user->restore();
        });
    }
}
