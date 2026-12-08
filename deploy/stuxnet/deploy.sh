#!/usr/bin/env bash
# Deploy (or update) EagleEye from the Git repository into a new release, then switch to it atomically.
#
#   sudo /www/wwwroot/eagleeye.wtf/deploy/deploy.sh            # latest commit of REPO_BRANCH
#   sudo /www/wwwroot/eagleeye.wtf/deploy/deploy.sh --ref <sha|branch|tag>
#   add --yes to answer yes to the migration prompt (for scripted runs)
#
# Other sites are not touched: only EagleEye's own PHP-FPM is reloaded (gracefully) and only
# Nginx's EagleEye site is involved. If the new release fails its health check after the switch,
# the previous release is put back automatically.
. "$(dirname "$(readlink -f "$0")")/lib.sh"
require_root
require_data_mount

REF="$REPO_BRANCH"; INITIAL=0
while [ $# -gt 0 ]; do
    case "$1" in
        --ref) REF="$2"; shift ;;
        --initial) INITIAL=1 ;;
        --yes) ;;
        *) die "Unknown option $1" ;;
    esac
    shift
done

exec 9>/run/lock/eagleeye-deploy.lock
flock -n 9 || die "Another EagleEye deploy is running."

[ -f "$ENV_FILE" ] || die "$ENV_FILE is missing. Run install.sh first."
[ -d "$REPO_DIR/.git" ] || die "$REPO_DIR is not a git checkout. Run install.sh first."

log "Fetching $REF from the repository"
as_app git -C "$REPO_DIR" fetch --prune --tags origin
SHA="$(as_app git -C "$REPO_DIR" rev-parse --verify "origin/$REF^{commit}" 2>/dev/null || as_app git -C "$REPO_DIR" rev-parse --verify "$REF^{commit}")" \
    || die "Cannot find $REF."
SHORT="${SHA:0:8}"
PREV="$(current_release)"
PREV_SHA="$( [ -n "$PREV" ] && cat "$PREV/.release-sha" 2>/dev/null || true)"

if [ -n "$PREV_SHA" ]; then
    [ "$PREV_SHA" = "$SHA" ] && warn "Commit $SHORT is already live; building it again."
    echo "${c_dim}Changes since the live release:${c_off}"
    as_app git -C "$REPO_DIR" log --oneline --no-decorate "$PREV_SHA..$SHA" 2>/dev/null | head -30 || true
fi

# Refresh the deploy kit itself from the commit being deployed (atomic renames; safe while running).
log "Updating deploy scripts from $SHORT"
KIT_TMP="$(mktemp -d)"
as_app git -C "$REPO_DIR" archive "$SHA" deploy/stuxnet | tar -x -C "$KIT_TMP"
rsync -a --delete "$KIT_TMP/deploy/stuxnet/" "$APP_ROOT/deploy/"
chown -R root:root "$APP_ROOT/deploy"; chmod 0755 "$APP_ROOT/deploy"/*.sh
rm -rf "$KIT_TMP"

RELEASE="$RELEASES_DIR/$(date +%Y%m%d-%H%M%S)-$SHORT"
log "Building release $(basename "$RELEASE")"
install -d -o "$APP_USER" -g "$APP_USER" -m 0751 "$RELEASE"
as_app bash -c "git -C '$REPO_DIR' archive '$SHA' backend | tar -x --strip-components=1 -C '$RELEASE'"
echo "$SHA" > "$RELEASE/.release-sha"

SWITCHED=0
on_exit() { [ "$SWITCHED" = 0 ] && [ -d "$RELEASE" ] && { warn "Not deployed; removing unfinished release $(basename "$RELEASE")."; rm -rf "$RELEASE"; }; true; }
trap on_exit EXIT

# Shared, persistent pieces: settings on the SSD (protected), storage on the HDD array.
rm -rf "$RELEASE/storage"
ln -s "$STORAGE_DIR" "$RELEASE/storage"
ln -s "$ENV_FILE" "$RELEASE/.env"
chown -h "$APP_USER:$APP_USER" "$RELEASE/storage" "$RELEASE/.env" "$RELEASE/.release-sha"

log "Installing PHP dependencies (no dev packages)"
(cd "$RELEASE" && composer_cmd install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress)

log "Building the web app (Vite)"
(cd "$RELEASE" && as_app "$NPM_BIN" ci --no-audit --no-fund --loglevel=error && as_app "$NPM_BIN" run build --silent)
rm -rf "$RELEASE/node_modules"

# Permissions: code readable by the app user only; public/ readable by Nginx (user www).
chown -R "$APP_USER:$APP_USER" "$RELEASE"
find "$RELEASE" -path "$RELEASE/storage" -prune -o -type d -exec chmod 0750 {} +
find "$RELEASE" -path "$RELEASE/storage" -prune -o -type f -exec chmod 0640 {} +
chmod 0751 "$RELEASE"
find "$RELEASE/public" -type d -exec chmod 0755 {} +
find "$RELEASE/public" -type f -exec chmod 0644 {} +
chmod 0750 "$RELEASE/artisan"

export ARTISAN_DIR="$RELEASE"
artisan list >/dev/null || die "The new release does not boot (artisan list failed)."

# Database migrations: run before the switch, after a backup, and only with confirmation.
if STATUS="$(artisan migrate:status --pending --no-ansi 2>&1)"; then
    PENDING="$(grep -cE 'Pending' <<<"$STATUS" || true)"
    [ "${PENDING:-0}" -gt 0 ] && grep -E 'Pending' <<<"$STATUS"
elif grep -qiE 'migration table not found|doesn.t exist' <<<"$STATUS"; then
    PENDING="$(ls "$RELEASE"/database/migrations/*.php | wc -l)"
    warn "The database is empty: all $PENDING migrations will create the tables."
else
    echo "$STATUS" | tail -5 >&2
    die "Cannot read migration status. Is the database reachable with the credentials in $ENV_FILE?"
fi
if [ "${PENDING:-0}" -gt 0 ]; then
    warn "$PENDING database migration(s) are pending."
    if ! confirm "Back up the database and run these migrations now?"; then
        die "Deploy stopped before any change: migrations were not confirmed. The live site is unchanged."
    fi
    if [ "$INITIAL" = 0 ]; then
        log "Backing up the database before migrating"
        "$APP_ROOT/deploy/backup.sh" --db-only --quiet --label "pre-migrate-$SHORT"
    fi
    log "Running migrations"
    artisan migrate --force --no-interaction
fi

log "Caching configuration, routes, views and events"
artisan optimize --no-interaction >/dev/null

log "Switching live release to $(basename "$RELEASE")"
ln -sfn "$RELEASE" "$CURRENT_LINK.next"
chown -h "$APP_USER:$APP_USER" "$CURRENT_LINK.next"
mv -Tf "$CURRENT_LINK.next" "$CURRENT_LINK"
SWITCHED=1
unset ARTISAN_DIR

if systemctl is-active --quiet eagleeye-php-fpm.service; then
    reload_services
fi

# Health check through Nginx exactly as the tunnel reaches it.
if systemctl is-active --quiet eagleeye-php-fpm.service; then
    ok=0
    for _ in $(seq 1 15); do
        code="$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $APP_DOMAIN" -H 'X-Forwarded-Proto: https' "http://127.0.0.1/up" || true)"
        [ "$code" = 200 ] && { ok=1; break; }
        sleep 2
    done
    if [ "$ok" != 1 ]; then
        if [ -n "$PREV" ] && [ -d "$PREV" ]; then
            alert "Deploy of $SHORT failed its health check (HTTP $code); rolled back to $(basename "$PREV")."
            ln -sfn "$PREV" "$CURRENT_LINK.next" && mv -Tf "$CURRENT_LINK.next" "$CURRENT_LINK"
            reload_services
            [ "${PENDING:-0}" -gt 0 ] && warn "Migrations from $SHORT were applied and are NOT undone. See the rollback notes in README.md."
            exit 1
        fi
        die "The new release does not answer on /up (HTTP $code). Check: journalctl -u eagleeye-php-fpm and $STORAGE_DIR/logs/."
    fi
fi

# Keep the newest releases (never the live one).
LIVE="$(current_release)"
mapfile -t OLD < <(ls -1dt "$RELEASES_DIR"/*/ 2>/dev/null | sed 's#/$##' | tail -n +$((KEEP_RELEASES + 1)))
for r in "${OLD[@]}"; do [ "$(readlink -f "$r")" != "$LIVE" ] && rm -rf "$r"; done

echo "$(date -Is) deployed $SHA by ${SUDO_USER:-root}" >> "$FILES_DIR/deploys.log"
log "Live: $(basename "$LIVE") ($SHORT)"
