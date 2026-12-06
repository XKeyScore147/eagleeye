<?php

namespace App\Services\Payments;

use App\Support\ApiError;
use Illuminate\Support\Facades\Http;

class LiveRazorpayGateway implements RazorpayGateway
{
    private function client()
    {
        return Http::baseUrl(config('services.razorpay.base_url'))
            ->withBasicAuth((string) config('services.razorpay.key_id'), (string) config('services.razorpay.key_secret'))
            ->acceptJson()->timeout(15);
    }

    private function call(string $method, string $path, array $data = []): array
    {
        try {
            $res = $this->client()->send($method, $path, $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        } catch (\Throwable) {
            throw new ApiError('payment_gateway_unavailable', 'The payment service is unreachable. Try again shortly.', 503);
        }
        if (! $res->successful()) {
            throw new ApiError('payment_gateway_error', 'The payment service rejected the request.', 502, ['gateway_code' => $res->json('error.code')]);
        }

        return $res->json();
    }

    public function createOrder(int $amountPaise, string $currency, string $receipt, array $notes = []): array
    {
        return $this->call('POST', '/orders', ['amount' => $amountPaise, 'currency' => $currency, 'receipt' => $receipt, 'notes' => $notes]);
    }

    public function fetchPayment(string $paymentId): array
    {
        return $this->call('GET', '/payments/'.rawurlencode($paymentId));
    }

    public function orderPayments(string $orderId): array
    {
        return $this->call('GET', '/orders/'.rawurlencode($orderId).'/payments')['items'] ?? [];
    }

    public function refund(string $paymentId, int $amountPaise, array $notes = []): array
    {
        return $this->call('POST', '/payments/'.rawurlencode($paymentId).'/refund', ['amount' => $amountPaise, 'notes' => $notes]);
    }

    public function keyId(): string { return (string) config('services.razorpay.key_id'); }

    public function mode(): string { return 'live'; }
}
