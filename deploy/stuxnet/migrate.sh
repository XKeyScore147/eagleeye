#!/usr/bin/env bash
# Run pending database migrations on the live release, after a backup and with confirmation.
# deploy.sh already does this for new releases; use this only to re-run after a failure.
#
#   sudo /www/wwwroot/eagleeye.wtf/deploy/migrate.sh            # show status, back up, ask, migrate
#   sudo /www/wwwroot/eagleeye.wtf/deploy/migrate.sh --status   # show status only
. "$(dirname "$(readlink -f "$0")")/lib.sh"
require_root
require_data_mount

artisan migrate:status --no-ansi | tail -20
[ "${1:-}" = "--status" ] && exit 0

PENDING="$(artisan migrate:status --pending --no-ansi 2>/dev/null | grep -c 'Pending' || true)"
[ "${PENDING:-0}" -gt 0 ] || { log "Nothing to migrate."; exit 0; }
warn "$PENDING migration(s) pending."
confirm "Back up the database and run them now?" || die "Cancelled. Nothing was changed."

"$KIT_DIR/backup.sh" --db-only --label pre-migrate
artisan migrate --force --no-interaction
artisan optimize >/dev/null
reload_services
log "Done."
