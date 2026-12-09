<?php

namespace App\Services\Payments;

use App\Models\BillingReviewItem;
use App\Models\RechargeOrder;
use App\Services\Notifications\NotificationService;
use App\Services\Wallet\WalletService;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The one place a recharge turns into wallet money, for every gateway and every path
 * (checkout, webhook, status check, reconciliation).
 *
 * Exactly once: the order row is locked, a paid order is never credited again, and the ledger's
 * unique posting reference ("recharge:<order ref>") plus the unique recharge_orders.ledger_entry_id
 * make a second credit impossible even if two requests race past the lock.
 */
class RechargeCreditor
{
    public function __construct(
        private readonly WalletService $wallet,
        private readonly NotificationService $notifications,
    ) {}

    /** @return string credited | already_credited | mismatch */
    public function credit(RechargeOrder $order, string $paymentReference, int $amountPaise, string $currency, string $source): string
    {
        try {
            return DB::transaction(function () use ($order, $paymentReference, $amountPaise, $currency, $source) {
                $order = RechargeOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
                if ($order->status === 'paid' || $order->ledger_entry_id) {
                    return 'already_credited';
                }
                if ($amountPaise !== (int) $order->amount_paise || strtoupper($currency) !== strtoupper($order->currency)) {
                    $this->flagMismatch($order, "Payment $paymentReference reported ".Money::format($amountPaise).' '.strtoupper($currency)
                        ." but recharge {$order->receipt} is ".Money::format((int) $order->amount_paise).' '.$order->currency.'. Not credited.', $amountPaise);

                    return 'mismatch';
                }

                $entry = $this->wallet->credit($order->user_id, (int) $order->amount_paise, 'recharge', $order->postingReference(), [
                    'label' => 'Wallet recharge',
                    'method' => $order->provider,
                    'external_reference' => mb_substr($paymentReference, 0, 120),
                    'source' => $order,
                ]);
                $paymentColumn = $order->provider === 'razorpay' ? 'razorpay_payment_id' : 'provider_payment_id';
                if (! $entry->wasRecentlyCreated) {
                    // The posting already exists (a racing path got there first): link it, credit nothing new.
                    $order->update(['status' => 'paid', 'ledger_entry_id' => $entry->id, 'paid_at' => $order->paid_at ?? now()]);

                    return 'already_credited';
                }
                $order->update([
                    'status' => 'paid', $paymentColumn => $paymentReference, 'ledger_entry_id' => $entry->id, 'paid_at' => now(), 'failure_reason' => null,
                ] + ($order->provider === 'razorpay' ? [] : ['provider_status' => 'SUCCESS', 'last_error' => null]));
                Audit::record('payment.recharge_credited', $order, ['amount_paise' => $order->amount_paise, 'source' => $source, 'provider' => $order->provider], null, $order->user_id);
                DB::afterCommit(fn () => $this->notifications->notify($order->user, 'wallet_credited', ['email'], [
                    'amount' => Money::format((int) $order->amount_paise), 'label' => $order->providerLabel(), 'reference' => $order->receipt,
                ]));

                return 'credited';
            });
        } catch (UniqueConstraintViolationException) {
            return 'already_credited'; // a concurrent path credited it first; the database refused the second posting
        }
    }

    public function flagMismatch(RechargeOrder $order, string $description, int $amountPaise = 0): void
    {
        BillingReviewItem::firstOrCreate(
            ['kind' => 'amount_mismatch', 'subject_type' => $order->getMorphClass(), 'subject_id' => $order->id],
            ['user_id' => $order->user_id, 'amount_paise' => $amountPaise, 'description' => mb_substr($description, 0, 500)],
        );
        RechargeOrder::whereKey($order->id)->where('status', '!=', 'paid')->update(['failure_reason' => 'Payment did not match the recharge']);
    }
}
