package main

import (
	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/update"
)

// updateNotice is the id of the notifications about updates. A click on one opens the window.
const updateNotice = "update"

// installUpdate starts an installer the engine has downloaded and checked, with the usual priority: the person is
// waiting for it.
func installUpdate(path string) (done <-chan error, err error) {
	err = asUsual(func() error {
		var started error
		done, started = update.Start(path)
		return started
	})

	return done, err
}

func forced(status engine.Status) bool { return status.Update != nil && status.Update.Forced }

// whenForced decides what a forced update does as the status changes from before to now. It takes over the window,
// which comes up by itself, though never in the middle of a game: then a notification says it, and the window comes
// once the game has ended.
func whenForced(before, now engine.Status) (open, tell bool) {
	switch {
	case !forced(now):
		return false, false
	case !forced(before):
		return !now.GameRunning, now.GameRunning
	default:
		return before.GameRunning && !now.GameRunning, false
	}
}

// tellAboutUpdate says once per version that it is ready, and leaves the rest to the quiet note in the window. A
// forced update is said once as well, and opens the window as whenForced decides.
func (s *shell) tellAboutUpdate(before, now engine.Status) {
	news := now.Update
	if news == nil {
		return
	}
	if !news.Forced {
		if s.engine.TellAboutUpdate(news.Version, false) {
			s.tell(notice{updateNotice, frontend.Text("notify.update", "version", news.Version), frontend.Text("notify.update_text")})
		}
		return
	}

	open, tell := whenForced(before, now)
	if open {
		go s.open(false)
	}
	if tell && s.engine.TellAboutUpdate(news.Version, true) {
		s.tell(notice{updateNotice, frontend.Text("notify.update_required"), frontend.Text("notify.update_required_text")})
	}
}

// tell shows a notification unless too many wait already.
func (s *shell) tell(n notice) {
	select {
	case s.notices <- n:
	default:
	}
}
