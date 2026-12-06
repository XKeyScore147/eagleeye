<?php

namespace App\Services\Payments;

use App\Support\ApiError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Local Razorpay simulator. Orders and payments live in the cache. The portal shows a
 * "simulate payment" dialog in this mode; signatures are computed with the configured
 * secrets so the real verification code paths run unchanged.
 */
class FakeRazorpayGateway implements RazorpayGateway
{
    public function createOrder(int $amountPaise, string $currency, string $receipt, array $notes = []): array
    {
        $order = ['id' => 'order_'.Str::random(14), 'amount' => $amountPaise, 'currency' => $currency, 'receipt' => $receipt, 'status' => 'created'];
        Cache::put('fake_rzp:order:'.$order['id'], $order, now()->addDays(2));

        return $order;
    }

    /** Simulate the customer completing checkout. */
    public function capture(string $orderId, string $status = 'captured', ?int $amountOverride = null): array
    {
        $order = Cache::get('fake_rzp:order:'.$orderId) ?? throw new ApiError('not_found', 'Unknown order', 404);
        $payment = ['id' => 'pay_'.Str::random(14), 'order_id' => $orderId, 'amount' => $amountOverride ?? $order['amount'], 'currency' => $order['currency'], 'status' => $status, 'method' => 'upi'];
        Cache::put('fake_rzp:payment:'.$payment['id'], $payment, now()->addDays(2));
        Cache::put('fake_rzp:order_payments:'.$orderId, array_merge(Cache::get('fake_rzp:order_payments:'.$orderId, []), [$payment['id']]), now()->addDays(2));

        return $payment + ['signature' => hash_hmac('sha256', $orderId.'|'.$payment['id'], (string) config('services.razorpay.key_secret'))];
    }

    public function fetchPayment(string $paymentId): array
    {
        return Cache::get('fake_rzp:payment:'.$paymentId) ?? throw new ApiError('payment_not_found', 'Payment not found.', 404);
    }

    public function orderPayments(string $orderId): array
    {
        return array_values(array_filter(array_map(fn ($id) => Cache::get('fake_rzp:payment:'.$id), Cache::get('fake_rzp:order_payments:'.$orderId, []))));
    }

    public function refund(string $paymentId, int $amountPaise, array $notes = []): array
    {
        $this->fetchPayment($paymentId);

        return ['id' => 'rfnd_'.Str::random(14), 'payment_id' => $paymentId, 'amount' => $amountPaise, 'status' => 'processed'];
    }

    public function keyId(): string { return (string) (config('services.razorpay.key_id') ?: 'rzp_test_fake'); }

    public function mode(): string { return 'fake'; }
}
