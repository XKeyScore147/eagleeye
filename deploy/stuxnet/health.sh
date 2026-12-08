#!/usr/bin/env bash
# Health check for EagleEye on STUXNET. Exit code 0 = healthy.
#
#   sudo /www/wwwroot/eagleeye.wtf/deploy/health.sh            # human-readable report
#   sudo /www/wwwroot/eagleeye.wtf/deploy/health.sh --public   # also check https://app.eagleeye.wtf via Cloudflare
#   --alert  send an alert (ALERT_CMD) when the state changes between healthy and failing
#   --quiet  print only failures
. "$(dirname "$(readlink -f "$0")")/lib.sh"

ALERT=0; QUIET=0; PUBLIC=0
for a in "$@"; do
    case "$a" in --alert) ALERT=1 ;; --quiet) QUIET=1 ;; --public) PUBLIC=1 ;; *) die "Unknown option $a" ;; esac
done

FAILS=()
pass() { [ "$QUIET" = 1 ] || printf '%sOK  %s %-22s %s\n' "$c_grn" "$c_off" "$1" "${2:-}"; }
fail() { FAILS+=("$1: ${2:-}"); printf '%sFAIL%s %-22s %s\n' "$c_red" "$c_off" "$1" "${2:-}"; }

if mountpoint -q "$DATA_MOUNT"; then pass "/data mounted" "$(findmnt -no SOURCE,FSTYPE "$DATA_MOUNT" | tr -s ' ')"; else fail "/data mounted" "NOT MOUNTED"; fi

for u in eagleeye-php-fpm.service eagleeye-queue.service eagleeye-scheduler.timer eagleeye-backup.timer eagleeye-health.timer; do
    if systemctl is-active --quiet "$u"; then pass "$u" active; else fail "$u" "$(systemctl is-active "$u" 2>/dev/null || true)"; fi
done

code="$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H "Host: $APP_DOMAIN" -H 'X-Forwarded-Proto: https' http://127.0.0.1/up || true)"
[ "$code" = 200 ] && pass "nginx -> app (/up)" "HTTP 200" || fail "nginx -> app (/up)" "HTTP $code"

if [ "$PUBLIC" = 1 ]; then
    code="$(curl -s -o /dev/null -m 15 -w '%{http_code}' "https://$APP_DOMAIN/up" || true)"
    [ "$code" = 200 ] && pass "public https (/up)" "HTTP 200 via Cloudflare" || fail "public https (/up)" "HTTP $code"
fi

if [ -L "$CURRENT_LINK" ]; then
    if out="$(artisan eagleeye:health --json 2>/dev/null)"; then
        pass "app checks" "database, cache, storage, scheduler, queue, settings"
    else
        detail="$(echo "$out" | php_cli -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(($d["checks"]??[]) as $k=>$c){ if(!$c["ok"]) echo "$k ".($c["detail"]??"")."; "; }' 2>/dev/null || true)"
        fail "app checks" "${detail:-artisan eagleeye:health failed}"
    fi
else
    fail "release" "no live release at $CURRENT_LINK"
fi

for p in "$DATA_MOUNT" /www; do
    use="$(df --output=pcent "$p" | tail -1 | tr -dc '0-9')"
    [ "${use:-0}" -lt 90 ] && pass "disk $p" "${use}% used" || fail "disk $p" "${use}% used"
done

STATE_FILE="$FILES_DIR/health.state"
if [ ${#FAILS[@]} -eq 0 ]; then
    [ "$QUIET" = 1 ] || log "Healthy."
    if [ "$ALERT" = 1 ] && [ "$(cat "$STATE_FILE" 2>/dev/null)" = "failing" ]; then alert "Recovered: all checks pass."; fi
    echo healthy > "$STATE_FILE" 2>/dev/null || true
    exit 0
fi
if [ "$ALERT" = 1 ] && [ "$(cat "$STATE_FILE" 2>/dev/null)" != "failing" ]; then
    alert "Health check failing on $(hostname): ${FAILS[*]}"
fi
echo failing > "$STATE_FILE" 2>/dev/null || true
exit 1
