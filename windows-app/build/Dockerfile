# Builds the installer. Run it with build/build.sh; nothing but Docker is needed.

# Where the installer takes the app from: app-files builds it here; given-files takes the build context "given",
# which build/build.sh pack points at dist/app/, where a release puts the app after signing it.
ARG APP_FILES=app-files

FROM --platform=$BUILDPLATFORM node:24-trixie-slim@sha256:dba4ec110a0d6a2f5c030319586a231e634325e344b80577e25f9cbf303aa6f7 AS page
WORKDIR /src/frontend
COPY frontend/package.json frontend/package-lock.json frontend/.npmrc ./
RUN npm ci
COPY frontend ./
RUN npm run build

FROM --platform=$BUILDPLATFORM golang:1.27.5-trixie@sha256:0927a69e8e51ee2a7c8a9eebd81faf0dc9b363f3192a7e84f8c9b41635565f3c AS app
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY . .
COPY --from=page /src/frontend/dist frontend/dist
ARG VERSION SITE
RUN go run ./build/resources "$VERSION"
RUN CGO_ENABLED=0 GOOS=windows GOARCH=amd64 go build -trimpath -tags production -o "/out/SC Killboard.exe" \
    -ldflags "-s -w -H windowsgui -X main.version=$VERSION -X github.com/enigm4ticcode/sc-killboard/windows-app/internal/api.DefaultBaseURL=$SITE" \
    ./cmd/sc-killboard
# Microsoft's small downloader for WebView2, as it comes with Wails
RUN cp "$(go list -m -f '{{.Dir}}' github.com/wailsapp/wails/v3)/internal/commands/webview2/MicrosoftEdgeWebview2Setup.exe" /out/

FROM --platform=$BUILDPLATFORM debian:trixie-slim@sha256:8aa5a7bf5a1955bddbe7d74fcdd0b91ab30e74362a8b73af672b0481b35b44a0 AS nsis
# NSIS's version is fixed, so that the same source gives the same installer. When Debian replaces it, the build stops
# here: raise both numbers to the new version.
RUN apt-get update && apt-get install --yes --no-install-recommends nsis=3.11-1 nsis-common=3.11-1
# Its plug-ins are not signed, so the installer must not carry one (see installer.nsi).
RUN find /usr/share/nsis/Plugins -name '*.dll' -delete

# The uninstaller on its own, so that a release can sign it as it signs the app (see installer.nsi). makensis writes it
# while it makes an installer, which is not kept.
FROM nsis AS uninstaller
WORKDIR /src
COPY --from=app /out/ ./
COPY --from=app /src/cmd/sc-killboard/icons/app.ico ./
COPY --from=app /src/build/texts/ ./
COPY build/installer.nsi ./
ARG VERSION
RUN mkdir /out && makensis -V3 -WX "-DVERSION=$VERSION" -DUNINSTALLER_OUT=/out/uninstall.exe installer.nsi \
    && chmod 644 /out/uninstall.exe

# The files the installer packs: the app, its uninstaller, WebView2's setup program, the installer's texts and the icon.
FROM scratch AS app-files
COPY --from=app /out/ /
COPY --from=uninstaller /out/uninstall.exe /
COPY --from=app /src/cmd/sc-killboard/icons/app.ico /
COPY --from=app /src/build/texts/ /

FROM scratch AS given-files
COPY --from=given / /

FROM ${APP_FILES} AS files

FROM nsis AS installer
WORKDIR /src
COPY --from=files / ./
COPY build/installer.nsi ./
ARG VERSION
RUN makensis -V3 -WX "-DVERSION=$VERSION" installer.nsi

FROM scratch
COPY --from=installer /src/SC-Killboard-Setup-*.exe /
