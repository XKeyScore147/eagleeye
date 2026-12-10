<?php

namespace Tests\Feature;

use App\Models\BillingReviewItem;
use App\Models\PaymentEvent;
use App\Models\RechargeOrder;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\RechargeCreditor;
use App\Services\Payments\Roxmint\RoxmintRecharges;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Roxmint hosted UPI recharges against a mocked Roxmint API. No real network calls, no live payments. */
class RoxmintRechargeTest extends TestCase
{
    private const SECRET = 'whsec_test_only_not_real';

    /** Mocked Roxmint: attempts keyed by Idempotency-Key, like the real API. */
    private array $attempts = [];
    /** @var list<string> what the next create/status calls do: ok | timeout | 500 | 429 | 409 */
    private array $createPlan = [];
    private array $statusOverride = [];
    /** @var list<array{key: string, body: string}> every create call, including ones that timed out */
    private array $creates = [];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        config([
            'eagleeye.recharge.provider' => 'roxmint',
            'services.roxmint.mode' => 'live',
            'services.roxmint.base_url' => 'https://roxmint.test/api/v2',
            'services.roxmint.api_secret' => 'rox_test_api_secret',
            'services.roxmint.webhook_secret' => self::SECRET,
            'services.roxmint.return_url' => 'https://app.example.test/wallet/recharge/return',
        ]);
        Http::preventStrayRequests();
        Http::fake(['roxmint.test/*' => fn (Request $r) => $this->roxmint($r)]);
    }

    private function roxmint(Request $r)
    {
        if ($r->method() === 'POST') {
            $this->creates[] = ['key' => $r->header('Idempotency-Key')[0], 'body' => $r->body()];
            $step = array_shift($this->createPlan) ?? 'ok';
            if ($step === 'timeout') {
                throw new ConnectionException('Operation timed out');
            }
            if ($step === 'nosource') {
                return Http::response(['error' => 'no_compatible_collection_source', 'evaluated' => [['reason' => 'amount_below_minimum', 'minimum_amount' => 20000]]], 409);
            }
            if ($step !== 'ok') {
                return Http::response(['error' => ['code' => 'x']], (int) $step);
            }
            $key = $r->header('Idempotency-Key')[0];
            $body = json_decode($r->body(), true);
            $this->attempts[$key] ??= [
                'attempt_id' => 'att_'.Str::lower(Str::random(12)), 'status' => 'PENDING', 'amount' => $body['amount'],
                'merchant_reference' => $body['merchant_reference'], 'checkout' => ['url' => 'https://roxmint.test/pay/'.Str::random(8)],
                'expires_at' => now()->addMinutes(15)->toIso8601String(), 'body' => $r->body(),
            ];
            $this->assertSame($this->attempts[$key]['body'], $r->body(), 'same key must always carry the same body');

            return Http::response(array_diff_key($this->attempts[$key], ['body' => 1]), 201);
        }
        $id = basename(parse_url($r->url(), PHP_URL_PATH));
        foreach ($this->attempts as $a) {
            if ($a['attempt_id'] === $id) {
                return Http::response(array_merge(array_diff_key($a, ['body' => 1]), $this->statusOverride[$id] ?? []));
            }
        }

        return Http::response(['error' => ['code' => 'not_found']], 404);
    }

    private function start(User $user, int $paise = 50000): array
    {
        $this->actingAsUser($user);

        return $this->postJson('/portal-api/v1/web/recharges', ['amount_paise' => $paise])->assertCreated()->json('data');
    }

    private function webhook(array $body, ?string $secret = null, ?int $ts = null, ?string $sig = null, ?string $eventId = null)
    {
        $raw = json_encode($body, JSON_UNESCAPED_SLASHES);
        $ts ??= time();
        $sig ??= hash_hmac('sha256', $ts.'.'.$raw, $secret ?? self::SECRET);

        return $this->call('POST', '/api/webhooks/roxmint/collections', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PAYXL_SIGNATURE' => $sig, 'HTTP_X_PAYXL_TIMESTAMP' => (string) $ts,
            'HTTP_X_PAYXL_EVENT_ID' => $eventId ?? (string) ($body['id'] ?? 'evt_'.Str::random(10)),
        ], $raw);
    }

    private function success(RechargeOrder $o, ?int $amount = null, string $eventId = 'evt_1'): array
    {
        return ['id' => $eventId, 'type' => 'payment.success', 'data' => [
            'paymentId' => $o->fresh()->provider_attempt_id, 'merchantReference' => $o->merchant_reference,
            'amountPaise' => $amount ?? (int) $o->amount_paise, 'currency' => 'INR', 'status' => 'SUCCESS',
        ]];
    }

    private function setStatus(RechargeOrder $o, string $status): void
    {
        $this->statusOverride[$o->fresh()->provider_attempt_id] = ['status' => $status, 'payment_id' => $status === 'SUCCESS' ? 'pay_'.$o->id : null];
    }

    private function credits(User $u): int
    {
        return WalletLedgerEntry::where('user_id', $u->id)->where('category', 'recharge')->count();
    }

    public function test_recharge_is_persisted_before_roxmint_is_called_and_opens_hosted_checkout(): void
    {
        $user = $this->approvedUser(0);
        $data = $this->start($user, 10000);
        $this->assertSame('roxmint', $data['provider']);
        $this->assertStringStartsWith('https://roxmint.test/pay/', $data['checkout_url']);

        $o = RechargeOrder::findOrFail($data['recharge_id']);
        $this->assertStringStartsWith('EE-RECHARGE-', $o->merchant_reference);
        $this->assertNotNull($o->provider_attempt_id);
        $sent = json_decode($o->provider_request, true);
        $this->assertSame(['minor' => 10000, 'currency' => 'INR'], $sent['amount']);
        $this->assertSame('PAYXL_ONLY', $sent['presentation']);
        $this->assertSame('https://app.example.test/wallet/recharge/return', $sent['return_url']);
        $this->assertArrayNotHasKey('customer', $sent);
        $this->assertSame(['platform' => 'WEB'], $sent['device']);

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://roxmint.test/api/v2/collections'
            && $r->header('Idempotency-Key')[0] === $o->idempotency_key && $r->header('Authorization')[0] === 'Bearer rox_test_api_secret'
            && $r->body() === $o->provider_request);

        // Amount limits are the existing recharge limits.
        $this->postJson('/portal-api/v1/web/recharges', ['amount_paise' => 50])->assertStatus(422);
    }

    public function test_uncertain_create_stays_pending_and_is_retried_with_the_same_key_and_body(): void
    {
        $user = $this->approvedUser(0);
        $this->createPlan = ['timeout', 'timeout', 'timeout'];
        $data = $this->start($user);
        $this->assertNull($data['checkout_url']);
        $this->assertSame('pending', $data['state']);
        $o = RechargeOrder::findOrFail($data['recharge_id']);
        $this->assertNull($o->provider_attempt_id);
        $this->assertSame('created', $o->status);

        // 409 and 429 are also "don't know yet": still pending, nothing failed.
        $this->createPlan = ['409'];
        $this->travel(5)->seconds();
        $this->getJson("/portal-api/v1/web/recharges/{$o->id}/status")->assertOk()->assertJsonPath('data.state', 'pending')->assertJsonPath('data.checkout_url', null);

        $this->createPlan = ['429', 'ok'];
        $this->travel(5)->seconds();
        $url = $this->getJson("/portal-api/v1/web/recharges/{$o->id}/status")->assertOk()->json('data.checkout_url');
        $this->assertNotNull($url);

        $this->assertCount(6, $this->creates); // 3 timeouts, 409, 429, then success
        foreach ($this->creates as $c) {
            $this->assertSame($o->idempotency_key, $c['key']);
            $this->assertSame($o->provider_request, $c['body']);
        }
        $this->assertCount(1, $this->attempts, 'one attempt for one recharge');
    }

    public function test_definite_refusal_marks_the_recharge_failed(): void
    {
        $this->createPlan = ['422'];
        $this->actingAsUser($user = $this->approvedUser(0));
        $this->postJson('/portal-api/v1/web/recharges', ['amount_paise' => 50000])->assertStatus(422)->assertJsonPath('error.code', 'payment_gateway_error');
        $o = RechargeOrder::where('user_id', $user->id)->sole();
        $this->assertSame('failed', $o->status);
        $this->assertStringContainsString('HTTP 422', $o->last_error);
    }

    public function test_webhook_rejects_bad_signatures_and_stale_timestamps(): void
    {
        $user = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($user)['recharge_id']);

        $this->webhook($this->success($o), 'wrong-secret')->assertStatus(401);
        $this->webhook($this->success($o), sig: str_repeat('0', 64))->assertStatus(401);
        $this->webhook($this->success($o), ts: time() - 3600)->assertStatus(401);
        $this->webhook($this->success($o), sig: '')->assertStatus(401);
        // Signature over different bytes (body re-serialised) does not verify.
        $raw = json_encode($this->success($o));
        $this->call('POST', '/api/webhooks/roxmint/collections', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYXL_TIMESTAMP' => (string) time(), 'HTTP_X_PAYXL_EVENT_ID' => 'evt_x',
            'HTTP_X_PAYXL_SIGNATURE' => hash_hmac('sha256', time().'.'.$raw.' ', self::SECRET),
        ], $raw)->assertStatus(401);

        $this->assertSame(0, PaymentEvent::where('provider', 'roxmint')->count());
        $this->assertSame(0, $this->credits($user));
        $this->assertSame('created', $o->fresh()->status);
    }

    public function test_verified_webhook_credits_once_and_duplicates_are_ignored(): void
    {
        $user = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($user, 75000)['recharge_id']);

        $this->webhook($this->success($o, eventId: 'evt_a'))->assertOk()->assertJsonPath('status', 'credited');
        $this->webhook($this->success($o, eventId: 'evt_a'))->assertOk()->assertJsonPath('status', 'duplicate');
        $this->webhook($this->success($o, eventId: 'evt_b'))->assertOk()->assertJsonPath('status', 'already_credited');

        $this->assertSame(1, $this->credits($user));
        $this->assertSame(75000, $this->balances($user)['posted']);
        $o->refresh();
        $this->assertSame('paid', $o->status);
        $this->assertSame($o->provider_attempt_id, $o->provider_payment_id);
        $this->assertSame('recharge:'.$o->merchant_reference, WalletLedgerEntry::find($o->ledger_entry_id)->posting_reference);
    }

    public function test_amount_or_currency_mismatch_never_credits(): void
    {
        $user = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($user, 50000)['recharge_id']);

        $this->webhook($this->success($o, 100, 'evt_low'))->assertOk()->assertJsonPath('status', 'mismatch');
        $bad = $this->success($o, eventId: 'evt_usd');
        $bad['data']['currency'] = 'USD';
        $this->webhook($bad)->assertOk()->assertJsonPath('status', 'mismatch');
        // Authenticated status with a wrong amount is refused by the shared credit function too.
        $this->statusOverride[$o->provider_attempt_id] = ['status' => 'SUCCESS', 'amount' => ['minor' => 1, 'currency' => 'INR']];
        $this->assertSame('mismatch', app(RoxmintRecharges::class)->syncStatus($o->fresh()));

        $this->assertSame(0, $this->credits($user));
        $this->assertSame('created', $o->fresh()->status);
        $this->assertTrue(BillingReviewItem::where('kind', 'amount_mismatch')->where('subject_id', $o->id)->exists());
    }

    public function test_webhook_and_status_success_together_credit_exactly_once(): void
    {
        $user = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($user)['recharge_id']);
        $this->setStatus($o, 'SUCCESS');

        $this->getJson("/portal-api/v1/web/recharges/{$o->id}/status")->assertOk()->assertJsonPath('data.state', 'credited');
        $this->webhook($this->success($o))->assertOk()->assertJsonPath('status', 'already_credited');

        // A racing path that read the order before it was paid: the database refuses the second posting.
        RechargeOrder::whereKey($o->id)->update(['status' => 'created', 'ledger_entry_id' => null]);
        $this->assertSame('already_credited', app(RechargeCreditor::class)->credit($o->fresh(), 'pay_'.$o->id, 50000, 'INR', 'status'));
        $this->assertSame(1, $this->credits($user));
        $this->assertSame(50000, $this->balances($user)['posted']);
    }

    public function test_stale_pending_or_failed_status_never_downgrades_a_credited_recharge(): void
    {
        $user = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($user)['recharge_id']);
        $this->webhook($this->success($o))->assertOk();
        $svc = app(RoxmintRecharges::class);

        foreach (['PENDING', 'FAILED', 'EXPIRED'] as $s) {
            $svc->applyStatus($o->fresh(), ['attempt_id' => $o->provider_attempt_id, 'status' => $s], 'status');
            $this->assertSame('paid', $o->fresh()->status);
        }
        $this->webhook(['id' => 'evt_fail', 'type' => 'payment.failed', 'data' => ['merchantReference' => $o->merchant_reference, 'status' => 'FAILED']])->assertOk();
        $this->assertSame('paid', $o->fresh()->status);
    }

    public function test_success_before_attempt_id_is_saved_waits_for_authenticated_confirmation(): void
    {
        $user = $this->approvedUser(0);
        $this->createPlan = ['timeout', 'timeout', 'timeout'];
        $o = RechargeOrder::findOrFail($this->start($user)['recharge_id']);
        $this->assertNull($o->provider_attempt_id);

        $this->webhook($this->success($o))->assertOk()->assertJsonPath('status', 'awaiting_attempt');
        $this->assertSame(0, $this->credits($user));
        $this->assertSame('pending_match', PaymentEvent::where('provider', 'roxmint')->sole()->status);

        // Reconcile recovers the attempt with the same key, then confirms SUCCESS via GET before crediting.
        $this->travel(2)->minutes();
        $this->createPlan = ['ok'];
        $key = $o->idempotency_key;
        $this->statusOverride['att_late'] = ['status' => 'SUCCESS', 'payment_id' => 'pay_late'];
        $this->attempts[$key] = ['attempt_id' => 'att_late', 'status' => 'PENDING', 'amount' => ['minor' => 50000, 'currency' => 'INR'],
            'merchant_reference' => $o->merchant_reference, 'checkout' => ['url' => 'https://roxmint.test/pay/x'], 'expires_at' => now()->addMinutes(5)->toIso8601String(), 'body' => $o->provider_request];
        $this->artisan('eagleeye:reconcile-payments')->assertExitCode(0);

        $this->assertSame('paid', $o->fresh()->status);
        $this->assertSame(1, $this->credits($user));
        $this->assertSame('processed', PaymentEvent::where('provider', 'roxmint')->sole()->status);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/collections/att_late'));
    }

    public function test_two_open_recharges_with_the_same_amount_credit_the_right_one(): void
    {
        $user = $this->approvedUser(0);
        $first = RechargeOrder::findOrFail($this->start($user, 50000)['recharge_id']);
        $second = RechargeOrder::findOrFail($this->start($user, 50000)['recharge_id']);

        $this->webhook($this->success($second))->assertOk()->assertJsonPath('status', 'credited');
        $this->assertSame('created', $first->fresh()->status);
        $this->assertSame('paid', $second->fresh()->status);
    }

    public function test_customers_only_see_their_own_recharges(): void
    {
        $owner = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($owner)['recharge_id']);

        $this->actingAsUser($this->approvedUser(0));
        $this->getJson("/portal-api/v1/web/recharges/{$o->id}/status")->assertNotFound();
        $this->getJson("/portal-api/v1/web/recharges/{$o->id}")->assertNotFound();
        $this->withoutVite();
        $this->get('/wallet/recharge/return?merchant_reference='.$o->merchant_reference)->assertOk()
            ->assertInertia(fn ($p) => $p->component('Portal/RechargeReturn', false)->where('recharge', null));
    }

    public function test_expired_attempt_stays_traceable_and_a_late_payment_is_credited(): void
    {
        $user = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($user)['recharge_id']);
        $this->setStatus($o, 'EXPIRED');
        $this->travel(2)->minutes();
        $this->artisan('eagleeye:reconcile-payments')->assertExitCode(0);
        $this->assertSame('expired', $o->fresh()->status);
        $this->assertSame($o->provider_attempt_id, $o->fresh()->provider_attempt_id);

        $this->setStatus($o, 'SUCCESS');
        $this->travel(31)->minutes();
        $this->artisan('eagleeye:reconcile-payments')->assertExitCode(0);
        $this->assertSame('paid', $o->fresh()->status);
        $this->assertSame(1, $this->credits($user));
        $this->assertCount(1, $this->attempts, 'no second payment attempt was opened automatically');
    }

    public function test_razorpay_keeps_working_when_it_is_the_active_gateway(): void
    {
        config(['eagleeye.recharge.provider' => 'razorpay', 'services.razorpay.mode' => 'fake']);
        $data = $this->start($this->approvedUser(0));
        $this->assertSame('razorpay', $data['provider']);
        $this->assertNotEmpty($data['order_id']);
    }

    public function test_super_admin_picks_the_gateway_only_when_roxmint_is_configured(): void
    {
        $this->actingAsAdmin();
        $base = ['mode' => 'fake', 'min_rupees' => 100, 'max_rupees' => 100000, 'presets_rupees' => '500', 'pending_expiry_hours' => 24];
        config(['services.roxmint.api_secret' => '']);
        $this->post('/admin/settings/payments', $base + ['provider' => 'roxmint'])->assertSessionHasErrors('provider');

        config(['services.roxmint.api_secret' => 'rox_test_api_secret']);
        $this->post('/admin/settings/payments', $base + ['provider' => 'roxmint'])->assertSessionHasNoErrors();
        $this->assertSame('roxmint', \App\Services\Payments\RechargeService::activeProvider());
        $this->post('/admin/settings/payments', $base + ['provider' => 'razorpay'])->assertSessionHasNoErrors();
        $this->assertSame('razorpay', \App\Services\Payments\RechargeService::activeProvider());
    }

    private function challenge(array $body, array $headers = [])
    {
        return $this->call('POST', '/api/webhooks/roxmint/collections', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'] + $headers, json_encode($body));
    }

    public function test_endpoint_setup_challenge_is_echoed_and_kept_apart_from_payments(): void
    {
        $this->challenge(['challenge' => 'abc123XYZ'])->assertOk()->assertExactJson(['challenge' => 'abc123XYZ']);
        $this->challenge(['type' => 'endpoint.verification', 'challenge' => 'c-2'])->assertOk()->assertExactJson(['challenge' => 'c-2']);

        // Signed challenge: the signature must verify.
        $raw = json_encode(['challenge' => 'signed-1']);
        $ts = (string) time();
        $this->challenge(['challenge' => 'signed-1'], ['HTTP_X_PAYXL_TIMESTAMP' => $ts, 'HTTP_X_PAYXL_SIGNATURE' => hash_hmac('sha256', $ts.'.'.$raw, self::SECRET)])
            ->assertOk()->assertExactJson(['challenge' => 'signed-1']);
        $this->challenge(['challenge' => 'signed-1'], ['HTTP_X_PAYXL_TIMESTAMP' => $ts, 'HTTP_X_PAYXL_SIGNATURE' => str_repeat('a', 64)])->assertStatus(401);

        // A challenge never stores an event or credits anything, even if it carries payment-looking data.
        $user = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($user)['recharge_id']);
        $this->challenge(['challenge' => 'x'] + $this->success($o))->assertOk()->assertExactJson(['challenge' => 'x']);
        $this->assertSame(0, PaymentEvent::where('provider', 'roxmint')->count());
        $this->assertSame(0, $this->credits($user));

        // Without a challenge, an unsigned payment event is still refused.
        $this->challenge($this->success($o))->assertStatus(401);
    }

    public function test_events_are_deduplicated_by_the_payxl_event_id_header(): void
    {
        $user = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($user)['recharge_id']);
        $body = $this->success($o);
        unset($body['id']);

        $this->webhook($body, eventId: 'evt_hdr_1')->assertOk()->assertJsonPath('status', 'credited');
        $this->webhook($body, eventId: 'evt_hdr_1')->assertOk()->assertJsonPath('status', 'duplicate');
        $this->assertSame(1, PaymentEvent::where('provider', 'roxmint')->count());
        $this->assertSame(1, $this->credits($user));
    }

    public function test_payment_id_must_match_the_stored_recharge(): void
    {
        $user = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($user)['recharge_id']);
        $other = RechargeOrder::findOrFail($this->start($user)['recharge_id']);
        $body = $this->success($o);
        $body['data']['paymentId'] = $other->provider_attempt_id; // someone else's payment, our reference

        $this->webhook($body)->assertOk()->assertJsonPath('status', 'mismatch');
        $this->assertSame(0, $this->credits($user));
        $this->assertSame('created', $o->fresh()->status);
    }

    public function test_gpay_success_with_pending_utr_is_credited_and_the_utr_is_fetched_later(): void
    {
        $user = $this->approvedUser(0);
        $o = RechargeOrder::findOrFail($this->start($user)['recharge_id']);
        $body = $this->success($o);
        $body['data'] += ['utr' => null, 'evidenceStatus' => 'UTR_PENDING', 'app' => 'GPAY'];

        $this->webhook($body)->assertOk()->assertJsonPath('status', 'credited');
        $o->refresh();
        $this->assertSame('paid', $o->status);
        $this->assertNull($o->provider_utr);
        $this->assertSame('UTR_PENDING', $o->provider_evidence_status);
        $this->assertSame(50000, $this->balances($user)['posted']);

        // Later the status API knows the UTR: reconcile records it without touching the money.
        $this->statusOverride[$o->provider_attempt_id] = ['status' => 'SUCCESS', 'utr' => '412345678901', 'evidenceStatus' => 'UTR_CONFIRMED'];
        $this->travel(31)->minutes();
        $this->artisan('eagleeye:reconcile-payments')->assertExitCode(0);
        $o->refresh();
        $this->assertSame('412345678901', $o->provider_utr);
        $this->assertSame('UTR_CONFIRMED', $o->provider_evidence_status);
        $this->assertSame(1, $this->credits($user));
        $this->assertSame(50000, $this->balances($user)['posted']);
    }

    public function test_no_compatible_source_is_a_definite_refusal_not_a_retry(): void
    {
        $this->createPlan = ['nosource'];
        $this->actingAsUser($user = $this->approvedUser(0));
        $this->postJson('/portal-api/v1/web/recharges', ['amount_paise' => 10000])->assertStatus(422)->assertJsonPath('error.code', 'payment_unavailable');
        $o = RechargeOrder::where('user_id', $user->id)->sole();
        $this->assertSame('failed', $o->status);
        $this->assertStringContainsString('amount_below_minimum', $o->last_error);
        $this->assertCount(1, $this->creates, 'not retried');
    }
}
