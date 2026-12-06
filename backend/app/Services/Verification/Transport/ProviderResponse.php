<?php

namespace App\Services\Verification\Transport;

final class ProviderResponse
{
    public function __construct(
        public readonly ?int $status,
        public readonly ?string $body,
        public readonly array $headers = [],
        public readonly ?string $transportError = null, // timeout | connection | blocked_destination | response_too_large | redirect_blocked
        public readonly int $durationMs = 0,
        public readonly ?string $errorDetail = null,
    ) {}

    public static function failure(string $error, int $durationMs = 0, ?string $detail = null): self
    {
        return new self(null, null, [], $error, $durationMs, $detail);
    }

    public function json(): mixed
    {
        if ($this->body === null || trim($this->body) === '') {
            return null;
        }
        $d = json_decode($this->body, true);

        return json_last_error() === JSON_ERROR_NONE ? $d : null;
    }
}
