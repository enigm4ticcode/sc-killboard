#!/usr/bin/env bash
# Checks a running copy of the site from the outside. It only reads, so it is safe against production.
#
#   scripts/smoke.sh https://sc-killboard.com
#   scripts/smoke.sh http://127.0.0.1:8080
#
# It waits up to a minute for /up, then reports every check and exits with 1 if one failed.
set -uo pipefail

BASE="${1:?usage: scripts/smoke.sh <address of the site>}"
BASE="${BASE%/}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
FAILED=0

# get <path> [curl options]: leaves the status in $STATUS, the headers and the body in files. The container is asked
# on plain http as Fly's proxy does it: with the visitor's scheme in a header. (Fly overwrites that header.)
get() {
    local path="$1"
    shift
    STATUS="$(curl -sS --max-time 20 -H 'X-Forwarded-Proto: https' -D "$WORK/headers" -o "$WORK/body" \
        -w '%{http_code}' "$@" "$BASE$path" 2>"$WORK/error")" || STATUS="none ($(cat "$WORK/error"))"
    tr -d '\r' <"$WORK/headers" >"$WORK/head" 2>/dev/null || true
}

ok() { printf '  ok    %s\n' "$1"; }
bad() {
    printf '  FAIL  %s: %s\n' "$1" "$2"
    FAILED=1
}

expect_status() { if [ "$STATUS" = "$2" ]; then ok "$1"; else bad "$1" "expected $2, got $STATUS"; fi; }
expect_header() { if grep -qiE "$2" "$WORK/head"; then ok "$1"; else bad "$1" "no header matches $2"; fi; }
expect_no_header() { if grep -qiE "$2" "$WORK/head"; then bad "$1" "found $(grep -iE "$2" "$WORK/head" | head -1)"; else ok "$1"; fi; }
expect_body() { if grep -qE "$2" "$WORK/body"; then ok "$1"; else bad "$1" "nothing in the answer matches $2"; fi; }

echo "Checking $BASE"

for _ in $(seq 1 60); do
    get /up
    [ "$STATUS" = 200 ] && break
    sleep 1
done
expect_status "the application answers (/up)" 200
[ "$FAILED" = 0 ] || exit 1

# The SSR server may need a moment longer than the web server.
for _ in $(seq 1 15); do
    get /up/ssr
    [ "$STATUS" = 200 ] && break
    sleep 1
done
expect_status "the SSR server answers (/up/ssr)" 200
get /up/db
expect_status "the database answers (/up/db)" 200

get / -H 'Accept-Language: en'
expect_status "home page" 200
# Inertia sets this mark on markup that came from the SSR server. A page that failed there is marked too, but empty.
expect_body "home page is rendered on the server" 'data-server-rendered="true" id="app"><[a-z!]'
expect_body "home page has a title" '<title[^>]*>[^<]+</title>'
expect_header "Content-Security-Policy" "^content-security-policy:.*default-src 'self'"
expect_header "X-Content-Type-Options" '^x-content-type-options: nosniff'
expect_header "X-Frame-Options" '^x-frame-options: DENY'
expect_header "Referrer-Policy" '^referrer-policy: strict-origin-when-cross-origin'
expect_header "Strict-Transport-Security" '^strict-transport-security: max-age='
expect_no_header "a visitor with nothing to remember gets no cookie" '^set-cookie:'
expect_no_header "no version of PHP is given away" '^x-powered-by:'
expect_header "no proxy may inject anything (no-transform)" '^cache-control:.*no-transform'
# A session begins with the first thing worth remembering: here, the page to return to after signing in.
get /account
expect_status "a page for signed-in visitors sends to the sign-in page" 302
expect_header "session cookie is Secure, HttpOnly and SameSite=Lax" '^set-cookie: [^=]*-session=.*secure.*httponly.*samesite=lax'
get / -H 'Accept-Encoding: zstd, br, gzip'
expect_header "pages are compressed" '^content-encoding: (zstd|br|gzip)'

# Workers keep the application between requests: what one visitor chose must not reach the next. More rounds than
# there are workers, so each of them gets both.
LEAK=''
for _ in $(seq 1 12); do
    get / -H 'Accept-Language: de'
    grep -q '<html lang="de"' "$WORK/body" || LEAK='a German request was not answered in German'
    get / -H 'Accept-Language: en'
    grep -q '<html lang="en"' "$WORK/body" || LEAK='an English request after a German one was not answered in English'
done
if [ -z "$LEAK" ]; then ok "languages do not leak between requests"; else bad "languages do not leak between requests" "$LEAK"; fi

for language in de es fr ko ru uk zh-CN zh-TW; do
    get / -H "Accept-Language: $language"
    expect_body "home page in $language is rendered on the server" 'data-server-rendered="true" id="app"><[a-z!]'
    grep -q "<html lang=\"$language\"" "$WORK/body" || bad "home page in $language" "it came in another language"
done

get / -H 'Accept-Language: en'
SCRIPT="$(grep -oE '/build/assets/[A-Za-z0-9_.-]+\.js' "$WORK/body" | head -1)"
if [ -n "$SCRIPT" ]; then
    get "$SCRIPT" -H 'Accept-Encoding: zstd, br, gzip'
    expect_status "the page's script" 200
    expect_header "the script is kept by browsers" '^cache-control: public, max-age=31536000, immutable'
    expect_header "the script is compressed" '^content-encoding: (zstd|br|gzip)'
else
    bad "the page's script" "the home page names none"
fi
get /build/assets/no-such-file.js
expect_status "a missing build file is a 404" 404
expect_no_header "the 404 is not kept by browsers" '^cache-control:.*immutable'

for path in /.env /.git/config /index.php /frankenphp-worker.php /build/manifest.json; do
    get "$path"
    expect_status "$path is not served" 404
done

get /this-page-does-not-exist
expect_status "an unknown page is a 404" 404
expect_body "the 404 page is rendered on the server" 'data-server-rendered="true" id="app"><[a-z!]'

get /live
expect_status "the pages' polling address (/live)" 200
expect_header "/live may be cached for a moment" '^cache-control:.*max-age=5'
expect_no_header "/live sets no cookie" '^set-cookie:'

get /api/app/v1/session -H 'Accept: application/json'
expect_status "the app's API refuses a request without a token" 401

head -c 1500000 /dev/zero >"$WORK/large"
get /api/app/v1/links -X POST -H 'Content-Type: application/json' --data-binary "@$WORK/large"
expect_status "a request above 1 MB is refused" 413

if [ "$FAILED" = 0 ]; then echo "All checks passed."; else echo "Some checks failed."; fi
exit "$FAILED"
