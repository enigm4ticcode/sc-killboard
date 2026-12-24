package main

import (
	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
)

// mood is the state of the app in one word. The tray icons and some texts are named after it.
type mood string

const (
	recording mood = "recording"
	starting  mood = "starting" // the game loads
	waiting   mood = "waiting"
	attention mood = "attention"
)

func moodOf(status engine.Status) mood {
	switch {
	case status.Problem != nil && !status.Problem.Optional, status.Account.State != engine.Connected:
		return attention
	case status.GameStarting:
		return starting
	case status.GameRunning && status.GameLog.State == engine.LogReading:
		return recording
	default:
		return waiting
	}
}

// State is what the page shows.
type State struct {
	engine.Status
	Mood     mood   `json:"mood"`
	Version  string `json:"version"`
	Language string `json:"language"` // the one to speak, whoever chose it
}

func (s *shell) state(status engine.Status) State {
	return State{Status: status, Mood: moodOf(status), Version: version, Language: languageOf(status.LanguageChoice)}
}

// languageOf is the language the person chose, or else the closest one to the language of Windows.
func languageOf(choice string) string {
	if frontend.Speaks(choice) {
		return choice
	}

	return frontend.Closest(systemLanguages())
}
