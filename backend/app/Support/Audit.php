<?php

namespace App\Support;

use App\Models\Admin;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

final class Audit
{
    public static function record(string $action, ?Model $subject = null, array $context = [], Admin|User|null $actor = null, ?int $userId = null): AuditEvent
    {
        $actor ??= auth('admin')->user() ?? auth()->user();

        return AuditEvent::create([
            'actor_type' => $actor instanceof Admin ? 'admin' : ($actor instanceof User ? 'user' : 'system'),
            'actor_id' => $actor?->getKey(),
            'action' => $action,
            'subject_type' => $subject ? $subject->getMorphClass() : null,
            'subject_id' => $subject?->getKey(),
            'user_id' => $userId ?? ($subject instanceof User ? $subject->id : ($subject?->getAttribute('user_id'))),
            'context' => Redactor::secrets($context),
            'ip_address' => request()?->ip(),
        ]);
    }
}
