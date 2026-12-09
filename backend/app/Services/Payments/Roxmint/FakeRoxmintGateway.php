<?php

namespace App\Services\Payments\Roxmint;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Local simulator: no network. The checkout URL opens /wallet/recharge/simulate, where you pick an outcome. */
class FakeRoxmintGateway implements RoxmintGateway
{
    public function createCollection(string $body, string $idempotencyKey): array
    {
        $req = json_decode($body, true);
        $key = 'roxmint-fake:key:'.$idempotencyKey;
        $attemptId = Cache::get($key) ?? 'att_fake_'.Str::lower(Str::random(18));
        if (! Cache::has('roxmint-fake:att:'.$attemptId)) {
            Cache::put($key, $attemptId, now()->addDay());
            Cache::put('roxmint-fake:att:'.$attemptId, [
                'attempt_id' => $attemptId,
                'status' => 'PENDING',
                'amount' => $req['amount'],
                'merchant_reference' => $req['merchant_reference'],
                'payment_id' => null,
                'expires_at' => now()->addMinutes(15)->toIso8601String(),
            ], now()->addDay());
        }

        return $this->getCollection($attemptId);
    }

    public function getCollection(string $attemptId): array
    {
        $a = Cache::get('roxmint-fake:att:'.$attemptId) ?? throw new RoxmintRejected('Unknown attempt', 404);

        return $a + ['checkout' => ['url' => url('/wallet/recharge/simulate?attempt='.urlencode($attemptId))]];
    }

    /** Simulator only: decide the attempt's outcome. */
    public function settle(string $attemptId, string $status): array
    {
        $a = $this->getCollection($attemptId);
        unset($a['checkout']);
        $a['status'] = $status;
        $a['payment_id'] = $status === 'SUCCESS' ? 'pay_fake_'.Str::lower(Str::random(14)) : null;
        Cache::put('roxmint-fake:att:'.$attemptId, $a, now()->addDay());

        return $a;
    }

    public function mode(): string
    {
        return 'fake';
    }
}
