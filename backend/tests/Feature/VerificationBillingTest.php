<?php

namespace Tests\Feature;

use App\Models\VerificationRequest;
use App\Models\WalletLedgerEntry;
use App\Services\Verification\VerificationService;
use App\Services\Wallet\WalletService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Acceptance criteria 4 and 5: the billing rule, idempotency and overspend protection. */
class VerificationBillingTest extends TestCase
{
    public function test_valid_200_match_charges_once(): void
    {
        $user = $this->approvedUser(50000);
        $res = $this->runCheck($user, 'pan-verification', ['pan' => 'abcde1234f'])->assertCreated();

        $res->assertJsonPath('data.outcome', 'verified')
            ->assertJsonPath('data.outcome_label', 'Found')
            ->assertJsonPath('data.charged.paise', 1000)
            ->assertJsonPath('data.result.fields.0.label', 'Name on PAN');
        $this->assertSame(['posted' => 49000, 'reserved' => 0, 'available' => 49000], $this->balances($user));
        $this->assertSame(1, WalletLedgerEntry::where('user_id', $user->id)->where('category', 'verification_charge')->count());
        $this->assertTrue(app(WalletService::class)->verifyIntegrity($user->wallet)['ok']);
    }

    public function test_valid_200_no_match_charges_once(): void
    {
        $user = $this->approvedUser(50000);
        $this->runCheck($user, 'pan-verification', ['pan' => 'NOMAT1234N'])->assertCreated()
            ->assertJsonPath('data.outcome', 'no_match')->assertJsonPath('data.outcome_label', 'Not found')->assertJsonPath('data.charged.paise', 1000);
        $this->assertSame(49000, $this->balances($user)['available']);
    }

    #[DataProvider('failureScenarios')]
    public function test_failures_release_the_hold_without_a_debit(string $slug, string $field, string $value, string $code): void
    {
        $user = $this->approvedUser(50000);
        $this->runCheck($user, $slug, [$field => $value])->assertCreated()
            ->assertJsonPath('data.outcome', 'failed')
            ->assertJsonPath('data.charged.paise', 0)
            ->assertJsonPath('data.failure.code', $code)
            ->assertJsonPath('data.result', null);

        $this->assertSame(['posted' => 50000, 'reserved' => 0, 'available' => 50000], $this->balances($user));
        $this->assertSame(0, WalletLedgerEntry::where('user_id', $user->id)->where('category', 'verification_charge')->count());
        $this->assertSame('released', VerificationRequest::where('user_id', $user->id)->first()->reservation->status);
    }

    public static function failureScenarios(): array
    {
        return [
            '200 with provider error' => ['pan-verification', 'pan', 'ERROR1234E', 'provider_error'],
            '200 with malformed body' => ['pan-verification', 'pan', 'BADJS1234B', 'malformed_response'],
            'non-200 response' => ['pan-verification', 'pan', 'FAILS1234F', 'http_500'],
            'timeout' => ['pan-verification', 'pan', 'TIMEO1234T', 'timeout'],
            'DIN timeout' => ['din-verification', 'din', '99999408', 'timeout'],
            'RC non-200' => ['rc-verification', 'rc_number', 'FAILS1234', 'http_500'],
        ];
    }

    public function test_hold_is_visible_while_pending_and_released_on_failure(): void
    {
        config(['eagleeye.verification.dispatch' => 'queue']);
        \Illuminate\Support\Facades\Queue::fake();
        $user = $this->approvedUser(50000);

        $res = $this->runCheck($user, 'pan-verification', ['pan' => 'TIMEO1234T'])->assertStatus(202)->assertJsonPath('data.status', 'pending');
        $this->assertSame(['posted' => 50000, 'reserved' => 1000, 'available' => 49000], $this->balances($user));
        $this->getJson('/portal-api/v1/wallet')->assertJsonPath('data.available.paise', 49000)->assertJsonPath('data.reserved.paise', 1000);

        app(VerificationService::class)->execute(VerificationRequest::first()->id);
        $this->getJson('/portal-api/v1/runs/'.$res->json('data.reference'))->assertJsonPath('data.outcome', 'failed');
        $this->assertSame(50000, $this->balances($user)['available']);
    }

    public function test_retrying_the_same_submission_does_not_charge_again(): void
    {
        $user = $this->approvedUser(50000);
        $first = $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'], 'retry-key-0001')->assertCreated();
        $second = $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'], 'retry-key-0001')->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame($first->json('data.reference'), $second->json('data.reference'));
        $this->assertSame(1, VerificationRequest::where('user_id', $user->id)->count());
        $this->assertSame(49000, $this->balances($user)['posted']);

        $this->runCheck($user, 'pan-verification', ['pan' => 'ZZZZZ9999Z'], 'retry-key-0001')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    }

    public function test_settlement_is_idempotent_even_if_finalize_runs_twice(): void
    {
        $user = $this->approvedUser(50000);
        $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'])->assertCreated();
        $req = VerificationRequest::first();
        $svc = app(VerificationService::class);
        $svc->execute($req->id); // claim fails: already completed, provider not called again
        app(WalletService::class)->settle($req->reservation, 'again');
        $svc->finalize($req, 'verified', null, ['fields' => []]);

        $this->assertSame(1, WalletLedgerEntry::where('category', 'verification_charge')->where('user_id', $user->id)->count());
        $this->assertSame(1, $req->attempts()->count());
    }

    public function test_insufficient_balance_is_rejected_before_execution(): void
    {
        $user = $this->approvedUser(500);
        $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'])->assertStatus(402)->assertJsonPath('error.code', 'insufficient_balance');
        $this->assertSame(0, VerificationRequest::count());
    }

    public function test_two_submissions_cannot_overspend(): void
    {
        config(['eagleeye.verification.dispatch' => 'queue']);
        \Illuminate\Support\Facades\Queue::fake();
        $user = $this->approvedUser(1500); // enough for one ₹10 check, not two

        $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'], 'concurrent-a-0001')->assertStatus(202);
        $this->runCheck($user, 'pan-verification', ['pan' => 'PQRST1234Z'], 'concurrent-b-0001')->assertStatus(402);

        $this->assertSame(['posted' => 1500, 'reserved' => 1000, 'available' => 500], $this->balances($user));
    }

    public function test_price_change_requires_confirmation(): void
    {
        $user = $this->approvedUser(50000);
        $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'], null, ['expected_price_paise' => 800])
            ->assertStatus(409)->assertJsonPath('error.code', 'price_changed')->assertJsonPath('error.details.price.paise', 1000);
    }

    public function test_invalid_input_and_missing_consent_are_not_charged(): void
    {
        $user = $this->approvedUser(50000);
        $this->runCheck($user, 'pan-verification', ['pan' => '123'])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['fields' => ['pan']]]]);
        $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'], null, ['consent_accepted' => false])->assertStatus(422)->assertJsonPath('error.code', 'consent_required');
        $this->runCheck($user, 'rc-verification', ['rc_number' => 'MH12AB1234'], null, ['purpose' => ''])->assertStatus(422)->assertJsonPath('error.code', 'purpose_required');
        $this->assertSame(0, VerificationRequest::count());
        $this->assertSame(50000, $this->balances($user)['posted']);
    }

    public function test_historical_request_keeps_version_and_price(): void
    {
        $user = $this->approvedUser(50000);
        $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'])->assertCreated();
        \App\Models\VerificationCheck::where('slug', 'pan-verification')->update(['default_price_paise' => 2500]);
        $req = VerificationRequest::first();
        $this->assertSame(1000, (int) $req->price_paise);
        $this->assertSame(1, $req->version->version);
    }

    public function test_stale_processing_requests_are_released_not_retried(): void
    {
        config(['eagleeye.verification.dispatch' => 'queue']);
        \Illuminate\Support\Facades\Queue::fake();
        $user = $this->approvedUser(50000);
        $this->runCheck($user, 'pan-verification', ['pan' => 'ABCDE1234F'])->assertStatus(202);
        VerificationRequest::query()->update(['status' => 'processing', 'started_at' => now()->subHour()]);

        $stats = app(VerificationService::class)->recoverStale();
        $this->assertSame(1, $stats['failed']);
        $this->assertSame('worker_lost', VerificationRequest::first()->failure_code);
        $this->assertSame(['posted' => 50000, 'reserved' => 0, 'available' => 50000], $this->balances($user));
        $this->assertDatabaseHas('billing_review_items', ['kind' => 'stale_reservation']);
    }

    public function test_portal_session_requests_can_run_checks(): void
    {
        // The web portal authenticates with the session cookie (Sanctum stateful), not a bearer token.
        $user = $this->approvedUser();
        $before = $this->balances($user);

        $res = $this->actingAs($user, 'web')
            ->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/checks/pan-verification', 'Idempotency-Key' => 'portal-session-1'])
            ->postJson('/portal-api/v1/checks/pan-verification/runs', ['inputs' => ['pan' => 'ABCDE1234F'], 'consent_accepted' => true]);

        $res->assertCreated()->assertJsonPath('data.outcome', 'verified');
        $this->assertSame('web', \App\Models\VerificationRequest::firstWhere('reference', $res->json('data.reference'))->client);
        $this->assertSame($before['posted'] - 1000, $this->balances($user)['posted']);
    }
}
