#!/usr/bin/env bash
# Restart EagleEye's own processes. Other sites and aaPanel's PHP are never touched.
#
#   sudo /www/wwwroot/eagleeye.wtf/deploy/restart.sh            # graceful: reload PHP-FPM, recycle the queue worker
#   sudo /www/wwwroot/eagleeye.wtf/deploy/restart.sh --config   # after editing shared/.env: rebuild cached config first (needed for .env changes)
#   sudo /www/wwwroot/eagleeye.wtf/deploy/restart.sh --hard     # full stop/start of PHP-FPM and the worker
. "$(dirname "$(readlink -f "$0")")/lib.sh"
require_root

CONFIG=0; HARD=0
for a in "$@"; do case "$a" in --config) CONFIG=1 ;; --hard) HARD=1 ;; *) die "Unknown option $a" ;; esac; done

if [ "$CONFIG" = 1 ]; then
    log "Rebuilding cached configuration from $ENV_FILE"
    artisan optimize:clear >/dev/null
    artisan optimize >/dev/null
fi

if [ "$HARD" = 1 ]; then
    log "Restarting PHP-FPM and the queue worker"
    systemctl restart eagleeye-php-fpm.service eagleeye-queue.service
else
    log "Reloading PHP-FPM (in-flight requests finish) and recycling the queue worker"
    reload_services
fi
systemctl is-active --quiet eagleeye-scheduler.timer || systemctl start eagleeye-scheduler.timer
# The worker exits on queue:restart and systemd starts it again after RestartSec; wait for that before checking.
for _ in $(seq 1 15); do systemctl is-active --quiet eagleeye-queue.service && break; sleep 1; done
"$KIT_DIR/health.sh" --quiet && log "Healthy."
