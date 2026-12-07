<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Recharge from the app opens the web portal already signed in. */
class AppWebLinkTest extends TestCase
{
    public function test_the_link_signs_in_once_and_the_session_ends_after_15_minutes(): void
    {
        $this->withoutVite();
        $user = $this->approvedUser(0);
        $url = $this->actingAs($user, 'sanctum')->postJson('/api/v1/web-login-link', ['page' => '/wallet'])->assertOk()->json('data.url');
        $path = parse_url($url, PHP_URL_PATH);
        $this->app['auth']->forgetGuards();

        $this->get($path)->assertRedirect('/wallet');
        $this->assertAuthenticatedAs($user, 'web');
        $this->get('/wallet')->assertOk();

        $this->travel(16)->minutes();
        $this->get('/wallet')->assertRedirect('/login');
        $this->assertGuest('web');

        // Used once already.
        $this->get($path)->assertRedirect('/login');
        $this->assertGuest('web');
    }

    public function test_an_unused_link_expires_and_pages_are_limited(): void
    {
        $user = $this->approvedUser(0);
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/web-login-link', ['page' => 'https://evil.example'])->assertUnprocessable();
        $url = $this->postJson('/api/v1/web-login-link')->json('data.url');
        $this->app['auth']->forgetGuards();
        $this->travel(16)->minutes();
        $this->get(parse_url($url, PHP_URL_PATH))->assertRedirect('/login');
        $this->assertGuest('web');
    }
}
