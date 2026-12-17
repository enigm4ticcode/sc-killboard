#!/usr/bin/env bash
# Builds the app for macOS: build/mac.sh <version> <address of the website>
#
#   build/mac.sh 1.0.0 https://killboard.example
#
# writes dist/SC Killboard.app and dist/SC-Killboard-Mac-1.0.0.zip. It is for trying the app: Star Citizen does not run
# on a Mac, so there is nothing to find, but a Game.log copied from a PC can be picked in the app. Needs Go, Node and
# Apple's command line tools. build/practice/start.sh builds its own variant with the variables below.
set -euo pipefail

VERSION="${1:-}"
SITE="${2:-}"
if ! [[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && "$SITE" =~ ^(https://[A-Za-z0-9.:-]+|http://127\.0\.0\.1:[0-9]+)$ ]]; then
    echo "usage: $0 <version, like 1.0.0> <address of the website, like https://killboard.example>" >&2
    exit 1
fi

NAME="${APP_NAME:-SC Killboard}"
ID="${APP_ID:-com.sc-killboard.app}"
TAGS="${APP_TAGS:-production}"
ARCHITECTURES="${APP_ARCHITECTURES:-arm64 amd64}"

cd "$(dirname "$0")/.."
BUNDLE="dist/$NAME.app"
PROGRAM="$BUNDLE/Contents/MacOS/sc-killboard"

[ -d frontend/node_modules ] || (cd frontend && npm ci --no-audit --no-fund)
(cd frontend && npm run build --silent)

rm -rf "$BUNDLE"
mkdir -p "$BUNDLE/Contents/MacOS" "$BUNDLE/Contents/Resources"

export MACOSX_DEPLOYMENT_TARGET=13.0 CGO_ENABLED=1 GOOS=darwin
for architecture in $ARCHITECTURES; do
    clang="clang -arch ${architecture/amd64/x86_64}"
    GOARCH="$architecture" CC="$clang" CXX="$clang" go build -trimpath -tags "$TAGS" -o "$PROGRAM-$architecture" \
        -ldflags "-s -w -X main.version=$VERSION -X github.com/enigm4ticcode/sc-killboard/windows-app/internal/api.DefaultBaseURL=$SITE" \
        ./cmd/sc-killboard
done
lipo -create -output "$PROGRAM" "$PROGRAM"-*
rm "$PROGRAM"-*

sips -s format icns cmd/sc-killboard/icons/app.ico --out "$BUNDLE/Contents/Resources/app.icns" >/dev/null

cat >"$BUNDLE/Contents/Info.plist" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
    <key>CFBundleName</key><string>$NAME</string>
    <key>CFBundleIdentifier</key><string>$ID</string>
    <key>CFBundleExecutable</key><string>sc-killboard</string>
    <key>CFBundleIconFile</key><string>app</string>
    <key>CFBundlePackageType</key><string>APPL</string>
    <key>CFBundleShortVersionString</key><string>$VERSION</string>
    <key>CFBundleVersion</key><string>$VERSION</string>
    <key>LSMinimumSystemVersion</key><string>$MACOSX_DEPLOYMENT_TARGET</string>
    <key>LSUIElement</key><true/>
    ${APP_PLIST:-}
</dict></plist>
PLIST
plutil -lint -s "$BUNDLE/Contents/Info.plist"

# A signature without a name. macOS wants one, but still asks people who downloaded the app whether they trust it.
codesign --force --sign - "$BUNDLE"
codesign --verify --strict "$BUNDLE"

if [ "$TAGS" = production ]; then
    ditto -c -k --keepParent "$BUNDLE" "dist/SC-Killboard-Mac-$VERSION.zip"
    ls -l "dist/SC-Killboard-Mac-$VERSION.zip"
fi
