<?php

namespace App\Services\Payments\Roxmint;

use App\Models\PaymentEvent;
use App\Models\RechargeOrder;
use App\Models\User;
use App\Services\Payments\RechargeCreditor;
use App\Support\ApiError;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Roxmint hosted UPI recharges.
 *
 * Start: the recharge row (unique merchant reference, stable idempotency key, the exact request JSON) is committed
 * BEFORE Roxmint is called. If the create call's outcome is unknown, the recharge stays pending and the same bytes
 * are resent later with the same key, so Roxmint can never open two attempts for one recharge.
 *
 * Money moves only through RechargeCreditor, from a verified webhook or an authenticated status read.
 * Redirects back from checkout and anything the browser sends are hints for which recharge to show, never proof.
 */
class RoxmintRecharges
{
    public const MAX_CREATE_TRIES = 6;
    public const FINAL = ['FAILED' => 'failed', 'EXPIRED' => 'expired'];

    public function __construct(
        private readonly RoxmintGateway $gateway,
        private readonly RechargeCreditor $creditor,
    ) {}

    public function start(User $user, int $amountPaise): RechargeOrder
    {
        $reference = 'EE-RECHARGE-'.strtoupper((string) Str::ulid());
        $body = json_encode([
            'amount' => ['minor' => $amountPaise, 'currency' => 'INR'],
            'merchant_reference' => $reference,
            'presentation' => 'PAYXL_ONLY',
            // Required by Roxmint. WEB: EagleEye always opens Roxmint's hosted checkout URL in the browser.
            'device' => ['platform' => 'WEB'],
            'return_url' => self::returnUrl(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $order = RechargeOrder::create([
            'user_id' => $user->id,
            'provider' => 'roxmint',
            'receipt' => 'rch_'.Str::lower(Str::random(16)),
            'amount_paise' => $amountPaise,
            'currency' => 'INR',
            'status' => 'created',
            'merchant_reference' => $reference,
            'idempotency_key' => (string) Str::uuid(), // plain UUID: the most widely accepted Idempotency-Key format
            'provider_request' => $body,
        ]);
        $this->initiate($order);
        $order->refresh();
        if ($order->status === 'failed') {
            // 422, not 502: Cloudflare replaces 502 answers with its own error page.
            if (str_contains((string) $order->last_error, 'no_compatible_collection_source')) {
                throw new ApiError('payment_unavailable', 'UPI payment is not available for this amount right now. No money was taken. Try a different amount or try again later.', 422);
            }
            throw new ApiError('payment_gateway_error', 'The UPI payment service refused this recharge. No money was taken. Try again later.', 422);
        }

        return $order;
    }

    public static function returnUrl(): string
    {
        return (string) (config('services.roxmint.return_url') ?: url('/wallet/recharge/return'));
    }

    public function checkoutPayload(RechargeOrder $order): array
    {
        return [
            'recharge_id' => $order->id,
            'provider' => 'roxmint',
            'mode' => $this->gateway->mode(),
            'receipt' => strtoupper($order->receipt),
            'amount' => Money::toArray((int) $order->amount_paise),
            'status' => $order->status,
            'state' => $order->state(),
            // Null while Roxmint's answer is uncertain; the app polls the status endpoint until it appears.
            'checkout_url' => $this->openCheckoutUrl($order),
        ];
    }

    /** The hosted checkout link, only while it can still be paid. */
    public function openCheckoutUrl(RechargeOrder $order): ?string
    {
        if ($order->status !== 'created' || ! $order->checkout_url || ($order->expires_at && $order->expires_at->isPast())) {
            return null;
        }

        return $order->checkout_url;
    }

    /** Create the attempt (or recover it with the same key and body). Safe to call repeatedly. */
    public function initiate(RechargeOrder $order): void
    {
        if ($order->provider_attempt_id || $order->status !== 'created') {
            return;
        }
        $order->increment('create_attempts');
        try {
            $res = $this->gateway->createCollection((string) $order->provider_request, (string) $order->idempotency_key);
        } catch (RoxmintUncertain $e) {
            $order->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);

            return;
        } catch (RoxmintRejected $e) {
            RechargeOrder::whereKey($order->id)->where('status', 'created')->whereNull('provider_attempt_id')->update([
                'status' => 'failed', 'last_error' => mb_substr($e->getMessage(), 0, 250), 'failure_reason' => 'The payment service refused to start this payment',
            ]);

            return;
        }
        $this->saveAttempt($order, $res);
    }

    private function saveAttempt(RechargeOrder $order, array $res): void
    {
        $attemptId = $res['attempt_id'] ?? $res['id'] ?? null;
        $ref = $res['merchant_reference'] ?? null;
        if (! is_string($attemptId) || $attemptId === '' || ($ref !== null && $ref !== $order->merchant_reference)) {
            $order->update(['last_error' => 'Create answer had no attempt id or a different merchant reference']);

            return;
        }
        try {
            $order->update([
                'provider_attempt_id' => mb_substr($attemptId, 0, 80),
                'checkout_url' => self::safeUrl($res['checkout']['url'] ?? $res['checkout_url'] ?? null),
                'provider_status' => self::status($res),
                'expires_at' => self::time($res['expires_at'] ?? null),
                'last_error' => null,
            ]);
        } catch (UniqueConstraintViolationException) {
            $order->update(['last_error' => 'Roxmint returned an attempt id that belongs to another recharge']);

            return;
        }
        if (self::status($res) !== 'PENDING') {
            $this->applyStatus($order->fresh(), $res, 'create');
        }
        // A success webhook that arrived before we knew the attempt id is confirmed by an authenticated status read.
        if (PaymentEvent::where('provider', 'roxmint')->where('merchant_reference', $order->merchant_reference)->where('status', 'pending_match')->exists()) {
            $this->syncStatus($order->fresh(), 'webhook_confirm');
            $this->settleDeferredEvents($order->fresh());
        }
    }

    /** Authenticated GET /collections/{attempt_id}, applied to the recharge. */
    public function syncStatus(RechargeOrder $order, string $source = 'status'): string
    {
        if ($order->status === 'paid') {
            return 'already_credited';
        }
        if (! $order->provider_attempt_id) {
            if ($order->status === 'created' && $order->create_attempts < self::MAX_CREATE_TRIES) {
                $this->initiate($order);
            }

            return 'initiating';
        }
        try {
            $res = $this->gateway->getCollection($order->provider_attempt_id);
        } catch (RoxmintUncertain|RoxmintRejected $e) {
            $order->update(['last_error' => mb_substr($e->getMessage(), 0, 250), 'last_reconciled_at' => now()]);

            return 'unknown';
        }
        $order->update(['last_reconciled_at' => now()]);

        return $this->applyStatus($order, $res, $source);
    }

    /** Apply an authenticated Roxmint answer. Never moves a credited recharge backwards. */
    public function applyStatus(RechargeOrder $order, array $res, string $source): string
    {
        $status = self::status($res);
        $attemptId = $res['attempt_id'] ?? $res['id'] ?? null;
        $ref = $res['merchant_reference'] ?? null;
        if (($ref !== null && $ref !== $order->merchant_reference) || ($attemptId !== null && $attemptId !== $order->provider_attempt_id)) {
            $this->creditor->flagMismatch($order, "Roxmint status for recharge {$order->receipt} named a different attempt or reference. Not credited.");

            return 'mismatch';
        }

        if ($status === 'SUCCESS') {
            $amount = $res['amount']['minor'] ?? $res['amount_minor'] ?? null;
            $currency = $res['amount']['currency'] ?? $res['currency'] ?? '';
            if (! is_int($amount) && ! (is_string($amount) && ctype_digit($amount))) {
                $this->creditor->flagMismatch($order, "Roxmint reported success for recharge {$order->receipt} without an amount. Not credited.");

                return 'mismatch';
            }
            $payment = $res['payment_id'] ?? $res['paymentId'] ?? $order->provider_attempt_id;
            $result = $this->creditor->credit($order, (string) $payment, (int) $amount, (string) $currency, $source);
            if (in_array($result, ['credited', 'already_credited'], true)) {
                $this->saveEvidence($order, $res['utr'] ?? null, $res['evidenceStatus'] ?? $res['evidence_status'] ?? null);
            }

            return $result;
        }
        if (isset(self::FINAL[$status])) {
            RechargeOrder::whereKey($order->id)->where('status', 'created')->update([
                'status' => self::FINAL[$status], 'provider_status' => $status,
                'failure_reason' => $status === 'FAILED' ? 'The UPI payment failed' : 'The payment page expired before payment',
            ]);
            RechargeOrder::whereKey($order->id)->whereIn('status', ['failed', 'expired'])->update(['provider_status' => $status]);

            return 'marked_'.self::FINAL[$status];
        }
        if ($status === 'PENDING') {
            RechargeOrder::whereKey($order->id)->where('status', 'created')->update(['provider_status' => 'PENDING']);

            return 'pending';
        }

        return 'unknown_status';
    }

    // ---------------------------------------------------------------- webhooks

    /**
     * Endpoint setup: Roxmint verifies the URL by sending a challenge and expects {"challenge":"<same value>"} back.
     * Kept apart from payment events: a challenge is never stored, deduplicated or allowed near the wallet.
     * If the request carries a signature it must verify; an unsigned challenge is answered too, because echoing
     * a value changes nothing and Roxmint may verify the URL before the signing secret is saved here.
     *
     * @return string|null the challenge to echo, or null when this is not a setup challenge
     */
    public function setupChallenge(string $rawBody, ?string $queryChallenge, ?string $signature, ?string $timestamp): ?string
    {
        $body = json_decode($rawBody, true);
        $challenge = is_array($body) && array_key_exists('challenge', $body) ? $body['challenge'] : $queryChallenge;
        if ($challenge === null || $challenge === '') {
            return null;
        }
        if (is_array($body) && isset($body['data']) && ! array_key_exists('challenge', $body)) {
            return null; // a payment event, whatever the query string says
        }
        if (! is_string($challenge) || strlen($challenge) > 512) {
            throw new ApiError('invalid_challenge', 'Challenge must be a string of at most 512 characters.', 400);
        }
        if ($signature !== null && $signature !== '') {
            $this->verifySignature($rawBody, $signature, $timestamp);
        }
        Log::info('Roxmint endpoint verification challenge answered', ['signed' => (bool) $signature]);

        return $challenge;
    }

    /** Hex HMAC-SHA256 over "<timestamp>.<raw body>", constant-time compare, timestamp within the allowed window. */
    public function verifySignature(string $rawBody, ?string $signature, ?string $timestamp): void
    {
        $secret = (string) config('services.roxmint.webhook_secret');
        if ($secret === '' || ! $signature || ! $timestamp || ! ctype_digit($timestamp)) {
            throw new ApiError('invalid_signature', 'Webhook signature missing or invalid.', 401);
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
        $given = strtolower(trim((string) preg_replace('/^(sha256|v1)=/i', '', $signature)));
        if (! hash_equals($expected, $given)) {
            throw new ApiError('invalid_signature', 'Webhook signature missing or invalid.', 401);
        }
        $ts = (int) $timestamp;
        $ts = $ts > 100_000_000_000 ? intdiv($ts, 1000) : $ts; // milliseconds
        if (abs(now()->getTimestamp() - $ts) > (int) config('services.roxmint.webhook_tolerance_seconds', 300)) {
            throw new ApiError('stale_webhook', 'Webhook timestamp is outside the allowed window.', 401);
        }
    }

    /**
     * A payment event. $rawBody must be the exact request bytes (read before any JSON parsing).
     * Returns once the event is durably stored; processing failures are retried by reconcile().
     */
    public function handleWebhook(string $rawBody, ?string $signature, ?string $timestamp, ?string $headerEventId): array
    {
        $this->verifySignature($rawBody, $signature, $timestamp);

        $body = json_decode($rawBody, true);
        if (! is_array($body)) {
            throw new ApiError('invalid_payload', 'Malformed webhook payload.', 400);
        }
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $type = (string) ($body['type'] ?? $body['event'] ?? 'unknown');
        $eventId = $headerEventId ?: ($body['id'] ?? $body['event_id'] ?? null);
        $eventId = is_scalar($eventId) && $eventId !== '' ? (string) $eventId : 'sha256:'.hash('sha256', $rawBody);

        try {
            $event = PaymentEvent::create([
                'provider' => 'roxmint',
                'source' => 'webhook',
                'event_id' => mb_substr('roxmint:'.$eventId, 0, 120),
                'event_type' => mb_substr($type, 0, 64),
                'merchant_reference' => is_scalar($data['merchantReference'] ?? null) ? mb_substr((string) $data['merchantReference'], 0, 64) : null,
                'payload_summary' => ['type' => $type, 'data' => array_intersect_key($data, array_flip(['paymentId', 'merchantReference', 'amountPaise', 'currency', 'status', 'attemptId', 'utr', 'evidenceStatus', 'app']))],
            ]);
        } catch (UniqueConstraintViolationException) {
            return ['status' => 'duplicate'];
        }

        try {
            $result = $this->processEvent($event);
        } catch (\Throwable $e) {
            $event->update(['status' => 'failed', 'result' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 250)]);
            Log::warning('Roxmint webhook stored but not processed yet; reconcile will retry', ['event' => $event->id, 'error' => class_basename($e)]);
            $result = 'accepted';
        }

        return ['status' => $result];
    }

    /** Process a stored event. Also used by reconcile() to retry. */
    public function processEvent(PaymentEvent $event): string
    {
        $type = $event->payload_summary['type'] ?? $event->event_type;
        $d = $event->payload_summary['data'] ?? [];
        $order = $event->merchant_reference
            ? RechargeOrder::where('provider', 'roxmint')->where('merchant_reference', $event->merchant_reference)->first()
            : null;
        $done = function (string $status, string $result) use ($event) {
            $event->update(['status' => $status, 'result' => $result, 'processed_at' => $status === 'pending_match' ? null : now()]);

            return $result;
        };

        if (! $order) {
            return $done('ignored', 'unknown_reference');
        }

        if ($type === 'payment.success') {
            if (strtoupper((string) ($d['status'] ?? '')) !== 'SUCCESS') {
                return $done('ignored', 'status_not_success');
            }
            // Deferred events (no attempt id when they arrived) are confirmed via the authenticated status API.
            if (! $order->provider_attempt_id || $event->status === 'pending_match') {
                if (! $order->provider_attempt_id) {
                    return $done('pending_match', 'awaiting_attempt');
                }
                $result = $this->syncStatus($order, 'webhook_confirm');

                return in_array($result, ['credited', 'already_credited', 'mismatch'], true) ? $done('processed', $result) : $done('pending_match', 'confirm_'.$result);
            }
            // Every field must agree with the recharge before the event may reach the credit function.
            $payment = is_scalar($d['paymentId'] ?? null) && $d['paymentId'] !== '' ? (string) $d['paymentId'] : null;
            if (! $payment) {
                return $done('processed', $this->syncStatus($order, 'webhook_confirm')); // no id to match: ask Roxmint
            }
            $amount = $d['amountPaise'] ?? null;
            $paymentOk = in_array($payment, array_filter([$order->provider_attempt_id, $order->provider_payment_id]), true);
            $amountOk = (is_int($amount) || (is_string($amount) && ctype_digit($amount))) && (int) $amount === (int) $order->amount_paise;
            $currencyOk = strtoupper((string) ($d['currency'] ?? '')) === strtoupper($order->currency);
            $attemptOk = ! isset($d['attemptId']) || $d['attemptId'] === $order->provider_attempt_id;
            if (! $paymentOk || ! $amountOk || ! $currencyOk || ! $attemptOk) {
                $this->creditor->flagMismatch($order, "Roxmint success event {$event->event_id} does not match recharge {$order->receipt} (payment id, amount, currency or attempt). Not credited.", is_numeric($amount) ? (int) $amount : 0);

                return $done('processed', 'mismatch');
            }

            // A verified GPay success may come with utr: null and evidenceStatus UTR_PENDING. The payment is still
            // confirmed, so it is credited; the UTR is filled in later from the status API (reconcile()).
            $result = $this->creditor->credit($order, $payment, (int) $amount, (string) $d['currency'], 'webhook');
            if (in_array($result, ['credited', 'already_credited'], true)) {
                $this->saveEvidence($order, $d['utr'] ?? null, $d['evidenceStatus'] ?? null);
            }

            return $done('processed', $result);
        }

        if (in_array($type, ['payment.failed', 'payment.expired'], true)) {
            // Don't trust a failure event to close the recharge: read the real status (also catches late success).
            return $done('processed', $order->provider_attempt_id ? $this->syncStatus($order, 'webhook') : 'awaiting_attempt');
        }

        return $done('ignored', 'unhandled_type');
    }

    /** Store the UPI reference once known. Never touches money or status; a known UTR is never blanked. */
    public function saveEvidence(RechargeOrder $order, mixed $utr, mixed $evidenceStatus): void
    {
        $update = [];
        if (is_scalar($utr) && trim((string) $utr) !== '') {
            $update['provider_utr'] = mb_substr(trim((string) $utr), 0, 64);
        }
        if (is_string($evidenceStatus) && $evidenceStatus !== '') {
            $update['provider_evidence_status'] = mb_substr($evidenceStatus, 0, 32);
        }
        if ($update) {
            RechargeOrder::whereKey($order->id)->update($update);
        }
    }

    /** For a credited recharge whose UTR was pending: read the status again just to record the UTR. */
    public function refreshEvidence(RechargeOrder $order): bool
    {
        if ($order->status !== 'paid' || $order->provider_utr || ! $order->provider_attempt_id) {
            return false;
        }
        try {
            $res = $this->gateway->getCollection($order->provider_attempt_id);
        } catch (RoxmintUncertain|RoxmintRejected $e) {
            $order->update(['last_reconciled_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 250)]);

            return false;
        }
        $order->update(['last_reconciled_at' => now()]);
        $this->saveEvidence($order, $res['utr'] ?? null, $res['evidenceStatus'] ?? $res['evidence_status'] ?? null);

        return (bool) $order->fresh()->provider_utr;
    }

    private function settleDeferredEvents(RechargeOrder $order): void
    {
        if ($order->status !== 'paid') {
            return;
        }
        PaymentEvent::where('provider', 'roxmint')->where('merchant_reference', $order->merchant_reference)->where('status', 'pending_match')
            ->update(['status' => 'processed', 'result' => 'confirmed_by_status', 'processed_at' => now()]);
    }

    // ---------------------------------------------------------------- reconciliation

    /** Run by eagleeye:reconcile-payments (every 5 minutes). */
    public function reconcile(): array
    {
        $stats = ['roxmint_checked' => 0, 'roxmint_credited' => 0, 'roxmint_events_retried' => 0];
        $count = function (string $result) use (&$stats) {
            $stats['roxmint_checked']++;
            if ($result === 'credited') {
                $stats['roxmint_credited']++;
            }
        };

        // 1. Creation outcome unknown: resend the same body with the same key.
        RechargeOrder::where('provider', 'roxmint')->where('status', 'created')->whereNull('provider_attempt_id')
            ->where('created_at', '<', now()->subMinute())->orderBy('id')->limit(200)->get()
            ->each(function (RechargeOrder $o) {
                if ($o->create_attempts < self::MAX_CREATE_TRIES) {
                    $this->initiate($o);
                } elseif ($o->created_at->lt(now()->subHours((int) config('eagleeye.recharge.pending_expiry_hours', 24)))) {
                    RechargeOrder::whereKey($o->id)->where('status', 'created')->update(['status' => 'expired', 'failure_reason' => 'The payment page could not be started']);
                }
            });

        // 2. Open attempts and recently closed ones (late payments): read the authenticated status.
        RechargeOrder::where('provider', 'roxmint')->whereNotNull('provider_attempt_id')
            ->where(fn ($q) => $q->where('status', 'created')
                ->orWhere(fn ($q) => $q->whereIn('status', ['failed', 'expired'])
                    ->where('updated_at', '>', now()->subHours((int) config('services.roxmint.late_payment_hours', 72)))
                    ->where(fn ($q) => $q->whereNull('last_reconciled_at')->orWhere('last_reconciled_at', '<', now()->subMinutes(30)))))
            ->where('created_at', '<', now()->subMinute())
            ->where(fn ($q) => $q->whereNull('last_reconciled_at')->orWhere('last_reconciled_at', '<', now()->subMinutes(2)))
            ->orderBy('id')->limit(200)->get()
            ->each(function (RechargeOrder $o) use ($count) {
                $count($this->syncStatus($o, 'reconcile'));
                $o->refresh();
                $this->settleDeferredEvents($o);
                if ($o->status === 'created' && $o->created_at->lt(now()->subHours((int) config('eagleeye.recharge.pending_expiry_hours', 24)))) {
                    RechargeOrder::whereKey($o->id)->where('status', 'created')->update(['status' => 'expired', 'failure_reason' => 'No payment confirmation from Roxmint']);
                }
            });

        // 3. Credited recharges whose UTR was still pending (e.g. GPay): fetch it, at most every 30 minutes, for 7 days.
        RechargeOrder::where('provider', 'roxmint')->where('status', 'paid')->whereNull('provider_utr')->whereNotNull('provider_attempt_id')
            ->where('paid_at', '>', now()->subDays(7))
            ->where(fn ($q) => $q->whereNull('last_reconciled_at')->orWhere('last_reconciled_at', '<', now()->subMinutes(30)))
            ->orderBy('id')->limit(200)->get()
            ->each(function (RechargeOrder $o) use (&$stats) {
                if ($this->refreshEvidence($o)) {
                    $stats['roxmint_utr_filled'] = ($stats['roxmint_utr_filled'] ?? 0) + 1;
                }
            });

        // 4. Stored webhook events that could not be processed yet.
        PaymentEvent::where('provider', 'roxmint')->whereIn('status', ['received', 'failed', 'pending_match'])
            ->where('created_at', '>', now()->subDays(7))->orderBy('id')->limit(200)->get()
            ->each(function (PaymentEvent $e) use (&$stats) {
                $stats['roxmint_events_retried']++;
                try {
                    $this->processEvent($e);
                } catch (\Throwable $ex) {
                    $e->update(['status' => 'failed', 'result' => mb_substr(class_basename($ex).': '.$ex->getMessage(), 0, 250)]);
                }
            });

        return $stats;
    }

    // ---------------------------------------------------------------- helpers

    private static function status(array $res): string
    {
        return strtoupper((string) ($res['status'] ?? ''));
    }

    private static function time(mixed $v): ?Carbon
    {
        try {
            return is_string($v) && $v !== '' ? Carbon::parse($v) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function safeUrl(mixed $url): ?string
    {
        if (! is_string($url) || strlen($url) > 1000) {
            return null;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $ok = $scheme === 'https' || ($scheme === 'http' && ! app()->isProduction());

        return $ok ? $url : null;
    }
}
