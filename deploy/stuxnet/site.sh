#!/usr/bin/env bash
# Publish the EagleEye marketing website (website/ in the repository) to https://eagleeye.wtf.
# Static files only: no PHP, no database. Safe to re-run after every change.
#
#   sudo /www/wwwroot/eagleeye.wtf/deploy/site.sh            # publish the latest commit
#   sudo /www/wwwroot/eagleeye.wtf/deploy/site.sh --yes      # don't ask before writing the Nginx file
. "$(dirname "$(readlink -f "$0")")/lib.sh"
require_root

SITE_DOMAIN="eagleeye.wtf"
SITE_DIR="$APP_ROOT/site"
REF="$REPO_BRANCH"

exec 9>/run/lock/eagleeye-site.lock
flock -n 9 || die "Another website publish is running."
[ -d "$REPO_DIR/.git" ] || die "$REPO_DIR is not a git checkout. Run install.sh first."

log "Fetching $REF from the repository"
as_app git -C "$REPO_DIR" fetch --prune origin
SHA="$(as_app git -C "$REPO_DIR" rev-parse --verify "origin/$REF^{commit}")" || die "Cannot find $REF."
as_app git -C "$REPO_DIR" cat-file -e "$SHA:website/index.html" 2>/dev/null || die "Commit ${SHA:0:8} has no website/index.html."

log "Publishing website from ${SHA:0:8} to $SITE_DIR"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
as_app git -C "$REPO_DIR" archive "$SHA" website | tar -x -C "$TMP"
install -d -o root -g root -m 0755 "$SITE_DIR"
rsync -a --delete --delay-updates --chown=root:root --chmod=D0755,F0644 "$TMP/website/" "$SITE_DIR/"
echo "$SHA" > "$SITE_DIR/.site-sha"; chmod 0644 "$SITE_DIR/.site-sha"

NGINX_BIN="/www/server/nginx/sbin/nginx"; [ -x "$NGINX_BIN" ] || NGINX_BIN="$(command -v nginx)"
VHOST="/www/server/panel/vhost/nginx/$SITE_DOMAIN.conf"
SRC="$KIT_DIR/nginx/$SITE_DOMAIN.conf"
install -d -m 0755 /etc/eagleeye
if [ -f "$VHOST" ] && cmp -s "$VHOST" "$SRC"; then
    log "Nginx site for $SITE_DOMAIN is already up to date."
else
    if [ -f "$VHOST" ]; then
        warn "$VHOST exists (perhaps created in aaPanel). Differences:"
        diff -u "$VHOST" "$SRC" | head -40 || true
    fi
    if confirm "Write $VHOST and reload Nginx (graceful; other sites keep serving)?"; then
        BAK=""
        if [ -f "$VHOST" ]; then BAK="/etc/eagleeye/nginx-$SITE_DOMAIN-before-$(date +%Y%m%d-%H%M%S).conf"; cp "$VHOST" "$BAK"; fi
        install -m 0644 "$SRC" "$VHOST"
        if "$NGINX_BIN" -t; then
            "$NGINX_BIN" -s reload
            log "Nginx reloaded.${BAK:+ Previous file saved as $BAK}"
        else
            if [ -n "$BAK" ]; then cp "$BAK" "$VHOST"; else rm -f "$VHOST"; fi
            die "nginx -t failed. The $SITE_DOMAIN site file was put back as it was and Nginx was NOT reloaded."
        fi
    else
        warn "Skipped the Nginx file. The website files are in place but not served yet."
        exit 0
    fi
fi

code="$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H "Host: $SITE_DOMAIN" http://127.0.0.1/ || true)"
[ "$code" = 200 ] && log "Local check: http://$SITE_DOMAIN via Nginx -> HTTP 200" || warn "Local check returned HTTP $code."
code="$(curl -s -o /dev/null -m 15 -w '%{http_code}' "https://$SITE_DOMAIN/" || true)"
if [ "$code" = 200 ]; then log "Public check: https://$SITE_DOMAIN -> HTTP 200"; else warn "Public https://$SITE_DOMAIN returned HTTP $code (add the hostname in Cloudflare if you haven't yet)."; fi
