#!/bin/sh
# Builds the installer: build/build.sh <version> <address of the website>
#
#   build/build.sh 1.0.0 https://killboard.example
#
# writes dist/SC-Killboard-Setup-1.0.0.exe. It only needs Docker.
set -eu

version=${1:-}
site=${2:-}
if ! printf '%s' "$version" | grep -Eqx '[0-9]+\.[0-9]+\.[0-9]+' || ! printf '%s' "$site" | grep -Eqx 'https://[A-Za-z0-9.:-]+'; then
    echo "usage: $0 <version, like 1.0.0> <address of the website, like https://killboard.example>" >&2
    exit 1
fi

cd "$(dirname "$0")/.."
docker build --file build/Dockerfile --build-arg "VERSION=$version" --build-arg "SITE=$site" --output type=local,dest=dist .
ls -l "dist/SC-Killboard-Setup-$version.exe"
