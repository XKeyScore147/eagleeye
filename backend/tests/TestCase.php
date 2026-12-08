<?php

namespace Tests;

use App\Models\Admin;
use App\Models\User;
use App\Services\Wallet\WalletService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected string $seeder = DatabaseSeeder::class;

    protected function approvedUser(int $balancePaise = 50000, array $attrs = []): User
    {
        static $n = 0;
        $n++;
        $user = User::create(array_merge([
            'name' => 'Test User '.$n,
            'email' => "user{$n}_".Str::random(4).'@example.test',
            'mobile' => '+9198'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'password' => 'Password123',
            'status' => User::STATUS_APPROVED,
            'email_verified_at' => now(),
            'mobile_verified_at' => now(),
        ], $attrs));
        $wallet = app(WalletService::class);
        $wallet->forUser($user);
        if ($balancePaise > 0) {
            $wallet->manualCredit($user, $this->admin(Admin::ROLE_SUPER), $balancePaise, 'promotional_credit', 'Test funds', null, 'test-'.Str::uuid());
        }

        return $user;
    }

    protected function admin(string $role = Admin::ROLE_SUPER): Admin
    {
        return Admin::firstOrCreate(['email' => $role.'@test.local'], ['name' => ucfirst($role), 'password' => 'Password123', 'role' => $role, 'active' => true, 'mfa_confirmed_at' => now(), 'mfa_secret' => 'JBSWY3DPEHPK3PXP']);
    }

    protected function actingAsAdmin(string $role = Admin::ROLE_SUPER): Admin
    {
        $admin = $this->admin($role);
        $this->actingAs($admin, 'admin')->withSession(['admin_mfa_passed' => $admin->id]);

        return $admin;
    }

    protected function actingAsUser(User $user): User
    {
        // Signed in to the web portal the way a browser is (session + sign-in time).
        $this->actingAs($user, 'web')->withSession(['signed_in_at' => now()->getTimestamp()]);

        return $user;
    }

    protected function runCheck(User $user, string $slug, array $inputs, ?string $key = null, array $extra = [])
    {
        $this->actingAsUser($user);

        return $this->postJson("/portal-api/v1/checks/$slug/runs", array_merge(['inputs' => $inputs, 'consent_accepted' => true, 'purpose' => 'Tenant screening'], $extra), ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    protected function balances(User $user): array
    {
        $w = app(WalletService::class)->forUser($user)->fresh();

        return ['posted' => (int) $w->posted_balance_paise, 'reserved' => (int) $w->reserved_paise, 'available' => $w->availablePaise()];
    }
}
