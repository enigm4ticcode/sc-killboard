package tracker

import (
	"fmt"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	. "github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/gamelog"
)

// A ship of Maru's that Sample_Vex walks aboard.
var reclaimer = Ship{Class: "AEGS_Reclaimer", ID: "900000000301"}

// after reads one line that the game writes this long after the last one, to the millisecond.
func (s *session) after(pause time.Duration, text string) {
	s.now = s.now.Add(pause)
	s.readLog(Line(s.now, text))
}

// marked tells of every report whether it says that the pilot had just been at the controls, in the order of the
// explosions: a kill that waits for a line about the controls leaves the tracker after later ones that do not.
func marked(reports []api.Report) []bool {
	reports = slices.Clone(reports)
	slices.SortStableFunc(reports, func(a, b api.Report) int { return strings.Compare(a.Kill.DestroyedAt, b.Kill.DestroyedAt) })
	marks := make([]bool, len(reports))
	for i, report := range reports {
		marks[i] = report.Kill.AtControls
	}

	return marks
}

func TestAShipThatBlowsUpAfterThePilotLetGoOfItsControlsIsSentWithAMark(t *testing.T) {
	for name, test := range map[string]struct {
		countdown time.Duration
		want      bool
	}{
		"boarded, and scuttled with a countdown of 80 s": {78700 * time.Millisecond, true},
		"the longest countdown in the game":              {120 * time.Second, true},
		"the last moment that still counts":              {150 * time.Second, true},
		"a moment too late":                              {151 * time.Second, false},
		"ten minutes later":                              {10 * time.Minute, false},
	} {
		t.Run(name, func(t *testing.T) {
			s := playing()
			s.read(SeatLeft(gladius))
			s.after(2*time.Minute, SeatLeft(reclaimer))
			s.after(test.countdown, Destroyed(reclaimer, Maru.ID, "SelfDestruct", Vex))

			got := one(t, s.flush())
			if got.Kill.AtControls != test.want || got.Role() != api.RoleKiller || got.Kill.VehicleID != reclaimer.ID {
				t.Fatalf("at the controls %v, want %v: %+v", got.Kill.AtControls, test.want, got)
			}
		})
	}
}

func TestAShipOnceSatInAndShotDownFromTheOwnShipLaterIsAnOrdinaryKill(t *testing.T) {
	s := playing()
	s.read(SeatLeft(reclaimer))
	// Back in the own ship, and a fight that goes on for longer than any countdown.
	s.after(controlsMemory, QuantumTarget(gladius, "OOC_Stanton_2_Crusader"))
	s.after(time.Second, Destroyed(reclaimer, Maru.ID, "Combat", Vex))

	got := one(t, s.flush())
	if got.Kill.AtControls || got.Role() != api.RoleKiller || got.Kill.PilotShipClass != "AEGS_Gladius" {
		t.Fatalf("at the controls %v, role %s, own ship %q", got.Kill.AtControls, got.Role(), got.Kill.PilotShipClass)
	}
}

func TestTheShipIsRememberedWhateverThePilotDoesMeanwhile(t *testing.T) {
	for name, meanwhile := range map[string][]string{
		"a quantum target in the own ship": {QuantumTarget(gladius, "OOC_Stanton_2_Crusader")},
		"out of the own ship again":        {SeatLeft(gladius)},
		"both, and a third ship":           {QuantumTarget(gladius, "OOC_Stanton_2_Crusader"), SeatLeft(gladius), SeatLeft(mantis)},
		"the same controls once more":      {SeatLeft(gladius), SeatLeft(reclaimer), SeatLeft(gladius)},
	} {
		t.Run(name, func(t *testing.T) {
			s := playing()
			s.read(SeatLeft(reclaimer))
			s.read(meanwhile...)
			s.after(40*time.Second, Destroyed(reclaimer, Maru.ID, "SelfDestruct", Vex))
			if got := one(t, s.flush()); !got.Kill.AtControls {
				t.Fatalf("sent as a kill: %+v", got)
			}
		})
	}
}

// A quantum jump leaves the station behind, and not the ship the pilot let go of before it: the report is marked,
// and names where the pilot is now.
func TestAJumpForgetsTheStationAndNotTheShipThePilotLetGoOf(t *testing.T) {
	for want, destination := range map[string]string{"log|OOC_Stanton_1b_Aberdeen|||false||Stanton": "OOC_Stanton_1b_Aberdeen", "log||||false||Stanton": "123456"} {
		s := playing()
		s.read(Landing(Vex, "0", "5"), Station(Vex, "Stanton3_Area18"), SeatLeft(reclaimer), Landing(Vex, "5", "0"))
		s.read(QuantumTarget(gladius, destination), QuantumArrival(gladius))
		s.after(40*time.Second, Destroyed(reclaimer, Maru.ID, "SelfDestruct", Vex))

		if got := one(t, s.flush()); !got.Kill.AtControls || placeText(got.Kill.Place) != want {
			t.Errorf("jump to %s: at the controls %v at %s, want it marked at %s", destination, got.Kill.AtControls, placeText(got.Kill.Place), want)
		}
	}
}

func TestOnlyTheShipThePilotLetGoOfIsMarked(t *testing.T) {
	arrow := Ship{Class: "ANVL_Arrow", ID: "900000000104"}
	s := playing()
	s.read(SeatLeft(reclaimer), SeatLeft(mantis), SeatLeft(gladius))
	// Never boarded: nothing in the log of this PC tells it from any other kill.
	s.after(20*time.Second, Destroyed(arrow, Maru.ID, "SelfDestruct", Vex))
	s.after(20*time.Second, Destroyed(mantis, Maru.ID, "Collision", Vex))
	s.after(20*time.Second, Destroyed(reclaimer, Maru.ID, "SelfDestruct", Vex))

	reports := s.flush()
	if got := fmt.Sprint(marked(reports)); len(reports) != 3 || got != "[false true true]" {
		t.Fatalf("got %s for %+v", got, reports)
	}
}

func TestTheGameCanWriteTheReleaseAfterTheExplosion(t *testing.T) {
	for pause, want := range map[time.Duration]bool{2 * time.Millisecond: true, sameExplosion: true, sameExplosion + time.Millisecond: false} {
		for name, lines := range map[string][]string{"at a place the log knows": {Grid("nyx1")}, "at a place nobody knows yet": nil} {
			s := playing()
			s.read(lines...)
			at := s.now.Add(time.Second)
			s.readLog(Line(at, Destroyed(mantis, Maru.ID, "Collision", Vex)))
			// The app looks for finished kills after every read, and a read can end between the two lines.
			if early := s.Flush(); len(early) != 0 {
				t.Fatalf("%s: sent before the next lines could tell of the controls: %+v", name, early)
			}
			s.readLog(Line(at.Add(pause), SeatLeft(mantis)))
			if got := one(t, s.flush()); got.Kill.AtControls != want {
				t.Errorf("%s, released %v after the explosion: at the controls %v, want %v", name, pause, got.Kill.AtControls, want)
			}
		}
	}
}

// The game does not write its lines in the order of their times: a release that is in the log before the explosion
// can carry a time a moment after it.
func TestAReleaseWrittenFirstCanBeStampedAfterTheExplosion(t *testing.T) {
	for pause, want := range map[time.Duration]bool{time.Millisecond: true, sameExplosion: true, sameExplosion + time.Millisecond: false} {
		s := playing()
		at := s.now.Add(time.Second)
		s.readLog(Line(at.Add(pause), SeatLeft(mantis)) + Line(at, Destroyed(mantis, Maru.ID, "Collision", Vex)))
		if got := one(t, s.flush()); got.Kill.AtControls != want {
			t.Errorf("stamped %v after the explosion: at the controls %v, want %v", pause, got.Kill.AtControls, want)
		}
	}
}

// The game stamps the release within milliseconds of the explosion, but the line can reach the file later. The app
// waits a few reads for it and sends nothing meanwhile; after that the ship has left as a kill.
func TestAKillOfThePilotWaitsAFewReadsForTheLineAboutTheControls(t *testing.T) {
	for reads := 1; reads <= releaseReads+1; reads++ {
		s := playing()
		s.read(Grid("nyx1"))
		at := s.now.Add(time.Second)
		s.readLog(Line(at, Destroyed(mantis, Maru.ID, "Collision", Vex)))
		var early []api.Report
		for range reads {
			early = append(early, s.Flush()...)
		}
		s.readLog(Line(at.Add(2*time.Millisecond), SeatLeft(mantis)))
		late := s.flush()

		if reads <= releaseReads {
			if len(early) != 0 || len(late) != 1 || !late[0].Kill.AtControls {
				t.Errorf("the release %d reads after the explosion: %+v sent before it, %+v after it, want one marked report after it", reads, early, late)
			}
			continue
		}
		if len(early) != 1 || early[0].Kill.AtControls || len(late) != 0 {
			t.Errorf("the release %d reads after the explosion: %+v sent before it, %+v after it, want one kill before it", reads, early, late)
		}
	}
}

func TestOnlyAKillOfThePilotWaitsForALineAboutTheControls(t *testing.T) {
	s := playing()
	s.read(Grid("nyx1"), Destroyed(mantis, Vex.ID, "Combat", Maru), Destroyed(gladius, Orrin.ID, "Combat", Maru), SeatLeft(reclaimer), Destroyed(reclaimer, Maru.ID, "SelfDestruct", Vex))

	// A loss, what a bystander saw and a ship whose controls were let go of before: nothing more can be learned.
	if reports := s.Flush(); len(reports) != 3 || fmt.Sprint(marked(reports)) != "[false false true]" {
		t.Fatalf("got %+v", reports)
	}
}

func TestLettingGoOfAnotherShipRightAfterAKillDoesNotMarkIt(t *testing.T) {
	s := playing()
	at := s.now.Add(time.Second)
	// Out of the own seat a moment after a ship was shot down.
	s.readLog(Line(at, Destroyed(mantis, Maru.ID, "Combat", Vex)) + Line(at.Add(2*time.Millisecond), SeatLeft(gladius)))
	if got := one(t, s.flush()); got.Kill.AtControls || got.Kill.VehicleID != mantis.ID {
		t.Fatalf("sent as the pilot's own doing: %+v", got)
	}
}

func TestTheLineThatSaysWhoIsPlayingCanComeAfterTheExplosion(t *testing.T) {
	for name, test := range map[string]struct {
		pilot Pilot
		role  api.Role
		want  bool
	}{
		"the pilot the game credits": {Vex, api.RoleKiller, true},
		"the owner of the ship":      {Maru, api.RoleVictim, false},
		"somebody who was there":     {Orrin, api.RoleWitness, false},
	} {
		t.Run(name, func(t *testing.T) {
			s := newSession()
			s.readLog(Header(s.now, "LIVE", "4.10.201.48085", "sc-alpha-4.10.0"))
			s.read(Mode("SC_Default"), SeatLeft(reclaimer))
			s.after(time.Minute, Destroyed(reclaimer, Maru.ID, "SelfDestruct", Vex))
			if got := len(s.flush()); got != 0 || s.Held() != 1 {
				t.Fatalf("%d reports and %d held, want it held", got, s.Held())
			}

			// Whoever had sat at those controls: it is marked for the pilot the game credits and for nobody else.
			s.read(Login(test.pilot))
			if got := one(t, s.flush()); got.Role() != test.role || got.Kill.AtControls != test.want || s.Held() != 0 {
				t.Fatalf("role %s, at the controls %v, %d held", got.Role(), got.Kill.AtControls, s.Held())
			}
		})
	}
}

func TestTheOwnShipCrashedIsStillNotSentAtAll(t *testing.T) {
	// The game writes the release up to 2 ms before the line about the destroyed ship.
	for _, reason := range []string{"Collision", "SelfDestruct"} {
		s := playing()
		at := s.now.Add(time.Second)
		s.readLog(Line(at, SeatLeft(gladius)) + Line(at.Add(2*time.Millisecond), Destroyed(gladius, Vex.ID, reason, Vex)))
		if reports := s.flush(); len(reports) != 0 || s.Held() != 0 {
			t.Errorf("%s: got %+v, %d held", reason, reports, s.Held())
		}
	}
}

func TestAShipLostAtItsControlsIsAnOrdinaryLoss(t *testing.T) {
	s := playing()
	at := s.now.Add(time.Second)
	s.readLog(Line(at, SeatLeft(gladius)) + Line(at.Add(2*time.Millisecond), Destroyed(gladius, Vex.ID, "Combat", Maru)))
	if got := one(t, s.flush()); got.Role() != api.RoleVictim || got.Kill.AtControls {
		t.Fatalf("got %+v", got)
	}
}

func TestANewLogForgetsTheShipsThePilotLetGoOf(t *testing.T) {
	s := playing()
	s.read(SeatLeft(reclaimer))
	s.Reset()
	s.readLog(Header(s.now, "LIVE", "4.10.201.48085", "sc-alpha-4.10.0"))
	s.read(Login(Vex), Mode("SC_Default"), Destroyed(reclaimer, Maru.ID, "SelfDestruct", Vex))
	if got := one(t, s.flush()); got.Kill.AtControls {
		t.Fatalf("marked from the old log: %+v", got)
	}
}

func TestOnlyAHandfulOfShipsIsRemembered(t *testing.T) {
	s := playing()
	fleet := make([]Ship, mostReleased+1)
	for i := range fleet {
		fleet[i] = Ship{Class: "AEGS_Gladius", ID: fmt.Sprint(900000000500 + i)}
		s.read(SeatLeft(fleet[i]))
	}
	// One more than fits: the release longest ago is given up, and no other.
	s.read(Destroyed(fleet[0], Maru.ID, "SelfDestruct", Vex), Destroyed(fleet[1], Maru.ID, "SelfDestruct", Vex), Destroyed(fleet[mostReleased], Maru.ID, "SelfDestruct", Vex))
	if got := fmt.Sprint(marked(s.flush())); got != "[false true true]" {
		t.Fatalf("got %s", got)
	}

	// The same few ships again and again take no room from another one.
	s = playing()
	s.read(SeatLeft(reclaimer))
	for range 3 * mostReleased {
		s.read(SeatLeft(gladius), SeatLeft(mantis))
	}
	s.read(Destroyed(reclaimer, Maru.ID, "SelfDestruct", Vex))
	if got := one(t, s.flush()); !got.Kill.AtControls {
		t.Fatalf("forgotten after %d other releases: %+v", 6*mostReleased, got)
	}
}

// The app runs beside the game: a line about the controls must cost next to nothing.
func TestLettingGoOfTheControlsTakesNoMemory(t *testing.T) {
	tracker := &Tracker{}
	at := start
	releases := []gamelog.Entry{{Event: gamelog.SeatLeft{Ship: gamelog.Vehicle(reclaimer)}}, {Event: gamelog.SeatLeft{Ship: gamelog.Vehicle(gladius)}}, {Event: gamelog.SeatLeft{Ship: gamelog.Vehicle(mantis)}}}
	turn := 0

	// Each of three ships once a minute, for hours.
	allocations := testing.AllocsPerRun(1000, func() {
		at = at.Add(20 * time.Second)
		release := releases[turn%len(releases)]
		release.Time = at
		tracker.Log(release)
		if !tracker.releasedBefore(reclaimer.ID, at) {
			t.Fatal("the ship is not remembered")
		}
		turn++
	})
	if allocations != 0 {
		t.Fatalf("%v allocations for each line", allocations)
	}
}
