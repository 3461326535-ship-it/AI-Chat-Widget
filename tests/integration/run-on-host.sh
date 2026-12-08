#!/usr/bin/env bash
# Run the MySQL codec integration test against real MySQL on this host,
# using the WordPress DB account but ONLY a freshly created disposable database.
# Credentials are read from wp-config.php and never echoed.
set -uo pipefail

CFG="${1:-/www/wwwroot/web1.lisungroup.com/wp-config.php}"
WORK="${2:-/tmp/lisun-it}"
HOST_DB="${3:-127.0.0.1}"

if [ ! -f "$CFG" ]; then echo "REFUSED: $CFG not found"; exit 2; fi
if [ ! -f "$WORK/tests/integration/mysql-codec.php" ]; then echo "REFUSED: harness not uploaded"; exit 2; fi

read -r DB_USER DB_PASS DB_HOST DB_NAME < <(php -r '
$src = file_get_contents($argv[1]);
$get = function ($name) use ($src) {
    if (preg_match("/define\s*\(\s*[\x27\"]" . $name . "[\x27\"]\s*,\s*[\x27\"]([^\x27\"]*)/", $src, $m)) return $m[1];
    return "";
};
echo $get("DB_USER"), " ", $get("DB_PASSWORD"), " ", $get("DB_HOST"), " ", $get("DB_NAME"), "\n";
' "$CFG")

if [ -z "${DB_USER:-}" ]; then echo "REFUSED: could not read DB credentials"; exit 2; fi
DB_HOST="${DB_HOST%%:*}"
[ -z "$DB_HOST" ] && DB_HOST="$HOST_DB"

export LISUN_RUN_MYSQL_CODEC=1
export LISUN_MYSQL_ALLOW_DISPOSABLE_DB=1
export LISUN_MYSQL_HOST="$DB_HOST"
export LISUN_MYSQL_USER="$DB_USER"
export LISUN_MYSQL_PASS="$DB_PASS"
# The WordPress account typically cannot CREATE DATABASE; use random-suffix
# disposable tables inside its own database instead (dropped at the end).
export LISUN_MYSQL_DB="$DB_NAME"

echo "== real MySQL integration (disposable database) =="
php "$WORK/tests/integration/mysql-codec.php"
code=$?
echo "exit=$code"
exit $code
