#!/usr/bin/env bash
# Put a previous EagleEye release back live.
#
#   sudo /www/wwwroot/eagleeye.wtf/deploy/rollback.sh             # back to the release before the live one
#   sudo /www/wwwroot/eagleeye.wtf/deploy/rollback.sh --list
#   sudo /www/wwwroot/eagleeye.wtf/deploy/rollback.sh <release-folder-name>
#
# Database migrations are NOT undone automatically (that can destroy data). If the newer release
# added migrations, the script lists them and explains how to roll them back by hand.
. "$(dirname "$(readlink -f "$0")")/lib.sh"
require_root
require_data_mount

LIVE="$(current_release)"
mapfile -t RELEASES < <(ls -1dt "$RELEASES_DIR"/*/ 2>/dev/null | sed 's#/$##')

if [ "${1:-}" = "--list" ]; then
    for r in "${RELEASES[@]}"; do
        mark="  "; [ "$(readlink -f "$r")" = "$LIVE" ] && mark="* "
        echo "$mark$(basename "$r")  $(cut -c1-8 "$r/.release-sha" 2>/dev/null)"
    done
    exit 0
fi

TARGET=""
if [ -n "${1:-}" ] && [ "$1" != "--yes" ]; then
    TARGET="$RELEASES_DIR/$1"; [ -d "$TARGET" ] || die "No release $1 (see --list)."
else
    for i in "${!RELEASES[@]}"; do
        if [ "$(readlink -f "${RELEASES[$i]}")" = "$LIVE" ] && [ -n "${RELEASES[$((i + 1))]:-}" ]; then TARGET="${RELEASES[$((i + 1))]}"; fi
    done
    [ -n "$TARGET" ] || die "No earlier release to go back to (see --list)."
fi
[ "$(readlink -f "$TARGET")" = "$LIVE" ] && die "$(basename "$TARGET") is already live."

# Migrations the live release ran that the target release does not know about.
EXTRA=()
for m in "$LIVE"/database/migrations/*.php; do
    [ -f "$TARGET/database/migrations/$(basename "$m")" ] || EXTRA+=("$(basename "$m" .php)")
done

echo "Live:   $(basename "$LIVE")"
echo "Target: $(basename "$TARGET")"
if [ ${#EXTRA[@]} -gt 0 ]; then
    warn "The live release has ${#EXTRA[@]} migration(s) the target does not have:"
    printf '   %s\n' "${EXTRA[@]}"
    warn "They stay applied. Usually that is fine (new columns/tables are ignored by older code)."
    warn "To undo them, BEFORE rolling back run (after a backup):"
    warn "   cd $LIVE && sudo -u $APP_USER $PHP_BIN artisan migrate:rollback --step=${#EXTRA[@]}"
fi
confirm "Switch the live site to $(basename "$TARGET")?" || die "Cancelled."

export ARTISAN_DIR="$TARGET"
artisan optimize --no-interaction >/dev/null     # rebuild caches against the current .env
unset ARTISAN_DIR
ln -sfn "$TARGET" "$CURRENT_LINK.next" && mv -Tf "$CURRENT_LINK.next" "$CURRENT_LINK"
reload_services
echo "$(date -Is) rolled back to $(cat "$TARGET/.release-sha" 2>/dev/null) by ${SUDO_USER:-root}" >> "$FILES_DIR/deploys.log"
log "Live: $(basename "$TARGET")"
"$KIT_DIR/health.sh" --quiet || warn "Health check reports problems; see above."
