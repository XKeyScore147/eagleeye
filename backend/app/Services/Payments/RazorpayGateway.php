<?php

namespace App\Services\Payments;

interface RazorpayGateway
{
    /** @return array{id: string, amount: int, currency: string, status: string} */
    public function createOrder(int $amountPaise, string $currency, string $receipt, array $notes = []): array;

    /** @return array{id: string, order_id: ?string, amount: int, currency: string, status: string} */
    public function fetchPayment(string $paymentId): array;

    /** @return list<array{id: string, order_id: ?string, amount: int, currency: string, status: string}> */
    public function orderPayments(string $orderId): array;

    /** @return array{id: string, amount: int, status: string} */
    public function refund(string $paymentId, int $amountPaise, array $notes = []): array;

    public function keyId(): string;

    public function mode(): string;
}
