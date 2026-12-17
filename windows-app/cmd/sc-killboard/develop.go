//go:build !production

package main

import (
	"os"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
)

// develop lets a development build run beside cmd/fakegame instead of the game:
//
//	go run ./cmd/fakegame -dir /tmp/game -telemetry 127.0.0.1:29420
//	SC_KILLBOARD_DATA=/tmp/app SC_KILLBOARD_GAME_DIR=/tmp/game/StarCitizen SC_KILLBOARD_TELEMETRY=127.0.0.1:29420 \
//	    SC_KILLBOARD_URL=http://localhost:8000 go run -tags server ./cmd/sc-killboard
func develop(options *engine.Options) {
	options.BaseURL = os.Getenv(api.BaseURLVariable)
	options.Folder = os.Getenv("SC_KILLBOARD_DATA")
	options.TelemetryAddress = os.Getenv("SC_KILLBOARD_TELEMETRY")
	if folder := os.Getenv("SC_KILLBOARD_GAME_DIR"); folder != "" {
		options.GameRoots = func() []string { return []string{folder} }
		options.GameRunning = func() bool { return true }
	}
}
