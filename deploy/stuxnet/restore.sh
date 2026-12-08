#!/usr/bin/env bash
# Restore EagleEye from a backup made by backup.sh. Destructive: replaces live data.
#
#   sudo /www/wwwroot/eagleeye.wtf/deploy/restore.sh                       # list backups
#   sudo /www/wwwroot/eagleeye.wtf/deploy/restore.sh <backup> --db         # database only
#   sudo /www/wwwroot/eagleeye.wtf/deploy/restore.sh <backup> --db --uploads
#   add --env to also put back the settings file (APP_KEY): only when moving to a fresh server
#
# A safety backup of the current state is taken first. The site is in maintenance mode and the
# queue worker is stopped while restoring.
. "$(dirname "$(readlink -f "$0")")/lib.sh"
require_root
require_data_mount

if [ $# -eq 0 ] || [ "$1" = "-h" ] || [ "$1" = "--help" ]; then
    echo "Backups in $BACKUP_DIR (newest first):"
    ls -1t "$BACKUP_DIR" 2>/dev/null | head -30
    echo; echo "Usage: restore.sh <backup-name> [--db] [--uploads] [--env]"
    exit 0
fi

SRC="$1"; shift
[ -d "$SRC" ] || SRC="$BACKUP_DIR/$SRC"
[ -d "$SRC" ] || die "No backup at $SRC"
DO_DB=0; DO_UP=0; DO_ENV=0
for a in "$@"; do
    case "$a" in --db) DO_DB=1 ;; --uploads) DO_UP=1 ;; --env) DO_ENV=1 ;; --yes) ;; *) die "Unknown option $a" ;; esac
done
[ $((DO_DB + DO_UP + DO_ENV)) -gt 0 ] || die "Say what to restore: --db, --uploads and/or --env."

log "Checking backup integrity"
(cd "$SRC" && sha256sum -c --quiet SHA256SUMS) || die "Checksums do not match; refusing to restore from $SRC."
[ "$DO_DB" = 1 ] && { [ -f "$SRC/database.sql.gz" ] || die "No database dump in $SRC."; }
[ "$DO_UP" = 1 ] && { [ -f "$SRC/uploads.tar.gz" ] || die "No uploads archive in $SRC."; }
[ "$DO_ENV" = 1 ] && { [ -f "$SRC/env.backup" ] || die "No settings file in $SRC."; }

if [ "$DO_ENV" = 0 ] && [ -f "$SRC/env.backup" ]; then
    if [ "$(grep -E '^APP_KEY=' "$SRC/env.backup")" != "$(grep -E '^APP_KEY=' "$ENV_FILE")" ]; then
        warn "This backup was made with a different APP_KEY. Encrypted fields (provider keys, ID numbers,"
        warn "staff MFA secrets) will not be readable unless you also restore --env."
    fi
fi

echo
warn "This REPLACES live EagleEye data with the backup from $(basename "$SRC"):"
[ "$DO_DB" = 1 ] && echo "   - database $(env_get DB_DATABASE)"
[ "$DO_UP" = 1 ] && echo "   - uploads in $UPLOADS_DIR"
[ "$DO_ENV" = 1 ] && echo "   - settings file $ENV_FILE"
read -r -p "Type RESTORE to continue: " ans </dev/tty
[ "$ans" = "RESTORE" ] || die "Cancelled. Nothing was changed."

log "Safety backup of the current state"
SAFETY="$("$KIT_DIR/backup.sh" --quiet --label pre-restore | tail -1)"
log "Safety backup: $SAFETY"

maintenance_on
systemctl stop eagleeye-queue.service eagleeye-scheduler.timer
restore_done() { systemctl start eagleeye-queue.service eagleeye-scheduler.timer || true; maintenance_off; }
trap restore_done EXIT

if [ "$DO_ENV" = 1 ]; then
    log "Restoring settings"
    install -m 0600 -o "$APP_USER" -g "$APP_USER" "$SRC/env.backup" "$ENV_FILE"
fi

if [ "$DO_DB" = 1 ]; then
    log "Restoring database (the dump drops and recreates each table)"
    CNF="$(mktemp)"; chmod 600 "$CNF"
    printf '[client]\nuser=%s\npassword="%s"\nhost=%s\nport=%s\n' \
        "$(env_get DB_USERNAME)" "$(env_get DB_PASSWORD)" "$(env_get DB_HOST)" "$(env_get DB_PORT)" > "$CNF"
    gunzip -c "$SRC/database.sql.gz" | "$MYSQL_BIN" --defaults-extra-file="$CNF" --default-character-set=utf8mb4 "$(env_get DB_DATABASE)"
    rm -f "$CNF"
fi

if [ "$DO_UP" = 1 ]; then
    log "Restoring uploads"
    TMP="$(mktemp -d -p "$TMP_DIR")"
    tar -C "$TMP" -xzf "$SRC/uploads.tar.gz"
    rsync -a --delete "$TMP/uploads/" "$UPLOADS_DIR/"
    chown -R "$APP_USER:$APP_USER" "$UPLOADS_DIR"
    rm -rf "$TMP"
fi

artisan optimize:clear >/dev/null
artisan optimize >/dev/null
systemctl reload eagleeye-php-fpm.service
log "Restored from $(basename "$SRC"). If anything is wrong, restore the safety backup: $(basename "$SAFETY")"
