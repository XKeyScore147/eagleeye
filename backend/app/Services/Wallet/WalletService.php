<?php

namespace App\Services\Wallet;

use App\Models\Admin;
use App\Models\BillingReviewItem;
use App\Models\User;
use App\Models\VerificationRequest;
use App\Models\Wallet;
use App\Models\WalletLedgerEntry;
use App\Models\WalletReservation;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * All wallet mutations go through here.
 *
 * Invariants:
 *  - posted_balance_paise == SUM(signed ledger amounts)
 *  - reserved_paise       == SUM(active reservations)
 *  - available            == posted - reserved, and a reservation never makes it negative
 *  - every ledger entry has a unique posting_reference, so an economic event posts once
 */
class WalletService
{
    public function forUser(User|int $user): Wallet
    {
        $userId = $user instanceof User ? $user->id : $user;

        return Wallet::firstOrCreate(['user_id' => $userId], ['currency' => 'INR']);
    }

    public function summary(User $user): array
    {
        $w = $this->forUser($user)->fresh();

        return [
            'currency' => 'INR',
            'posted' => Money::toArray((int) $w->posted_balance_paise),
            'reserved' => Money::toArray((int) $w->reserved_paise),
            'available' => Money::toArray(max(0, $w->availablePaise())),
            'pending_checks' => WalletReservation::where('wallet_id', $w->id)->where('status', 'active')->count(),
        ];
    }

    /** Lock and return the wallet row. Must be called inside a transaction. */
    private function lock(int $userId): Wallet
    {
        $this->forUser($userId);

        return Wallet::where('user_id', $userId)->lockForUpdate()->firstOrFail();
    }

    /**
     * Post one ledger entry against a locked wallet. If the posting reference was used before
     * the original entry is returned and nothing changes (idempotent replay).
     */
    private function post(Wallet $wallet, string $direction, string $category, int $amount, string $reference, array $attrs = []): WalletLedgerEntry
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Ledger amounts must be positive paise.');
        }
        if ($existing = WalletLedgerEntry::where('posting_reference', $reference)->first()) {
            return $existing;
        }

        $delta = $direction === 'credit' ? $amount : -$amount;
        DB::table('wallets')->where('id', $wallet->id)->update([
            'posted_balance_paise' => DB::raw('posted_balance_paise + ('.(int) $delta.')'),
            'updated_at' => now(),
        ]);
        $wallet->refresh();

        $source = $attrs['source'] ?? null;
        unset($attrs['source']);

        return WalletLedgerEntry::create(array_merge([
            'wallet_id' => $wallet->id,
            'user_id' => $wallet->user_id,
            'direction' => $direction,
            'category' => $category,
            'amount_paise' => $amount,
            'balance_after_paise' => $wallet->posted_balance_paise,
            'posting_reference' => $reference,
            'source_type' => $source instanceof Model ? $source->getMorphClass() : null,
            'source_id' => $source instanceof Model ? $source->getKey() : null,
        ], $attrs));
    }

    public function credit(int $userId, int $amount, string $category, string $reference, array $attrs = []): WalletLedgerEntry
    {
        return DB::transaction(fn () => $this->post($this->lock($userId), 'credit', $category, $amount, $reference, $attrs));
    }

    // ---------------------------------------------------------------- reservations

    /**
     * Reserve the price for a verification request. Uses a conditional UPDATE so that two
     * concurrent submissions can never push available balance below zero, on any database.
     * Must run inside the same transaction that created the request.
     */
    public function reserve(VerificationRequest $request): WalletReservation
    {
        $wallet = $this->lock($request->user_id);
        $amount = (int) $request->price_paise;

        if ($amount > 0) {
            $affected = DB::table('wallets')
                ->where('id', $wallet->id)
                ->whereRaw('posted_balance_paise - reserved_paise >= ?', [$amount])
                ->update(['reserved_paise' => DB::raw('reserved_paise + '.$amount), 'updated_at' => now()]);

            if ($affected !== 1) {
                $wallet->refresh();
                throw new ApiError('insufficient_balance', 'Your available balance is too low for this check. Recharge your wallet and try again.', 402, [
                    'required' => Money::toArray($amount),
                    'available' => Money::toArray(max(0, $wallet->availablePaise())),
                ]);
            }
        }

        return WalletReservation::create([
            'wallet_id' => $wallet->id,
            'user_id' => $request->user_id,
            'verification_request_id' => $request->id,
            'amount_paise' => $amount,
            'status' => 'active',
            'settlement_reference' => 'verification:'.$request->reference,
        ]);
    }

    /** Convert an active reservation into one debit. Safe to call repeatedly. */
    public function settle(WalletReservation $reservation, string $label): ?WalletLedgerEntry
    {
        return DB::transaction(function () use ($reservation, $label) {
            $wallet = $this->lock($reservation->user_id);
            $res = WalletReservation::whereKey($reservation->id)->lockForUpdate()->first();
            if ($res->status !== 'active') {
                return WalletLedgerEntry::where('posting_reference', $res->settlement_reference)->first();
            }

            $entry = null;
            if ($res->amount_paise > 0) {
                $entry = $this->post($wallet, 'debit', 'verification_charge', (int) $res->amount_paise, $res->settlement_reference, [
                    'label' => $label,
                    'source' => $res->request,
                ]);
            }
            $this->unreserve($wallet, $res, 'settled');

            return $entry;
        });
    }

    /** Release an active reservation without charging. Safe to call repeatedly. */
    public function release(WalletReservation $reservation, string $reason): void
    {
        DB::transaction(function () use ($reservation, $reason) {
            $wallet = $this->lock($reservation->user_id);
            $res = WalletReservation::whereKey($reservation->id)->lockForUpdate()->first();
            if ($res->status === 'active') {
                $this->unreserve($wallet, $res, 'released', $reason);
            }
        });
    }

    private function unreserve(Wallet $wallet, WalletReservation $res, string $status, ?string $reason = null): void
    {
        DB::table('wallets')->where('id', $wallet->id)->update([
            'reserved_paise' => DB::raw('reserved_paise - '.(int) $res->amount_paise),
            'updated_at' => now(),
        ]);
        $res->update(['status' => $status, 'release_reason' => $reason, 'resolved_at' => now()]);
    }

    // ---------------------------------------------------------------- admin adjustments

    public function manualCredit(User $user, Admin $admin, int $amount, string $method, string $reason, ?string $externalReference, string $requestKey): WalletLedgerEntry
    {
        $max = (int) config('eagleeye.manual_credit.max_paise');
        if ($amount < 1 || $amount > $max) {
            throw new ApiError('invalid_amount', 'Manual credit must be between ₹0.01 and '.Money::format($max).'.', 422);
        }
        $labels = config('eagleeye.manual_credit.methods');
        if (! isset($labels[$method])) {
            throw new ApiError('invalid_method', 'Unknown credit method.', 422);
        }

        $entry = $this->credit($user->id, $amount, 'manual_credit', 'manual:'.$requestKey, [
            'label' => $labels[$method],
            'method' => $method,
            'reason' => $reason,
            'external_reference' => $externalReference,
            'admin_id' => $admin->id,
        ]);

        if ($entry->wasRecentlyCreated) {
            Audit::record('wallet.manual_credit', $entry, ['amount_paise' => $amount, 'method' => $method, 'reason' => $reason, 'reference' => $externalReference], $admin, $user->id);
        }

        return $entry;
    }

    /**
     * Reverse a manual credit with a linked debit. The original entry is preserved.
     * If the user has already spent part of it, only the available amount is reversed and
     * the shortfall is flagged for billing review.
     *
     * @return array{entry: ?WalletLedgerEntry, shortfall_paise: int}
     */
    public function reverseManualCredit(WalletLedgerEntry $original, Admin $admin, string $reason): array
    {
        if ($original->category !== 'manual_credit') {
            throw new ApiError('not_reversible', 'Only manual credits can be reversed here.', 422);
        }
        if (WalletLedgerEntry::where('reverses_entry_id', $original->id)->exists() || BillingReviewItem::where('subject_type', $original->getMorphClass())->where('subject_id', $original->id)->where('kind', 'reversal_shortfall')->exists()) {
            throw new ApiError('already_reversed', 'This credit has already been reversed.', 409);
        }

        return $this->debitUpToAvailable(
            userId: $original->user_id,
            amount: (int) $original->amount_paise,
            category: 'manual_credit_reversal',
            reference: 'reversal:'.$original->id,
            attrs: ['label' => 'Credit reversal', 'reason' => $reason, 'reverses_entry_id' => $original->id, 'admin_id' => $admin->id, 'method' => $original->method],
            reviewKind: 'reversal_shortfall',
            reviewSubject: $original,
            reviewText: 'Manual credit #'.$original->id.' reversal could not be fully recovered',
            auditActor: $admin,
        );
    }

    /**
     * Debit up to the user's available balance; anything that cannot be recovered becomes a
     * billing review item. Used for manual reversals, refunds and disputes.
     *
     * @return array{entry: ?WalletLedgerEntry, shortfall_paise: int}
     */
    public function debitUpToAvailable(int $userId, int $amount, string $category, string $reference, array $attrs, string $reviewKind, Model $reviewSubject, string $reviewText, ?Admin $auditActor = null): array
    {
        return DB::transaction(function () use ($userId, $amount, $category, $reference, $attrs, $reviewKind, $reviewSubject, $reviewText, $auditActor) {
            $wallet = $this->lock($userId);
            if ($existing = WalletLedgerEntry::where('posting_reference', $reference)->first()) {
                return ['entry' => $existing, 'shortfall_paise' => 0];
            }

            $recoverable = min($amount, max(0, $wallet->availablePaise()));
            $shortfall = $amount - $recoverable;
            $entry = $recoverable > 0 ? $this->post($wallet, 'debit', $category, $recoverable, $reference, $attrs) : null;

            if ($shortfall > 0) {
                BillingReviewItem::create([
                    'user_id' => $userId,
                    'kind' => $reviewKind,
                    'amount_paise' => $shortfall,
                    'description' => $reviewText.': '.Money::format($shortfall).' already spent.',
                    'subject_type' => $reviewSubject->getMorphClass(),
                    'subject_id' => $reviewSubject->getKey(),
                ]);
            }
            Audit::record('wallet.'.$category, $entry ?? $reviewSubject, ['amount_paise' => $amount, 'recovered_paise' => $recoverable, 'shortfall_paise' => $shortfall, 'reason' => $attrs['reason'] ?? null], $auditActor, $userId);

            return ['entry' => $entry, 'shortfall_paise' => $shortfall];
        });
    }

    /** Recompute balances from source rows (used by reconciliation and tests). */
    public function verifyIntegrity(Wallet $wallet): array
    {
        $ledger = (int) WalletLedgerEntry::where('wallet_id', $wallet->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount_paise ELSE -amount_paise END), 0) AS s")
            ->value('s');
        $reserved = (int) WalletReservation::where('wallet_id', $wallet->id)->where('status', 'active')->sum('amount_paise');
        $wallet->refresh();

        return [
            'ok' => $ledger === (int) $wallet->posted_balance_paise && $reserved === (int) $wallet->reserved_paise,
            'ledger_sum' => $ledger,
            'posted' => (int) $wallet->posted_balance_paise,
            'active_reservations' => $reserved,
            'reserved' => (int) $wallet->reserved_paise,
        ];
    }
}
