<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VerificationCheckVersion extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'request_config' => 'array',
            'form_schema' => 'array',
            'response_schema' => 'array',
            'outcome_rules' => 'array',
            'consent' => 'array',
            'sample_responses' => 'array',
            'import_warnings' => 'array',
            'published_at' => 'datetime',
        ];
    }

    public function check(): BelongsTo { return $this->belongsTo(VerificationCheck::class, 'verification_check_id'); }
    public function testCredential(): BelongsTo { return $this->belongsTo(ProviderCredential::class, 'test_credential_id'); }
    public function productionCredential(): BelongsTo { return $this->belongsTo(ProviderCredential::class, 'production_credential_id'); }

    public function publishedBy(): BelongsTo { return $this->belongsTo(Admin::class, 'published_by'); }

    public function credentialFor(string $environment): ?ProviderCredential
    {
        return $environment === 'production' ? $this->productionCredential : $this->testCredential;
    }
}
