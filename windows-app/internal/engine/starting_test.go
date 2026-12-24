package engine

import (
	"os"
	"sync/atomic"
	"testing"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
)

// header is the log of a game that has just been started: it names the program, and nobody is logged in yet.
func header(at time.Time) string {
	return fakegame.Header(at, "LIVE", fakegame.Version4, "sc-alpha-4.10.0")
}

func newSession(t *testing.T, path, text string) {
	t.Helper()
	if err := os.WriteFile(path, []byte(text), 0o644); err != nil {
		t.Fatal(err)
	}
}

// stays fails when the status changes to something else while the app looks a few more times.
func (p *pc) stays(t *testing.T, what string, still func(Status) bool) {
	t.Helper()
	for deadline := time.Now().Add(5 * lookEvery); time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
		if status := p.Status(); !still(status) {
			t.Fatalf("no longer %s: %+v", what, status)
		}
	}
}

func loading(s Status) bool { return s.GameRunning && s.GameStarting }
func playing(s Status) bool {
	return s.GameRunning && !s.GameStarting && s.GameLog.State == LogReading
}

// The game's program runs for a while before anybody can play. The log of the evening before names a pilot too, which
// must not pass for the login of this start.
func TestTheGameIsStartingUntilThePilotIsLoggedIn(t *testing.T) {
	var running atomic.Bool
	p := startPC(t, newBoard(t), func(o *Options) { o.GameRunning = running.Load })
	log := install(t, p, "LIVE")
	before := time.Now().Add(-20 * time.Hour)
	write(t, log, header(before)+fakegame.Line(before, fakegame.Login(fakegame.Vex)))
	signal(p.look)
	p.until(t, "yesterday's log read", func(s Status) bool { return s.Pilot != nil && !s.GameRunning && !s.GameStarting })

	running.Store(true)
	p.until(t, "starting", loading)
	newSession(t, log, header(time.Now()))
	p.stays(t, "starting while the game loads", loading)

	write(t, log, fakegame.Line(time.Now(), fakegame.Login(fakegame.Vex)))
	p.until(t, "logged in", playing)

	// The next session has a log of its own, which does not name the pilot again.
	newSession(t, log, fakegame.Line(time.Now(), fakegame.Mode("SC_Default")))
	p.stays(t, "playing in the next session", playing)

	running.Store(false)
	p.until(t, "closed", func(s Status) bool { return !s.GameRunning && !s.GameStarting })
	running.Store(true)
	p.until(t, "starting again", loading)
}

func TestAnAppThatStartsLaterKnowsWhetherTheGameStillLoads(t *testing.T) {
	runs := func(o *Options) { o.GameRunning = func() bool { return true } }

	t.Run("somebody plays", func(t *testing.T) {
		p := startPC(t, newBoard(t), runs)
		log, began := install(t, p, "LIVE"), time.Now().Add(-time.Hour)
		write(t, log, header(began)+fakegame.Line(began, fakegame.Login(fakegame.Vex)))
		signal(p.look)
		p.until(t, "playing", playing)
		p.stays(t, "playing", playing)
	})
	t.Run("it loads", func(t *testing.T) {
		p := startPC(t, newBoard(t), runs)
		log := install(t, p, "LIVE")
		write(t, log, header(time.Now()))
		signal(p.look)
		p.until(t, "starting", loading)
		p.stays(t, "starting", loading)
		write(t, log, fakegame.Line(time.Now(), fakegame.Login(fakegame.Vex)))
		p.until(t, "logged in", playing)
	})
}

// A patch may word the login line in another way. Then the app must not say for the whole evening that the game starts.
func TestStartingEndsWithoutALogin(t *testing.T) {
	usual := gameStartup
	gameStartup = 10 * lookEvery
	t.Cleanup(func() { gameStartup = usual })

	var running atomic.Bool
	p := startPC(t, newBoard(t), func(o *Options) { o.GameRunning = running.Load })
	log := install(t, p, "LIVE")
	write(t, log, header(time.Now()))
	signal(p.look)
	p.until(t, "the log read", func(s Status) bool { return s.GameLog.State == LogReading })
	running.Store(true)
	p.until(t, "starting", loading)
	p.until(t, "playing after all", playing)
}
