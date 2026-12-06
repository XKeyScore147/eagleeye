<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UserApplication extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id_number_encrypted'];

    protected function casts(): array
    {
        return [
            'id_number_encrypted' => 'encrypted',
            'requested_fields' => 'array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function idType(): BelongsTo { return $this->belongsTo(IdType::class); }
    public function reviewer(): BelongsTo { return $this->belongsTo(Admin::class, 'reviewed_by'); }
    public function documents(): HasMany { return $this->hasMany(UserIdDocument::class)->whereNull('superseded_at'); }
}
