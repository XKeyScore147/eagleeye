# EagleEye

A prepaid OSINT checking platform. Approved customers run checks (PAN, DIN, RC and any check the team publishes) from the Flutter app or the web portal. Each check is paid from a rupee wallet and charged only for a completed result.

| Part | Path | Stack |
| --- | --- | --- |
| Backend API (`/api/v1`) | `backend/` | Laravel 13, MySQL, Redis queues and rate limits, private document storage |
| Customer web portal (`/`) | `backend/resources/js/Pages/Portal` | Inertia + React + TypeScript + Tailwind |
| Super admin panel (`/admin`) | `backend/resources/js/Pages/Admin` | same stack, separate staff guard with mandatory MFA |
| Mobile app | `mobile/` | Flutter (iPhone and Android) |
| API reference | `docs/openapi.yaml` | OpenAPI 3.1, covering all 37 routes |
| Setup | `docs/SETUP.md` | local, staging, processes, Razorpay, providers, seeded accounts, mock fixtures |

## Quick start

```bash
cd backend
composer install && npm ci
cp .env.example .env && php artisan key:generate
# quick start without MySQL/Redis: set DB_CONNECTION=sqlite, CACHE_STORE=database,
# SESSION_DRIVER=database, QUEUE_CONNECTION=database, then: touch database/database.sqlite
php artisan migrate --seed
npm run build
php artisan serve
```

- Portal: http://localhost:8000 (`demo@eagleeye.local` / `EagleEye-Demo-2026`, ₹500 starting credit)
- Admin: http://localhost:8000/admin (`super@eagleeye.local` / `EagleEye-Staff-2026`; enrol an authenticator app at first sign-in)
- Every OTP locally is `123456`.

All seeded accounts and the mock fixture inputs are listed in [docs/SETUP.md](docs/SETUP.md).

## How billing works

1. **Reserve.** Starting a check holds its price. Available balance = posted balance − active holds. A conditional update under a row lock makes overspending impossible, even with parallel submissions.
2. **Call once.** The provider is called once. Ambiguous calls are never retried automatically.
3. **Settle or release.**
   - HTTP 200 with a valid completed result (**Found** or **Not found**): one charge, under a unique settlement reference.
   - HTTP 200 with a provider error, a malformed or unrecognised 200, any non-200, or a timeout: the hold is released with no charge.
4. **Idempotency.** Every submission carries an `Idempotency-Key`. Replays return the original run, and clients poll by reference.

The ledger is append-only, in integer paise. Recharges, manual top-ups, reversals, refunds and disputes are all ledger entries linked to their source.

## Acceptance criteria → where each is verified

| # | Criterion | Automated checks |
| --- | --- | --- |
| 1 | Signup with separate email and SMS OTPs reaches manual approval | `RegistrationApprovalTest::test_full_signup_reaches_the_manual_approval_queue`, `…otp_limits_cooldown_attempts_and_expiry`, `…changing_a_destination_invalidates_its_verification`, `…reviewer_actions_and_more_information_loop` |
| 2 | Access matches account status | `RegistrationApprovalTest::test_approved_users_only_see_checks_enabled_for_them`, `…suspended_users_keep_history_but_cannot_run_or_recharge` |
| 3 | Razorpay webhooks are verified and credit once | `PaymentsWalletTest::test_replayed_webhook_credits_the_wallet_once`, `…webhook_signature_is_required`, `…checkout_confirmation_credits_once`, `…reconciliation_catches_missed_events`, `…refund_and_dispute_link_to_the_recharge_and_post_once` |
| 4 | Billing outcomes (match, no-match, 200 error, non-200, timeout) | `VerificationBillingTest::test_valid_200_match_charges_once`, `…valid_200_no_match_charges_once`, `…failures_release_the_hold_without_a_debit` |
| 5 | No overspend, no double charge | `VerificationBillingTest::test_two_submissions_cannot_overspend`, `…retrying_the_same_submission_does_not_charge_again`, `…settlement_is_idempotent_even_if_finalize_runs_twice`, `…stale_processing_requests_are_released_not_retried` |
| 6 | A check published from cURL appears in the app | `ApiBuilderTest::test_admin_publishes_a_check_from_curl_and_users_can_run_it`, `…publishing_blocks_unknown_hosts_and_missing_secrets` |
| 7 | Users see only their own data | `OwnershipTest` (runs, wallet, recharges, documents) |
| 8 | Consistent cyber theme | Shared design tokens: `backend/resources/css/app.css` (web) and `mobile/lib/theme.dart` (app). Status colours always appear with an icon and a label. |

```bash
cd backend && php artisan test     # 52 tests
cd mobile && flutter analyze && flutter test
```

## Security notes

- Provider secrets are encrypted and write-only in the admin panel. Imported cURL secrets are replaced with placeholders, and the raw command is never stored.
- Outbound provider calls: HTTPS only, approved hosts only, public IPs only (pinned per connection), redirects checked hop by hop, and responses size-capped.
- ID documents are on a private disk. Admin views are streamed through an authorised route and audited.
- Admins: role-based permissions (Super Admin, Account Reviewer, API Manager, Billing Admin), TOTP MFA, and an append-only audit log.
- Rate limits cover sign-in, OTP, check runs and the general API.

## Placeholders to replace before launch

- Logo files: `backend/public/brand/*.svg` and the mobile `BrandMark`. These are placeholders, not the official assets.
- Legal copy at `/legal/terms` and `/legal/privacy`.
- Real provider credentials, Razorpay live keys and DLT-registered SMS templates.
