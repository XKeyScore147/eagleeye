<?php

namespace App\Services\Verification;

use App\Models\User;
use App\Models\UserCheckRule;
use App\Models\VerificationCheck;
use App\Models\VerificationRequest;
use App\Support\ApiError;
use App\Support\Money;
use Illuminate\Support\Collection;

/** Which checks a user may run and what they pay. */
class CatalogService
{
    /** @return Collection<int, array{check: VerificationCheck, price_paise: int}> */
    public function eligibleChecks(User $user): Collection
    {
        if (! $user->isApproved()) {
            return collect();
        }
        $rules = UserCheckRule::where('user_id', $user->id)->get()->keyBy('verification_check_id');

        return VerificationCheck::with(['category', 'publishedVersion'])
            ->where('enabled', true)->whereNotNull('published_version_id')
            ->orderBy('name')->get()
            ->filter(fn ($c) => $this->allowed($c, $rules->get($c->id)))
            ->map(fn ($c) => ['check' => $c, 'price_paise' => $this->price($c, $rules->get($c->id))])
            ->values();
    }

    /**
     * Resolve a check for a user or throw the right customer-facing error.
     * @return array{check: VerificationCheck, rule: ?UserCheckRule, price_paise: int}
     */
    public function resolve(User $user, string $slug): array
    {
        if ($user->status === User::STATUS_SUSPENDED) {
            throw new ApiError('account_suspended', 'Your account is suspended. New checks are blocked.', 403);
        }
        if (! $user->isApproved()) {
            throw new ApiError('account_not_approved', 'Your account must be approved before you can run checks.', 403, ['status' => $user->status]);
        }
        $check = VerificationCheck::with('publishedVersion')->where('slug', $slug)->first();
        $rule = $check ? UserCheckRule::where('user_id', $user->id)->where('verification_check_id', $check->id)->first() : null;
        if (! $check || ! $check->isLive() || ! $this->allowed($check, $rule)) {
            throw new ApiError('check_unavailable', 'This check is not available for your account.', 404);
        }

        return ['check' => $check, 'rule' => $rule, 'price_paise' => $this->price($check, $rule)];
    }

    public function enforceLimits(User $user, VerificationCheck $check, ?UserCheckRule $rule): void
    {
        // Failed checks are free and do not count towards limits.
        $count = fn ($since) => VerificationRequest::where('user_id', $user->id)
            ->where('verification_check_id', $check->id)
            ->where('created_at', '>=', $since)
            ->where(fn ($q) => $q->whereNull('outcome')->orWhere('outcome', '!=', 'failed'))
            ->count();

        $daily = $rule?->daily_limit ?? $check->daily_limit_per_user;
        if ($daily && $count(now()->startOfDay()) >= $daily) {
            throw new ApiError('usage_limit_reached', "You have reached today's limit of $daily for this check.", 429);
        }
        if ($check->monthly_limit_per_user && $count(now()->startOfMonth()) >= $check->monthly_limit_per_user) {
            throw new ApiError('usage_limit_reached', "You have reached this month's limit for this check.", 429);
        }
    }

    public function allowed(VerificationCheck $check, ?UserCheckRule $rule): bool
    {
        if ($rule && ! $rule->granted) {
            return false; // explicit deny wins
        }

        return $check->access_policy === 'all' || ($rule && $rule->granted);
    }

    public function price(VerificationCheck $check, ?UserCheckRule $rule): int
    {
        return (int) ($rule?->price_override_paise ?? $check->default_price_paise);
    }

    public function summary(VerificationCheck $check, int $pricePaise): array
    {
        return [
            'slug' => $check->slug,
            'name' => $check->name,
            'description' => $check->description,
            'icon' => $check->icon,
            'category' => $check->category ? ['slug' => $check->category->slug, 'name' => $check->category->name] : null,
            'price' => Money::toArray($pricePaise),
            'version' => $check->publishedVersion?->version,
        ];
    }

    public function detail(VerificationCheck $check, int $pricePaise): array
    {
        $v = $check->publishedVersion;
        $consent = $v->consent ?? [];

        return $this->summary($check, $pricePaise) + [
            'form' => ['fields' => (new FormSchema($v->form_schema))->publicFields()],
            'consent' => ! empty($consent['required']) ? ['required' => true, 'text' => $consent['text'] ?? '', 'version' => $consent['version'] ?? '1'] : null,
            'purpose_required' => (bool) ($consent['purpose_required'] ?? false),
            'action_label' => 'Run check for '.Money::format($pricePaise),
        ];
    }
}
