#!/usr/bin/env bash
# Back up EagleEye: database dump, ID document uploads and the settings file (which holds APP_KEY:
# without it, encrypted fields such as provider keys and ID numbers cannot be read after a restore).
#
#   sudo /www/wwwroot/eagleeye.wtf/deploy/backup.sh               # full backup
#   sudo /www/wwwroot/eagleeye.wtf/deploy/backup.sh --db-only     # database only (used before migrations)
#
# Backups go to /data/apps/eagleeye/backups/<timestamp>/ (owner root, mode 700) and are pruned after
# BACKUP_KEEP_DAYS. They live on the same RAID array as the data: copy them off the server as well.
. "$(dirname "$(readlink -f "$0")")/lib.sh"
require_root
require_data_mount

DB_ONLY=0; QUIET=0; LABEL=""
while [ $# -gt 0 ]; do
    case "$1" in
        --db-only) DB_ONLY=1 ;;
        --quiet) QUIET=1 ;;
        --label) LABEL="-$2"; shift ;;
        *) die "Unknown option $1" ;;
    esac
    shift
done
say() { [ "$QUIET" = 1 ] || log "$@"; }

[ -f "$ENV_FILE" ] || die "$ENV_FILE is missing."
DEST="$BACKUP_DIR/$(date +%Y%m%d-%H%M%S)$LABEL"
install -d -m 0700 -o root -g root "$BACKUP_DIR" "$DEST"

# Credentials go through a temporary options file, never the command line (visible in ps).
CNF="$(mktemp)"; chmod 600 "$CNF"
trap 'rm -f "$CNF"' EXIT
printf '[client]\nuser=%s\npassword="%s"\nhost=%s\nport=%s\n' \
    "$(env_get DB_USERNAME)" "$(env_get DB_PASSWORD)" "$(env_get DB_HOST)" "$(env_get DB_PORT)" > "$CNF"

say "Dumping database $(env_get DB_DATABASE)"
ionice -c3 nice -n 10 "$MYSQLDUMP_BIN" --defaults-extra-file="$CNF" --single-transaction --quick \
    --no-tablespaces --hex-blob --default-character-set=utf8mb4 "$(env_get DB_DATABASE)" \
    | gzip -6 > "$DEST/database.sql.gz"
gzip -t "$DEST/database.sql.gz"

if [ "$DB_ONLY" = 0 ]; then
    say "Archiving uploads"
    ionice -c3 nice -n 10 tar -C "$DATA_ROOT" -czf "$DEST/uploads.tar.gz" uploads
    say "Saving settings (.env with APP_KEY)"
    install -m 0600 "$ENV_FILE" "$DEST/env.backup"
    current_release > "$DEST/release.txt"
    cat "$(current_release)/.release-sha" > "$DEST/commit.txt" 2>/dev/null || true
fi

(cd "$DEST" && sha256sum -- * > SHA256SUMS)
chmod 0600 "$DEST"/*

# Prune old backups (only timestamped folders made by this script).
find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -name '20[0-9][0-9][01][0-9][0-3][0-9]-*' -mtime +"$BACKUP_KEEP_DAYS" -exec rm -rf {} +

say "Backup written: $DEST ($(du -sh "$DEST" | cut -f1))"
[ "$QUIET" = 1 ] && echo "$DEST"
exit 0
