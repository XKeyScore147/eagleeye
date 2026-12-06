<?php

namespace App\Support;

use RuntimeException;

/** Domain error rendered as {"error":{"code","message","details"}} with a fixed HTTP status. */
class ApiError extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 400, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public function toJsonResponse()
    {
        return response()->json([
            'error' => array_filter([
                'code' => $this->errorCode,
                'message' => $this->getMessage(),
                'details' => $this->details ?: null,
            ], fn ($v) => $v !== null),
        ], $this->status);
    }
}
