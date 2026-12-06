<?php

namespace App\Services\Payments;

use App\Models\Admin;
use App\Models\BillingReviewItem;
use App\Models\PaymentEvent;
use App\Models\PaymentRefund;
use App\Models\RechargeOrder;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Services\Wallet\WalletService;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RechargeService
{
    public function __construct(
        private readonly RazorpayGateway $gateway,
        private readonly WalletService $wallet,
        private readonly NotificationService $notifications,
    ) {}

    public function create(User $user, int $amountPaise): array
    {
        if ($user->status === User::STATUS_SUSPENDED) {
            throw new ApiError('account_suspended', 'Your account is suspended. Recharges are blocked.', 403);
        }
        if (! $user->isApproved()) {
            throw new ApiError('account_not_approved', 'Your account must be approved before you can recharge.', 403);
        }
        $min = config('eagleeye.recharge.min_paise');
        $max = config('eagleeye.recharge.max_paise');
        if ($amountPaise < $min || $amountPaise > $max) {
            throw new ApiError('validation_failed', 'Check the highlighted fields.', 422, ['fields' => ['amount_paise' => ['Enter an amount between '.Money::format($min).' and '.Money::format($max).'.']]]);
        }

        $order = RechargeOrder::create([
            'user_id' => $user->id,
            'receipt' => 'rch_'.Str::lower(Str::random(16)),
            'amount_paise' => $amountPaise,
            'currency' => 'INR',
            'status' => 'created',
        ]);
        $gw = $this->gateway->createOrder($amountPaise, 'INR', $order->receipt, ['user_id' => (string) $user->id, 'recharge_id' => (string) $order->id]);
        $order->update(['razorpay_order_id' => $gw['id']]);

        return $this->checkoutPayload($order->fresh(), $user);
    }

    public function checkoutPayload(RechargeOrder $order, User $user): array
    {
        return [
            'recharge_id' => $order->id,
            'mode' => $this->gateway->mode(),
            'key_id' => $this->gateway->keyId(),
            'order_id' => $order->razorpay_order_id,
            'amount' => Money::toArray((int) $order->amount_paise),
            'currency' => 'INR',
            'name' => 'EagleEye',
            'description' => 'Wallet recharge',
            'prefill' => ['name' => $user->name, 'email' => $user->email, 'contact' => $user->mobile],
            'status' => $order->status,
        ];
    }

    /** Checkout handler: signature check, then the captured payment is verified against the order. */
    public function confirmCheckout(User $user, RechargeOrder $order, string $orderId, string $paymentId, string $signature): RechargeOrder
    {
        if ($order->user_id !== $user->id || $order->razorpay_order_id !== $orderId) {
            throw new ApiError('not_found', 'Recharge not found.', 404);
        }
        $expected = hash_hmac('sha256', $orderId.'|'.$paymentId, (string) config('services.razorpay.key_secret'));
        if (! hash_equals($expected, $signature)) {
            throw new ApiError('invalid_signature', 'Payment confirmation could not be verified.', 400);
        }
        $this->logEvent('checkout', 'checkout:'.$paymentId, 'checkout.confirmed', $orderId, $paymentId, ['order_id' => $orderId, 'payment_id' => $paymentId]);

        $payment = $this->gateway->fetchPayment($paymentId);
        $this->applyCapturedPayment($order, $payment, 'checkout');

        return $order->fresh();
    }

    /**
     * Process a Razorpay webhook. The raw body must be passed unmodified for the signature check.
     * Replayed events are recorded once (unique event id) and the credit itself is idempotent.
     */
    public function handleWebhook(string $rawBody, ?string $signature, ?string $eventId): array
    {
        $secret = (string) config('services.razorpay.webhook_secret');
        if ($secret === '' || ! $signature || ! hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature)) {
            throw new ApiError('invalid_signature', 'Webhook signature mismatch.', 400);
        }
        $data = json_decode($rawBody, true);
        if (! is_array($data) || empty($data['event'])) {
            throw new ApiError('invalid_payload', 'Malformed webhook payload.', 400);
        }
        $type = $data['event'];
        $payment = $data['payload']['payment']['entity'] ?? null;
        $refund = $data['payload']['refund']['entity'] ?? null;
        $dispute = $data['payload']['dispute']['entity'] ?? null;
        $orderEntity = $data['payload']['order']['entity'] ?? null;
        $eventId = $eventId ?: 'evt_'.hash('sha256', $rawBody);

        $event = $this->logEvent('webhook', $eventId, $type, $payment['order_id'] ?? $orderEntity['id'] ?? null, $payment['id'] ?? $refund['payment_id'] ?? $dispute['payment_id'] ?? null, [
            'event' => $type,
            'payment' => $payment ? array_intersect_key($payment, array_flip(['id', 'order_id', 'amount', 'currency', 'status', 'method'])) : null,
            'refund' => $refund ? array_intersect_key($refund, array_flip(['id', 'payment_id', 'amount', 'status'])) : null,
            'dispute' => $dispute ? array_intersect_key($dispute, array_flip(['id', 'payment_id', 'amount', 'status', 'phase'])) : null,
        ]);
        if (! $event) {
            return ['status' => 'duplicate'];
        }

        try {
            $result = match (true) {
                in_array($type, ['payment.captured', 'order.paid'], true) && $payment => $this->webhookCaptured($payment),
                $type === 'payment.failed' && $payment => $this->webhookFailed($payment),
                in_array($type, ['refund.processed', 'refund.created'], true) && $refund => $this->recordRefund($refund['payment_id'], $refund['id'], (int) $refund['amount'], $refund['status'] ?? 'processed'),
                str_starts_with($type, 'payment.dispute.') && $dispute => $this->recordDispute($dispute, $type),
                default => 'ignored',
            };
            $event->update(['status' => $result === 'ignored' ? 'ignored' : 'processed', 'result' => $result, 'processed_at' => now()]);
        } catch (\Throwable $e) {
            $event->update(['status' => 'failed', 'result' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 250)]);
            throw $e;
        }

        return ['status' => $result];
    }

    private function webhookCaptured(array $payment): string
    {
        $order = RechargeOrder::where('razorpay_order_id', $payment['order_id'] ?? '')->first();
        if (! $order) {
            return 'unknown_order';
        }
        // Never trust the webhook body alone for money: re-fetch the payment from the API.
        return $this->applyCapturedPayment($order, $this->gateway->fetchPayment($payment['id']), 'webhook');
    }

    private function webhookFailed(array $payment): string
    {
        RechargeOrder::where('razorpay_order_id', $payment['order_id'] ?? '')->where('status', 'created')
            ->update(['status' => 'failed', 'failure_reason' => 'Payment failed at checkout']);

        return 'marked_failed';
    }

    /** The single place that credits a recharge. Exactly-once via row lock + unique posting reference. */
    public function applyCapturedPayment(RechargeOrder $order, array $payment, string $source): string
    {
        return DB::transaction(function () use ($order, $payment, $source) {
            $order = RechargeOrder::whereKey($order->id)->lockForUpdate()->first();
            if ($order->status === 'paid') {
                return 'already_credited';
            }
            if (($payment['status'] ?? '') !== 'captured') {
                return 'not_captured';
            }
            if (($payment['order_id'] ?? null) !== $order->razorpay_order_id || (int) ($payment['amount'] ?? -1) !== (int) $order->amount_paise || strtoupper($payment['currency'] ?? '') !== $order->currency) {
                BillingReviewItem::firstOrCreate(
                    ['kind' => 'amount_mismatch', 'subject_type' => $order->getMorphClass(), 'subject_id' => $order->id],
                    ['user_id' => $order->user_id, 'amount_paise' => (int) ($payment['amount'] ?? 0), 'description' => "Captured payment {$payment['id']} does not match recharge {$order->receipt} (order, amount or currency). Not credited."],
                );
                $order->update(['failure_reason' => 'Payment did not match order']);

                return 'mismatch';
            }

            $entry = $this->wallet->credit($order->user_id, (int) $order->amount_paise, 'recharge', 'recharge:'.$order->razorpay_order_id, [
                'label' => 'Wallet recharge',
                'method' => 'razorpay',
                'external_reference' => $payment['id'],
                'source' => $order,
            ]);
            $order->update(['status' => 'paid', 'razorpay_payment_id' => $payment['id'], 'ledger_entry_id' => $entry->id, 'paid_at' => now(), 'failure_reason' => null]);
            Audit::record('payment.recharge_credited', $order, ['amount_paise' => $order->amount_paise, 'source' => $source], null, $order->user_id);
            DB::afterCommit(fn () => $this->notifications->notify($order->user, 'wallet_credited', ['email'], ['amount' => Money::format((int) $order->amount_paise), 'label' => 'Razorpay', 'reference' => $order->receipt]));

            return 'credited';
        });
    }

    public function adminRefund(RechargeOrder $order, Admin $admin, int $amountPaise, string $reason): PaymentRefund
    {
        if ($order->status !== 'paid' || ! $order->razorpay_payment_id) {
            throw new ApiError('not_refundable', 'Only paid recharges can be refunded.', 422);
        }
        $refunded = (int) $order->refunds()->where('kind', 'refund')->sum('amount_paise');
        if ($amountPaise < 1 || $amountPaise > $order->amount_paise - $refunded) {
            throw new ApiError('invalid_amount', 'Refund cannot exceed '.Money::format($order->amount_paise - $refunded).'.', 422);
        }
        $gw = $this->gateway->refund($order->razorpay_payment_id, $amountPaise, ['reason' => mb_substr($reason, 0, 200)]);
        $this->recordRefund($order->razorpay_payment_id, $gw['id'], $amountPaise, $gw['status'] ?? 'processed', $admin, $reason);

        return PaymentRefund::where('external_id', $gw['id'])->firstOrFail();
    }

    /** Record a refund and its wallet effect once, whether it arrives from the admin or a webhook. */
    public function recordRefund(string $paymentId, string $refundId, int $amountPaise, string $status, ?Admin $admin = null, ?string $reason = null): string
    {
        $order = RechargeOrder::where('razorpay_payment_id', $paymentId)->first();
        if (! $order) {
            return 'unknown_payment';
        }
        try {
            $refund = PaymentRefund::firstOrCreate(['external_id' => $refundId], [
                'recharge_order_id' => $order->id, 'kind' => 'refund', 'amount_paise' => $amountPaise, 'status' => $status, 'initiated_by' => $admin?->id,
            ]);
        } catch (QueryException) {
            $refund = PaymentRefund::where('external_id', $refundId)->firstOrFail();
        }
        $refund->update(['status' => $status]);
        if ($refund->ledger_entry_id || $refund->shortfall_paise > 0 || $status === 'failed') {
            return 'already_recorded';
        }

        $res = $this->wallet->debitUpToAvailable($order->user_id, $amountPaise, 'payment_refund', 'refund:'.$refundId,
            ['label' => 'Recharge refund', 'method' => 'razorpay', 'external_reference' => $refundId, 'reason' => $reason, 'admin_id' => $admin?->id, 'source' => $refund],
            'refund_shortfall', $refund, "Refund $refundId on recharge {$order->receipt}", $admin);
        $refund->update(['ledger_entry_id' => $res['entry']?->id, 'shortfall_paise' => $res['shortfall_paise']]);

        return $res['shortfall_paise'] > 0 ? 'refund_recorded_with_shortfall' : 'refund_recorded';
    }

    private function recordDispute(array $dispute, string $type): string
    {
        $order = RechargeOrder::where('razorpay_payment_id', $dispute['payment_id'] ?? '')->first();
        if (! $order) {
            return 'unknown_payment';
        }
        $record = PaymentRefund::firstOrCreate(['external_id' => $dispute['id']], [
            'recharge_order_id' => $order->id, 'kind' => 'dispute', 'amount_paise' => (int) $dispute['amount'], 'status' => $dispute['status'] ?? 'open',
        ]);
        $record->update(['status' => $dispute['status'] ?? str_replace('payment.dispute.', '', $type)]);

        // Funds leave the wallet once, when the dispute is lost.
        if ($type === 'payment.dispute.lost' && ! $record->ledger_entry_id && (int) $record->shortfall_paise === 0) {
            $res = $this->wallet->debitUpToAvailable($order->user_id, (int) $record->amount_paise, 'payment_dispute', 'dispute:'.$record->external_id,
                ['label' => 'Payment dispute', 'method' => 'razorpay', 'external_reference' => $record->external_id, 'source' => $record],
                'dispute_shortfall', $record, "Dispute {$record->external_id} on recharge {$order->receipt}");
            $record->update(['ledger_entry_id' => $res['entry']?->id, 'shortfall_paise' => $res['shortfall_paise']]);

            return 'dispute_debited';
        }
        if ($type === 'payment.dispute.created') {
            BillingReviewItem::firstOrCreate(['kind' => 'dispute_opened', 'subject_type' => $record->getMorphClass(), 'subject_id' => $record->id],
                ['user_id' => $order->user_id, 'amount_paise' => (int) $record->amount_paise, 'description' => "Dispute {$record->external_id} opened on recharge {$order->receipt}."]);
        }

        return 'dispute_'.($dispute['status'] ?? 'updated');
    }

    /** Catch missed webhooks/checkout confirmations and expire abandoned orders. */
    public function reconcile(): array
    {
        $stats = ['checked' => 0, 'credited' => 0, 'expired' => 0];
        RechargeOrder::where('status', 'created')->whereNotNull('razorpay_order_id')->where('created_at', '<', now()->subMinutes(5))->orderBy('id')
            ->chunkById(100, function ($orders) use (&$stats) {
                foreach ($orders as $order) {
                    $stats['checked']++;
                    try {
                        $payments = $this->gateway->orderPayments($order->razorpay_order_id);
                    } catch (\Throwable) {
                        continue;
                    }
                    foreach ($payments as $p) {
                        if (($p['status'] ?? '') === 'captured' && $this->applyCapturedPayment($order, $p, 'reconcile') === 'credited') {
                            $stats['credited']++;
                            $this->logEvent('reconcile', 'reconcile:'.$p['id'], 'reconcile.credited', $order->razorpay_order_id, $p['id'], ['amount' => $p['amount']]);
                            continue 2;
                        }
                    }
                    $order->update(['last_reconciled_at' => now()]);
                    if ($order->created_at->lt(now()->subHours(config('eagleeye.recharge.pending_expiry_hours')))) {
                        $order->update(['status' => 'expired']);
                        $stats['expired']++;
                    }
                }
            });

        return $stats;
    }

    private function logEvent(string $source, string $eventId, string $type, ?string $orderId, ?string $paymentId, array $summary): ?PaymentEvent
    {
        try {
            return PaymentEvent::create([
                'source' => $source, 'event_id' => $eventId, 'event_type' => $type,
                'razorpay_order_id' => $orderId, 'razorpay_payment_id' => $paymentId, 'payload_summary' => $summary,
            ]);
        } catch (QueryException) {
            return null; // duplicate event id
        }
    }
}
