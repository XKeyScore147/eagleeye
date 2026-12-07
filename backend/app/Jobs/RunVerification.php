<?php

namespace App\Jobs;

use App\Services\Verification\VerificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunVerification implements ShouldQueue
{
    use Queueable;

    /** Never retried automatically: a repeated provider call could be ambiguous. */
    public int $tries = 1;

    public int $timeout = 85; // provider calls may take up to 60 s; keep below the worker's --timeout=90

    public function __construct(public readonly int $requestId) {}

    public function handle(VerificationService $service): void
    {
        $service->execute($this->requestId);
    }
}
