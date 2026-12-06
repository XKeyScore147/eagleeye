<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VerificationAttempt extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['diagnostic' => 'array'];
    }
}
