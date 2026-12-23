// Package settings keeps the person's choices in a small JSON file.
package settings

import (
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"path/filepath"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/files"
)

// Settings are the choices a person can make in the app, and what the app has to remember.
type Settings struct {
	// GameLogPath is the Game.log picked by hand. Empty means that the app finds it.
	GameLogPath string `json:"game_log_path"`
	// LogOnly means that the game's telemetry is not used at all.
	LogOnly bool `json:"log_only"`
	// TelemetryAllowed means that the site lets the apps use the game's telemetry. Without the site's word Game.log is
	// the only source for everybody. It is kept for the next start, when the site may not answer at once.
	TelemetryAllowed bool `json:"telemetry_allowed,omitempty"`
	// TelemetryPaused means that the game's telemetry is switched on and did not answer, so the app stopped asking until
	// the person asks it to try again. Game.log is the only source meanwhile.
	TelemetryPaused  bool `json:"telemetry_paused,omitempty"`
	StartWithWindows bool `json:"start_with_windows"`
	Notifications    bool `json:"notifications"`
	// Language is the code of the language the person chose. Empty means that the app speaks the language of Windows.
	Language string `json:"language,omitempty"`
	// AgreedTerms is the date of the terms of use the person agreed to in this app, such as "2026-12-23". Empty means that
	// they have not, and then the app neither reads nor sends anything.
	AgreedTerms string `json:"agreed_terms,omitempty"`
	// ParentAgreedTerms is the same date once a parent or guardian has agreed, for somebody who is under 18 as far as
	// Windows knows. What Windows said is not kept.
	ParentAgreedTerms string `json:"parent_agreed_terms,omitempty"`
	// SetupDone means that the person has been through the first start.
	SetupDone bool `json:"setup_done"`
	// ToldAboutTray means that the person knows that the app goes on without its window.
	ToldAboutTray bool `json:"told_about_tray"`
	// ToldUpdate is the newest version a notification has said is ready; ToldForcedUpdate the one it said is needed.
	ToldUpdate       string `json:"told_update,omitempty"`
	ToldForcedUpdate string `json:"told_forced_update,omitempty"`
}

func defaults() Settings {
	return Settings{StartWithWindows: true, Notifications: true}
}

// Folder is where the app keeps its files: %APPDATA%\SC Killboard.
func Folder() (string, error) {
	base, err := os.UserConfigDir()
	if err != nil {
		return "", err
	}

	return filepath.Join(base, "SC Killboard"), nil
}

// Load reads the settings. A missing or broken file means the defaults: a person must never be locked out of
// the app by it. Only a file that exists and cannot be opened is an error.
func Load(path string) (Settings, error) {
	content, err := files.Read(path)
	if errors.Is(err, fs.ErrNotExist) {
		return defaults(), nil
	}
	if err != nil {
		return defaults(), err
	}

	loaded := defaults()
	if err := json.Unmarshal(content, &loaded); err != nil {
		return defaults(), nil
	}

	return loaded, nil
}

// Save writes the settings.
func Save(path string, settings Settings) error {
	content, err := json.MarshalIndent(settings, "", "  ")
	if err != nil {
		return err
	}

	return files.WriteAtomic(path, content)
}
