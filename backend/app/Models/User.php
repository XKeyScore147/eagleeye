<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    public const STATUS_INCOMPLETE = 'incomplete';
    public const STATUS_PENDING = 'pending_approval';
    public const STATUS_MORE_INFO = 'more_info_required';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_SUSPENDED = 'suspended';

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'mobile_verified_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'sessions_revoked_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function wallet(): HasOne { return $this->hasOne(Wallet::class); }
    public function application(): HasOne { return $this->hasOne(UserApplication::class); }
    public function documents(): HasMany { return $this->hasMany(UserIdDocument::class); }
    public function checkRules(): HasMany { return $this->hasMany(UserCheckRule::class); }
    public function verificationRequests(): HasMany { return $this->hasMany(VerificationRequest::class); }
    public function decisions(): HasMany { return $this->hasMany(ApplicationDecision::class)->latest('id'); }
    public function sessions(): HasMany { return $this->hasMany(UserSession::class); }

    public function isApproved(): bool { return $this->status === self::STATUS_APPROVED; }

    public function contactsVerified(): bool
    {
        return $this->email_verified_at !== null && $this->mobile_verified_at !== null;
    }

    public function maskedEmail(): string { return \App\Support\Mask::email($this->email); }
    public function maskedMobile(): string { return \App\Support\Mask::mobile($this->mobile); }
}
