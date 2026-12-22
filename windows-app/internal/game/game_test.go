package game

import (
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"
)

func put(t *testing.T, content string, parts ...string) string {
	t.Helper()
	path := filepath.Join(parts...)
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}

	return path
}

func TestInstallsAndTheNewestLog(t *testing.T) {
	root := filepath.Join(t.TempDir(), "StarCitizen")
	if got := NewestLog(Installs([]string{root})); got != "" {
		t.Fatalf("found %q in nothing", got)
	}

	put(t, "", root, "PTU", "Bin64", "StarCitizen.exe")
	put(t, "", root, "Backup", "Game.log")
	if got := NewestLog(Installs([]string{root})); got != filepath.Join(root, "PTU", "Game.log") {
		t.Fatalf("a channel that was never started: got %q", got)
	}

	// A channel is known by the game's files, not by a Game.log: one left behind after the game was moved does not count,
	// and the data file is enough while the launcher replaces the program.
	put(t, "", root, "EPTU", "Game.log")
	put(t, "", root, "LIVE", "Data.p4k")
	live := put(t, "", root, "LIVE", "Game.log")
	ptu := put(t, "", root, "PTU", "Game.log")
	old := time.Now().Add(-time.Hour)
	for older, newer := range map[string]string{live: ptu, ptu: live} {
		if err := errors.Join(os.Chtimes(older, old, old), os.Chtimes(newer, time.Now(), time.Now())); err != nil {
			t.Fatal(err)
		}
		if got := NewestLog(Installs([]string{root, filepath.Join(root, "missing")})); got != newer {
			t.Fatalf("got %q, want %q", got, newer)
		}
	}
}

func TestLogForWhatAPersonPicked(t *testing.T) {
	top := t.TempDir()
	root := filepath.Join(top, "Roberts Space Industries", "StarCitizen")
	put(t, "", root, "LIVE", "Bin64", "StarCitizen.exe")
	log := put(t, "", root, "LIVE", "Game.log")
	copied := put(t, "", top, "Desktop", "game.LOG")
	other := put(t, "", top, "Desktop", "notes.txt")
	leftOver := put(t, "", top, "Old", "StarCitizen", "PTU", "Game.log")

	for picked, want := range map[string]string{
		log:                          log,
		filepath.Dir(log):            log,
		filepath.Dir(log) + "/":      log,
		root:                         log,
		filepath.Dir(root):           log,
		copied:                       "",
		leftOver:                     "",
		filepath.Dir(leftOver):       "",
		other:                        "",
		filepath.Dir(other) + "/no":  "",
		filepath.Join(root, "Bin64"): "",
	} {
		got, err := LogFor(picked)
		if got != want || (err == nil) != (want != "") || err != nil && !errors.Is(err, ErrNotTheGame) {
			t.Errorf("%s: got %q, %v; want %q", picked, got, err, want)
		}
	}
}

func TestAPickedChannelStandsForAllChannels(t *testing.T) {
	top := t.TempDir()
	root := filepath.Join(top, "StarCitizen")
	put(t, "", root, "LIVE", "Data.p4k")
	notTheGame := filepath.Join(top, "Backups", "LIVE")
	put(t, "", notTheGame, "Game.log")

	for picked, want := range map[string]string{
		filepath.Join(root, "LIVE", "Game.log"): root,
		filepath.Join(root, "LIVE"):             root,
		root:                                    root,
		notTheGame:                              notTheGame,
	} {
		if got := AllChannels(picked); got != want {
			t.Errorf("%s: got %q, want %q", picked, got, want)
		}
	}
}

func TestChannel(t *testing.T) {
	for folder, want := range map[string]string{"LIVE": "LIVE", "live": "LIVE", "Tech-Preview": "TECH-PREVIEW", "LIVE_old": "", "": ""} {
		if got := Channel(folder); got != want {
			t.Errorf("%q: got %q, want %q", folder, got, want)
		}
	}
}

func TestLauncherFolders(t *testing.T) {
	log := `{ "t":"2026-01-01", "[main]": "Launching Star Citizen LIVE from (D:\\Games\\Roberts Space Industries\\StarCitizen\\LIVE)" },
Verifying E:\SC\StarCitizen\PTU\Data.p4k
again D:\games\Roberts Space Industries\StarCitizen\EPTU
not this C:\Users\Example\StarCitizen notes\LIVE`
	want := []string{`D:\Games\Roberts Space Industries\StarCitizen`, `E:\SC\StarCitizen`}
	if got := launcherFolders([]byte(log)); !reflect.DeepEqual(got, want) {
		t.Fatalf("got  %q\nwant %q", got, want)
	}
}

func TestTelemetryKeyFitsTheVersion(t *testing.T) {
	for version, want := range map[string]string{
		"sc-alpha-4.10.0": key4, "4.10.201.48085": key4, "1.0.191.5": key4, "": key4, "unknown": key4,
		"sc-alpha-5.0.0": key5, "5.0.204.100": key5, "sc-alpha-5.1.0-hotfix": key5, "sc-alpha-10.0": key5,
	} {
		if got := telemetryKey(version); got != want {
			t.Errorf("%q: got %s, want %s", version, got, want)
		}
	}
}

func utf16le(text string) string {
	var out strings.Builder
	out.WriteString("\xFF\xFE")
	for _, r := range text {
		out.WriteByte(byte(r))
		out.WriteByte(byte(r >> 8))
	}

	return out.String()
}

func TestEnableTelemetry(t *testing.T) {
	tests := map[string]struct{ before, version, after string }{
		"new file":           {"", "4.10", "grpc.client.server.enabled = 1\r\n"},
		"5.x":                {"", "sc-alpha-5.0.0", "server.game.telemetry.enabled = 1\r\n"},
		"other lines stay":   {"; my settings\r\nr_VSync = 0\r\n\r\nCon_Restricted=0", "4.10", "; my settings\r\nr_VSync = 0\r\n\r\nCon_Restricted=0\r\ngrpc.client.server.enabled = 1\r\n"},
		"unix endings":       {"a = 1\nb = 2\n", "4.10", "a = 1\nb = 2\ngrpc.client.server.enabled = 1\n"},
		"switched off":       {"a = 1\r\nGRPC.client.server.enabled=0 ; off\r\nb = 2\r\n", "4.10", "a = 1\r\nGRPC.client.server.enabled=1 ; off\r\nb = 2\r\n"},
		"quoted":             {"grpc.client.server.enabled = \"0\"\r\n", "4.10", "grpc.client.server.enabled = 1\r\n"},
		"no value":           {"grpc.client.server.enabled =\r\nb = 2\r\n", "4.10", "grpc.client.server.enabled =1\r\nb = 2\r\n"},
		"twice":              {"grpc.client.server.enabled = 1\ngrpc.client.server.enabled = 0\n", "4.10", "grpc.client.server.enabled = 1\ngrpc.client.server.enabled = 1\n"},
		"comment stays":      {"; grpc.client.server.enabled = 0\r\n", "4.10", "; grpc.client.server.enabled = 0\r\ngrpc.client.server.enabled = 1\r\n"},
		"4.x key stays":      {"grpc.client.server.enabled = 1\r\n", "5.0", "grpc.client.server.enabled = 1\r\nserver.game.telemetry.enabled = 1\r\n"},
		"old encoding":       {"; gr\xFC\xDFe\r\n", "4.10", "; gr\xFC\xDFe\r\ngrpc.client.server.enabled = 1\r\n"},
		"byte order mark":    {"\uFEFFgrpc.client.server.enabled = 0\r\n", "4.10", "\uFEFFgrpc.client.server.enabled = 1\r\n"},
		"UTF-16":             {utf16le("a = ü\r\n"), "4.10", utf16le("a = ü\r\ngrpc.client.server.enabled = 1\r\n")},
		"UTF-16, first line": {utf16le("\uFEFF")[2:] + utf16le("grpc.client.server.enabled = 0\r\n")[2:], "4.10", utf16le("grpc.client.server.enabled = 1\r\n")},
	}

	for name, test := range tests {
		t.Run(name, func(t *testing.T) {
			folder := t.TempDir()
			path := filepath.Join(folder, "user.cfg")
			if test.before != "" {
				put(t, test.before, path)
			}

			if TelemetryEnabled(folder, test.version) {
				t.Fatal("reported as on before the change")
			}
			if err := EnableTelemetry(folder, test.version); err != nil {
				t.Fatal(err)
			}
			if got, _ := os.ReadFile(path); string(got) != test.after {
				t.Fatalf("got  %q\nwant %q", got, test.after)
			}
			if !TelemetryEnabled(folder, test.version) {
				t.Fatal("still reported as off")
			}
			if backup, err := os.ReadFile(path + backupSuffix); test.before != "" && string(backup) != test.before {
				t.Fatalf("backup is %q, %v", backup, err)
			}

			if err := EnableTelemetry(folder, test.version); err != nil {
				t.Fatal(err)
			}
			if got, _ := os.ReadFile(path); string(got) != test.after {
				t.Fatalf("the second time changed it: %q", got)
			}
		})
	}
}

func TestTheFirstBackupOfTheSettingsStays(t *testing.T) {
	folder := t.TempDir()
	path := filepath.Join(folder, "user.cfg")
	put(t, "mine = 1\r\n", path)
	for _, version := range []string{"4.10", "5.0"} {
		if err := EnableTelemetry(folder, version); err != nil {
			t.Fatal(err)
		}
	}
	if backup, err := os.ReadFile(path + backupSuffix); string(backup) != "mine = 1\r\n" {
		t.Fatalf("backup is %q, %v", backup, err)
	}
}

func TestThePassphraseInUserCfg(t *testing.T) {
	for config, want := range map[string]string{
		"server.game.telemetry.passphrase = MadeUp123":                                          "MadeUp123",
		"Server.Game.Telemetry.Passphrase=MadeUp123\r\n":                                        "MadeUp123",
		"\tserver.game.telemetry.passphrase = \"two words; and more \" ; a comment\r\n":         "two words; and more ",
		"server.game.telemetry.passphrase = two words; and more  \r\nr_VSync = 1\r\n":           "two words; and more",
		"server.game.telemetry.passphrase = old\nserver.game.telemetry.passphrase = new\n":      "new",
		"server.game.telemetry.passphrase =\r\nserver.game.telemetry.enabled = 1\r\n":           "",
		"server.game.telemetry.passphrase = \"\"\r\n":                                           "",
		"; server.game.telemetry.passphrase = off\r\n-- server.game.telemetry.passphrase = off": "",
		"server.game.telemetry.passphrases = another setting\r\n":                               "",
		"server.game.telemetry.passphrase = " + strings.Repeat("x", 129):                        "",
		"server.game.telemetry.passphrase = gr\u00fc\u00dfe":                                    "",
		utf16le("\r\nserver.game.telemetry.passphrase = MadeUp123\r\n"):                         "MadeUp123",
	} {
		folder := t.TempDir()
		put(t, config, folder, "user.cfg")
		if got := strings.Join(TelemetryPassphrases(folder), " or "); got != want {
			t.Errorf("%q: got %q, want %q", config, got, want)
		}
	}
}

func TestTheGamesOwnOptions(t *testing.T) {
	folder := t.TempDir()
	if len(TelemetryPassphrases(folder)) != 0 || TelemetryEnabled(folder, "5.0") {
		t.Fatal("found options in an empty folder")
	}

	options := func(attributes string) {
		put(t, `<Attributes Version="55"><Attr name="Other" value="1"/>`+attributes+`</Attributes>`, folder, "USER", "Client", "0", "Profiles", "default", "attributes.xml")
	}
	options(`<Attr name="GameTelemetryEnabled" value="1"/><Attr name="GameTelemetryPassphrase" value="a&amp;b &quot;c&quot;"/>`)
	if got := TelemetryPassphrases(folder); !slices.Equal(got, []string{`a&b "c"`}) {
		t.Fatalf("got %q", got)
	}
	if !TelemetryEnabled(folder, "sc-alpha-5.0.0") || TelemetryEnabled(folder, "sc-alpha-4.10.0") {
		t.Fatal("the option switches telemetry on in 5.x, and only there")
	}
	put(t, "server.game.telemetry.enabled = 0\r\n", folder, "user.cfg")
	if TelemetryEnabled(folder, "5.0") {
		t.Fatal("user.cfg has the last word")
	}

	put(t, "server.game.telemetry.enabled = 1\r\nserver.game.telemetry.passphrase = made up\r\n", folder, "user.cfg")
	if got := TelemetryPassphrases(folder); !slices.Equal(got, []string{"made up", `a&b "c"`}) {
		t.Fatalf("got %q, want that of user.cfg first and then the game's own", got)
	}
	put(t, "server.game.telemetry.passphrase = a&b \"c\"\r\n", folder, "user.cfg")
	if got := TelemetryPassphrases(folder); !slices.Equal(got, []string{`a&b "c"`}) {
		t.Fatalf("got %q, but it is the same one twice", got)
	}
	put(t, "server.game.telemetry.enabled = 1\r\n", folder, "user.cfg")
	if got := TelemetryPassphrases(folder); !slices.Equal(got, []string{`a&b "c"`}) {
		t.Fatalf("got %q", got)
	}

	options(`<Attr name="GameTelemetryPassphrase" value="line&#10;break"/>`)
	if got := TelemetryPassphrases(folder); len(got) != 0 {
		t.Fatalf("%q cannot go into a header", got)
	}
}
