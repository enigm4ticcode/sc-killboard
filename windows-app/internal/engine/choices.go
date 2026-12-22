package engine

import (
	"errors"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/game"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/settings"
)

// ErrNoGameFolder means that the app does not know yet which folder and version of the game to set up.
var ErrNoGameFolder = errors.New("start the game once, so that the app can find it")

// SetGameLogPath uses a Game.log, a channel's folder or the StarCitizen folder picked by hand. A channel, or its
// Game.log, stands for all channels beside it. It returns game.ErrNotTheGame, and changes nothing, when the path is
// none of these.
func (e *Engine) SetGameLogPath(path string) error {
	if _, err := game.LogFor(path); err != nil {
		return err
	}

	return e.choose(func(s *settings.Settings) { s.GameLogPath = game.AllChannels(path) })
}

// UseAutomaticPath lets the app find the game by itself again.
func (e *Engine) UseAutomaticPath() error {
	return e.choose(func(s *settings.Settings) { s.GameLogPath = "" })
}

// SetLogOnly makes Game.log the only source, or lets the telemetry add the ship and the place again. Either way
// the telemetry is asked for afresh once it may be used.
func (e *Engine) SetLogOnly(on bool) error {
	return e.choose(func(s *settings.Settings) { s.LogOnly, s.TelemetryPaused = on, false })
}

// RetryTelemetry asks the game for its telemetry again, after the app stopped asking because it did not answer.
func (e *Engine) RetryTelemetry() error {
	return e.choose(func(s *settings.Settings) { s.TelemetryPaused = false })
}

// SetNotifications switches OnKill on or off.
func (e *Engine) SetNotifications(on bool) error {
	return e.choose(func(s *settings.Settings) { s.Notifications = on })
}

// SetStartWithWindows remembers the choice. Registering the app with Windows is the shell's job.
func (e *Engine) SetStartWithWindows(on bool) error {
	return e.choose(func(s *settings.Settings) { s.StartWithWindows = on })
}

// SetLanguage remembers the language of the window, "" for the one of Windows. Speaking it is the shell's job.
func (e *Engine) SetLanguage(code string) error {
	return e.choose(func(s *settings.Settings) { s.Language = code })
}

// FinishSetup remembers that the person has been through the first start.
func (e *Engine) FinishSetup() error {
	return e.choose(func(s *settings.Settings) { s.SetupDone = true })
}

// TellAboutTray is true once in the life of an installation: when the person should hear that the app goes on
// without its window.
func (e *Engine) TellAboutTray() bool {
	e.mu.Lock()
	told := e.settings.ToldAboutTray
	e.mu.Unlock()

	return !told && e.choose(func(s *settings.Settings) { s.ToldAboutTray = true }) == nil
}

// choose changes the settings and saves them. A choice that cannot be saved is not made.
func (e *Engine) choose(change func(*settings.Settings)) error {
	e.mu.Lock()
	chosen := e.settings
	change(&chosen)
	err := settings.Save(e.settingsPath(), chosen)
	if err == nil {
		e.settings = chosen
	}
	e.mu.Unlock()
	if err != nil {
		return err
	}

	signal(e.look)
	e.change()

	return nil
}

// EnableTelemetry switches the game's telemetry on from its next start. It changes one line in the game's
// user.cfg and keeps a copy of the file. Call it only when the person asked for it.
func (e *Engine) EnableTelemetry() error {
	e.mu.Lock()
	folder, release := e.gameFolder, e.tracker.Release()
	e.mu.Unlock()
	if folder == "" || release == "" {
		return ErrNoGameFolder
	}

	if err := game.EnableTelemetry(folder, release); err != nil {
		return err
	}
	e.checkTelemetrySetting()

	// It answers after the game's restart, and the app asks for it then. Should this not be saved, the person can
	// still ask again.
	_ = e.RetryTelemetry()

	return nil
}
