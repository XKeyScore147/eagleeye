# EagleEye on STUXNET: production deployment

Deploys EagleEye at **https://app.eagleeye.wtf** on the STUXNET server, using the services already
running there (aaPanel Nginx, PHP 8.3, MySQL, Redis, Cloudflare Tunnel). Nothing is reinstalled, and
no other site is touched.

```
Visitor ──HTTPS──▶ Cloudflare ──tunnel "stuxnet"──▶ cloudflared ──▶ http://127.0.0.1:80
   aaPanel Nginx (server_name app.eagleeye.wtf) ──unix socket──▶ EagleEye PHP-FPM (user eagleeye)
   EagleEye ──▶ MySQL :3306, Redis :6379 (localhost only; data on /data)
   eagleeye-queue (worker) · eagleeye-scheduler.timer (every minute) · backup and health timers
```

| Contents | Purpose |
| --- | --- |
| `install.sh` | One-time setup. Re-runnable, and asks before every change that matters. |
| `deploy.sh` | Updates from GitHub with zero-downtime release switching and automatic rollback if the health check fails. |
| `rollback.sh` | Puts a previous release back live. |
| `restart.sh` | Graceful reload; `--config` after editing `.env`; `--hard` for a full restart. |
| `migrate.sh` | Runs pending migrations after a backup and a confirmation. |
| `backup.sh` / `restore.sh` | Database, uploads and settings. |
| `health.sh` | All checks. A timer runs it every 5 minutes and sends a WhatsApp alert when the state changes. |
| `config.sh` | Paths and names. Override per server in `/etc/eagleeye/deploy.conf`. |
| `env.production.example` | The production `.env` template. |
| `nginx/`, `php-fpm/`, `systemd/` | Service configuration that `install.sh` puts in place. |

---

## 1. What EagleEye needs (from the codebase)

| | |
| --- | --- |
| Backend | Laravel 13 (PHP **8.3+**), Inertia v3 server adapter. No other Composer packages beyond Tinker. |
| Frontend | React 19 + TypeScript + Tailwind v4, built with Vite into `public/build`. Installable PWA (`sw.js`, manifest). |
| Build | Composer 2. Node **20+** with npm (only at build time; `node_modules` is deleted after the build). |
| PHP extensions | ctype, curl, dom, fileinfo, filter, hash, iconv, json, libxml, mbstring, openssl, pcre, **pdo_mysql**, **redis** (phpredis), session, tokenizer. OPcache and pcntl are recommended. |
| Database | MySQL 8 (utf8mb4), 15 migrations. Production seed data is limited to ID proof types and the check catalogue. |
| Redis | Cache, sessions (encrypted), queue, rate limits, locks. |
| Background worker | `queue:work` on the `verifications` then `default` queues. Checks run here when `VERIFICATION_DISPATCH=queue`; the portal polls for the result. |
| Scheduled jobs | Every minute: `eagleeye:recover-stale` and the health heartbeats. Every 5 minutes: `eagleeye:reconcile-payments`. 02:30 daily: `eagleeye:purge-retention`. |
| Payments | Razorpay Orders + Checkout. Webhook at `POST /api/v1/webhooks/razorpay` (HMAC-SHA256 signature, replay-safe), plus reconciliation every 5 minutes. Optional Roxmint hosted UPI (`POST /api/webhooks/roxmint/collections`, timestamped HMAC-SHA256); a super admin picks the active gateway. Keys go in the env file or Admin → Settings → Payments (stored encrypted). |
| Other integrations | Check providers via Admin → API Builder (credentials encrypted, host allow-list, SSRF guard). Email via SMTP and SMS/WhatsApp via HTTP, configured in Admin → Notifications (secrets encrypted). |
| Authentication | Customers use session login (web guard) with OTP verification for email and mobile. Staff use a separate `admin` guard with mandatory TOTP two-factor and role permissions. No third-party auth service. |
| Persistent files | ID document uploads (private disk). Laravel `storage/` (logs, compiled views, maintenance flag). CSV exports stream directly and are not stored. |
| WebSockets | None. |

## 2. Where things live

| Path | Disk | Owner and mode | What |
| --- | --- | --- | --- |
| `/www/wwwroot/eagleeye.wtf/repo` | SSD | eagleeye | Git clone, used as the build source |
| `/www/wwwroot/eagleeye.wtf/releases/<time>-<sha>` | SSD | eagleeye 750 (`public/` 755) | Built releases; the last 5 are kept |
| `/www/wwwroot/eagleeye.wtf/current` | SSD | symlink | The live release (Nginx root is `current/public`) |
| `/www/wwwroot/eagleeye.wtf/shared/.env` | SSD | eagleeye **600** | Production settings and secrets |
| `/www/wwwroot/eagleeye.wtf/deploy` | SSD | root | This kit (refreshed on every deploy) |
| `/data/apps/eagleeye/uploads` | HDD | eagleeye 700 | ID documents (`PRIVATE_STORAGE_ROOT`) |
| `/data/apps/eagleeye/storage` | HDD | eagleeye 700 | Laravel storage: logs, framework cache |
| `/data/apps/eagleeye/exports` | HDD | eagleeye 700 | Exports, if any are written to disk later |
| `/data/apps/eagleeye/tmp` | HDD | eagleeye 700 | PHP upload and temp files |
| `/data/apps/eagleeye/backups` | HDD | root 700 | Nightly and pre-migration backups |
| `/data/apps/eagleeye/files` | HDD | eagleeye 700 | Deploy log, health state, other persistent files |
| MySQL database `eagleeye` | HDD | (via the `/data/mysql` bind mount) | |

The `eagleeye` account is a system user with no login shell. Nginx (`www`) can read only `public/`
and the PHP-FPM socket. Other sites' PHP (which also runs as `www`) cannot read EagleEye's code,
settings or uploads.

---

## 3. Deployment, step by step

Run everything as a sudo-capable admin over SSH (LAN or Tailscale).

> **RAID rebuild:** while Bay 8 is rebuilding, wait. The install itself is light (empty tables,
> about 300 MB of code), but you asked to avoid storage work during recovery. Check the array with
> `sudo ssacli ctrl all show config`. The installer also checks it and asks before continuing.
>
> **Pending database tuning:** nothing here restarts MySQL or Redis, so the pending buffer-pool and
> shared-buffers changes stay pending until you choose to restart them.

### Step 1: Read-only checks

```bash
mountpoint /data && findmnt /data
```

```bash
/www/server/php/83/bin/php -v && /www/server/php/83/bin/php -m | grep -iE 'redis|pdo_mysql|fileinfo|opcache|pcntl'
```

```bash
node -v && npm -v && git --version
```

```bash
df --output=source /www/server/data /data
```

The last command must show the same device twice, which proves the MySQL data really is on `/data`.

If `redis`, `fileinfo`, `opcache` or `pcntl` is missing: in **aaPanel → App Store → PHP-8.3 →
Settings → Install extensions**, install it. This only reloads aaPanel's PHP 8.3, not other PHP versions.

### Step 2: Service account and GitHub deploy key

```bash
sudo useradd --system --home-dir /www/wwwroot/eagleeye.wtf --no-create-home --shell /usr/sbin/nologin --user-group eagleeye
```

```bash
sudo install -d -m 0755 /www/wwwroot/eagleeye.wtf
```

```bash
sudo install -d -o eagleeye -g eagleeye -m 0700 /www/wwwroot/eagleeye.wtf/.ssh
```

```bash
sudo -u eagleeye ssh-keygen -t ed25519 -N '' -C 'eagleeye@stuxnet deploy' -f /www/wwwroot/eagleeye.wtf/.ssh/id_ed25519
```

```bash
sudo cat /www/wwwroot/eagleeye.wtf/.ssh/id_ed25519.pub
```

In GitHub, open the repository → **Settings → Deploy keys → Add deploy key**, paste the key and
leave **Allow write access** off. Then pin GitHub's host key:

```bash
sudo -u eagleeye sh -c 'ssh-keyscan -t ed25519 github.com > /www/wwwroot/eagleeye.wtf/.ssh/known_hosts'
```

```bash
ssh-keygen -lf /www/wwwroot/eagleeye.wtf/.ssh/known_hosts
```

The fingerprint must be `SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU` (GitHub's published
ed25519 key). If it isn't, stop.

### Step 3: Clone the repository

```bash
sudo install -d -o eagleeye -g eagleeye -m 0750 /www/wwwroot/eagleeye.wtf/repo
```

```bash
sudo -u eagleeye -H env HOME=/www/wwwroot/eagleeye.wtf git clone --branch claude/eagleeye-initial git@github.com:XKeyScore147/eagleeye.git /www/wwwroot/eagleeye.wtf/repo
```

### Step 4 (optional): Show the site in aaPanel

To see it in aaPanel's website list, use **Website → Add site**:
- **Domain:** `app.eagleeye.wtf`
- **Root:** `/www/wwwroot/eagleeye.wtf/current/public`
- **PHP:** *Static*
- **Database / FTP:** none

The installer then replaces that site's Nginx file with EagleEye's after showing you the differences.
Afterwards, avoid editing this site's settings in aaPanel: the panel may rewrite the file. A copy is
kept in `/etc/eagleeye/` to restore it.

### Step 5: Run the installer

```bash
sudo /www/wwwroot/eagleeye.wtf/repo/deploy/stuxnet/install.sh
```

It checks the server, then walks through these steps:

| Step | Asks you | Changes |
| --- | --- | --- |
| 1. Checks | Only if the RAID reports a rebuild | Nothing |
| 2. Folders | – | Creates the folders in the table above |
| 3. Code | – | Copies this kit to `/www/wwwroot/eagleeye.wtf/deploy`, installs Composer for the app user if needed |
| 4. Settings | Your **Redis password** (empty if none) | Writes `shared/.env` (600) with a new `APP_KEY` and database password |
| 5. Database | **Confirm**, then the **MySQL root password** (aaPanel → Databases), used once and not stored | Creates database `eagleeye` (utf8mb4) and user `eagleeye`@localhost with rights on that database only |
| 6. Services | – | Installs `/etc/eagleeye/php-fpm.conf` and the `eagleeye-*` systemd units |
| 7. First release | **Confirm migrations**, **confirm starting data** | Builds the release, creates the tables, loads ID types and the check catalogue |
| 8. Start | – | Starts and enables PHP-FPM, the worker, the scheduler, and the backup and health timers |
| 9. Nginx | **Confirm** after seeing the file | Writes `/www/server/panel/vhost/nginx/app.eagleeye.wtf.conf`, runs `nginx -t`, then a graceful reload. If the test fails, the file is put back and Nginx is not reloaded. |
| 10. Admin | Email, name, password (12+ characters) | Creates the first super admin. Two-factor sign-in is set up at first login. |

**Right after it finishes, back up `shared/.env`** (for example to your password manager). Its `APP_KEY`
decrypts stored provider keys, ID numbers and staff two-factor secrets. Without it, a database backup
is only partly usable.

### Step 6: Cloudflare Tunnel

`eagleeye.wtf` must be a zone in the same Cloudflare account as the `stuxnet` tunnel (its nameservers
pointing to Cloudflare). First find out how the tunnel is managed:

```bash
sudo cloudflared tunnel list; ls /etc/cloudflared/ 2>/dev/null; systemctl cat cloudflared | grep ExecStart
```

**A. Dashboard-managed tunnel** (ExecStart contains `--token`), which is the usual setup:

1. In Cloudflare, go to **Zero Trust → Networks → Tunnels → stuxnet → Public Hostname → Add a public hostname**.
2. Fill in:
   - **Subdomain:** `app`
   - **Domain:** `eagleeye.wtf`
   - **Path:** empty
   - **Service type:** `HTTP`
   - **URL:** `127.0.0.1:80`
3. Under **Additional application settings → HTTP Settings**, set **HTTP Host Header** to `app.eagleeye.wtf`.
4. Save. Cloudflare creates the DNS record, and no restart is needed.

**B. Locally-managed tunnel** (`/etc/cloudflared/config.yml` with `ingress:`):

1. Add this rule above the final catch-all line (keep the existing rules as they are):

   ```yaml
     - hostname: app.eagleeye.wtf
       service: http://127.0.0.1:80
       originRequest:
         httpHostHeader: app.eagleeye.wtf
   ```

2. Then run these:

   ```bash
   sudo cloudflared tunnel ingress validate
   ```

   ```bash
   sudo cloudflared tunnel route dns stuxnet app.eagleeye.wtf
   ```

   ```bash
   sudo systemctl restart cloudflared
   ```

   The restart drops every tunnelled site for a few seconds, so do it at a quiet time.

**Cloudflare settings for app.eagleeye.wtf** (zone `eagleeye.wtf`):

| Setting | Value | Why |
| --- | --- | --- |
| SSL/TLS → Edge Certificates → Always Use HTTPS | On | The app sets secure cookies and HSTS |
| Minimum TLS version | 1.2 | |
| Security → WAF → Custom rule | *Skip* all remaining custom rules, rate limiting and managed rules for `URI Path equals /api/v1/webhooks/razorpay` or `/api/webhooks/roxmint/collections`, method POST | The payment gateways' servers must reach the webhooks; the app verifies their signatures |
| Bot Fight Mode | Off (or Super Bot Fight Mode with "Verified bots" allowed) | Free-plan Bot Fight Mode can't be skipped per path and blocks webhooks |
| Speed → Rocket Loader | Off | Rewrites scripts; breaks the React app |
| Caching | Default | HTML is not cached by default; `/build/*` is cached by its own headers |

The origin port is never exposed. Cloudflare reaches Nginx only through the tunnel, and EagleEye
trusts `X-Forwarded-For` and `X-Forwarded-Proto` only from `127.0.0.1`. LAN clients can't fake HTTPS
or their IP.

```bash
sudo /www/wwwroot/eagleeye.wtf/deploy/health.sh --public
```

### Step 7: First sign-in and go-live settings

1. Open `https://app.eagleeye.wtf/admin`, sign in, and set up two-factor sign-in.
2. In **Admin → Notifications**, configure SMTP email and SMS/WhatsApp. Until then, customers
   receive no OTP codes. The dashboard warns about this.
3. In **Admin → API Builder**, add provider credentials and publish the checks.
   `VERIFICATION_ENVIRONMENT=production` must be set in `shared/.env` so checks use each provider's live credential.
4. In **Admin → Settings → Payments**, enter the live Razorpay keys and webhook secret, then switch
   the mode to **live**. In the Razorpay dashboard → Webhooks, add
   `https://app.eagleeye.wtf/api/v1/webhooks/razorpay` with the events `payment.captured`,
   `payment.failed`, `order.paid`, `refund.processed` and all `payment.dispute.*` events, and the same secret.
5. Make a ₹100 test recharge and check it is credited once (Admin → Payments).
6. Optional, **Roxmint hosted UPI** instead of Razorpay:
   - In `shared/.env` set `ROXMINT_MODE=live`, `ROXMINT_API_SECRET`, `ROXMINT_WEBHOOK_SECRET` and
     `ROXMINT_RETURN_URL=https://app.eagleeye.wtf/wallet/recharge/return`, then redeploy.
   - In the Roxmint dashboard set the collection webhook to `https://app.eagleeye.wtf/api/webhooks/roxmint/collections`
     (same webhook secret) and keep **same-amount auto-credit off**.
   - Cloudflare: the WAF skip rule above must also cover `/api/webhooks/roxmint/collections`.
   - In **Admin → Settings → Payments**, choose **Roxmint** under *Customers pay with*.
   - Before going live, open two recharges for the same amount, pay only the second, and check that the second one is credited.
7. Check the **Admin dashboard → Needs attention** list is empty apart from expected items.

---

## Marketing website (eagleeye.wtf)

The public website lives in `website/` in the repository (static HTML and CSS, no PHP or database).
It is served by Nginx from `/www/wwwroot/eagleeye.wtf/site` and links to `app.eagleeye.wtf` for
sign-in and sign-up. `www.eagleeye.wtf` redirects to `eagleeye.wtf`.

Publish or update it (the first run asks before writing the Nginx file):

```bash
sudo /www/wwwroot/eagleeye.wtf/deploy/site.sh
```

In Cloudflare: **Zero Trust → Networks → Tunnels → stuxnet → Public Hostname**, add two hostnames:

- Subdomain empty, domain `eagleeye.wtf`, service `HTTP` `127.0.0.1:80`, HTTP Host Header `eagleeye.wtf`.
- Subdomain `www`, domain `eagleeye.wtf`, service `HTTP` `127.0.0.1:80`, HTTP Host Header `www.eagleeye.wtf`.

If Cloudflare says a DNS record already exists, delete the old `eagleeye.wtf` or `www` record
in **DNS → Records** first (check what it pointed to before removing it).

Prices on the website are written in `website/index.html` (section `id="pricing"`). Update them
there when you change check prices in the admin panel.

---

## 4. Day-to-day operations

| Task | Command |
| --- | --- |
| Deploy the latest commit | `sudo /www/wwwroot/eagleeye.wtf/deploy/deploy.sh` |
| Deploy a specific commit or tag | `sudo /www/wwwroot/eagleeye.wtf/deploy/deploy.sh --ref <sha>` |
| Roll back to the previous release | `sudo /www/wwwroot/eagleeye.wtf/deploy/rollback.sh` |
| List releases | `sudo /www/wwwroot/eagleeye.wtf/deploy/rollback.sh --list` |
| Apply an `.env` change | `sudo -u eagleeye nano /www/wwwroot/eagleeye.wtf/shared/.env`, then `sudo /www/wwwroot/eagleeye.wtf/deploy/restart.sh --config` |
| Graceful restart | `sudo /www/wwwroot/eagleeye.wtf/deploy/restart.sh` |
| Migration status | `sudo /www/wwwroot/eagleeye.wtf/deploy/migrate.sh --status` |
| Backup now | `sudo /www/wwwroot/eagleeye.wtf/deploy/backup.sh` |
| List backups and restore | `sudo /www/wwwroot/eagleeye.wtf/deploy/restore.sh`, then `restore.sh <name> --db --uploads` |
| Health | `sudo /www/wwwroot/eagleeye.wtf/deploy/health.sh --public` |
| Maintenance page on and off | `cd /www/wwwroot/eagleeye.wtf/current && sudo -u eagleeye /www/server/php/83/bin/php artisan down` (`up` to end it) |
| New staff account | `cd /www/wwwroot/eagleeye.wtf/current && sudo -u eagleeye /www/server/php/83/bin/php artisan eagleeye:create-admin <email> "<name>" <role>` |

**How an update works:**
1. Fetches the commit and builds a new release next to the live one. Visitors notice nothing.
2. If there are pending migrations, shows them, takes a database backup, and asks before running them.
3. Caches config and routes, then switches the `current` symlink atomically.
4. Reloads only EagleEye's PHP-FPM, gracefully, and recycles the worker after its current job.
5. Checks `/up` through Nginx. If that fails, it switches straight back and sends an alert.

Other sites and aaPanel's PHP are never restarted.

**Migrations and rollback:** migrations are not undone automatically. Write migrations so the previous
release still works with the new schema (add columns or tables; remove them in a later release).
`rollback.sh` lists any migrations the target release doesn't know and prints the exact
`migrate:rollback` command if you really need it.

**Logs:**

| What | Where |
| --- | --- |
| App | `/data/apps/eagleeye/storage/logs/laravel-YYYY-MM-DD.log` (kept 30 days, level warning) |
| PHP | `/data/apps/eagleeye/storage/logs/php-error.log`, `php-fpm.log`, `php-fpm-slow.log` (requests over 10 s) |
| Nginx | `/www/wwwlogs/app.eagleeye.wtf.log`, `.error.log` |
| Services | `journalctl -u eagleeye-queue -u eagleeye-php-fpm -u eagleeye-scheduler --since today` |
| Deploys | `/data/apps/eagleeye/files/deploys.log` |

**Backups:**
- **Schedule:** nightly at 03:15 (low I/O priority), kept 14 days. Also taken before every migration and every restore.
- **Contents:** gzipped `mysqldump --single-transaction`, `uploads.tar.gz`, `env.backup` (with APP_KEY) and SHA-256 checksums.
- **Off-site copy:** they share the RAID array with the live data, so copy `/data/apps/eagleeye/backups` off the server regularly (for example `rclone` to encrypted cloud storage). RAID is not a backup.

**Alerts:** the health timer calls `/opt/stuxnet-monitor/send-whatsapp.sh "<message>"` when EagleEye
goes from healthy to failing, and again when it recovers. If your script expects different arguments,
set `ALERT_CMD` in `/etc/eagleeye/deploy.conf` to a small wrapper.

---

## 5. Security: what is in place

| Requirement | How EagleEye meets it |
| --- | --- |
| Secure environment variables | `shared/.env` is mode 600, owned by `eagleeye`, outside the web root, and never in git. Config is cached at deploy, so `.env` isn't read per request. |
| Authentication and authorization | Customer and staff guards are separate. Staff two-factor sign-in is chosen by a super admin (off, email code, WhatsApp code or authenticator app; `ADMIN_2FA_DEFAULT` until first changed), and every admin route checks a role permission. Customers can only reach their own runs, wallet, recharges and documents (`OwnershipTest`). |
| Rate limiting | Per IP or user: sign-in 10/min, OTP 12/min plus a 60 s resend cooldown and 5/hour, check runs 30/min, API 120/min, admin sign-in 5/min. The real client IP comes from the tunnel. |
| Input validation | Server-side validation on every endpoint. Check inputs are validated against each check's published schema. Uploads are limited by type and size (5 MB). |
| Audit logging | Staff and customer actions go to `audit_events` (Admin → Audit Logs). Viewing an ID document is itself audited. |
| Sessions | Stored in Redis and encrypted. `Secure` and `HttpOnly` cookies, SameSite=Lax, 120-minute lifetime. "Sign out everywhere", password changes and resets end other sessions. |
| Payment webhooks | HMAC-SHA256 checked against the raw body with a constant-time comparison. Events are idempotent by event ID, and amounts are checked against the order. Checkout confirmations are signature-checked too. |
| Database permissions | `eagleeye`@localhost only, rights on database `eagleeye` only (no FILE, PROCESS, SUPER or GRANT). MySQL listens on localhost only. |
| Encryption of sensitive data | Encrypted with APP_KEY (AES-256): provider credentials, Razorpay and SMTP/WhatsApp secrets, ID numbers, staff MFA secrets, check inputs, sessions. OTPs are stored as HMACs. |
| Provider API keys | Used only server-side by the worker. Never sent to the browser: the portal receives only the published form schema. Admin pages show whether a secret is set, never its value. Outbound calls go only to approved hosts, with private and loopback IPs blocked. |
| Retention and deletion | Results are purged after 90 days and request inputs after the retention period. ID documents are deleted 365 days after the decision (`eagleeye:purge-retention`, 02:30 daily). Customers can delete their account in the portal; it is closed, contacts are retained for records, and any balance is flagged for refund. |
| Identity data in logs | Outside local development, notification logs mask emails, phone numbers, OTP codes and PAN/Aadhaar-style numbers. Provider diagnostics log only the response shape, not values. Passwords, codes and ID numbers are excluded from error flashes. |
| Exposure | Nothing listens publicly. PHP-FPM is a unix socket, and Nginx is reached only through the tunnel. Only `index.php` executes; dotfiles return 404. |

---

## 6. Production verification checklist

Run through this after the first install and after any big change.

**Server**
- [ ] `findmnt /data` shows the RAID volume (XFS); `ssacli` shows no rebuild in progress.
- [ ] `df --output=source /www/server/data /data` shows the same device.
- [ ] `sudo ls -la /www/wwwroot/eagleeye.wtf/shared/.env` shows `-rw------- eagleeye eagleeye`.
- [ ] `sudo -u www cat /www/wwwroot/eagleeye.wtf/shared/.env` is **denied**.
- [ ] `sudo -u www ls /data/apps/eagleeye/uploads` is **denied**.

**Services**
- [ ] `systemctl status eagleeye-php-fpm eagleeye-queue` shows both active (running).
- [ ] `systemctl list-timers 'eagleeye-*'` shows the scheduler, backup and health timers.
- [ ] `sudo /www/wwwroot/eagleeye.wtf/deploy/health.sh --public` reports all OK.
- [ ] After `sudo reboot` at a planned time: everything above comes back by itself.

**Exposure**
- [ ] `ss -ltnp | grep -E ':3306|:6379'` shows only `127.0.0.1` or `::1`.
- [ ] No new UFW rule or router port forward was added.
- [ ] From another network, `curl -I http://<public IP>/` does **not** show EagleEye.
- [ ] `curl -sI https://app.eagleeye.wtf/.env` returns 404.
- [ ] `curl -sI https://app.eagleeye.wtf/up` returns 200.

**Application**
- [ ] `https://app.eagleeye.wtf` loads with a valid certificate. DevTools → Application shows the service worker active and the manifest valid.
- [ ] `curl -sI https://app.eagleeye.wtf/login` shows these headers:
  - `strict-transport-security`, `x-frame-options: DENY`, `x-content-type-options: nosniff`
  - `set-cookie` with `secure; httponly; samesite=lax`
- [ ] The links in the page source are `https://app.eagleeye.wtf/...` (proves the forwarded protocol is handled).
- [ ] In Admin → Audit Logs, a sign-in shows your real public IP, not 127.0.0.1.
- [ ] Staff sign-in asks for two-factor setup on first login.
- [ ] Customer sign-up sends real email and SMS codes (Admin → Notifications configured). `OTP_FIXED_CODE` is empty.
- [ ] A check run completes through the queue: `journalctl -u eagleeye-queue -f` shows the job.
- [ ] The Razorpay test webhook from the Razorpay dashboard is accepted (Admin → Payments → Events). A wrong secret is rejected.
- [ ] A ₹100 recharge is credited exactly once.
- [ ] `sudo /www/wwwroot/eagleeye.wtf/deploy/backup.sh` succeeds. A test restore of `--db` into a copy works, or at least `restore.sh` lists the backup and its checksums pass.
- [ ] `sudo /www/wwwroot/eagleeye.wtf/deploy/deploy.sh` (same commit) completes and the site stays up throughout.
- [ ] `rollback.sh --list` shows the releases.
- [ ] A WhatsApp alert arrives when you `systemctl stop eagleeye-queue` for 6 minutes. Start it again afterwards.

**Still open on STUXNET (outside EagleEye)**
- No UPS. A power cut during a write can damage data even on RAID; prioritise a UPS and off-site backups.
- Pending MySQL, PostgreSQL and ClickHouse memory tuning. Apply it at a planned restart, then re-run `health.sh`.
