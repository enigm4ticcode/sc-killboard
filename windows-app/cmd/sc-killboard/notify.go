package main

import (
	"runtime"
	"strings"

	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/age"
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

// problemNotice returns the notification about a problem that keeps kills from the board until the person does something,
// and false for everything else. The tray icon alone is easy to miss, and nobody opens the window without a reason. The
// first start happens in the window, and a forced update has a notification of its own. A child is always told, because no
// window opens for them after a hidden start.
func problemNotice(status engine.Status) (notice, bool) {
	if status.Problem == nil || forced(status) {
		return notice{}, false
	}
	if status.Terms.Age == age.Child {
		text := "consent.child_text"
		switch status.Terms.Account {
		case engine.AccountDeleting:
			text = "consent.child_deleting"
		case engine.AccountDeleted:
			text = "consent.child_deleted"
		}
		return notice{"problem", frontend.Text("consent.child_title"), frontend.Text(text)}, true
	}
	if !status.SetupDone {
		return notice{}, false
	}

	switch code := status.Problem.Code; code {
	case engine.ProblemTerms:
		// Somebody who has never agreed sees the question in the window, which opens by itself.
		return notice{"problem", frontend.Text("consent.title_changed"), frontend.Text("notify.problem_text")}, status.Terms.Changed
	case engine.ProblemReconnect, engine.ProblemNameTaken, engine.ProblemLogUnknown, engine.ProblemLogNotUnderstood, engine.ProblemLogUnreadable:
		return notice{"problem", frontend.Text("problem." + code), frontend.Text("notify.problem_text")}, true
	case engine.ProblemBanned, engine.ProblemPilotBanned:
		return notice{"problem", frontend.Text("problem." + code), frontend.Text("notify.banned_text")}, true
	default:
		// The rest is no loss, or passes by itself. The game may be missing only because its drive is slower than the
		// start of Windows.
		return notice{}, false
	}
}

// tellAboutProblem says each such problem once while the app runs. One that comes back with every session of the game
// would only be a nuisance. That the account of a child is being deleted, and that it is deleted, are two things to say.
func (s *shell) tellAboutProblem(status engine.Status) {
	n, wanted := problemNotice(status)
	if !wanted {
		return
	}
	if what := status.Problem.Code + status.Terms.Account; !s.told[what] {
		s.told[what] = true
		s.tell(n)
	}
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
