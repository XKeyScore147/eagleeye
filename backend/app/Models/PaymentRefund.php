<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefund extends Model
{
    protected $guarded = ['id'];

    public function order(): BelongsTo { return $this->belongsTo(RechargeOrder::class, 'recharge_order_id'); }
}
