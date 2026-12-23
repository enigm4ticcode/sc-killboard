// Command sc-killboard is the app people install: a tray icon, and a small window while somebody looks at it.
// The work is done by internal/engine; this package only shows it.
//
// Build it for release with -tags production. With -tags server the window is a page at http://localhost:8080
// instead, which is how the app can be tried without Windows (see develop.go).
package main

import (
	"context"
	"embed"
	"errors"
	"log/slog"
	"os"
	"path/filepath"
	"runtime"
	"runtime/debug"
	"slices"

	"github.com/wailsapp/wails/v3/pkg/application"

	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/update"
)

// version is set with -ldflags "-X main.version=1.0.0".
var version = "0.1.0"

// The installer and the uninstaller know this name and these arguments, see build/installer.nsi.
const (
	appName  = "SC Killboard"
	runValue = "SC-Killboard" // in the registry, for the start with Windows

	argHidden     = "--hidden"     // started by Windows: only the tray icon
	argQuit       = "--quit"       // closes the running copy
	argDisconnect = "--disconnect" // forgets the account on this PC
	argAgreed     = "--agreed"     // started by the installer, where the person has agreed to the terms of use
)

//go:embed icons/tray-*.ico
var icons embed.FS

func icon(name string) []byte {
	content, err := icons.ReadFile("icons/" + name + ".ico")
	if err != nil {
		panic(err) // the file is part of the program
	}

	return content
}

func main() {
	// The app shares the PC with a demanding game: a low priority, and never more than two cores at once.
	stayBehind()
	runtime.GOMAXPROCS(min(2, runtime.NumCPU()))

	allowForeground()
	frontend.Speak(languageOf(""))
	logger := openLog()

	s := &shell{log: logger, changed: make(chan struct{}, 1), notices: make(chan notice, 8), told: map[string]bool{}}
	s.register = s.registerWithWindows

	// When the app is running already, New hands the arguments to that copy and ends this one.
	s.app = application.New(application.Options{
		Name:     appName,
		Services: []application.Service{application.NewService(&Bridge{shell: s})},
		Assets: application.AssetOptions{
			Handler:    application.AssetFileServerFS(frontend.Page()),
			Middleware: secure,
		},
		MarshalError: marshalError,
		SingleInstance: &application.SingleInstanceOptions{
			UniqueID:               "sc-killboard",
			OnSecondInstanceLaunch: func(second application.SecondInstanceData) { s.startedAgain(second.Args) },
		},
		Mac: application.MacOptions{ActivationPolicy: application.ActivationPolicyAccessory}, // the test app, build/mac.sh
		Windows: application.WindowsOptions{
			DisableQuitOnLastWindowClosed: true,
			WebviewUserDataPath:           filepath.Join(cacheFolder(), "WebView2"),
		},
		ErrorHandler: func(err error) {
			logger.Error("window system", "error", err)
			if _, fatal := errors.AsType[*application.FatalError](err); fatal {
				showError(frontend.Text("fatal.text"))
			}
		},
		WarningHandler: func(warning string) { logger.Warn("window system", "warning", warning) },
	})
	if slices.Contains(os.Args[1:], argQuit) {
		return // nothing was running
	}

	options := engine.Options{
		Version:  version,
		Logger:   logger,
		OnStatus: func(engine.Status) { s.change() },
		OnKill:   s.announce,
		// The game runs when this happens, so the window is not where the person looks.
		OnTelemetryLost: s.telemetryLost,
		Language:        frontend.Language,
		TooOld:          func() string { return frontend.Text("kill.too_old") },
		// On this PC only: an installer has no place in a profile that travels between PCs.
		Updates: update.Downloader{Folder: filepath.Join(cacheFolder(), "updates")},
	}
	if update.Supported {
		options.StartInstaller = installUpdate
	}
	develop(&options)

	var err error
	if s.engine, err = engine.New(options); err != nil {
		logger.Error("the app cannot start", "error", err)
		showError(frontend.Text("fatal.text"))
		os.Exit(1)
	}
	if slices.Contains(os.Args[1:], argDisconnect) {
		if err := s.engine.Disconnect(context.Background()); err != nil {
			logger.Error("the saved connection cannot be removed", "error", err)
		}
		return
	}

	if slices.Contains(os.Args[1:], argAgreed) {
		s.agreed()
	}

	frontend.Speak(languageOf(s.engine.Status().LanguageChoice))
	s.hidden = slices.Contains(os.Args[1:], argHidden)
	rest(s.hidden)
	if err := s.app.Run(); err != nil {
		logger.Error("the app cannot run", "error", err)
		showError(frontend.Text("fatal.text"))
	}
	s.engine.Stop()
}

// cacheFolder is for files the app can do without: its log, the browser's cache and downloaded updates.
func cacheFolder() string {
	base, err := os.UserCacheDir()
	if err != nil {
		base = os.TempDir()
	}

	return filepath.Join(base, appName)
}

// openLog opens the app's own log. It holds technical messages only, no names, ids or codes. A crash ends up there too.
func openLog() *slog.Logger {
	const enough = 1 << 20
	path := filepath.Join(cacheFolder(), "app.log")
	mode := os.O_CREATE | os.O_WRONLY | os.O_APPEND
	if info, err := os.Stat(path); err == nil && info.Size() > enough {
		mode |= os.O_TRUNC
	}

	if err := os.MkdirAll(cacheFolder(), 0o700); err != nil {
		return slog.New(slog.DiscardHandler)
	}
	file, err := os.OpenFile(path, mode, 0o600)
	if err != nil {
		return slog.New(slog.DiscardHandler)
	}
	_ = debug.SetCrashOutput(file, debug.CrashOptions{}) // without it only the crash report is missing

	return slog.New(slog.NewTextHandler(file, nil))
}
