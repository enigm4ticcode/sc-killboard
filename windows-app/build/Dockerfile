# Builds the installer. Run it with build/build.sh; nothing but Docker is needed.

FROM --platform=$BUILDPLATFORM node:25-trixie-slim@sha256:aabbe39553d15ede8a97cc60c9e1a97034ff772afcf696ea42b94e7f5f2ec71b AS page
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

FROM --platform=$BUILDPLATFORM debian:trixie-slim@sha256:8aa5a7bf5a1955bddbe7d74fcdd0b91ab30e74362a8b73af672b0481b35b44a0 AS installer
RUN apt-get update && apt-get install --yes --no-install-recommends nsis
WORKDIR /src
COPY --from=app /out ./
COPY --from=app /src/build/notice.txt /src/cmd/sc-killboard/icons/app.ico ./
COPY build/installer.nsi ./
ARG VERSION
RUN makensis -V3 -WX "-DVERSION=$VERSION" installer.nsi

FROM scratch
COPY --from=installer /src/SC-Killboard-Setup-*.exe /
