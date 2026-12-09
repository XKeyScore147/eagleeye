<?php

namespace App\Services\Payments\Roxmint;

/** Roxmint definitely refused the request (a 4xx other than 409/429). */
class RoxmintRejected extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400, public readonly ?string $providerCode = null)
    {
        parent::__construct($message);
    }
}
