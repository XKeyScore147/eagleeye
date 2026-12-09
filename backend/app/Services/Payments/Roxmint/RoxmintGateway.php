<?php

namespace App\Services\Payments\Roxmint;

interface RoxmintGateway
{
    /**
     * POST /collections. $body is the exact JSON string to send; retries must send the same bytes with the same key.
     *
     * @return array the decoded create response (attempt_id, status, checkout.url, expires_at, ...)
     *
     * @throws RoxmintUncertain when Roxmint may or may not have created the attempt (timeout, 5xx, 429, 409)
     * @throws RoxmintRejected when Roxmint definitely refused it (other 4xx)
     */
    public function createCollection(string $body, string $idempotencyKey): array;

    /** GET /collections/{attempt_id}. Throws RoxmintUncertain when the status can't be read right now. */
    public function getCollection(string $attemptId): array;

    public function mode(): string;
}
