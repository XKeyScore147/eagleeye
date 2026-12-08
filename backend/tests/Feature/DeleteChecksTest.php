<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ProviderCredential;
use App\Models\VerificationCheck;
use App\Models\VerificationCheckVersion;
use App\Models\VerificationRequest;
use Tests\TestCase;

/** Deleting checks and credentials from the API Builder. */
class DeleteChecksTest extends TestCase
{
    public function test_a_check_nobody_ran_is_deleted_with_its_versions(): void
    {
        $this->actingAsAdmin();
        $check = VerificationCheck::where('slug', 'rc-verification')->firstOrFail();
        $versionIds = $check->versions()->pluck('id');

        $this->delete("/admin/api-builder/{$check->id}", ['confirm_name' => 'RC Lookup'])->assertRedirect('/admin/api-builder');

        $this->assertNull(VerificationCheck::find($check->id));
        $this->assertSame(0, VerificationCheckVersion::whereIn('id', $versionIds)->count());
    }

    public function test_the_name_must_be_typed_exactly(): void
    {
        $this->actingAsAdmin();
        $check = VerificationCheck::where('slug', 'rc-verification')->firstOrFail();

        $this->delete("/admin/api-builder/{$check->id}", ['confirm_name' => 'rc lookup'])->assertSessionHasErrors('confirm_name');
        $this->assertNotNull(VerificationCheck::find($check->id));
    }

    public function test_a_check_with_runs_is_archived_hidden_and_restorable(): void
    {
        $user = $this->approvedUser(50000);
        $ref = $this->runCheck($user, 'pan-verification', ['pan' => 'abcde1234f'])->assertCreated()->json('data.reference');

        $this->actingAsAdmin();
        $check = VerificationCheck::where('slug', 'pan-verification')->firstOrFail();
        $this->delete("/admin/api-builder/{$check->id}", ['confirm_name' => 'PAN Lookup'])->assertRedirect('/admin/api-builder');

        $check->refresh();
        $this->assertTrue($check->isArchived());
        $this->assertFalse($check->enabled);
        $this->assertNotSame('pan-verification', $check->slug, 'the slug is freed for a new check');
        $this->assertSame('pan-verification', $check->archived_slug);
        $this->assertNotNull(VerificationRequest::where('reference', $ref)->first()->check, 'history still points at it');

        // Hidden from customers and from the builder list; the edit page is gone.
        $this->actingAsUser($user);
        $slugs = collect($this->getJson('/portal-api/v1/checks')->assertOk()->json('data.items') ?? $this->getJson('/portal-api/v1/checks')->json('data'))->pluck('slug');
        $this->assertNotContains('pan-verification', $slugs);
        $this->assertNotContains($check->slug, $slugs);
        $res = $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'])->assertNotFound();
        $this->assertStringContainsString('check_unavailable', $res->getContent());

        $this->actingAsAdmin();
        $this->withoutVite();
        $this->get('/admin/api-builder')->assertInertia(fn ($p) => $p->where('archived.0.slug', 'pan-verification')->where('checks', fn ($c) => ! collect($c)->contains('id', $check->id)));
        $this->get("/admin/api-builder/{$check->id}")->assertNotFound();
        $this->post("/admin/api-builder/{$check->id}/toggle", ['enabled' => true]);
        $this->assertFalse($check->fresh()->enabled, 'an archived check cannot be enabled');

        // Restore: back under its own slug, still disabled until an admin enables it.
        $this->post("/admin/api-builder/{$check->id}/restore")->assertRedirect("/admin/api-builder/{$check->id}");
        $check->refresh();
        $this->assertFalse($check->isArchived());
        $this->assertSame('pan-verification', $check->slug);
        $this->assertFalse($check->enabled);
    }

    public function test_reviewers_cannot_delete_checks(): void
    {
        $this->actingAsAdmin(Admin::ROLE_REVIEWER);
        $check = VerificationCheck::where('slug', 'rc-verification')->firstOrFail();
        $this->delete("/admin/api-builder/{$check->id}", ['confirm_name' => 'RC Lookup'])->assertForbidden();
        $this->assertNotNull(VerificationCheck::find($check->id));
    }

    public function test_a_credential_in_use_is_kept_and_an_unused_one_is_deleted(): void
    {
        $this->actingAsAdmin();
        $used = ProviderCredential::firstOrFail(); // the seeded checks use it
        $this->delete("/admin/credentials/{$used->id}")->assertSessionHas('error');
        $this->assertNotNull(ProviderCredential::find($used->id));

        $spare = ProviderCredential::create(['name' => 'Old provider', 'provider' => 'Old', 'environment' => 'test', 'secrets_encrypted' => ['api_key' => 'dummy-value'], 'allowed_hosts' => ['api.example.test']]);
        $this->delete("/admin/credentials/{$spare->id}")->assertSessionHas('success');
        $this->assertNull(ProviderCredential::find($spare->id));
    }
}
