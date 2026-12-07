<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\UserCheckRule;
use App\Models\VerificationCheck;
use App\Models\VerificationRequest;
use App\Services\Verification\Transport\ProviderResponse;
use App\Services\Verification\VerificationService;
use Tests\TestCase;

/** Your cost per check, profit and loss, and each client's own price. */
class ProfitAndClientPricingTest extends TestCase
{
    public function test_run_cost_follows_the_billing_basis(): void
    {
        $check = new VerificationCheck(['provider_cost_paise' => 250, 'provider_cost_basis' => 'every_call']);
        $ok = new ProviderResponse(200, '{}');
        $timeout = ProviderResponse::failure('timeout');
        $noCredential = ProviderResponse::failure('credential_missing');

        $this->assertSame(250, VerificationService::providerCost($check, 'production', $ok, 'failed'));
        $this->assertSame(250, VerificationService::providerCost($check, 'production', $timeout, 'failed'));
        $this->assertSame(0, VerificationService::providerCost($check, 'production', $noCredential, 'failed'), 'never left EagleEye');
        $this->assertSame(0, VerificationService::providerCost($check, 'mock', $ok, 'verified'), 'mock costs nothing');

        $check->provider_cost_basis = 'completed';
        $this->assertSame(250, VerificationService::providerCost($check, 'test', $ok, 'no_match'));
        $this->assertSame(0, VerificationService::providerCost($check, 'test', $ok, 'failed'));

        $check->provider_cost_basis = 'found';
        $this->assertSame(0, VerificationService::providerCost($check, 'test', $ok, 'no_match'));
        $this->assertSame(250, VerificationService::providerCost($check, 'test', $ok, 'verified'));

        $check->provider_cost_paise = null;
        $this->assertNull(VerificationService::providerCost($check, 'test', $ok, 'verified'), 'no cost set');
    }

    public function test_check_details_save_the_cost_and_profit_adds_up(): void
    {
        $this->withoutVite();
        $check = VerificationCheck::where('slug', 'pan-verification')->firstOrFail();
        $this->actingAsAdmin();
        $this->put("/admin/api-builder/{$check->id}", [
            'name' => $check->name, 'slug' => $check->slug, 'default_price_rupees' => 10, 'access_policy' => 'all',
            'provider_cost_rupees' => '2.5', 'provider_cost_basis' => 'completed',
        ])->assertRedirect();
        $this->assertSame(250, $check->fresh()->provider_cost_paise);
        $this->assertSame('completed', $check->fresh()->provider_cost_basis);

        $a = $this->approvedUser(50000);
        $b = $this->approvedUser(50000);
        $this->runCheck($a, 'pan-verification', ['pan' => 'abcde1234f'])->assertCreated();
        $this->runCheck($a, 'pan-verification', ['pan' => 'FAILS1234F'])->assertCreated();
        $this->runCheck($b, 'pan-verification', ['pan' => 'NOMAT1234N'])->assertCreated();
        // Tests run in mock mode (cost 0); give the runs the cost a real provider would have charged.
        VerificationRequest::where('outcome', '!=', 'failed')->update(['provider_cost_paise' => 250]);
        VerificationRequest::where('outcome', 'failed')->update(['provider_cost_paise' => 0]);

        $this->actingAsAdmin();
        $this->get('/admin/profit')->assertOk()->assertInertia(fn ($p) => $p
            ->where('total.runs', 3)->where('total.revenue.paise', 2000)->where('total.cost.paise', 500)
            ->where('total.profit.paise', 1500)->where('total.margin', 75)
            ->where('by_check.0.name', 'PAN Verification')->where('by_check.0.failed', 1)
            ->has('by_client', 2)->has('by_day', 1));

        $this->actingAsAdmin(Admin::ROLE_REVIEWER);
        $this->get('/admin/profit')->assertForbidden();
    }

    public function test_a_client_price_set_on_the_check_is_what_they_pay(): void
    {
        $this->withoutVite();
        $check = VerificationCheck::where('slug', 'pan-verification')->firstOrFail();
        $client = $this->approvedUser(50000);

        $this->actingAsAdmin(Admin::ROLE_BILLING);
        $this->post("/admin/api-builder/{$check->id}/client-prices", ['email' => $client->email, 'price_rupees' => 4])->assertRedirect()->assertSessionHasNoErrors();
        $this->post("/admin/api-builder/{$check->id}/client-prices", ['email' => 'nobody@example.com', 'price_rupees' => 4])->assertSessionHasErrors('email');
        $this->assertSame(400, UserCheckRule::where('user_id', $client->id)->value('price_override_paise'));

        $this->runCheck($client, 'pan-verification', ['pan' => 'abcde1234f'])->assertCreated()->assertJsonPath('data.charged.paise', 400);

        $this->actingAsAdmin(Admin::ROLE_BILLING);
        $this->post("/admin/api-builder/{$check->id}/client-prices", ['email' => $client->email, 'price_rupees' => null])->assertRedirect();
        $this->assertSame(0, UserCheckRule::where('user_id', $client->id)->count(), 'back to the default');

        $this->actingAsAdmin(Admin::ROLE_API_MANAGER);
        $this->post("/admin/api-builder/{$check->id}/client-prices", ['email' => $client->email, 'price_rupees' => 1])->assertForbidden();
    }

    public function test_a_setup_file_can_set_your_cost(): void
    {
        $this->withoutVite();
        $this->actingAsAdmin(Admin::ROLE_API_MANAGER);
        $check = VerificationCheck::where('slug', 'pan-verification')->firstOrFail();
        $this->post("/admin/api-builder/{$check->id}/drafts")->assertRedirect();
        $draft = $check->versions()->where('status', 'draft')->firstOrFail();
        $this->postJson("/admin/api-builder/versions/{$draft->id}/setup", ['setup' => ['cost_rupees' => 3, 'cost_basis' => 'found']])->assertOk();
        $this->assertSame(300, $check->fresh()->provider_cost_paise);
        $this->assertSame('found', $check->fresh()->provider_cost_basis);
        $this->assertSame(3, (int) $this->get("/admin/api-builder/versions/{$draft->id}/setup")->json('cost_rupees'));
    }
}
