package main

import (
	"runtime"
	"strings"

	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
)

// notice is one Windows notification. The id is the key of the kill it is about.
type notice struct{ id, title, text string }

func killNotice(kill engine.Kill) notice {
	ship := shipName(kill.ShipClass)
	if kill.Role == api.RoleVictim {
		return notice{kill.Key, frontend.Text("notify.loss", "ship", ship), frontend.Text("notify.loss_text", "killer", kill.Killer)}
	}

	return notice{kill.Key, frontend.Text("notify.kill", "ship", ship), frontend.Text("notify.kill_text")}
}

// shipName is the game's name for a ship, "RSI_Mantis", in a readable form. The page has the same in text.ts.
func shipName(class string) string { return strings.ReplaceAll(class, "_", " ") }

// announce tells about a new kill. The engine calls it and must not wait; when many kills come at once, the
// first few are enough.
func (s *shell) announce(kill engine.Kill) {
	select {
	case s.notices <- killNotice(kill):
	default:
	}
}

// telemetryLost says that the app stopped asking for the game's telemetry. A click opens the window, where the
// person can ask for it again.
func (s *shell) telemetryLost() {
	s.tell(notice{"telemetry", frontend.Text("notify.telemetry_lost"), frontend.Text("notify.telemetry_lost_text")})
}

// notify shows notifications, one after the other. Windows ties them to the thread that sent the first one, so
// they all come from this one.
func (s *shell) notify(send func(notice) error) {
	runtime.LockOSThread()
	for next := range s.notices {
		if err := send(next); err != nil {
			s.log.Warn("a notification was not shown", "error", err)
		}
	}
}

// noticeClicked opens the page of the kill the notification was about, or else the window.
func (s *shell) noticeClicked(id string) {
	for _, kill := range s.engine.Status().Kills {
		if kill.Key == id && s.openPage(kill.URL) == nil {
			return
		}
	}
	s.open(false)
}
