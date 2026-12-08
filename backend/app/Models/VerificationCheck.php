<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VerificationCheck extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'archived_at' => 'datetime'];
    }

    public function category(): BelongsTo { return $this->belongsTo(CheckCategory::class, 'category_id'); }
    public function versions(): HasMany { return $this->hasMany(VerificationCheckVersion::class)->orderByDesc('version'); }
    public function publishedVersion(): BelongsTo { return $this->belongsTo(VerificationCheckVersion::class, 'published_version_id'); }

    public function isLive(): bool { return $this->enabled && $this->published_version_id !== null && $this->archived_at === null; }
    public function isArchived(): bool { return $this->archived_at !== null; }
    public function scopeActive($query) { return $query->whereNull('archived_at'); }
}
