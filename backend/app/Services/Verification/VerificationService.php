<?php

namespace App\Services\Verification;

use App\Jobs\RunVerification;
use App\Models\BillingReviewItem;
use App\Models\PolicyAcceptance;
use App\Models\User;
use App\Models\VerificationAttempt;
use App\Models\VerificationCheckVersion;
use App\Models\VerificationRequest;
use App\Models\VerificationResult;
use App\Services\Verification\Transport\HttpProviderTransport;
use App\Services\Verification\Transport\MockProviderTransport;
use App\Services\Verification\Transport\ProviderResponse;
use App\Services\Verification\Transport\ProviderTransport;
use App\Services\Wallet\WalletService;
use App\Support\ApiError;
use App\Support\Money;
use App\Support\Redactor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class VerificationService
{
    public function __construct(
        private readonly CatalogService $catalog,
        private readonly WalletService $wallet,
        private readonly RequestBuilder $builder,
        private readonly OutcomeEvaluator $evaluator,
        private readonly ResultMapper $mapper,
    ) {}

    /**
     * Steps 1–3 of the execution flow: resolve, validate, then create the request and reserve the
     * price in one transaction. Replaying the same idempotency key returns the original request.
     */
    public function submit(User $user, string $slug, array $payload, string $idempotencyKey, string $client = 'app'): VerificationRequest
    {
        if (! preg_match('/^[A-Za-z0-9_\-:.]{8,100}$/', $idempotencyKey)) {
            throw new ApiError('idempotency_key_invalid', 'Send an Idempotency-Key of 8–100 letters, digits, dashes or underscores.', 400);
        }

        ['check' => $check, 'rule' => $rule, 'price_paise' => $price] = $this->catalog->resolve($user, $slug);
        $version = $check->publishedVersion;
        $inputs = (new FormSchema($version->form_schema))->validate((array) ($payload['inputs'] ?? []));
        $hash = hash('sha256', $slug.'|'.json_encode($inputs));

        if ($existing = $this->findReplay($user, $idempotencyKey, $hash)) {
            return $existing;
        }

        $consent = $version->consent ?? [];
        if (! empty($consent['required']) && ! filter_var($payload['consent_accepted'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new ApiError('consent_required', 'Accept the consent statement to continue.', 422, ['fields' => ['consent_accepted' => ['Consent is required for this check.']]]);
        }
        $purpose = isset($payload['purpose']) ? trim((string) $payload['purpose']) : null;
        if (! empty($consent['purpose_required']) && ($purpose === null || mb_strlen($purpose) < 3)) {
            throw new ApiError('purpose_required', 'Tell us why you are running this check.', 422, ['fields' => ['purpose' => ['Purpose is required for this check.']]]);
        }

        if (array_key_exists('expected_price_paise', $payload) && $payload['expected_price_paise'] !== null && (int) $payload['expected_price_paise'] !== $price) {
            throw new ApiError('price_changed', 'The price of this check changed to '.Money::format($price).'. Confirm to continue.', 409, ['price' => Money::toArray($price)]);
        }

        $this->catalog->enforceLimits($user, $check, $rule);

        try {
            $request = DB::transaction(function () use ($user, $check, $version, $price, $idempotencyKey, $hash, $inputs, $consent, $purpose, $client) {
                $request = VerificationRequest::create([
                    'reference' => $this->newReference(),
                    'user_id' => $user->id,
                    'verification_check_id' => $check->id,
                    'verification_check_version_id' => $version->id,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $hash,
                    'price_paise' => $price,
                    'status' => VerificationRequest::STATUS_PENDING,
                    'inputs_encrypted' => $inputs,
                    'inputs_masked' => (new FormSchema($version->form_schema))->mask($inputs),
                    'consent_version' => ! empty($consent['required']) ? ($consent['version'] ?? '1') : null,
                    'consent_accepted_at' => ! empty($consent['required']) ? now() : null,
                    'purpose' => $purpose,
                    'client' => $client,
                ]);
                $this->wallet->reserve($request);

                if (! empty($consent['required'])) {
                    PolicyAcceptance::create(['user_id' => $user->id, 'policy' => 'check_consent', 'version' => $consent['version'] ?? '1', 'context' => $check->slug.':'.$request->reference, 'ip_address' => request()?->ip(), 'accepted_at' => now()]);
                }

                return $request;
            });
        } catch (QueryException $e) {
            // Two concurrent submissions with the same key: the unique index lets only one in.
            if ($existing = $this->findReplay($user, $idempotencyKey, $hash)) {
                return $existing;
            }
            throw $e;
        }

        $this->dispatch($request);

        $fresh = $request->fresh();
        $fresh->wasRecentlyCreated = true;

        return $fresh;
    }

    private function findReplay(User $user, string $key, string $hash): ?VerificationRequest
    {
        $existing = VerificationRequest::where('user_id', $user->id)->where('idempotency_key', $key)->first();
        if ($existing && ! hash_equals($existing->payload_hash, $hash)) {
            throw new ApiError('idempotency_conflict', 'This Idempotency-Key was already used for a different submission.', 409);
        }

        return $existing;
    }

    public function dispatch(VerificationRequest $request): void
    {
        if (config('eagleeye.verification.dispatch') === 'queue') {
            RunVerification::dispatch($request->id)->onQueue('verifications');
        } else {
            RunVerification::dispatchSync($request->id);
        }
    }

    /** Steps 4–5: call the provider once, map the result, then settle or release atomically. */
    public function execute(int $requestId): void
    {
        $claimed = VerificationRequest::whereKey($requestId)->where('status', VerificationRequest::STATUS_PENDING)
            ->update(['status' => VerificationRequest::STATUS_PROCESSING, 'started_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return; // already running or finished: never call the provider twice
        }

        $request = VerificationRequest::with(['version', 'check', 'reservation'])->findOrFail($requestId);
        $environment = config('eagleeye.verification.environment');

        [$response, $host, $method] = $this->callProvider($request->version, $request->inputs_encrypted, $environment, ['reference' => $request->reference]);
        $evaluation = $this->evaluator->evaluate($response, $request->version->outcome_rules ?? []);
        $mapped = $evaluation['chargeable'] ? $this->mapper->map($response->json(), $request->version->response_schema ?? [], $evaluation['outcome']) : null;

        VerificationAttempt::create([
            'verification_request_id' => $request->id,
            'environment' => $environment,
            'method' => $method,
            'host' => $host,
            'http_status' => $response->status,
            'transport_error' => $response->transportError,
            'duration_ms' => $response->durationMs,
            'mapped_outcome' => $evaluation['outcome'],
            'diagnostic' => $evaluation['diagnostic'],
        ]);
        if ($evaluation['failure_code'] && in_array($evaluation['failure_code'], ['malformed_response', 'unrecognized_response'], true)) {
            Log::warning('verification.mapping_diagnostic', ['reference' => $request->reference, 'check' => $request->check->slug, 'version' => $request->version->version, 'code' => $evaluation['failure_code'], 'diagnostic' => $evaluation['diagnostic']]);
        }

        $this->finalize($request, $evaluation['outcome'], $evaluation['failure_code'], $mapped, self::providerCost($request->check, $environment, $response, $evaluation['outcome']));
    }

    /**
     * What this run cost with the provider, by the check's billing basis. Mock runs cost nothing;
     * calls that never left EagleEye (no credential, blocked host, no connection) cost nothing.
     * Null when no cost is set for the check.
     */
    public static function providerCost(\App\Models\VerificationCheck $check, string $environment, ProviderResponse $response, string $outcome): ?int
    {
        if ($environment === 'mock') {
            return 0;
        }
        if ($check->provider_cost_paise === null) {
            return null;
        }
        $reached = ! in_array($response->transportError, ['credential_missing', 'blocked_destination', 'connection'], true);
        $billed = match ($check->provider_cost_basis) {
            'found' => $outcome === 'verified',
            'completed' => in_array($outcome, ['verified', 'no_match'], true),
            default => $reached,
        };

        return $billed ? (int) $check->provider_cost_paise : 0;
    }

    public function finalize(VerificationRequest $request, string $outcome, ?string $failureCode, ?array $mapped, ?int $providerCost = null): void
    {
        DB::transaction(function () use ($request, $outcome, $failureCode, $mapped, $providerCost) {
            $locked = VerificationRequest::whereKey($request->id)->lockForUpdate()->first();
            if ($locked->isFinal()) {
                return;
            }
            $chargeable = in_array($outcome, ['verified', 'no_match'], true);
            $reservation = $locked->reservation;

            if ($chargeable) {
                $this->wallet->settle($reservation, $request->check->name.' · '.$locked->reference);
            } else {
                $this->wallet->release($reservation, $failureCode ?? 'failed');
            }

            $locked->update([
                'status' => $chargeable ? VerificationRequest::STATUS_COMPLETED : VerificationRequest::STATUS_FAILED,
                'outcome' => $outcome,
                'failure_code' => $failureCode,
                'charged_paise' => $chargeable ? $locked->price_paise : 0,
                'provider_cost_paise' => $providerCost,
                'provider_reference' => $mapped['provider_reference'] ?? null,
                'completed_at' => now(),
            ]);

            if ($chargeable) {
                VerificationResult::create([
                    'verification_request_id' => $locked->id,
                    'fields' => $mapped['fields'] ?? [],
                    'rows' => $mapped['rows'] ?? [],
                    'summary' => $outcome === 'verified' ? 'Verified' : 'No Match',
                    'expires_at' => now()->addDays((int) config('eagleeye.verification.result_retention_days')),
                ]);
            }
        });
    }

    /** @return array{0: ProviderResponse, 1: string, 2: string} */
    public function callProvider(VerificationCheckVersion $version, array $inputs, string $environment, array $meta = []): array
    {
        $credential = $environment === 'mock' ? null : $version->credentialFor($environment);
        if ($environment !== 'mock' && (! $credential || ! $credential->active)) {
            return [ProviderResponse::failure('credential_missing', 0, "No active $environment credential is configured."), parse_url($version->request_config['url'] ?? '', PHP_URL_HOST) ?? '', $version->request_config['method'] ?? 'POST'];
        }

        $built = $this->builder->build($version->request_config, $version->form_schema['fields'] ?? [], $inputs, $credential?->secrets() ?? [], $meta);
        $built['mock_fixture'] = $version->request_config['mock_fixture'] ?? 'generic';

        $transport = $this->transportFor($environment);
        $response = $transport->send($built, $credential?->allowed_hosts ?? []);

        return [$response, (string) parse_url($built['url'], PHP_URL_HOST), $built['method']];
    }

    public function transportFor(string $environment): ProviderTransport
    {
        return $environment === 'mock' ? app(MockProviderTransport::class) : app(HttpProviderTransport::class);
    }

    /**
     * Worker-failure recovery. Pending requests never reached the provider, so they are safely
     * re-dispatched. Processing requests are ambiguous (the provider may have been called), so
     * they are not retried: they fail without a charge and are flagged for review.
     */
    public function recoverStale(): array
    {
        $redispatched = 0;
        $failed = 0;
        VerificationRequest::where('status', 'pending')->where('created_at', '<', now()->subMinutes(config('eagleeye.verification.stale_pending_minutes')))
            ->each(function ($r) use (&$redispatched) {
                $this->dispatch($r);
                $redispatched++;
            });

        VerificationRequest::with(['check', 'reservation'])->where('status', 'processing')->where('started_at', '<', now()->subMinutes(config('eagleeye.verification.stale_processing_minutes')))
            ->each(function ($r) use (&$failed) {
                $this->finalize($r, 'failed', 'worker_lost', null);
                BillingReviewItem::create([
                    'user_id' => $r->user_id,
                    'kind' => 'stale_reservation',
                    'amount_paise' => 0,
                    'description' => "Verification {$r->reference} stalled after the provider call started. The hold was released without a charge; confirm with the provider if needed.",
                    'subject_type' => $r->getMorphClass(),
                    'subject_id' => $r->id,
                ]);
                $failed++;
            });

        return ['redispatched' => $redispatched, 'failed' => $failed];
    }

    private function newReference(): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        do {
            $ref = 'EE-';
            for ($i = 0; $i < 10; $i++) {
                $ref .= $alphabet[random_int(0, 31)];
            }
        } while (VerificationRequest::where('reference', $ref)->exists());

        return $ref;
    }

    /**
     * A run as the client or an admin sees it.
     *
     * Clients see a result once: $deliver hands it over (the run response, the first poll after
     * completion, or opening it) and records that; every later view shows the history without it.
     * Lists never deliver. Admins ($audience = 'admin') always see the stored result.
     */
    public function present(VerificationRequest $r, bool $deliver = false, string $audience = 'client'): array
    {
        $r->loadMissing(['check', 'result', 'version']);
        $result = $r->result;
        $expired = $result && $result->expires_at && $result->expires_at->isPast();
        $showable = $result && ! $expired;

        if ($audience === 'admin') {
            $show = $showable;
        } elseif ($showable && $deliver && $r->result_viewed_at === null) {
            // Claimed in one statement, so two simultaneous requests cannot both receive it.
            $show = VerificationRequest::whereKey($r->getKey())->whereNull('result_viewed_at')->update(['result_viewed_at' => now()]) === 1;
            $r->result_viewed_at = $show ? now() : ($r->fresh()->result_viewed_at ?? now());
        } else {
            $show = false;
        }

        return [
            'reference' => $r->reference,
            'check' => ['slug' => $r->check->slug, 'name' => $r->check->name, 'icon' => $r->check->icon, 'version' => $r->version?->version],
            'status' => $r->status,
            'outcome' => $r->outcome,
            'outcome_label' => match ($r->outcome) {
                'verified' => 'Verified',
                'no_match' => 'No Match',
                'failed' => 'Failed',
                default => 'In progress',
            },
            'price' => Money::toArray((int) $r->price_paise),
            'charged' => Money::toArray((int) $r->charged_paise),
            'failure' => $r->failure_code ? ['code' => $r->failure_code, 'message' => OutcomeEvaluator::failureMessage($r->failure_code)] : null,
            'inputs' => $this->presentInputs($r),
            'result' => $show ? ['fields' => $result->fields, 'rows' => $result->rows] : null,
            'result_expired' => (bool) $expired,
            // Shown once already (to the client); the result is not shown again.
            'result_viewed' => $audience === 'client' && ! $show && $r->result_viewed_at !== null,
            // Not yet shown: opening the run will show it, once.
            'result_available' => $audience === 'client' && ! $show && $showable && $r->result_viewed_at === null,
            'result_viewed_at' => $r->result_viewed_at?->toIso8601String(),
            'provider_reference' => $r->provider_reference,
            'created_at' => $r->created_at?->toIso8601String(),
            'completed_at' => $r->completed_at?->toIso8601String(),
            'poll_after_ms' => $r->isFinal() ? null : 1500,
        ];
    }

    /** Inputs in full: from the encrypted copy while it is kept, else the stored history copy. */
    private function presentInputs(VerificationRequest $r): array
    {
        $raw = $r->inputs_encrypted;
        if (is_array($raw) && ! isset($raw['purged']) && $r->version) {
            return (new FormSchema($r->version->form_schema ?? []))->mask($raw);
        }

        return $r->inputs_masked ?? [];
    }
}
