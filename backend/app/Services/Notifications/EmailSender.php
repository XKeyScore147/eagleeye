<?php

namespace App\Services\Notifications;

interface EmailSender
{
    /** @return array{ok: bool, id?: string, error?: string} */
    public function send(string $to, string $subject, string $body): array;

    public function name(): string;
}
