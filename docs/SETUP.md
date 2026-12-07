# EagleEye: local and staging setup

```
backend/   Laravel 13 API, customer web portal and super admin panel (Inertia + React + TypeScript)
mobile/    Flutter app (iPhone and Android)
docs/      openapi.yaml (API v1), this guide
```

## Requirements

| | Local | Staging / production |
| --- | --- | --- |
| PHP | 8.3+ with `pdo_mysql`, `redis` (phpredis), `mbstring`, `openssl`, `curl`, `fileinfo`, `bcmath` | same |
| Composer | 2.x | 2.x |
| Node.js | 20+ (to build the web assets) | build step only |
| MySQL | 8.0+ (or SQLite for a quick start) | 8.0+ |
| Redis | 6+ (or the database driver for a quick start) | 6+ |
| Flutter | 3.50+ for `mobile/` | CI only |

---

## Local setup

```bash
cd backend
composer install
npm ci
cp .env.example .env
php artisan key:generate
```

Choose a database in `.env`:

- **MySQL + Redis** (matches production): create database `eagleeye` and user `eagleeye`, then fill in `DB_*`.
- **Quick start**: set `DB_CONNECTION=sqlite`, `CACHE_STORE=database`, `SESSION_DRIVER=database` and `QUEUE_CONNECTION=database`, then run `touch database/database.sqlite`.

Then:

```bash
php artisan migrate --seed
npm run build            # or `npm run dev` for hot reload
php artisan serve        # http://localhost:8000
```

The local defaults in `.env.example` need no outside services:

| Setting | Local value | Effect |
| --- | --- | --- |
| `VERIFICATION_ENVIRONMENT` | `mock` | Checks use built-in fixtures; no provider is called |
| `VERIFICATION_DISPATCH` | `sync` | Checks finish within the request, so no worker is needed |
| `RAZORPAY_MODE` | `fake` | The Wallet page shows a payment simulator instead of Razorpay Checkout |
| `SMS_DRIVER` / `EMAIL_DRIVER` | `log` | Messages go to `storage/logs/laravel.log` |
| `OTP_FIXED_CODE` | `123456` | Every OTP is `123456` (only when `APP_ENV` is `local` or `testing`) |
| `ADMIN_MFA_REQUIRED` | `true` | Staff enrol an authenticator app at first sign-in. Set `false` only on a throwaway database. |

To try the production-style queue locally, set `VERIFICATION_DISPATCH=queue` and run the worker and the scheduler in two more terminals:

```bash
php artisan queue:work --queue=verifications,default --tries=1
php artisan schedule:work
```

### Seeded accounts (local and staging only; never created when `APP_ENV=production`)

| Who | Sign in at | Email | Password |
| --- | --- | --- | --- |
| Super Admin | `/admin/login` | `super@eagleeye.local` | `EagleEye-Staff-2026` |
| Account Reviewer | `/admin/login` | `reviewer@eagleeye.local` | `EagleEye-Staff-2026` |
| Billing Admin | `/admin/login` | `billing@eagleeye.local` | `EagleEye-Staff-2026` |
| API Manager | `/admin/login` | `api@eagleeye.local` | `EagleEye-Staff-2026` |
| Approved demo user (₹500 promotional credit) | `/login` or the app | `demo@eagleeye.local` / `+919876543210` | `EagleEye-Demo-2026` |
| Pending approval user | `/login` | `pending@eagleeye.local` | `EagleEye-Demo-2026` |
| Incomplete signup | `/login` | `incomplete@eagleeye.local` | `EagleEye-Demo-2026` |

Change or delete these on any shared environment. Create real staff with:

```bash
php artisan eagleeye:create-admin someone@company.com "Full Name" account_reviewer   # prompts for a password
```

Roles: `super_admin`, `account_reviewer`, `api_manager`, `billing_admin`.

### Mock fixtures (PAN, DIN and RC checks)

With `VERIFICATION_ENVIRONMENT=mock`, the input value picks the outcome:

| Input contains | Example (PAN / DIN / RC) | Provider response | Outcome | Charged |
| --- | --- | --- | --- | --- |
| anything else | `ABCDE1234F` / `01234567` / `MH12AB1234` | HTTP 200, `status: success`, `result: FOUND` | **Found** | yes |
| `NOMAT` or `00000000` | `NOMAT1234F` / `00000000` / `NOMAT1234` | HTTP 200, `result: NOT_FOUND` | **Not found** | yes |
| `ERROR` or `99999200` | `ERROR1234F` / `99999200` | HTTP 200, `status: error` | Failed (`provider_error`) | no |
| `FAILS` or `99999500` | `FAILS1234F` / `99999500` | HTTP 500 | Failed (`http_500`) | no |
| `TIMEO` or `99999408` | `TIMEO1234F` / `99999408` | no response (timeout) | Failed (`timeout`) | no |
| `BADJS` or `99999999` | `BADJS1234F` / `99999999` | HTTP 200, HTML body | Failed (`malformed_response`) | no |

The admin API Builder test panel uses the same fixtures when its environment is set to **Mock fixtures**.

### Tests

```bash
cd backend
php artisan test              # PHPUnit: billing, idempotency, webhooks, approvals, ownership, builder, SSRF guard
npx tsc --noEmit              # web portal and admin types

cd ../mobile
flutter analyze
flutter test                  # widget flow test
# Contract test against a running, freshly seeded backend:
flutter test test/api_contract_test.dart --dart-define=CONTRACT_API=http://localhost:8000/api/v1
```

### Mobile app against the local backend

```bash
cd mobile
flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/v1    # Android emulator
flutter run --dart-define=API_BASE_URL=http://localhost:8000/api/v1   # iOS simulator
```

For a physical phone, run `php artisan serve --host=0.0.0.0` and use your computer's LAN IP. Android allows plain HTTP in debug builds only.

---

## Staging

Staging should match production. Use separate credentials everywhere: Razorpay **test** keys, provider **test** credentials, and a separate database and Redis.

### 1. Environment

Start from `.env.example` and change at least:

```dotenv
APP_ENV=staging
APP_DEBUG=false
APP_URL=https://staging.example.com
SESSION_SECURE_COOKIE=true
SANCTUM_STATEFUL_DOMAINS=staging.example.com

DB_CONNECTION=mysql            # plus DB_HOST / DB_DATABASE / DB_USERNAME / DB_PASSWORD
CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis

VERIFICATION_DISPATCH=queue
VERIFICATION_ENVIRONMENT=test  # "mock" is fine until provider credentials are added
OTP_FIXED_CODE=                # must be empty outside local

ID_DOCUMENT_DISK=s3            # private bucket, no public ACL; plus AWS_* (or keep "private" on a persistent volume)

RAZORPAY_MODE=live             # with rzp_test_ keys on staging
RAZORPAY_KEY_ID=rzp_test_...
RAZORPAY_KEY_SECRET=...
RAZORPAY_WEBHOOK_SECRET=...

SMS_DRIVER=http                # plus SMS_HTTP_* for your DLT-registered gateway
EMAIL_DRIVER=mail              # plus MAIL_* (SMTP, SES, Postmark…)
ADMIN_MFA_REQUIRED=true
```

Keep secrets in your platform's secret store, not in files in the repository.

### 2. Deploy

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan db:seed --force                        # ID types, check catalog; staff and demo accounts outside production
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

`db:seed` is also safe in production: when `APP_ENV=production` it creates only the ID types and the check catalog, and skips staff and demo accounts.

### 3. Processes

| Process | Command | Notes |
| --- | --- | --- |
| Web | PHP-FPM + nginx serving `backend/public` | HTTPS only. Allow uploads up to 6 MB (`client_max_body_size 6m`). |
| Verification worker | `php artisan queue:work redis --queue=verifications,default --tries=1 --timeout=90` | Keep `--tries=1`: an ambiguous provider call must never be retried automatically. Run at least two, under systemd or Supervisor. |
| Scheduler | `* * * * * php artisan schedule:run` | `eagleeye:recover-stale` every minute; `eagleeye:reconcile-payments` every 5 minutes; `eagleeye:purge-retention` daily at 02:30 |

`eagleeye:recover-stale` re-queues checks still pending after 5 minutes. Checks stuck in processing for more than 10 minutes (the worker died mid-call) are marked failed, the hold is released with no charge, and a billing review item is opened so staff can confirm with the provider.

### 4. Razorpay

1. In the Razorpay dashboard (test mode on staging), add a webhook to `https://staging.example.com/api/v1/webhooks/razorpay`.
2. Subscribe to: `payment.captured`, `payment.failed`, `order.paid`, `refund.created`, `refund.processed`, `payment.dispute.created`, `payment.dispute.won`, `payment.dispute.lost`, `payment.dispute.closed`. Other events are recorded and ignored.
3. Put the webhook secret in `RAZORPAY_WEBHOOK_SECRET`.

A payment credits the wallet exactly once, from whichever arrives first: the checkout confirmation (signature check plus a captured payment check) or a signed webhook. Duplicate events are recorded and ignored. **Payments → Reconcile now** in the admin panel (also run every 5 minutes) fetches unpaid orders from Razorpay.

### 5. Providers

1. Admin → **Credentials**: add the provider's test credential and its exact approved hostnames.
2. Admin → **API Builder**: create a check and paste the provider's cURL (the customer form is built from it). Run a **Test call**, then in **Choose what to show** tick the values customers see, turn lists into tables, and set Found / Not found rules from the response. Publish.
   Large responses such as credit bureau reports are supported up to `PROVIDER_MAX_RESPONSE_BYTES` (5 MB) and `PROVIDER_MAX_TIMEOUT_SECONDS` (60 s).
3. Set `VERIFICATION_ENVIRONMENT=test`, or `production` with production credentials on live.

Outbound calls go only to HTTPS hosts listed on the credential (plus the optional `PROVIDER_APPROVED_HOSTS`), and only when DNS resolves to a public IP address. The connection is pinned to the checked address, redirects are checked hop by hop, and response size is capped.

### 6. Smoke test after deploy

- `GET /up` returns 200.
- Sign in to `/admin` as the super admin and complete MFA enrolment.
- Approve a fresh signup from **Approvals**.
- Make a ₹100 recharge with a Razorpay test card. The wallet is credited once, and the webhook appears as processed under **Payments → Webhook events**.
- Run each check once with a Found input and once with a failure input. Confirm that only the completed one is charged.

## Before going live

- Replace the placeholder logo files `backend/public/brand/eagleeye-icon.svg` and `eagleeye-wordmark.svg`, the mobile `BrandMark`, and the launcher icons with the official assets.
- Have the Terms and Privacy pages (`/legal/terms`, `/legal/privacy`) reviewed. Bump `EAGLEEYE_TERMS_VERSION` / `EAGLEEYE_PRIVACY_VERSION` to make users re-accept.
- Register SMS templates with your DLT provider and copy their exact wording into Admin → **Notifications**.
- Back up MySQL and the private document storage. ID documents are kept for `ID_DOCUMENT_RETENTION_DAYS`, and result details for `VERIFICATION_RESULT_RETENTION_DAYS`.

## Installable app (PWA)

The customer portal is also the mobile app: customers open your site and install it to the home screen.

- **HTTPS is required** for installing on Android and for the offline page (service worker). On a plain `http://` LAN address the portal still works, and iPhone "Add to Home Screen" still works, but Android shows no Install button.
- **iPhone:** Safari → Share → Add to Home Screen. The portal shows this guide itself (banner on each page, and under Profile & security).
- **Android / desktop Chrome:** an Install button appears in the portal banner.
- Files: `public/manifest.webmanifest`, `public/sw.js`, `public/offline.html`, icons and iPhone launch screens in `public/pwa/`.
- Serve `sw.js` with `Cache-Control: no-cache` so updates reach phones promptly. After changing `sw.js`, bump `VERSION` inside it.
- The service worker caches only public build files and icons. Pages and API responses (account data) are never cached on the device.
- An installed app on iPhone keeps its own sign-in, separate from Safari: customers sign in once inside the app.

### Testing on a phone from your Mac

`php artisan serve` answers one request at a time, which feels slow on a phone. Start it with a few workers instead:

```bash
PHP_CLI_SERVER_WORKERS=4 php artisan serve --host=0.0.0.0 --port=8000
```

Run `npm run build` (not `npm run dev`) when testing on a phone: the dev server sends hundreds of small unbundled files. On the real server, use Nginx or Apache with PHP-FPM; it serves the built files directly and much faster.
