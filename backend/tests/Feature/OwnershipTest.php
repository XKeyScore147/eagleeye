<?php

namespace Tests\Feature;

use App\Models\RechargeOrder;
use App\Models\UserIdDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Acceptance criterion 7: no cross-user access through the real API routes. */
class OwnershipTest extends TestCase
{
    public function test_a_user_cannot_read_another_users_data(): void
    {
        Storage::fake('private');
        $alice = $this->approvedUser(50000);
        $bob = $this->approvedUser(50000);

        $ref = $this->runCheck($alice, 'pan-verification', ['pan' => 'ABCDE1234F'])->assertCreated()->json('data.reference');
        $this->actingAsUser($alice);
        $recharge = $this->postJson('/api/v1/web/recharges', ['amount_paise' => 50000])->json('data.recharge_id');

        $this->actingAsUser($bob);
        $this->getJson("/api/v1/runs/$ref")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/runs')->json('data'));
        $this->getJson("/api/v1/web/recharges/$recharge")->assertNotFound();
        $this->getJson("/api/v1/web/recharges/$recharge/receipt")->assertNotFound();
        $this->postJson("/api/v1/web/recharges/$recharge/simulate")->assertNotFound();
        $order = RechargeOrder::find($recharge);
        $this->postJson("/api/v1/web/recharges/$recharge/confirm", ['razorpay_order_id' => $order->razorpay_order_id, 'razorpay_payment_id' => 'pay_x', 'razorpay_signature' => 'x'])->assertNotFound();
        $this->assertSame(1, $this->getJson('/api/v1/wallet/transactions')->json('meta.total'));
        $this->assertSame(50000, $this->getJson('/api/v1/wallet')->json('data.posted.paise'));
        $this->assertStringNotContainsString($alice->email, $this->getJson('/api/v1/me/application')->getContent());

        // Documents: Bob cannot delete Alice's document id.
        $alice->update(['status' => 'incomplete']);
        $this->actingAsUser($alice->fresh());
        $docId = $this->post('/api/v1/me/application/documents', ['document' => UploadedFile::fake()->image('id.jpg')], ['Accept' => 'application/json'])->json('document.id');
        $bob->update(['status' => 'incomplete']);
        $this->actingAsUser($bob->fresh());
        $this->deleteJson("/api/v1/me/application/documents/$docId")->assertNotFound();
        $this->assertNull(UserIdDocument::find($docId)->superseded_at);

        // Sessions are user-scoped too.
        $this->deleteJson('/api/v1/me/sessions/999999')->assertNotFound();
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        foreach (['/api/v1/me', '/api/v1/wallet', '/api/v1/runs', '/api/v1/checks', '/api/v1/me/application'] as $url) {
            $this->getJson($url)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
        }
    }

    public function test_id_documents_are_private_and_views_are_audited(): void
    {
        Storage::fake('private');
        $user = $this->approvedUser(0, ['status' => 'incomplete']);
        $this->actingAsUser($user);
        $docId = $this->post('/api/v1/me/application/documents', ['document' => UploadedFile::fake()->image('id.jpg')], ['Accept' => 'application/json'])->assertCreated()->json('document.id');
        $doc = UserIdDocument::find($docId);
        $this->assertStringStartsWith('id-documents/', $doc->path);
        Storage::disk('private')->assertExists($doc->path);

        $this->get("/admin/documents/$docId")->assertRedirect('/admin/login');
        $this->actingAsAdmin(\App\Models\Admin::ROLE_API_MANAGER);
        $this->get("/admin/documents/$docId")->assertForbidden();
        $this->actingAsAdmin(\App\Models\Admin::ROLE_REVIEWER);
        $this->get("/admin/documents/$docId")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseHas('audit_events', ['action' => 'document.viewed', 'subject_id' => $docId, 'user_id' => $user->id]);
    }
}
