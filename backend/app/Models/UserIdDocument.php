<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserIdDocument extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['path', 'disk'];

    protected function casts(): array
    {
        return ['superseded_at' => 'datetime', 'purge_after' => 'datetime'];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
