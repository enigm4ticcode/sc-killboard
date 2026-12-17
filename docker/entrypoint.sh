#!/bin/sh
# Starts the container: checks the two settings nothing works without, caches the configuration, then keeps the
# processes of docker/supervisord.conf running. Given a command, it runs that instead (fly.toml, release_command).
set -eu
cd /var/www/html

# Writable for the user everything runs as. Inherited by every process below.
export HOME=/tmp
as_app="setpriv --reuid=www-data --regid=www-data --init-groups"

fail() {
    printf '\n[boot] FATAL: %s\n\n' "$*" >&2
    exit 1
}

[ -n "${APP_KEY:-}" ] \
    || fail "APP_KEY is not set. Make one with 'php artisan key:generate --show' and set it with 'fly secrets set APP_KEY=...'."

[ -n "${DB_URL:-}${DATABASE_URL:-}${DB_HOST:-}" ] \
    || fail "no database is set. 'fly mpg attach' sets DATABASE_URL; DB_URL or DB_HOST work too."

# Without a token there is nobody to send recordings to: record nothing and leave the agent off.
if [ -n "${NIGHTWATCH_TOKEN:-}" ]; then
    export NIGHTWATCH_ENABLED=true
else
    export NIGHTWATCH_ENABLED=false
fi

if [ "$#" -gt 0 ]; then
    exec $as_app "$@"
fi

# At boot, not in the image: the cached configuration holds the secrets of this environment.
$as_app php artisan optimize --no-interaction >&2 || fail "php artisan optimize failed."

rm -f /run/octane-fatal
supervisord --configuration /etc/supervisord.conf &
supervisor=$!
trap 'kill -TERM "$supervisor" 2>/dev/null || true' TERM INT

# "wait" also returns when the trap ran, so wait until supervisord has really ended.
while kill -0 "$supervisor" 2>/dev/null; do
    wait "$supervisor" || true
done

[ ! -e /run/octane-fatal ] || fail "the web server could not be kept running (see above)."
