<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IdType extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['number_required' => 'boolean', 'active' => 'boolean'];
    }
}
