<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\BillingReviewItem;
use App\Models\PaymentEvent;
use App\Models\RechargeOrder;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\RazorpayGateway;
use App\Services\Wallet\WalletService;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Acceptance criterion 3, plus refunds, disputes and reconciliation. */
class PaymentsWalletTest extends TestCase
{
    private function webhook(string $event, array $entities, ?string $eventId = null, ?string $secret = null)
    {
        $body = json_encode(['entity' => 'event', 'event' => $event, 'payload' => $entities, 'created_at' => time()]);
        $sig = hash_hmac('sha256', $body, $secret ?? config('services.razorpay.webhook_secret'));

        return $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $sig, 'HTTP_X_RAZORPAY_EVENT_ID' => $eventId ?? 'evt_'.Str::random(10),
        ], $body);
    }

    private function createRecharge($user, int $amount = 50000): array
    {
        $this->actingAsUser($user);

        return $this->postJson('/portal-api/v1/web/recharges', ['amount_paise' => $amount])->assertCreated()->json('data');
    }

    public function test_checkout_confirmation_credits_once(): void
    {
        $user = $this->approvedUser(0);
        $order = $this->createRecharge($user);
        $sim = $this->postJson("/portal-api/v1/web/recharges/{$order['recharge_id']}/simulate")->assertOk()->json();

        $this->postJson("/portal-api/v1/web/recharges/{$order['recharge_id']}/confirm", $sim)->assertOk()->assertJsonPath('data.status', 'paid');
        $this->postJson("/portal-api/v1/web/recharges/{$order['recharge_id']}/confirm", $sim)->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame(50000, $this->balances($user)['posted']);

        $bad = $sim;
        $bad['razorpay_signature'] = str_repeat('a', 64);
        $this->postJson("/portal-api/v1/web/recharges/{$order['recharge_id']}/confirm", $bad)->assertStatus(400)->assertJsonPath('error.code', 'invalid_signature');
    }

    public function test_replayed_webhook_credits_the_wallet_once(): void
    {
        $user = $this->approvedUser(0);
        $order = $this->createRecharge($user, 75000);
        $payment = app(RazorpayGateway::class)->capture($order['order_id']);
        $entity = ['payment' => ['entity' => array_intersect_key($payment, array_flip(['id', 'order_id', 'amount', 'currency', 'status', 'method']))]];

        $this->webhook('payment.captured', $entity, 'evt_same_1')->assertOk()->assertJsonPath('status', 'credited');
        $this->webhook('payment.captured', $entity, 'evt_same_1')->assertOk()->assertJsonPath('status', 'duplicate');
        $this->webhook('payment.captured', $entity, 'evt_other_2')->assertOk()->assertJsonPath('status', 'already_credited');
        $this->webhook('order.paid', $entity, 'evt_other_3')->assertOk()->assertJsonPath('status', 'already_credited');

        $this->assertSame(1, WalletLedgerEntry::where('user_id', $user->id)->where('category', 'recharge')->count());
        $this->assertSame(75000, $this->balances($user)['posted']);
        $this->assertSame(1, PaymentEvent::where('event_id', 'evt_same_1')->count());
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($user->wallet)['ok']);
    }

    public function test_webhook_signature_is_required(): void
    {
        $this->webhook('payment.captured', [], null, 'wrong-secret')->assertStatus(400)->assertJsonPath('error.code', 'invalid_signature');
    }

    public function test_amount_mismatch_is_not_credited_and_is_flagged(): void
    {
        $user = $this->approvedUser(0);
        $order = $this->createRecharge($user, 50000);
        $payment = app(RazorpayGateway::class)->capture($order['order_id'], 'captured', 100);
        $this->webhook('payment.captured', ['payment' => ['entity' => $payment]])->assertOk()->assertJsonPath('status', 'mismatch');
        $this->assertSame(0, $this->balances($user)['posted']);
        $this->assertDatabaseHas('billing_review_items', ['kind' => 'amount_mismatch', 'user_id' => $user->id]);
    }

    public function test_reconciliation_catches_missed_events(): void
    {
        $user = $this->approvedUser(0);
        $order = $this->createRecharge($user, 30000);
        app(RazorpayGateway::class)->capture($order['order_id']);
        $this->travel(10)->minutes();
        $this->artisan('eagleeye:reconcile-payments')->assertSuccessful();
        $this->assertSame(30000, $this->balances($user)['posted']);
        $this->artisan('eagleeye:reconcile-payments')->assertSuccessful();
        $this->assertSame(30000, $this->balances($user)['posted']);
    }

    public function test_refund_and_dispute_link_to_the_recharge_and_post_once(): void
    {
        $user = $this->approvedUser(0);
        $order = $this->createRecharge($user, 50000);
        $p = app(RazorpayGateway::class)->capture($order['order_id']);
        $this->webhook('payment.captured', ['payment' => ['entity' => $p]])->assertOk();

        // User spends ₹10 so a later full dispute has a shortfall.
        $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'])->assertCreated();

        $refund = ['refund' => ['entity' => ['id' => 'rfnd_test1', 'payment_id' => $p['id'], 'amount' => 20000, 'status' => 'processed']]];
        $this->webhook('refund.processed', $refund)->assertJsonPath('status', 'refund_recorded');
        $this->webhook('refund.processed', $refund)->assertJsonPath('status', 'already_recorded');
        $this->assertSame(29000, $this->balances($user)['posted']);

        $dispute = ['dispute' => ['entity' => ['id' => 'disp_1', 'payment_id' => $p['id'], 'amount' => 30000, 'status' => 'lost']]];
        $this->webhook('payment.dispute.lost', $dispute)->assertJsonPath('status', 'dispute_debited');
        $this->webhook('payment.dispute.lost', $dispute)->assertOk();
        $this->assertSame(0, $this->balances($user)['posted']);
        $this->assertSame(1000, (int) BillingReviewItem::where('kind', 'dispute_shortfall')->value('amount_paise'));
        $this->assertSame(2, RechargeOrder::first()->refunds()->count());
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($user->wallet)['ok']);
    }

    public function test_manual_top_up_and_reversal_share_the_ledger(): void
    {
        $user = $this->approvedUser(0);
        $this->actingAsAdmin(Admin::ROLE_BILLING);
        $this->withoutVite();
        $key = (string) Str::uuid();

        $payload = ['amount_rupees' => 250, 'method' => 'bank_transfer', 'reason' => 'NEFT received for invoice 1042', 'external_reference' => 'UTR123456', 'request_key' => $key, 'confirmed' => true];
        $this->post("/admin/users/{$user->id}/wallet/credits", $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post("/admin/users/{$user->id}/wallet/credits", $payload)->assertRedirect(); // double-submit
        $this->assertSame(25000, $this->balances($user)['posted']);

        $this->post("/admin/users/{$user->id}/wallet/credits", ['amount_rupees' => 10, 'method' => 'bank_transfer', 'reason' => 'Missing UTR test', 'request_key' => (string) Str::uuid(), 'confirmed' => true])->assertSessionHasErrors('external_reference');

        $credit = WalletLedgerEntry::where('user_id', $user->id)->where('category', 'manual_credit')->first();
        $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'])->assertCreated(); // spends ₹10

        $this->actingAsAdmin(Admin::ROLE_BILLING);
        $this->post("/admin/ledger/{$credit->id}/reverse", ['reason' => 'Transfer bounced', 'confirmed' => true])->assertRedirect();
        $this->post("/admin/ledger/{$credit->id}/reverse", ['reason' => 'Transfer bounced', 'confirmed' => true])->assertSessionHasErrors();

        $this->assertSame(0, $this->balances($user)['posted']);
        $reversal = WalletLedgerEntry::where('reverses_entry_id', $credit->id)->first();
        $this->assertSame(24000, (int) $reversal->amount_paise);
        $this->assertSame(1000, (int) BillingReviewItem::where('kind', 'reversal_shortfall')->value('amount_paise'));
        $this->assertDatabaseHas('wallet_ledger_entries', ['id' => $credit->id, 'amount_paise' => 25000]); // original preserved

        $this->actingAsUser($user);
        $labels = collect($this->getJson('/portal-api/v1/wallet/transactions')->json('data'))->pluck('type_label')->all();
        $this->assertSame(['Reversal', 'Check charge', 'Credit'], $labels);
        $this->assertDatabaseHas('audit_events', ['action' => 'wallet.manual_credit', 'user_id' => $user->id]);
    }

    public function test_ledger_rows_cannot_be_modified(): void
    {
        $user = $this->approvedUser(1000);
        $entry = WalletLedgerEntry::where('user_id', $user->id)->first();
        $this->expectException(\LogicException::class);
        $entry->update(['amount_paise' => 1]);
    }

    public function test_billing_admin_cannot_review_applications_and_reviewer_cannot_post_credit(): void
    {
        $user = $this->approvedUser(0);
        $this->withoutVite();
        $this->actingAsAdmin(Admin::ROLE_REVIEWER);
        $this->post("/admin/users/{$user->id}/wallet/credits", ['amount_rupees' => 5, 'method' => 'promotional_credit', 'reason' => 'Nope nope', 'request_key' => (string) Str::uuid(), 'confirmed' => true])->assertForbidden();
        $this->actingAsAdmin(Admin::ROLE_BILLING);
        $this->get('/admin/approvals')->assertForbidden();
        $this->get('/admin/api-builder')->assertForbidden();
        $this->actingAsAdmin(Admin::ROLE_API_MANAGER);
        $this->get('/admin/payments')->assertForbidden();
        $this->get('/admin/audit')->assertForbidden();
    }
}
