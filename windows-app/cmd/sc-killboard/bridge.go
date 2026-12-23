package main

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/url"
	"path/filepath"

	"github.com/wailsapp/wails/v3/pkg/application"

	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/game"
)

var (
	errNoPage     = errors.New("there is no page to show")
	errNoLanguage = errors.New("the app does not speak this language")
)

// Bridge is what the page in the window can ask for; frontend/src/bridge.ts is the other end. Its methods return
// nothing but an error, because every result shows in the State.
type Bridge struct{ shell *shell }

// ServiceStartup is called by Wails when the app starts.
func (b *Bridge) ServiceStartup(context.Context, application.ServiceOptions) error {
	b.shell.start()

	return nil
}

// State is the current state. Later ones arrive as "state" events.
func (b *Bridge) State() State { return b.shell.state(b.shell.engine.Status()) }

// AgreeToTerms remembers that the person has agreed to the terms of use. Only then does the app read or send anything.
func (b *Bridge) AgreeToTerms() error { return b.shell.engine.AgreeToTerms() }

// DeclineTerms ends the app: without the agreement it can do nothing.
func (b *Bridge) DeclineTerms() { go b.shell.app.Quit() }

// Connect gets a code and opens the page where the person approves it. While a code is good it opens that page again.
func (b *Bridge) Connect(ctx context.Context) error {
	link, err := b.shell.engine.StartLink(ctx)
	if _, tooOld := errors.AsType[*api.UpdateRequiredError](err); tooOld {
		return nil // the state says so
	}
	if err != nil {
		return err
	}

	return b.shell.openPage(link.ConnectURL)
}

// Update installs the newest version: the app downloads it, checks it and starts its installer, which closes the
// app and opens the new version. The state follows every step.
func (b *Bridge) Update() error { return b.shell.engine.Update() }

// Disconnect forgets the account on this PC.
func (b *Bridge) Disconnect(ctx context.Context) error { return b.shell.engine.Disconnect(ctx) }

// ChooseGameLog lets the person pick the game's folder. The name is older: it was the file once.
func (b *Bridge) ChooseGameLog() error {
	// A folder, because Game.log is there only once the game has run. Any folder of the game will do: the one with
	// the channels, a channel, or the folder above.
	dialog := b.shell.app.Dialog.OpenFile().
		SetTitle(frontend.Text("action.choose")).
		CanChooseDirectories(true).
		CanChooseFiles(false)
	if window, found := b.shell.app.Window.GetByName(windowName); found {
		dialog.AttachToWindow(window)
	}
	if path := b.shell.engine.Status().GameLog.Path; path != "" {
		dialog.SetDirectory(filepath.Dir(filepath.Dir(path)))
	}

	path, err := dialog.PromptForSingleSelection()
	if err != nil && err.Error() != "cancelled by user" { // Wails keeps this error to itself
		return err
	}
	if path == "" {
		return nil
	}

	return b.shell.engine.SetGameLogPath(path)
}

// FindGame goes back to looking for the game.
func (b *Bridge) FindGame() error { return b.shell.engine.UseAutomaticPath() }

// EnableTelemetry writes the setting into the game's user.cfg.
func (b *Bridge) EnableTelemetry() error { return b.shell.engine.EnableTelemetry() }

// RetryTelemetry asks the game for its telemetry again, after the app stopped asking because it did not answer.
func (b *Bridge) RetryTelemetry() error { return b.shell.engine.RetryTelemetry() }

// FinishSetup ends the first start.
func (b *Bridge) FinishSetup() error {
	if err := b.shell.engine.FinishSetup(); err != nil {
		return err
	}

	return b.shell.startWithWindows()
}

// SetStartWithWindows makes Windows start the app, or not. It does so at once, also during the first start: the person
// has answered, and may close the window before the last step.
func (b *Bridge) SetStartWithWindows(on bool) error {
	if err := b.shell.engine.SetStartWithWindows(on); err != nil {
		return err
	}

	return b.shell.register(on)
}

// SetLogOnly leaves the game's telemetry out, or uses it again.
func (b *Bridge) SetLogOnly(on bool) error { return b.shell.engine.SetLogOnly(on) }

// SetNotifications switches notifications on or off.
func (b *Bridge) SetNotifications(on bool) error { return b.shell.engine.SetNotifications(on) }

// SetLanguage changes the language of the app; "" is the language of Windows.
func (b *Bridge) SetLanguage(code string) error {
	if code != "" && !frontend.Speaks(code) {
		return errNoLanguage
	}

	return b.shell.engine.SetLanguage(code)
}

// OpenPage shows one of the pages the state knows, or one that is always there, in the browser. The page in the window
// never names an address.
func (b *Bridge) OpenPage(which string) error {
	status := b.shell.engine.Status()
	switch {
	case which == "kills":
		return b.shell.openPage(status.Account.KillsURL)
	case which == "problem" && status.Problem != nil:
		return b.shell.openPage(status.Problem.URL)
	case which == "update" && status.Update != nil:
		return b.shell.openPage(status.Update.URL)
	case which == "terms", which == "legal":
		return b.shell.openPage(b.shell.engine.Page("/" + which))
	default:
		return errNoPage
	}
}

// OpenKill shows one kill of the list in the browser.
func (b *Bridge) OpenKill(key string) error {
	for _, kill := range b.shell.engine.Status().Kills {
		if kill.Key == key {
			return b.shell.openPage(kill.URL)
		}
	}

	return errNoPage
}

// errorCode names the text "error.<code>" that tells a person what went wrong.
func errorCode(err error) string {
	_, limited := errors.AsType[*api.RateLimitedError](err)
	_, failed := errors.AsType[*api.StatusError](err)
	_, unreachable := errors.AsType[*url.Error](err)

	switch {
	case limited, failed:
		return "busy"
	case unreachable:
		return "offline"
	case errors.Is(err, game.ErrNotTheGame):
		return "not_the_game"
	case errors.Is(err, engine.ErrNoGameFolder):
		return "no_game_folder"
	case errors.Is(err, engine.ErrFolderNotWritable):
		return "not_allowed"
	default:
		return "other"
	}
}

func marshalError(err error) []byte {
	code, _ := json.Marshal(errorCode(err)) // a string always has JSON

	return code
}

// secure allows the page its own files and nothing else.
func secure(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Security-Policy", "default-src 'none'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'")
		w.Header().Set("X-Content-Type-Options", "nosniff")
		next.ServeHTTP(w, r)
	})
}
