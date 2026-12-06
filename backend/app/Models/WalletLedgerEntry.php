<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/** Append-only ledger row. Updates and deletes are refused at the model layer. */
class WalletLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entries are append-only.'));
        static::deleting(fn () => throw new LogicException('Ledger entries are append-only.'));
    }

    public function source(): MorphTo { return $this->morphTo(); }
    public function admin(): BelongsTo { return $this->belongsTo(Admin::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function reverses(): BelongsTo { return $this->belongsTo(self::class, 'reverses_entry_id'); }

    public function signedAmount(): int
    {
        return $this->direction === 'credit' ? (int) $this->amount_paise : -(int) $this->amount_paise;
    }
}
