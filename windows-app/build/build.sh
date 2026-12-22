#!/bin/sh
# Builds the installer. It only needs Docker.
#
#   build/build.sh 1.0.0 https://killboard.example
#
# writes dist/SC-Killboard-Setup-1.0.0.exe. A release builds it in two steps, so that the app can be signed before
# the installer packs it:
#
#   build/build.sh app 1.0.0 https://killboard.example    writes the files the installer packs into dist/app/:
#                                                         the app and its uninstaller, which a release signs
#   build/build.sh pack 1.0.0                             packs dist/app/ into dist/SC-Killboard-Setup-1.0.0.exe
set -eu

step=all
case "${1:-}" in app | pack) step=$1; shift ;; esac
version=${1:-}
site=${2:-}
usage() {
    echo "usage: $0 [app] <version, like 1.0.0> <address of the website, like https://killboard.example>" >&2
    echo "       $0 pack <version, like 1.0.0>" >&2
    exit 1
}
printf '%s' "$version" | grep -Eqx '[0-9]+\.[0-9]+\.[0-9]+' || usage
if [ "$step" != pack ]; then
    printf '%s' "$site" | grep -Eqx 'https://[A-Za-z0-9.:-]+' || usage
fi

cd "$(dirname "$0")/.."
case "$step" in
    all)
        docker build --file build/Dockerfile --build-arg "VERSION=$version" --build-arg "SITE=$site" --output type=local,dest=dist .
        ;;
    app)
        rm -rf dist/app
        docker build --file build/Dockerfile --target app-files --build-arg "VERSION=$version" --build-arg "SITE=$site" --output type=local,dest=dist/app .
        ls -l dist/app
        exit 0
        ;;
    pack)
        [ -f "dist/app/SC Killboard.exe" ] && [ -f dist/app/uninstall.exe ] || { echo "dist/app/ has no app or no uninstaller: run $0 app first" >&2; exit 1; }
        docker build --file build/Dockerfile --build-context given=dist/app --build-arg APP_FILES=given-files --build-arg "VERSION=$version" --output type=local,dest=dist .
        ;;
esac
ls -l "dist/SC-Killboard-Setup-$version.exe"
