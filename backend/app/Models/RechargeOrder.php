<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RechargeOrder extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'last_reconciled_at' => 'datetime'];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function refunds(): HasMany { return $this->hasMany(PaymentRefund::class); }
    public function ledgerEntry(): BelongsTo { return $this->belongsTo(WalletLedgerEntry::class); }
}
