package main

import (
	"errors"
	"fmt"
	"io/fs"
	"net/http"
	"net/http/httptest"
	"net/url"
	"testing"

	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/game"
)

func TestErrorCodesHaveTexts(t *testing.T) {
	for want, err := range map[string]error{
		"offline":        &url.Error{Op: "Post", URL: "https://killboard.invalid", Err: errors.New("no such host")},
		"busy":           &api.RateLimitedError{},
		"not_the_game":   game.ErrNotTheGame,
		"no_game_folder": engine.ErrNoGameFolder,
		"not_allowed":    &fs.PathError{Op: "open", Path: "user.cfg", Err: fs.ErrPermission},
		"other":          errors.New("anything"),
	} {
		if got := errorCode(fmt.Errorf("wrapped: %w", err)); got != want {
			t.Errorf("%v is %q, want %q", err, got, want)
		}
		if key := "error." + want; frontend.Text(key) == key {
			t.Errorf("there is no text %s", key)
		}
	}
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
