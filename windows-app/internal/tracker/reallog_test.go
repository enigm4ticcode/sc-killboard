package tracker

import (
	"context"
	"fmt"
	"os"
	"testing"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/gamelog"
)

// TestRealLog reads a real Game.log on the developer's own PC and prints numbers only, because the file is full
// of private data:
//
//	SC_KILLBOARD_REAL_LOG=path/to/Game.log go test ./internal/tracker -run RealLog -v
//
// SC_KILLBOARD_REAL_LOG_WANT can hold the summary it has to match.
func TestRealLog(t *testing.T) {
	path := os.Getenv("SC_KILLBOARD_REAL_LOG")
	if path == "" {
		t.Skip("SC_KILLBOARD_REAL_LOG is not set")
	}

	tracker := &Tracker{}
	lines, used := 0, 0
	places := placeTotals{}
	err := gamelog.NewTailer(path).Poll(context.Background(), tracker.NextLog, func(line []byte) {
		lines++
		if entry, ok := gamelog.Parse(line); ok {
			used++
			station := tracker.place.station
			tracker.Log(entry)
			switch entry.Event.(type) {
			case gamelog.QuantumArrival, gamelog.QuantumBroken:
				if station != "" && tracker.place.station == "" {
					places.forgotten++
				}
			}
		}
	})
	if err != nil {
		t.Fatal("the log cannot be read") // the error would show the path
	}

	roles := map[api.Role]int{}
	bodies, ships, atControls := 0, 0, 0
	for _, report := range settled(tracker) {
		if report.Kill.AtControls {
			atControls++
			continue
		}
		roles[report.Role()]++
		if place := report.Kill.Place; place != nil && place.Body != "" {
			bodies++
		}
		if report.Kill.PilotShipClass != "" {
			ships++
		}
		places.kill(report.Kill.Place)
	}
	t.Logf("places: %s", places)

	summary := fmt.Sprintf("kills %d, losses %d, witnessed %d, with body %d, with own ship %d, held %d, blown up at the controls %d",
		roles[api.RoleKiller], roles[api.RoleVictim], roles[api.RoleWitness], bodies, ships, tracker.Held(), atControls)
	t.Logf("%d of %d lines used: %s", used, lines, summary)
	if want := os.Getenv("SC_KILLBOARD_REAL_LOG_WANT"); want != "" && want != summary {
		t.Fatalf("want: %s", want)
	}
}

// placeTotals tells where the kills of a real log happened, and how often a quantum jump left a station behind.
type placeTotals struct{ bodies, stations, systems, nowhere, forgotten int }

func (p *placeTotals) kill(place *api.Place) {
	if place == nil || place.Body == "" && place.Station == "" && len(place.Hierarchy) == 0 {
		if place != nil && place.System != "" {
			p.systems++
		} else {
			p.nowhere++
		}

		return
	}
	if place.Body != "" {
		p.bodies++
	}
	if place.Station != "" {
		p.stations++
	}
}

func (p placeTotals) String() string {
	return fmt.Sprintf("kills with body %d, with station %d, with the system alone %d, without a place %d, stations forgotten after a jump %d",
		p.bodies, p.stations, p.systems, p.nowhere, p.forgotten)
}
