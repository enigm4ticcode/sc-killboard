package main

import (
	"testing"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
)

func TestMood(t *testing.T) {
	connected := engine.Account{State: engine.Connected}
	reading := engine.GameLog{State: engine.LogReading}

	for name, test := range map[string]struct {
		status engine.Status
		want   mood
	}{
		"playing":                 {engine.Status{Account: connected, GameLog: reading, GameRunning: true}, recording},
		"not playing":             {engine.Status{Account: connected, GameLog: reading}, waiting},
		"playing, no log yet":     {engine.Status{Account: connected, GameRunning: true}, waiting},
		"the game loads":          {engine.Status{Account: connected, GameLog: reading, GameRunning: true, GameStarting: true}, starting},
		"loads, no log yet":       {engine.Status{Account: connected, GameRunning: true, GameStarting: true}, starting},
		"loads, with a problem":   {engine.Status{Account: connected, GameLog: reading, GameRunning: true, GameStarting: true, Problem: &engine.Problem{Code: "reconnect"}}, attention},
		"a problem":               {engine.Status{Account: connected, GameLog: reading, GameRunning: true, Problem: &engine.Problem{Code: "reconnect"}}, attention},
		"something small":         {engine.Status{Account: connected, GameLog: reading, GameRunning: true, Problem: &engine.Problem{Code: "offline", Optional: true}}, recording},
		"waiting for the browser": {engine.Status{Account: engine.Account{State: engine.Linking}}, attention},
	} {
		t.Run(name, func(t *testing.T) {
			if got := moodOf(test.status); got != test.want {
				t.Errorf("got %s, want %s", got, test.want)
			}
		})
	}
}

func TestLanguageOf(t *testing.T) {
	if got := languageOf("ko"); got != "ko" {
		t.Errorf("the person chose Korean and gets %s", got)
	}
	if got, want := languageOf("xx"), languageOf(""); got != want {
		t.Errorf("a language the app does not have gives %s instead of the one of Windows, %s", got, want)
	}
}
