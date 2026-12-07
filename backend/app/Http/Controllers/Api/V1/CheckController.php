<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\VerificationRequest;
use App\Services\Verification\CatalogService;
use App\Services\Verification\VerificationService;
use App\Support\ApiError;
use Illuminate\Http\Request;

class CheckController extends Controller
{
    public function __construct(private readonly CatalogService $catalog, private readonly VerificationService $verifications) {}

    public function index(Request $request)
    {
        $user = $request->user();
        if (! $user->isApproved()) {
            throw new ApiError($user->status === 'suspended' ? 'account_suspended' : 'account_not_approved', 'Checks are available once your account is approved.', 403, ['status' => $user->status]);
        }
        $items = $this->catalog->eligibleChecks($user)->map(fn ($x) => $this->catalog->summary($x['check'], $x['price_paise']));
        if ($q = trim((string) $request->query('q'))) {
            $items = $items->filter(fn ($c) => str_contains(mb_strtolower($c['name'].' '.$c['description'].' '.($c['category']['name'] ?? '')), mb_strtolower($q)));
        }
        $recent = VerificationRequest::where('user_id', $user->id)->latest('id')->limit(30)->pluck('verification_check_id')->unique()->take(4);

        return response()->json([
            'data' => $items->values(),
            'categories' => $items->pluck('category')->filter()->unique('slug')->values(),
            'recent_slugs' => \App\Models\VerificationCheck::whereIn('id', $recent)->pluck('slug')->intersect($items->pluck('slug'))->values(),
        ]);
    }

    public function show(Request $request, string $slug)
    {
        ['check' => $check, 'price_paise' => $price] = $this->catalog->resolve($request->user(), $slug);

        return response()->json(['data' => $this->catalog->detail($check, $price)]);
    }

    public function run(Request $request, string $slug)
    {
        $request->validate([
            'inputs' => ['required', 'array'],
            'expected_price_paise' => ['nullable', 'integer', 'min:0'],
            'consent_accepted' => ['nullable', 'boolean'],
            'purpose' => ['nullable', 'string', 'max:500'],
        ]);
        $key = (string) ($request->header('Idempotency-Key') ?? $request->input('idempotency_key', ''));
        $token = $request->user()->currentAccessToken(); // TransientToken for portal (session) requests
        $client = $token instanceof \Laravel\Sanctum\PersonalAccessToken && str_starts_with((string) $token->name, 'app:') ? 'app' : 'web';
        $run = $this->verifications->submit($request->user(), $slug, $request->only(['inputs', 'expected_price_paise', 'consent_accepted', 'purpose']), $key, $client);

        $replayed = ! $run->wasRecentlyCreated;

        return response()->json(['data' => $this->verifications->present($run, deliver: true), 'replayed' => $replayed], $run->isFinal() ? ($replayed ? 200 : 201) : 202);
    }

    public function runs(Request $request)
    {
        $request->validate([
            'check' => ['nullable', 'string'], 'outcome' => ['nullable', 'in:verified,no_match,failed,pending'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $q = VerificationRequest::with(['check', 'result', 'version'])->where('user_id', $request->user()->id)->latest('id');
        if ($slug = $request->query('check')) {
            $q->whereHas('check', fn ($c) => $c->where('slug', $slug));
        }
        if ($o = $request->query('outcome')) {
            $o === 'pending' ? $q->whereNull('outcome') : $q->where('outcome', $o);
        }
        if ($from = $request->query('from')) {
            $q->where('created_at', '>=', \Carbon\Carbon::parse($from)->startOfDay());
        }
        if ($to = $request->query('to')) {
            $q->where('created_at', '<=', \Carbon\Carbon::parse($to)->endOfDay());
        }
        $page = $q->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => $this->verifications->present($r)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
        ]);
    }

    public function showRun(Request $request, string $reference)
    {
        $run = VerificationRequest::where('user_id', $request->user()->id)->where('reference', $reference)->first()
            ?? throw new ApiError('not_found', 'Verification not found.', 404);

        return response()->json(['data' => $this->verifications->present($run, deliver: true)]);
    }
}
