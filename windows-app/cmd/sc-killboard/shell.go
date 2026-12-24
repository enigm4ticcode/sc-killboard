package main

import (
	"log/slog"
	"runtime"
	"runtime/debug"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/wailsapp/wails/v3/pkg/application"
	"github.com/wailsapp/wails/v3/pkg/events"

	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/age"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
)

const (
	windowName = "main"
	// The window's browser processes need a moment to end.
	settleAfter = 3 * time.Second
)

// shell is everything a person sees: the tray icon, the window and the notifications.
type shell struct {
	app    *application.App
	engine *engine.Engine
	log    *slog.Logger
	hidden bool // start without the window

	// register makes Windows start the app, or not. It is registerWithWindows, except in tests.
	register func(on bool) error

	changed chan struct{} // there is a new status to show
	notices chan notice
	told    map[string]bool // the problems a notification has named; only paint uses it

	opening sync.Mutex // one window, however fast somebody clicks
}

// start runs on the main thread, before its loop does.
func (s *shell) start() {
	go s.notify(s.startNotifications())

	s.engine.Start()
	if err := s.startWithWindows(); err != nil {
		s.log.Error("the app cannot be registered to start with Windows", "error", err)
	}

	go func() {
		application.InvokeSync(func() {}) // the tray icon needs the main loop
		if s.hidden {
			go s.openForTheQuestion()
		} else {
			go s.open(false)
		}
		s.paint()
	}()
}

// openForTheQuestion opens the window once the age is known, when there is something to answer. Nothing happens
// before the person has agreed to the terms of use, so the question does not wait for a click. A child has none to answer;
// a notification tells them.
func (s *shell) openForTheQuestion() {
	if s.engine.WaitForAge(s.app.Context()) != nil {
		return // the app is closing
	}
	if terms := s.engine.Status().Terms; !terms.Agreed && terms.Age != age.Child {
		s.open(false)
	}
}

// change asks paint for a new picture. The engine calls it and must not wait for the main thread, which may be
// waiting for the engine to stop.
func (s *shell) change() {
	select {
	case s.changed <- struct{}{}:
	default:
	}
}

// paint creates the tray icon and keeps it and the open window up to date.
func (s *shell) paint() {
	tray := s.app.SystemTray.New()
	tray.OnClick(func() { go s.open(false) }) // the click comes on the main thread, which open needs

	menu := application.NewMenu()
	line := menu.Add("").SetEnabled(false)
	menu.AddSeparator()
	open := menu.Add("").OnClick(func(*application.Context) { s.open(false) })
	kills := menu.Add("").SetEnabled(false)
	kills.OnClick(func(*application.Context) { s.openPage(s.engine.Status().Account.KillsURL) })
	settings := menu.Add("").OnClick(func(*application.Context) { s.open(true) })
	menu.AddSeparator()
	quit := menu.Add("").OnClick(func(*application.Context) { s.app.Quit() })

	var (
		shown, tip string
		before     engine.Status
	)
	for {
		status := s.engine.Status()
		state := s.state(status)
		now := state.Mood
		frontend.Speak(state.Language)
		// A version that has to be updated offers nothing but the update.
		words := string(now)
		if forced(status) {
			words = "update_required"
		}
		application.InvokeSync(func() {
			line.SetLabel(frontend.Text("menu." + words))
			open.SetLabel(frontend.Text("menu.open"))
			kills.SetLabel(frontend.Text("menu.kills"))
			settings.SetLabel(frontend.Text("menu.settings"))
			quit.SetLabel(frontend.Text("menu.quit"))
			kills.SetEnabled(status.Account.KillsURL != "")
			kills.SetHidden(forced(status) || !status.Terms.Agreed)
			settings.SetHidden(forced(status) || !status.Terms.Agreed)
		})
		if shown == "" {
			tray.SetMenu(menu)
		}
		if string(now) != shown {
			shown = string(now)
			light, dark := trayIcons(now)
			if runtime.GOOS == "darwin" && !s.app.Env.IsDarkMode() {
				dark = light // Wails shows the last one there, whatever the menu bar looks like
			}
			tray.SetIcon(light)
			tray.SetDarkModeIcon(dark)
		}
		if text := frontend.Text("tray." + words); text != tip {
			tip = text
			tray.SetTooltip(tip)
		}
		s.app.Event.Emit("state", state)
		s.tellAboutUpdate(before, status)
		s.tellAboutProblem(status)
		before = status

		select {
		case <-s.app.Context().Done():
			return
		case <-s.changed:
		}
	}
}

// trayIcons returns the icon for a light and for a dark taskbar.
func trayIcons(m mood) (light, dark []byte) {
	if m == waiting || m == starting {
		return icon("tray-waiting-light"), icon("tray-waiting-dark")
	}

	return icon("tray-" + string(m)), icon("tray-" + string(m))
}

// open shows the window. It exists only while it is open, so that the app needs next to nothing during the game.
func (s *shell) open(settings bool) {
	s.opening.Lock()
	defer s.opening.Unlock()

	rest(false)
	if window, found := s.app.Window.GetByName(windowName); found {
		window.Show().Focus()
		if settings {
			s.app.Event.Emit("settings")
		}
		return
	}

	options := application.WebviewWindowOptions{
		Name:      windowName,
		Title:     appName,
		URL:       "/",
		Width:     420,
		Height:    640,
		MinWidth:  340,
		MinHeight: 420,
		// The page's own color, --space in frontend/src/theme.css, so that nothing flashes while it loads.
		BackgroundColour:           application.NewRGB(0x03, 0x0b, 0x18),
		MaximiseButtonState:        application.ButtonDisabled,
		DefaultContextMenuDisabled: true,
		Windows:                    application.WindowsWindow{Theme: application.Dark},
	}
	if settings {
		options.URL = "/#settings"
	}
	if screen := s.app.Screen.GetPrimary(); screen != nil && screen.WorkArea.Height > 0 {
		options.Height = min(options.Height, screen.WorkArea.Height) // a small screen at 150%
	}

	s.log.Info("the window opens")
	window := s.app.Window.NewWithOptions(options)
	window.OnWindowEvent(events.Common.WindowRuntimeReady, func(*application.WindowEvent) { s.log.Info("the window shows the page") })
	window.OnWindowEvent(events.Common.WindowClosing, func(*application.WindowEvent) { s.closed() })
	window.Focus()
	s.engine.Retry()
}

// agreed takes the installer's word that the person has agreed to the terms of use. If that fails, the window asks.
func (s *shell) agreed() {
	if err := s.engine.AgreedInInstaller(); err != nil {
		s.log.Error("the agreement to the terms cannot be saved", "error", err)
	}
}

// closed tells once that closing the window does not end the app. Without the person's agreement to the terms of use it
// does: there is nothing the app could do.
func (s *shell) closed() {
	terms := s.engine.Status().Terms
	if s.app.Context().Err() == nil && !terms.Agreed {
		go s.app.Quit()
		return
	}
	if terms.Asking {
		go s.openForTheQuestion() // Windows may say that a parent has to agree
	}
	if s.app.Context().Err() == nil && s.engine.TellAboutTray() {
		s.notices <- notice{"tray", frontend.Text("notify.tray"), frontend.Text("notify.tray_text")}
	}
	go s.settle()
}

// settle hands back what the window needed once it is gone: its memory, and the fast cores.
func (s *shell) settle() {
	select {
	case <-s.app.Context().Done():
		return
	case <-time.After(settleAfter):
	}

	s.opening.Lock()
	defer s.opening.Unlock()
	if _, open := s.app.Window.GetByName(windowName); open {
		return
	}
	rest(true)
	debug.FreeOSMemory()
}

// startedAgain is called when somebody starts the app while it runs. It is also the way back when the tray icon
// got lost.
func (s *shell) startedAgain(args []string) {
	switch {
	case slices.Contains(args, argQuit):
		s.app.Quit()
	case slices.Contains(args, argHidden), slices.Contains(args, argDisconnect):
	case slices.Contains(args, argAgreed):
		s.agreed()
		s.open(false)
	default:
		s.open(false)
	}
}

// openPage shows an address the engine has checked in the person's browser.
func (s *shell) openPage(address string) error {
	if address == "" {
		return errNoPage
	}

	return asUsual(func() error { return s.app.Browser.OpenURL(address) })
}

// startWithWindows registers the app with Windows, or removes it, as the settings say. It waits for the end of the
// first start: until then the setting is only a suggestion, unless the person has answered, and an answer is registered
// at once.
func (s *shell) startWithWindows() error {
	status := s.engine.Status()
	if !status.SetupDone {
		return nil
	}

	return s.register(status.StartWithWindows)
}

// registerWithWindows writes the entry only when it is not there yet. Programs that guard a PC watch who writes to that
// part of the registry, and one of them closed an app that wrote it at every start.
func (s *shell) registerWithWindows(on bool) error {
	if runtime.GOOS != "windows" {
		return nil
	}
	if !on {
		return s.app.Autostart.Disable()
	}
	if status, err := s.app.Autostart.Status(); err == nil && isRegistered(status) {
		return nil
	}

	return s.app.Autostart.EnableWithOptions(application.AutostartOptions{Identifier: runValue, Arguments: []string{argHidden}})
}

// isRegistered tells whether Windows already starts this very program. An entry of another copy of the app counts as
// none: Status looks for the path of the program that asks.
func isRegistered(status application.AutostartStatus) bool {
	return status.Enabled && strings.HasSuffix(status.Path, `\`+runValue)
}
