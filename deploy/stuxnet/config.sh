# shellcheck shell=bash disable=SC2034
# EagleEye on STUXNET: settings shared by every script in this folder.
# Server-specific values can be overridden in /etc/eagleeye/deploy.conf (same KEY=value format),
# which is never committed. Nothing secret belongs in this file.

APP_NAME="eagleeye"
APP_DOMAIN="app.eagleeye.wtf"
APP_USER="eagleeye"                          # unprivileged service account (no login shell)
WEB_USER="www"                               # aaPanel's Nginx user

REPO_URL="git@github.com:XKeyScore147/eagleeye.git"
REPO_BRANCH="claude/eagleeye-initial"

# Source code and builds (SSD)
APP_ROOT="/www/wwwroot/eagleeye.wtf"
REPO_DIR="$APP_ROOT/repo"
RELEASES_DIR="$APP_ROOT/releases"
CURRENT_LINK="$APP_ROOT/current"
SHARED_DIR="$APP_ROOT/shared"
ENV_FILE="$SHARED_DIR/.env"
KEEP_RELEASES=5

# Persistent data (HDD RAID at /data)
DATA_MOUNT="/data"
DATA_ROOT="/data/apps/eagleeye"
STORAGE_DIR="$DATA_ROOT/storage"             # Laravel storage/: logs, framework cache
UPLOADS_DIR="$DATA_ROOT/uploads"             # ID documents (PRIVATE_STORAGE_ROOT)
EXPORTS_DIR="$DATA_ROOT/exports"
TMP_DIR="$DATA_ROOT/tmp"                     # PHP upload and temp files
BACKUP_DIR="$DATA_ROOT/backups"
FILES_DIR="$DATA_ROOT/files"                 # other persistent files
BACKUP_KEEP_DAYS=14

# Runtimes (aaPanel layout)
PHP_VERSION="83"
PHP_BIN="/www/server/php/$PHP_VERSION/bin/php"
PHP_FPM_BIN="/www/server/php/$PHP_VERSION/sbin/php-fpm"
FPM_SOCKET="/run/eagleeye/php-fpm.sock"
COMPOSER_BIN=""                              # empty: use $APP_ROOT/bin/composer.phar (installed by install.sh)
NPM_BIN="npm"

# MySQL (existing aaPanel instance, localhost only)
MYSQL_BIN="/www/server/mysql/bin/mysql"
MYSQLDUMP_BIN="/www/server/mysql/bin/mysqldump"
MYSQL_DATADIR="/www/server/data"
DB_NAME="eagleeye"
DB_USER="eagleeye"

# Alerts (optional): called with a message when the health timer finds a problem
ALERT_CMD="/opt/stuxnet-monitor/send-whatsapp.sh"

if [ -f /etc/eagleeye/deploy.conf ]; then . /etc/eagleeye/deploy.conf; fi
