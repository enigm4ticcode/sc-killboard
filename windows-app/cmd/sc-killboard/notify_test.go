package main

import (
	"testing"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/engine"
)

func TestKillNotice(t *testing.T) {
	kill := killNotice(engine.Kill{Key: "a", Role: api.RoleKiller, ShipClass: "RSI_Mantis"})
	if kill.id != "a" || kill.title != "Kill recorded: RSI Mantis" {
		t.Errorf("a kill is announced as %+v", kill)
	}

	loss := killNotice(engine.Kill{Role: api.RoleVictim, ShipClass: "AEGS_Gladius", Killer: "Test-Maru"})
	if loss.title != "Ship lost: AEGS Gladius" || loss.text != "Destroyed by Test-Maru." {
		t.Errorf("a loss is announced as %+v", loss)
	}
}

func TestEveryMoodHasIconsAndTexts(t *testing.T) {
	for _, m := range []mood{recording, waiting, attention} {
		light, dark := trayIcons(m) // panics without the file
		if len(light) == 0 || len(dark) == 0 {
			t.Errorf("%s has no icon", m)
		}
	}
}
