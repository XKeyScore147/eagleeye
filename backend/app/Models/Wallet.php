<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Wallet extends Model
{
    protected $guarded = ['id'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function entries(): HasMany { return $this->hasMany(WalletLedgerEntry::class); }
    public function reservations(): HasMany { return $this->hasMany(WalletReservation::class); }

    public function availablePaise(): int
    {
        return (int) $this->posted_balance_paise - (int) $this->reserved_paise;
    }
}
