package settings

import (
	"os"
	"path/filepath"
	"testing"
)

func TestSettingsAreKept(t *testing.T) {
	path := filepath.Join(t.TempDir(), "SC Killboard", "settings.json")
	if got, err := Load(path); got != defaults() || err != nil {
		t.Fatalf("without a file: got %+v, %v", got, err)
	}

	want := Settings{GameLogPath: `D:\Games\StarCitizen\LIVE\Game.log`}
	if err := Save(path, want); err != nil {
		t.Fatal(err)
	}
	if got, err := Load(path); got != want || err != nil {
		t.Fatalf("got %+v, %v; want %+v", got, err, want)
	}
}

// The first start comes before the site's first word, and versions before 0.7.0 kept "log_only_for_all": false.
func TestTelemetryIsOffUntilTheSiteAllowsIt(t *testing.T) {
	path := filepath.Join(t.TempDir(), "settings.json")
	if got, _ := Load(path); got.TelemetryAllowed {
		t.Error("telemetry is used before the site allowed it")
	}

	if err := os.WriteFile(path, []byte(`{"log_only":false,"log_only_for_all":false,"setup_done":true}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if got, _ := Load(path); got.TelemetryAllowed || !got.SetupDone {
		t.Errorf("the settings of an older version: got %+v", got)
	}
}

func TestABrokenFileMeansTheDefaults(t *testing.T) {
	path := filepath.Join(t.TempDir(), "settings.json")
	for _, content := range []string{"", "{", "[]", `{"notifications":"maybe"}`, `{"game_log_path":"x"`, "\x00\x00\x00"} {
		if err := os.WriteFile(path, []byte(content), 0o600); err != nil {
			t.Fatal(err)
		}
		if got, err := Load(path); got != defaults() || err != nil {
			t.Errorf("%q: got %+v, %v", content, got, err)
		}
	}

	if err := os.WriteFile(path, []byte(`{"notifications":false,"unknown":1}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if got, _ := Load(path); got.Notifications || !got.StartWithWindows {
		t.Errorf("a file of another version: got %+v", got)
	}
}
