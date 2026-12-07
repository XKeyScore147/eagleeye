<?php

namespace App\Services\Notifications;

interface SmsSender
{
    /** @return array{ok: bool, id?: string, error?: string} */
    /** $vars carries template values such as the OTP code, for WhatsApp templates. */
    public function send(string $toE164, string $message, array $vars = []): array;

    public function name(): string;
}
