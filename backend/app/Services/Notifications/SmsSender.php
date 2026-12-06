<?php

namespace App\Services\Notifications;

interface SmsSender
{
    /** @return array{ok: bool, id?: string, error?: string} */
    public function send(string $toE164, string $message): array;

    public function name(): string;
}
