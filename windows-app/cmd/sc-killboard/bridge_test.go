package main

import (
	"errors"
	"fmt"
	"io/fs"
	"net/http"
	"net/http/httptest"
	"net/url"
	"slices"
	"testing"

	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/game"
	"github.com/wailsapp/wails/v3/pkg/application"
)

func TestErrorCodesHaveTexts(t *testing.T) {
	for want, err := range map[string]error{
		"offline":        &url.Error{Op: "Post", URL: "https://killboard.invalid", Err: errors.New("no such host")},
		"busy":           &api.RateLimitedError{},
		"not_the_game":   game.ErrNotTheGame,
		"no_game_folder": engine.ErrNoGameFolder,
		"not_allowed":    engine.ErrFolderNotWritable,
		// The text for not_allowed is about the game's folder. This is one of the app's own files.
		"other": &fs.PathError{Op: "open", Path: "settings.json", Err: fs.ErrPermission},
	} {
		if got := errorCode(fmt.Errorf("wrapped: %w", err)); got != want {
			t.Errorf("%v is %q, want %q", err, got, want)
		}
		if key := "error." + want; frontend.Text(key) == key {
			t.Errorf("there is no text %s", key)
		}
	}
}

// Somebody may answer the question and close the window before the last step of the first start. The answer counts, and
// without one nothing is registered.
func TestTheStartWithWindowsIsRegisteredAsSoonAsThePersonAnswers(t *testing.T) {
	core, err := engine.New(engine.Options{Version: "1.0.0", Folder: t.TempDir(), BaseURL: "https://killboard.invalid"})
	if err != nil {
		t.Fatal(err)
	}
	var registered []bool
	s := &shell{engine: core, register: func(on bool) error { registered = append(registered, on); return nil }}
	bridge := &Bridge{shell: s}
	expect := func(want ...bool) {
		t.Helper()
		if !slices.Equal(registered, want) {
			t.Fatalf("registered %v, want %v", registered, want)
		}
		registered = nil
	}

	if err := s.startWithWindows(); err != nil { // as each start of the app does
		t.Fatal(err)
	}
	expect()

	for _, answer := range []bool{true, false} {
		if err := bridge.SetStartWithWindows(answer); err != nil {
			t.Fatal(err)
		}
		expect(answer)
	}

	if err := bridge.FinishSetup(); err != nil {
		t.Fatal(err)
	}
	expect(false)
	if err := s.startWithWindows(); err != nil {
		t.Fatal(err)
	}
	expect(false)
}

func TestThePageMayOnlyLoadItsOwnFiles(t *testing.T) {
	recorder := httptest.NewRecorder()
	secure(http.NotFoundHandler()).ServeHTTP(recorder, httptest.NewRequest(http.MethodGet, "/", nil))

	if got := recorder.Header().Get("Content-Security-Policy"); got == "" {
		t.Error("the page has no security policy")
	}
}

func TestAForcedUpdateWaitsForTheEndOfTheGame(t *testing.T) {
	usual := engine.Status{Update: &engine.Update{Version: "1.10.0"}}
	forcedNow := engine.Status{Update: &engine.Update{Version: "1.10.0", Forced: true}}
	inGame := func(s engine.Status) engine.Status { s.GameRunning = true; return s }

	for name, test := range map[string]struct {
		before, now engine.Status
		open, tell  bool
	}{
		"forced outside the game":      {before: usual, now: forcedNow, open: true},
		"forced during a game":         {before: inGame(usual), now: inGame(forcedNow), tell: true},
		"the game ends":                {before: inGame(forcedNow), now: forcedNow, open: true},
		"still forced":                 {before: forcedNow, now: forcedNow},
		"still in the game":            {before: inGame(forcedNow), now: inGame(forcedNow)},
		"forced at the start":          {before: engine.Status{}, now: forcedNow, open: true},
		"an update that is not forced": {before: engine.Status{}, now: usual},
		"no longer forced":             {before: forcedNow, now: usual},
	} {
		if open, tell := whenForced(test.before, test.now); open != test.open || tell != test.tell {
			t.Errorf("%s: open %v, tell %v", name, open, tell)
		}
	}
}

func TestTheStartWithWindowsIsWrittenOnlyOnce(t *testing.T) {
	const run = `HKCU\Software\Microsoft\Windows\CurrentVersion\Run\`
	for name, test := range map[string]struct {
		status application.AutostartStatus
		want   bool
	}{
		"nothing there":      {application.AutostartStatus{}, false},
		"there":              {application.AutostartStatus{Enabled: true, Path: run + "SC-Killboard"}, true},
		"under another name": {application.AutostartStatus{Enabled: true, Path: run + "Old-SC-Killboard"}, false},
	} {
		if got := isRegistered(test.status); got != test.want {
			t.Errorf("%s: got %v", name, got)
		}
	}
}
