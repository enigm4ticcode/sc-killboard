package main

import "github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"

// mood is the state of the app in one word. The tray icons and some texts are named after it.
type mood string

const (
	recording mood = "recording"
	waiting   mood = "waiting"
	attention mood = "attention"
)

func moodOf(status engine.Status) mood {
	switch {
	case status.Problem != nil && !status.Problem.Optional, status.Account.State != engine.Connected:
		return attention
	case status.GameRunning && status.GameLog.State == engine.LogReading:
		return recording
	default:
		return waiting
	}
}

// State is what the page shows.
type State struct {
	engine.Status
	Mood    mood   `json:"mood"`
	Version string `json:"version"`
}

func (s *shell) state(status engine.Status) State {
	return State{Status: status, Mood: moodOf(status), Version: version}
}
