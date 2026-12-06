<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\IdType;
use App\Models\PolicyAcceptance;
use App\Models\User;
use App\Models\UserApplication;
use App\Services\Wallet\WalletService;
use App\Support\Mask;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;

/**
 * Safe local/staging seed data. Every password here is a development default and is
 * refused in production: set real staff accounts with `php artisan eagleeye:create-admin`.
 */
class DatabaseSeeder extends Seeder
{
    public const STAFF_PASSWORD = 'EagleEye-Staff-2026';
    public const DEMO_PASSWORD = 'EagleEye-Demo-2026';

    public function run(): void
    {
        $this->seedIdTypes();
        $this->call(CheckCatalogSeeder::class);

        if (App::isProduction()) {
            $this->command?->warn('Production: skipped staff and demo accounts.');

            return;
        }

        foreach ([
            ['Super Admin', 'super@eagleeye.local', Admin::ROLE_SUPER],
            ['Riya Reviewer', 'reviewer@eagleeye.local', Admin::ROLE_REVIEWER],
            ['Bilal Billing', 'billing@eagleeye.local', Admin::ROLE_BILLING],
            ['Arun API Manager', 'api@eagleeye.local', Admin::ROLE_API_MANAGER],
        ] as [$name, $email, $role]) {
            Admin::updateOrCreate(['email' => $email], ['name' => $name, 'password' => self::STAFF_PASSWORD, 'role' => $role, 'active' => true]);
        }

        $pan = IdType::where('code', 'pan')->first();
        $demo = $this->user('Demo User', 'demo@eagleeye.local', '+919876543210', User::STATUS_APPROVED, $pan, 'ABCDE1234F', 'Tenant screening for my rental properties in Pune.');
        $super = Admin::where('email', 'super@eagleeye.local')->first();
        app(WalletService::class)->manualCredit($demo, $super, 50000, 'promotional_credit', 'Demo starting balance', 'SEED-DEMO', 'seed-demo-credit');

        $this->user('Pending Applicant', 'pending@eagleeye.local', '+919876500001', User::STATUS_PENDING, $pan, 'PQRSX6789K', 'Verifying contractors before onboarding them for my renovation business.');
        $this->user('Incomplete Signup', 'incomplete@eagleeye.local', '+919876500002', User::STATUS_INCOMPLETE, null, null, null, verified: false);
    }

    private function seedIdTypes(): void
    {
        foreach ([
            ['pan', 'PAN card', true, '[A-Z]{5}[0-9]{4}[A-Z]', '10 characters, e.g. ABCDE1234F', 'required', 1],
            ['aadhaar', 'Aadhaar (masked copy)', true, '[0-9]{12}', '12 digits; upload a masked Aadhaar', 'required', 2],
            ['passport', 'Passport', true, '[A-Z][0-9]{7}', 'Letter followed by 7 digits', 'required', 3],
            ['driving_licence', 'Driving licence', true, '[A-Z]{2}[0-9]{2}[0-9A-Z]{9,13}', 'As printed on the licence', 'required', 4],
            ['voter_id', 'Voter ID', true, '[A-Z]{3}[0-9]{7}', '3 letters and 7 digits', 'optional', 5],
        ] as [$code, $name, $req, $pattern, $hint, $doc, $sort]) {
            IdType::updateOrCreate(['code' => $code], ['name' => $name, 'number_required' => $req, 'number_pattern' => $pattern, 'number_hint' => $hint, 'document_requirement' => $doc, 'sort_order' => $sort, 'active' => true]);
        }
    }

    private function user(string $name, string $email, string $mobile, string $status, ?IdType $type, ?string $idNumber, ?string $use, bool $verified = true): User
    {
        $user = User::updateOrCreate(['email' => $email], [
            'name' => $name, 'mobile' => $mobile, 'password' => self::DEMO_PASSWORD, 'status' => $status, 'status_changed_at' => now(),
            'email_verified_at' => $verified ? now() : null, 'mobile_verified_at' => $verified ? now() : null,
        ]);
        app(WalletService::class)->forUser($user);
        UserApplication::updateOrCreate(['user_id' => $user->id], [
            'id_type_id' => $type?->id, 'id_number_encrypted' => $idNumber, 'id_number_masked' => $idNumber ? Mask::apply($idNumber, 'last4') : null,
            'intended_use' => $use, 'status' => $status === User::STATUS_APPROVED ? 'approved' : ($status === User::STATUS_PENDING ? 'submitted' : 'draft'),
            'submitted_at' => in_array($status, [User::STATUS_APPROVED, User::STATUS_PENDING], true) ? now()->subHours(3) : null,
            'submission_count' => in_array($status, [User::STATUS_APPROVED, User::STATUS_PENDING], true) ? 1 : 0,
        ]);
        foreach (['terms', 'privacy'] as $p) {
            PolicyAcceptance::firstOrCreate(['user_id' => $user->id, 'policy' => $p], ['version' => config("eagleeye.policies.{$p}_version"), 'accepted_at' => now()]);
        }

        return $user;
    }
}
