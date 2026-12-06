<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CheckCategory extends Model
{
    protected $guarded = ['id'];

    public function checks(): HasMany { return $this->hasMany(VerificationCheck::class, 'category_id'); }
}
