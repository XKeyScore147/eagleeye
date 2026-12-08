# shellcheck shell=bash
# Common helpers. Sourced by the scripts; not run directly.
set -Eeuo pipefail
KIT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
. "$KIT_DIR/config.sh"

c_red=$'\e[31m'; c_grn=$'\e[32m'; c_ylw=$'\e[33m'; c_dim=$'\e[2m'; c_off=$'\e[0m'
log()  { printf '%s==>%s %s\n' "$c_grn" "$c_off" "$*"; }
warn() { printf '%s!!%s  %s\n' "$c_ylw" "$c_off" "$*" >&2; }
die()  { printf '%sxx%s  %s\n' "$c_red" "$c_off" "$*" >&2; exit 1; }

ASSUME_YES=0
for a in "$@"; do [ "$a" = "--yes" ] && ASSUME_YES=1; done
confirm() {
    # confirm "question"  -> returns 0 on yes. --yes on the command line answers yes.
    [ "$ASSUME_YES" = 1 ] && return 0
    local ans; read -r -p "$1 [y/N] " ans </dev/tty || return 1
    [[ "$ans" =~ ^[Yy]([Ee][Ss])?$ ]]
}

require_root() { [ "$(id -u)" = 0 ] || die "Run as root (sudo)."; }

require_data_mount() {
    mountpoint -q "$DATA_MOUNT" || die "$DATA_MOUNT is not mounted. Refusing to touch persistent data."
    [ "$(findmnt -no FSTYPE "$DATA_MOUNT")" = "xfs" ] || warn "$DATA_MOUNT is not XFS (expected XFS)."
}

# Run a command as the app user with a sane HOME (composer/npm caches live under the app root).
as_app() { sudo -u "$APP_USER" -H env HOME="$APP_ROOT" COMPOSER_HOME="$APP_ROOT/.composer" npm_config_cache="$APP_ROOT/.npm" PATH="$(dirname "$PHP_BIN"):$PATH" "$@"; }

# aaPanel's php.ini disables proc_open/putenv etc.; the CLI needs them for composer and artisan.
php_cli() { as_app "$PHP_BIN" -d disable_functions= -d memory_limit=1024M "$@"; }
artisan() { local dir="${ARTISAN_DIR:-$CURRENT_LINK}"; (cd "$dir" && php_cli artisan "$@"); }

composer_cmd() {
    if [ -n "$COMPOSER_BIN" ]; then php_cli "$COMPOSER_BIN" "$@";
    elif [ -f "$APP_ROOT/bin/composer.phar" ]; then php_cli "$APP_ROOT/bin/composer.phar" "$@";
    else die "Composer not found at $APP_ROOT/bin/composer.phar. Run install.sh again to install it."; fi
}

env_get() { { grep -E "^$1=" "$ENV_FILE" 2>/dev/null || true; } | tail -1 | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/'; }

current_release() { readlink -f "$CURRENT_LINK" 2>/dev/null || true; }

alert() {
    local msg="[EagleEye] $*"
    warn "$msg"
    if [ -n "${ALERT_CMD:-}" ] && [ -x "$ALERT_CMD" ]; then "$ALERT_CMD" "$msg" >/dev/null 2>&1 || true; fi
}

# Put the live site into maintenance mode (static 503 page, admins included) and back.
maintenance_on()  { [ -L "$CURRENT_LINK" ] && artisan down --retry=30 >/dev/null 2>&1 || true; }
maintenance_off() { [ -L "$CURRENT_LINK" ] && artisan up >/dev/null 2>&1 || true; }

reload_services() {
    systemctl reload eagleeye-php-fpm.service      # graceful: finishes in-flight requests
    artisan queue:restart >/dev/null                # worker exits after its current job; systemd starts it again
}
