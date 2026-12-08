#!/usr/bin/env bash
# One-time installation of EagleEye on STUXNET, using the services already on the server
# (aaPanel Nginx, PHP 8.3, MySQL, Redis, Cloudflare Tunnel). Safe to re-run: every step checks
# what exists and asks before changing databases, Nginx or systemd.
#
#   sudo /www/wwwroot/eagleeye.wtf/repo/deploy/stuxnet/install.sh
#
# Before running it, follow steps 1-3 of deploy/stuxnet/README.md (service account, deploy key, clone).
. "$(dirname "$(readlink -f "$0")")/lib.sh"
require_root

step() { echo; printf '%s── %s ──%s\n' "$c_grn" "$*" "$c_off"; }

# ────────────────────────────────────────────────────────────────────────────
step "1/10 Checking the server"
require_data_mount
log "/data: $(findmnt -no SOURCE,FSTYPE,SIZE "$DATA_MOUNT" | tr -s ' ')"

if [ -x /usr/sbin/ssacli ]; then
    RAID="$(/usr/sbin/ssacli ctrl all show config 2>/dev/null || true)"
    if grep -qiE 'rebuild|recover|degraded|failed' <<<"$RAID"; then
        warn "The RAID array reports a rebuild or a problem:"
        grep -iE 'rebuild|recover|degraded|failed' <<<"$RAID" | sed 's/^/     /'
        warn "Installing is light (empty tables, small files), but you asked to avoid storage-heavy work during recovery."
        confirm "Continue anyway?" || die "Stopped. Run again when the rebuild has finished."
    else
        log "RAID: no rebuild or failure reported"
    fi
fi

[ -x "$PHP_BIN" ] || die "PHP 8.3 not found at $PHP_BIN. Install PHP 8.3 in aaPanel (App Store) or set PHP_BIN in /etc/eagleeye/deploy.conf."
[ -x "$PHP_FPM_BIN" ] || die "PHP-FPM not found at $PHP_FPM_BIN."
PHPV="$("$PHP_BIN" -r 'echo PHP_VERSION;')"
"$PHP_BIN" -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' || die "PHP $PHPV is too old; EagleEye needs 8.3+."
log "PHP $PHPV"

MODS="$("$PHP_BIN" -d disable_functions= -m | tr 'A-Z' 'a-z')"
MISSING=()
for ext in ctype curl dom fileinfo filter hash iconv json libxml mbstring openssl pcre pdo_mysql redis session tokenizer; do
    grep -qx "$ext" <<<"$MODS" || MISSING+=("$ext")
done
[ ${#MISSING[@]} -eq 0 ] || die "PHP 8.3 is missing: ${MISSING[*]}. In aaPanel: App Store -> PHP-8.3 -> Settings -> Install extensions. Then re-run."
grep -qx "zend opcache" <<<"$MODS" || warn "OPcache is not enabled for PHP 8.3 (recommended: aaPanel -> PHP-8.3 -> Install extensions -> opcache)."
grep -qx "pcntl" <<<"$MODS" || warn "pcntl is not installed: the queue worker cannot enforce its 90 s job timeout (recommended)."

for bin in git rsync curl gzip tar flock sudo; do command -v "$bin" >/dev/null || die "$bin is not installed."; done
command -v "$NPM_BIN" >/dev/null || die "npm not found. Node.js 20+ is needed to build the web app."
NODEV="$(node -v)"; NODEMAJ="${NODEV#v}"; NODEMAJ="${NODEMAJ%%.*}"
[ "$NODEMAJ" -ge 20 ] 2>/dev/null || die "Node $NODEV is too old; need 20+."
log "Node $NODEV, npm $("$NPM_BIN" -v)"

[ -x "$MYSQL_BIN" ] || MYSQL_BIN="$(command -v mysql || true)"
[ -x "$MYSQLDUMP_BIN" ] || MYSQLDUMP_BIN="$(command -v mysqldump || true)"
[ -n "$MYSQL_BIN" ] && [ -n "$MYSQLDUMP_BIN" ] || die "mysql/mysqldump client not found (expected under /www/server/mysql/bin)."
if [ -d "$MYSQL_DATADIR" ]; then
    if [ "$(df --output=source "$MYSQL_DATADIR" | tail -1)" = "$(df --output=source "$DATA_MOUNT" | tail -1)" ]; then
        log "MySQL data directory is on the HDD array"
    else
        die "MySQL's data directory ($MYSQL_DATADIR) is not on $DATA_MOUNT. Fix the bind mount before installing."
    fi
fi
if command -v redis-cli >/dev/null; then
    [ "$(redis-cli -h 127.0.0.1 -p 6379 ping 2>/dev/null)" = "PONG" ] && log "Redis answers" || warn "Redis did not answer PING without a password (fine if it has one; you'll enter it below)."
fi
id "$WEB_USER" >/dev/null 2>&1 || die "Web server user '$WEB_USER' not found (aaPanel's Nginx normally runs as www)."

# ────────────────────────────────────────────────────────────────────────────
step "2/10 Service account and folders"
if ! id "$APP_USER" >/dev/null 2>&1; then
    useradd --system --home-dir "$APP_ROOT" --no-create-home --shell /usr/sbin/nologin --user-group "$APP_USER"
    log "Created system user $APP_USER"
else
    log "User $APP_USER exists"
fi
install -d -o root -g root -m 0755 "$APP_ROOT" "$APP_ROOT/deploy" /etc/eagleeye
install -d -o "$APP_USER" -g "$APP_USER" -m 0751 "$RELEASES_DIR"
install -d -o "$APP_USER" -g "$APP_USER" -m 0750 "$SHARED_DIR" "$APP_ROOT/bin" "$APP_ROOT/.composer" "$APP_ROOT/.npm"
install -d -o root -g root -m 0755 /data/apps
install -d -o "$APP_USER" -g "$APP_USER" -m 0750 "$DATA_ROOT"
for d in "$UPLOADS_DIR" "$EXPORTS_DIR" "$TMP_DIR" "$FILES_DIR" "$STORAGE_DIR" "$STORAGE_DIR/app" "$STORAGE_DIR/app/private" "$STORAGE_DIR/app/public" \
         "$STORAGE_DIR/framework" "$STORAGE_DIR/framework/cache" "$STORAGE_DIR/framework/cache/data" "$STORAGE_DIR/framework/sessions" \
         "$STORAGE_DIR/framework/views" "$STORAGE_DIR/logs"; do
    install -d -o "$APP_USER" -g "$APP_USER" -m 0700 "$d"
done
install -d -o root -g root -m 0700 "$BACKUP_DIR"
log "Code: $APP_ROOT (SSD)   Data: $DATA_ROOT (HDD)"

# ────────────────────────────────────────────────────────────────────────────
step "3/10 Source code"
[ -d "$REPO_DIR/.git" ] || die "$REPO_DIR is not a clone of the repository. Follow README.md steps 2-3 first."
[ "$(stat -c %U "$REPO_DIR")" = "$APP_USER" ] || die "$REPO_DIR must be owned by $APP_USER (chown -R $APP_USER: $REPO_DIR)."
as_app git -C "$REPO_DIR" fetch --prune origin
log "Repository OK ($(as_app git -C "$REPO_DIR" remote get-url origin))"
rsync -a --delete "$REPO_DIR/deploy/stuxnet/" "$APP_ROOT/deploy/"
chown -R root:root "$APP_ROOT/deploy"; chmod 0755 "$APP_ROOT/deploy"/*.sh

# Always use our own current Composer: distro packages (e.g. /usr/bin/composer 2.0) are too old for Laravel 13.
if [ -z "$COMPOSER_BIN" ] && [ ! -f "$APP_ROOT/bin/composer.phar" ]; then
    log "Installing Composer for the app user (signature-checked)"
    EXPECTED="$(curl -fsSL https://composer.github.io/installer.sig)"
    curl -fsSL https://getcomposer.org/installer -o "$APP_ROOT/bin/composer-setup.php" || die "Could not download Composer from getcomposer.org."
    chown "$APP_USER:$APP_USER" "$APP_ROOT/bin/composer-setup.php"
    ACTUAL="$(sha384sum "$APP_ROOT/bin/composer-setup.php" | cut -d' ' -f1)"
    [ "$EXPECTED" = "$ACTUAL" ] || { rm -f "$APP_ROOT/bin/composer-setup.php"; die "Composer installer signature mismatch."; }
    as_app "$PHP_BIN" -d disable_functions= "$APP_ROOT/bin/composer-setup.php" --quiet --install-dir="$APP_ROOT/bin" --filename=composer.phar
    rm -f "$APP_ROOT/bin/composer-setup.php"
fi

# ────────────────────────────────────────────────────────────────────────────
step "4/10 Settings file ($ENV_FILE)"
if [ -f "$ENV_FILE" ]; then
    log "Exists; leaving it as it is."
else
    read -r -s -p "Redis password (leave empty if Redis has none): " REDIS_PASS </dev/tty; echo
    APP_KEY="base64:$(openssl rand -base64 32)"
    DB_PASS="$(openssl rand -hex 24)"
    ENV_TMP="$(mktemp -p "$SHARED_DIR")"
    cp "$KIT_DIR/env.production.example" "$ENV_TMP"
    sed -i \
        -e "s#^APP_KEY=.*#APP_KEY=$APP_KEY#" \
        -e "s#^DB_PASSWORD=.*#DB_PASSWORD=$DB_PASS#" \
        -e "s#^DB_DATABASE=.*#DB_DATABASE=$DB_NAME#" \
        -e "s#^DB_USERNAME=.*#DB_USERNAME=$DB_USER#" \
        -e "s#^REDIS_PASSWORD=.*#REDIS_PASSWORD=${REDIS_PASS:-null}#" \
        "$ENV_TMP"
    chown "$APP_USER:$APP_USER" "$ENV_TMP"; chmod 0600 "$ENV_TMP"
    mv "$ENV_TMP" "$ENV_FILE"
    log "Created with a new APP_KEY and database password."
    warn "Back up $ENV_FILE somewhere safe (password manager). APP_KEY decrypts provider keys and ID numbers."
fi
chown "$APP_USER:$APP_USER" "$ENV_FILE"; chmod 0600 "$ENV_FILE"
if grep -qE '^[^#]*<[^>]*>' "$ENV_FILE"; then
    warn "Fill in these values in $ENV_FILE: $(grep -E '^[^#]*<[^>]*>' "$ENV_FILE" | cut -d= -f1 | tr '\n' ' ')"
fi

# ────────────────────────────────────────────────────────────────────────────
step "5/10 Database"
DB_PASS="$(env_get DB_PASSWORD)"
CNF="$(mktemp)"; chmod 600 "$CNF"; trap 'rm -f "$CNF"' EXIT
printf '[client]\nuser=%s\npassword="%s"\nhost=127.0.0.1\nport=3306\n' "$DB_USER" "$DB_PASS" > "$CNF"
if "$MYSQL_BIN" --defaults-extra-file="$CNF" -e "SELECT 1" "$DB_NAME" >/dev/null 2>&1; then
    log "Database $DB_NAME is reachable as $DB_USER."
else
    echo "EagleEye needs its own database '$DB_NAME' and user '$DB_USER'@'localhost' with rights on that database only."
    echo "This uses the MySQL root password once (not stored). aaPanel shows it under Databases -> root password."
    if confirm "Create the database and user now?"; then
        read -r -s -p "MySQL root password: " ROOTPW </dev/tty; echo
        ROOTCNF="$(mktemp)"; chmod 600 "$ROOTCNF"
        printf '[client]\nuser=root\npassword="%s"\nhost=127.0.0.1\nport=3306\n' "$ROOTPW" > "$ROOTCNF"; unset ROOTPW
        "$MYSQL_BIN" --defaults-extra-file="$ROOTCNF" <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, CREATE TEMPORARY TABLES, LOCK TABLES
  ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost', '$DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
        rm -f "$ROOTCNF"
        "$MYSQL_BIN" --defaults-extra-file="$CNF" -e "SELECT 1" "$DB_NAME" >/dev/null || die "Created, but cannot connect as $DB_USER."
        log "Database and restricted user ready (no global privileges)."
    else
        die "Stopped: EagleEye cannot run without its database."
    fi
fi

# ────────────────────────────────────────────────────────────────────────────
step "6/10 PHP-FPM pool and systemd units"
install -m 0644 "$KIT_DIR/php-fpm/eagleeye-fpm.conf" /etc/eagleeye/php-fpm.conf
for u in "$KIT_DIR"/systemd/*; do install -m 0644 "$u" "/etc/systemd/system/$(basename "$u")"; done
systemctl daemon-reload
log "Installed /etc/eagleeye/php-fpm.conf and eagleeye-* units (not started yet)."

# ────────────────────────────────────────────────────────────────────────────
step "7/10 First release (build, migrate, cache)"
if [ -L "$CURRENT_LINK" ]; then
    log "A release is already live: $(basename "$(current_release)"). Use deploy.sh for updates."
else
    "$APP_ROOT/deploy/deploy.sh" --initial
    if confirm "Load the starting data (ID proof types and the check catalogue; no demo accounts in production)?"; then
        artisan db:seed --force --no-interaction
    fi
fi

# ────────────────────────────────────────────────────────────────────────────
step "8/10 Start services"
systemctl enable --now eagleeye-php-fpm.service
systemctl enable --now eagleeye-queue.service
systemctl enable --now eagleeye-scheduler.timer eagleeye-backup.timer eagleeye-health.timer
sleep 2
[ -S "$FPM_SOCKET" ] || die "PHP-FPM socket $FPM_SOCKET did not appear. See: journalctl -u eagleeye-php-fpm -n 50"
log "PHP-FPM, queue worker, scheduler, nightly backup and health timers are running and start on boot."

# ────────────────────────────────────────────────────────────────────────────
step "9/10 Nginx site ($APP_DOMAIN)"
NGINX_BIN="/www/server/nginx/sbin/nginx"; [ -x "$NGINX_BIN" ] || NGINX_BIN="$(command -v nginx)"
VHOST="/www/server/panel/vhost/nginx/$APP_DOMAIN.conf"
install -m 0644 "$KIT_DIR/nginx/$APP_DOMAIN.conf" "/etc/eagleeye/nginx-$APP_DOMAIN.conf"
if [ -f "$VHOST" ] && cmp -s "$VHOST" "$KIT_DIR/nginx/$APP_DOMAIN.conf"; then
    log "Nginx site is already up to date."
else
    if [ -f "$VHOST" ]; then
        warn "$VHOST exists (perhaps created in aaPanel). Differences:"
        diff -u "$VHOST" "$KIT_DIR/nginx/$APP_DOMAIN.conf" | head -40 || true
    fi
    if confirm "Write $VHOST and reload Nginx (graceful; other sites keep serving)?"; then
        BAK=""
        if [ -f "$VHOST" ]; then BAK="/etc/eagleeye/nginx-vhost-before-$(date +%Y%m%d-%H%M%S).conf"; cp "$VHOST" "$BAK"; fi
        install -m 0644 "$KIT_DIR/nginx/$APP_DOMAIN.conf" "$VHOST"
        if "$NGINX_BIN" -t; then
            "$NGINX_BIN" -s reload
            log "Nginx reloaded.${BAK:+ Previous file saved as $BAK}"
        else
            if [ -n "$BAK" ]; then cp "$BAK" "$VHOST"; else rm -f "$VHOST"; fi
            die "nginx -t failed. The EagleEye site file was put back as it was and Nginx was NOT reloaded."
        fi
    else
        warn "Skipped. Install it later from /etc/eagleeye/nginx-$APP_DOMAIN.conf."
    fi
fi

# ────────────────────────────────────────────────────────────────────────────
step "10/10 First staff account and checks"
ADMINS="$(ARTISAN_DIR="$CURRENT_LINK" artisan eagleeye:admin-count 2>/dev/null | tail -1 || true)"
if [ "$ADMINS" = "0" ]; then
    echo "Create the first super admin (two-factor sign-in is set up at first login)."
    read -r -p "Admin email: " AEMAIL </dev/tty
    read -r -p "Admin name: " ANAME </dev/tty
    (cd "$CURRENT_LINK" && sudo -u "$APP_USER" -H "$PHP_BIN" -d disable_functions= artisan eagleeye:create-admin "$AEMAIL" "$ANAME" super_admin </dev/tty)
elif [ -z "$ADMINS" ]; then
    warn "Could not count staff accounts. Create one with: cd $CURRENT_LINK && sudo -u $APP_USER $PHP_BIN artisan eagleeye:create-admin you@example.com 'Your Name' super_admin"
fi
log "Waiting a minute for the scheduler and queue worker to report in..."
sleep 65
"$APP_ROOT/deploy/health.sh" || warn "Some checks failed; see above."

cat <<EOF

${c_grn}Installed.${c_off} Next: add the public hostname in Cloudflare (README.md, step 6), then run
  sudo $APP_ROOT/deploy/health.sh --public
EOF
