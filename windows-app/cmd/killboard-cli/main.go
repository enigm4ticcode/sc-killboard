// Command killboard-cli is the app without its window, for development. It prints every change of the status.
package main

import (
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"log"
	"log/slog"
	"os"
	"os/signal"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/game"
)

// version is set with -ldflags "-X main.version=1.0.0".
var version = "0.1.0"

func main() {
	options := engine.Options{Version: version}
	flag.StringVar(&options.BaseURL, "url", os.Getenv(api.BaseURLVariable), "address of the killboard (default $SC_KILLBOARD_URL or the built-in one)")
	flag.StringVar(&options.Folder, "data", "", "folder for settings and waiting kills (default: the app's own)")
	flag.StringVar(&options.TelemetryAddress, "telemetry", "", "address of the game's telemetry (default 127.0.0.1:2942)")
	gameDir := flag.String("game-dir", "", "look for the game in this StarCitizen folder only")
	agree := flag.Bool("agree", false, "agree to the terms of use, https://sc-killboard.com/terms; without it nothing is read or sent")
	link := flag.Bool("link", false, "connect this PC to an account")
	enableTelemetry := flag.Bool("enable-telemetry", false, "write the telemetry setting into the game's user.cfg")
	verbose := flag.Bool("v", false, "print technical messages")
	duration := flag.Duration("for", 0, "stop after this time")
	flag.Parse()

	if *gameDir != "" {
		options.GameRoots = func() []string { return []string{*gameDir} }
	}
	if *verbose {
		options.Logger = slog.New(slog.NewTextHandler(os.Stderr, nil))
	}
	options.OnStatus = func(status engine.Status) {
		line, _ := json.Marshal(status)
		fmt.Printf("%s status %s\n", time.Now().Format(time.TimeOnly), line)
	}
	options.OnKill = func(kill engine.Kill) {
		fmt.Printf("%s KILL   %s %s by %s: %s\n", time.Now().Format(time.TimeOnly), kill.Role, kill.ShipClass, kill.Killer, kill.URL)
	}

	if err := run(options, *agree, *link, *enableTelemetry, *duration); err != nil {
		log.Fatal(err)
	}
}

func run(options engine.Options, agree, link, enableTelemetry bool, duration time.Duration) error {
	ctx, cancel := signal.NotifyContext(context.Background(), os.Interrupt)
	defer cancel()
	if duration > 0 {
		ctx, cancel = context.WithTimeout(ctx, duration)
		defer cancel()
	}

	e, err := engine.New(options)
	if err != nil {
		return err
	}
	if agree {
		if err := e.AgreeToTerms(); err != nil {
			return err
		}
	}
	e.Start()
	defer e.Stop()

	if link {
		code, err := e.StartLink(ctx)
		if err != nil {
			return err
		}
		fmt.Printf("open %s and check that it shows %s\n", code.ConnectURL, code.Code)
	}
	if enableTelemetry {
		for e.Status().GameLog.Version == "" {
			select {
			case <-ctx.Done():
				return game.ErrNotTheGame
			case <-time.After(100 * time.Millisecond):
			}
		}
		if err := e.EnableTelemetry(); err != nil {
			return err
		}
	}
	<-ctx.Done()

	return nil
}
