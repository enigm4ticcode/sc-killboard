package main

import (
	"slices"
	"strings"
	"testing"

	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/age"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
)

func TestKillNotice(t *testing.T) {
	kill := killNotice(engine.Kill{Key: "a", Role: api.RoleKiller, ShipClass: "RSI_Mantis"})
	if kill.id != "a" || kill.title != "Kill recorded: RSI Mantis" {
		t.Errorf("a kill is announced as %+v", kill)
	}

	loss := killNotice(engine.Kill{Role: api.RoleVictim, ShipClass: "AEGS_Gladius", Killer: "Test-Maru"})
	if loss.title != "Ship lost: AEGS Gladius" || loss.text != "Destroyed by Test-Maru." {
		t.Errorf("a loss is announced as %+v", loss)
	}
}

func TestAProblemThatKeepsKillsFromTheBoardIsSaidOnce(t *testing.T) {
	s := &shell{notices: make(chan notice, 8), told: map[string]bool{}}
	status := func(code string) engine.Status {
		return engine.Status{SetupDone: true, Problem: &engine.Problem{Code: code}}
	}
	said := func(status engine.Status) (titles []string) {
		s.tellAboutProblem(status)
		for len(s.notices) > 0 {
			n := <-s.notices
			if want := map[bool]string{false: "notify.problem_text", true: "notify.banned_text"}[strings.HasSuffix(status.Problem.Code, "banned")]; n.text != frontend.Text(want) {
				t.Errorf("%q says %q", n.title, n.text)
			}
			titles = append(titles, n.title)
		}
		return titles
	}

	setup, update := status(engine.ProblemNameTaken), status(engine.ProblemNameTaken)
	setup.SetupDone = false
	update.Update = &engine.Update{Forced: true}
	for name, quiet := range map[string]engine.Status{
		"no problem":           {SetupDone: true},
		"the first start":      setup,
		"a forced update":      update,
		"the game not found":   status(engine.ProblemGameNotFound),
		"not connected":        status(engine.ProblemNotConnected),
		"offline":              status(engine.ProblemOffline),
		"never asked":          status(engine.ProblemTerms),
		"telemetry is not on":  status(engine.ProblemTelemetryOff),
		"telemetry went quiet": status(engine.ProblemTelemetryLost),
	} {
		if got := said(quiet); got != nil {
			t.Errorf("%s: said %q", name, got)
		}
	}

	changed := status(engine.ProblemTerms)
	changed.Terms.Changed = true
	if got := said(changed); !slices.Equal(got, []string{"The terms of use have changed"}) {
		t.Errorf("new terms: said %q", got)
	}

	child := status(engine.ProblemTerms)
	child.Terms.Age = age.Child
	for account, text := range map[string]string{
		"": "consent.child_text", engine.AccountDeleting: "consent.child_deleting", engine.AccountDeleted: "consent.child_deleted",
	} {
		child.Terms.Account = account
		if n, wanted := problemNotice(child); !wanted || n.title != "You must be at least 13 to use SC Killboard" || n.text != frontend.Text(text) {
			t.Errorf("a child: said %+v, %v", n, wanted)
		}
	}

	for code, title := range map[string]string{
		engine.ProblemReconnect:        "Connect this PC again",
		engine.ProblemBanned:           "Your account is banned",
		engine.ProblemPilotBanned:      "This pilot is banned",
		engine.ProblemNameTaken:        "Is this pilot yours?",
		engine.ProblemLogUnknown:       "Game.log has changed",
		engine.ProblemLogNotUnderstood: "Your kills are on hold",
		engine.ProblemLogUnreadable:    "Windows blocks Game.log",
	} {
		if got := said(status(code)); !slices.Equal(got, []string{title}) {
			t.Errorf("%s: said %q", code, got)
		}
		// The next session's log clears some of them, and they come back.
		if got := slices.Concat(said(status(code)), said(engine.Status{SetupDone: true}), said(status(code))); got != nil {
			t.Errorf("%s: said again %q", code, got)
		}
	}
}

func TestEveryMoodHasIconsAndTexts(t *testing.T) {
	for _, m := range []mood{recording, waiting, attention} {
		light, dark := trayIcons(m) // panics without the file
		if len(light) == 0 || len(dark) == 0 {
			t.Errorf("%s has no icon", m)
		}
	}
}
