<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The portal works on any host name (e.g. a Mac's LAN IP from an iPhone), not just localhost. */
class PortalSessionApiTest extends TestCase
{
    public function test_portal_recharge_works_from_a_lan_host(): void
    {
        $user = $this->approvedUser(0);
        $this->actingAs($user, 'web')
            ->withHeaders(['Origin' => 'http://192.168.1.20:8000', 'Referer' => 'http://192.168.1.20:8000/wallet'])
            ->postJson('http://192.168.1.20:8000/portal-api/v1/web/recharges', ['amount_paise' => 50000])
            ->assertCreated()->assertJsonPath('data.amount.paise', 50000);
        $this->getJson('http://192.168.1.20:8000/portal-api/v1/wallet/transactions/export')->assertOk();
    }

    public function test_signed_out_gets_the_json_error(): void
    {
        $this->postJson('/portal-api/v1/web/recharges', ['amount_paise' => 50000])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_signing_out_other_devices_keeps_this_browser(): void
    {
        $this->withoutVite();
        $user = $this->approvedUser(0);
        $this->actingAs($user, 'web')->withSession(['signed_in_at' => now()->subMinute()->getTimestamp()]);
        $this->postJson('/portal-api/v1/me/sessions/revoke-others')->assertNoContent();
        $this->assertNotNull($user->fresh()->sessions_revoked_at);

        // This browser's sign-in time was moved forward, so it stays signed in.
        $this->getJson('/portal-api/v1/wallet')->assertOk();

        // A browser that signed in earlier is signed out.
        $this->app['auth']->forgetGuards();
        $this->actingAs($user->fresh(), 'web')->withSession(['signed_in_at' => now()->subMinute()->getTimestamp()])->get('/wallet')->assertRedirect('/login');
    }
}
