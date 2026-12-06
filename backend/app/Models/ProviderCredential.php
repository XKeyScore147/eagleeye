<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderCredential extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secrets_encrypted'];

    protected function casts(): array
    {
        return [
            'secrets_encrypted' => 'encrypted:array',
            'allowed_hosts' => 'array',
            'active' => 'boolean',
        ];
    }

    public function secrets(): array { return $this->secrets_encrypted ?? []; }

    /** Secret names only; values never leave the server. */
    public function secretKeys(): array { return array_keys($this->secrets()); }
}
