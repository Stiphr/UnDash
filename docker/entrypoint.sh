#!/bin/sh
# UnDash container start: check /config, first-run tasks, then serve the dashboard on UNDASH_PORT.
set -e
PORT="${UNDASH_PORT:-9099}"
case "$PORT" in ''|*[!0-9]*) echo "UNDASH_PORT must be a number" >&2; exit 1 ;; esac

if ! touch /config/.write-test 2>/dev/null; then
  echo "UnDash: /config is not writable by uid $(id -u). On Unraid: chown -R 99:100 the appdata folder you mapped to /config." >&2
  exit 1
fi
rm -f /config/.write-test

# wrong-password counts start over: restarting is the owner's way back in after a lockout
rm -f /tmp/undash/login-*.json

# copies plugin settings on the very first start (if mounted), creates the setup code, prints what to do next
php -d auto_prepend_file= /usr/local/bin/firstrun.php

# the alert history: one check a minute in the background
( while true; do php -d auto_prepend_file= -d display_errors=0 -d log_errors=1 -d error_log=/dev/stderr /app/scripts/alertcheck.php; sleep 60; done ) &
# the Unraid API's slow reads (network rates, primary interface), refreshed while a dashboard is open
( while true; do php -d auto_prepend_file= -d display_errors=0 -d log_errors=1 -d error_log=/dev/stderr /app/scripts/apipoll.php; sleep 5; done ) &
# per-container CPU and memory, read every few seconds while a dashboard is open
( while true; do php -d auto_prepend_file= -d display_errors=0 -d log_errors=1 -d error_log=/dev/stderr /app/scripts/statpoll.php; sleep 5; done ) &

# nginx takes the connections and hands them to PHP; both keep their files here
WEB=/tmp/undash-web
rm -rf "$WEB"; mkdir -p "$WEB"; chmod 700 "$WEB"
sed "s/@PORT@/$PORT/" /usr/local/etc/undash/nginx.conf.in > "$WEB/nginx.conf"
php-fpm -F -y /usr/local/etc/undash/php-fpm.conf -d auto_prepend_file= -d expose_php=0 -d display_errors=0 -d log_errors=1 -d error_log=/dev/stderr \
  -d post_max_size=12M -d memory_limit=256M -d max_execution_time=0 &
FPM=$!
nginx -e /dev/stderr -c "$WEB/nginx.conf" &
NGINX=$!
trap 'kill "$FPM" "$NGINX" 2>/dev/null || true; exit 0' TERM INT

echo "UnDash listening on port $PORT (inside the container)"
# one without the other is no dashboard: stop, so Docker's restart policy starts both again
while kill -0 "$FPM" 2>/dev/null && kill -0 "$NGINX" 2>/dev/null; do sleep 2 & wait $!; done
echo "UnDash: the web server stopped, so the container stops too." >&2
kill "$FPM" "$NGINX" 2>/dev/null || true
exit 1
