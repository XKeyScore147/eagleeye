<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class VerificationRequest extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    public const OUTCOME_VERIFIED = 'verified';
    public const OUTCOME_NO_MATCH = 'no_match';
    public const OUTCOME_FAILED = 'failed';

    protected $guarded = ['id'];

    protected $hidden = ['inputs_encrypted', 'payload_hash'];

    protected function casts(): array
    {
        return [
            'inputs_encrypted' => 'encrypted:array',
            'inputs_masked' => 'array',
            'consent_accepted_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'result_viewed_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string { return 'reference'; }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function check(): BelongsTo { return $this->belongsTo(VerificationCheck::class, 'verification_check_id'); }
    public function version(): BelongsTo { return $this->belongsTo(VerificationCheckVersion::class, 'verification_check_version_id'); }
    public function attempts(): HasMany { return $this->hasMany(VerificationAttempt::class); }
    public function result(): HasOne { return $this->hasOne(VerificationResult::class); }
    public function reservation(): HasOne { return $this->hasOne(WalletReservation::class); }

    public function isFinal(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_FAILED], true);
    }
}
