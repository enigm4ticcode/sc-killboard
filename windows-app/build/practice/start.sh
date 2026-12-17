#!/usr/bin/env bash
# Tries the whole thing on a Mac, without Star Citizen, Windows or the internet site:
#
#   windows-app/build/practice/start.sh
#
# It builds the app for macOS, starts the website with an empty database on this computer and opens the app. Once the
# app is set up, a fake game plays an evening with made-up pilots. Everything it writes is in windows-app/dist/practice
# and starts afresh every time. Ctrl+C ends all of it.
#
# Needs Go, Node, PHP with the packages of "composer install", and "npm run build" in the project.
set -euo pipefail

APP="$(cd "$(dirname "$0")/../.." && pwd)"
SITE="$(dirname "$APP")"
WORK="$APP/dist/practice"
BUNDLE="$APP/dist/SC Killboard Practice.app"
PORT="${PORT:-8833}"
TELEMETRY="127.0.0.1:29421"
ADDRESS="http://127.0.0.1:$PORT"

say() { printf '\n%s\n' "$1"; }

quit_app() { "$BUNDLE/Contents/MacOS/sc-killboard" --quit >/dev/null 2>&1 || true; }

PIDS=()
finish() {
    trap - EXIT INT TERM
    quit_app
    for pid in "${PIDS[@]:-}"; do [ -n "$pid" ] && kill "$pid" 2>/dev/null || true; done
}
trap finish EXIT
trap 'exit 0' INT TERM

[ -f "$SITE/public/build/manifest.json" ] || { echo "Run \"npm run build\" in $SITE first."; exit 1; }
[ -x "$BUNDLE/Contents/MacOS/sc-killboard" ] && quit_app

say "Building the app ..."
rm -rf "$WORK"
mkdir -p "$WORK/views"
# A test build reads these settings (cmd/sc-killboard/develop.go); macOS hands them over however the app is opened.
APP_NAME="SC Killboard Practice" APP_ID=com.sc-killboard.practice APP_TAGS=practice \
    APP_ARCHITECTURES="$(uname -m | sed s/x86_64/amd64/)" \
    APP_PLIST="<key>NSAppTransportSecurity</key><dict><key>NSAllowsLocalNetworking</key><true/></dict>
    <key>LSEnvironment</key><dict>
        <key>SC_KILLBOARD_URL</key><string>$ADDRESS</string>
        <key>SC_KILLBOARD_DATA</key><string>$WORK/app</string>
        <key>SC_KILLBOARD_GAME_DIR</key><string>$WORK/StarCitizen</string>
        <key>SC_KILLBOARD_TELEMETRY</key><string>$TELEMETRY</string>
    </dict>" "$APP/build/mac.sh" 0.1.0 "$ADDRESS" >/dev/null
(cd "$APP" && go build -o "$WORK/fakegame" ./cmd/fakegame)

say "Starting the website ..."
cd "$SITE"
# All of them, because the file .env of this computer may hold something else.
export APP_ENV=local APP_DEBUG=false APP_URL="$ADDRESS" APP_KEY="base64:$(openssl rand -base64 32)" LOG_CHANNEL=stderr \
    DB_CONNECTION=sqlite DB_DATABASE="$WORK/site.sqlite" DB_URL='' SESSION_DRIVER=database SESSION_SECURE_COOKIE=false \
    CACHE_STORE=database KILLBOARD_CACHE_STORE=database QUEUE_CONNECTION=database INERTIA_SSR_ENABLED=false \
    APP_MAINTENANCE_DRIVER=file APP_MAINTENANCE_STORE=array BROADCAST_CONNECTION=log FILESYSTEM_DISK=local SESSION_DOMAIN=null SESSION_PATH=/ \
    NIGHTWATCH_ENABLED=false VIEW_COMPILED_PATH="$WORK/views" PHP_CLI_SERVER_WORKERS=4
touch "$DB_DATABASE"
php artisan migrate --force --no-interaction >"$WORK/site.log" 2>&1
php artisan db:seed --class=ShipSeeder --force --no-interaction >>"$WORK/site.log" 2>&1
php -d variables_order=EGPCS -S "127.0.0.1:$PORT" -t public "$APP/build/practice/site.php" >>"$WORK/site.log" 2>&1 &
PIDS+=($!)
for _ in $(seq 1 50); do curl -sf -m 5 -o /dev/null "$ADDRESS/up" && break; sleep 0.2; done
curl -sf -m 10 -o /dev/null "$ADDRESS/" || { echo "The website does not answer. See $WORK/site.log"; exit 1; }

# The pictures of the ships in the story. The only thing here that uses the internet.
php artisan tinker --execute '
    foreach (["RSI_Mantis", "ANVL_Arrow", "AEGS_Gladius", "DRAK_Cutlass_Black"] as $class) {
        rescue(fn () => App\Jobs\FetchShipImage::dispatchSync(App\Models\Ship::query()->where("class_name", $class)->sole()), report: false);
    }' >>"$WORK/site.log" 2>&1 &

"$WORK/fakegame" -dir "$WORK/StarCitizen" -game 5 -install

say "The app opens now. Follow its four steps. \"Continue with Discord\" signs you in as a made-up person."
open "$BUNDLE"

until grep -q '"setup_done": *true' "$WORK/app/settings.json" 2>/dev/null; do sleep 1; done

say "The fake game starts. Over the next two minutes there are two kills, one you only watch, and one loss."
sleep 5
"$WORK/fakegame" -dir "$WORK/StarCitizen" -game 5 -telemetry "$TELEMETRY" -pause 4s >"$WORK/game.log" 2>&1 &
PIDS+=($!)
echo "The board: $ADDRESS"
echo "Press Ctrl+C to end everything."
wait "${PIDS[0]}"
