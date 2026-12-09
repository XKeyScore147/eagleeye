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
        return ['paid_at' => 'datetime', 'last_reconciled_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /** Ledger posting reference: unique in wallet_ledger_entries, so a recharge can be credited only once. */
    public function postingReference(): string
    {
        return 'recharge:'.($this->provider === 'razorpay' ? $this->razorpay_order_id : $this->merchant_reference);
    }

    public function providerLabel(): string
    {
        return $this->provider === 'roxmint' ? 'UPI (Roxmint)' : 'Razorpay';
    }

    public function paymentReference(): ?string
    {
        return $this->provider === 'razorpay' ? $this->razorpay_payment_id : $this->provider_payment_id;
    }

    public function orderReference(): ?string
    {
        return $this->provider === 'razorpay' ? $this->razorpay_order_id : ($this->provider_attempt_id ?? $this->merchant_reference);
    }

    /** What the customer sees: pending | credited | failed | expired. */
    public function state(): string
    {
        return ['created' => 'pending', 'paid' => 'credited'][$this->status] ?? $this->status;
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function refunds(): HasMany { return $this->hasMany(PaymentRefund::class); }
    public function ledgerEntry(): BelongsTo { return $this->belongsTo(WalletLedgerEntry::class); }
}
