<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class Admin extends Authenticatable
{
    public const ROLE_SUPER = 'super_admin';
    public const ROLE_REVIEWER = 'account_reviewer';
    public const ROLE_API_MANAGER = 'api_manager';
    public const ROLE_BILLING = 'billing_admin';

    /** Permission matrix. Super admin implicitly has every permission. */
    public const PERMISSIONS = [
        self::ROLE_REVIEWER => ['applications.review', 'documents.view', 'users.view', 'users.suspend', 'dashboard.view'],
        self::ROLE_API_MANAGER => ['checks.manage', 'credentials.manage', 'verification.view', 'dashboard.view', 'users.view'],
        self::ROLE_BILLING => ['payments.manage', 'wallet.adjust', 'users.view', 'users.pricing', 'verification.view', 'dashboard.view'],
    ];

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token', 'mfa_secret'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'mfa_secret' => 'encrypted',
            'mfa_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'active' => 'boolean',
        ];
    }

    public function can($abilities, $arguments = []): bool
    {
        if (is_string($abilities) && str_contains($abilities, '.')) {
            return $this->hasPermission($abilities);
        }

        return parent::can($abilities, $arguments);
    }

    public function hasPermission(string $permission): bool
    {
        if (! $this->active) {
            return false;
        }
        if ($this->role === self::ROLE_SUPER) {
            return true;
        }

        return in_array($permission, self::PERMISSIONS[$this->role] ?? [], true);
    }

    public function permissions(): array
    {
        if ($this->role === self::ROLE_SUPER) {
            return array_values(array_unique(array_merge(
                ...array_values(self::PERMISSIONS),
                ...[['audit.view', 'notifications.manage', 'admins.manage', 'settings.manage', 'users.manage']],
            )));
        }

        return self::PERMISSIONS[$this->role] ?? [];
    }
}
