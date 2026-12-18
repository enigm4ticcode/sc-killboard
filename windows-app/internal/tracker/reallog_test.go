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
	err := gamelog.NewTailer(path).Poll(context.Background(), tracker.Reset, func(line []byte) {
		lines++
		if entry, ok := gamelog.Parse(line); ok {
			used++
			tracker.Log(entry)
		}
	})
	if err != nil {
		t.Fatal("the log cannot be read") // the error would show the path
	}

	roles := map[api.Role]int{}
	bodies, ships := 0, 0
	for _, report := range append(tracker.Flush(), tracker.Flush()...) {
		roles[report.Role()]++
		if place := report.Kill.Place; place != nil && place.Body != "" {
			bodies++
		}
		if report.Kill.PilotShipClass != "" {
			ships++
		}
	}

	summary := fmt.Sprintf("kills %d, losses %d, own losses %d, witnessed %d, with body %d, with own ship %d, held %d",
		roles[api.RoleKiller], roles[api.RoleVictim], roles[api.RoleOwnLoss], roles[api.RoleWitness], bodies, ships, tracker.Held())
	t.Logf("%d of %d lines used: %s", used, lines, summary)
	if want := os.Getenv("SC_KILLBOARD_REAL_LOG_WANT"); want != "" && want != summary {
		t.Fatalf("want: %s", want)
	}
}
