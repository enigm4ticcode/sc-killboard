package gamelog

import (
	"fmt"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
)

var (
	at    = time.Date(2026, 1, 2, 3, 4, 5, 678_000_000, time.UTC)
	ship  = fakegame.Ship{Class: "RSI_Mantis", ID: "900000000103"}
	mine  = fakegame.Ship{Class: "AEGS_Gladius_Example", ID: "900000000201"}
	fight = Destroyed{
		Vehicle:    Vehicle{"RSI_Mantis", "900000000103"},
		OwnerID:    fakegame.Maru.ID,
		Reason:     "SelfDestruct",
		LevelTo:    2,
		KillerName: fakegame.Vex.Name,
		KillerID:   fakegame.Vex.ID,
	}
)

func TestParse(t *testing.T) {
	disabled, withZone, withShipZone, byNobody := fight, fight, fight, fight
	disabled.LevelTo = 1
	withZone.Zone = "nyx1"
	byNobody.KillerName, byNobody.KillerID = "none", "0"

	destroyedLine := fakegame.Destroyed(ship, fakegame.Maru.ID, "SelfDestruct", fakegame.Vex)

	tests := map[string]struct {
		text string
		want any
	}{
		"destroyed":                            {destroyedLine, fight},
		"destroyed, other team":                {strings.Replace(destroyedLine, "Team_CGP4", "Team_CGP12", 1), fight},
		"destroyed, rate limited":              {"[SPAM 12]" + destroyedLine, fight},
		"destroyed, rate limited with a space": {"[SPAM 12] " + destroyedLine, fight},
		"destroyed, in a known zone":           {strings.Replace(destroyedLine, "] class", "] in zone 'nyx1' class", 1), withZone},
		"destroyed, in a ship":                 {strings.Replace(destroyedLine, "] class", "] in zone 'Hangar 3' class", 1), withShipZone},
		"disabled":                             {fakegame.DestroyedLevel(ship, fakegame.Maru.ID, "SelfDestruct", 0, 1, fakegame.Vex), disabled},
		"destroyed by nobody":                  {fakegame.Destroyed(ship, fakegame.Maru.ID, "SelfDestruct", fakegame.Nobody), byNobody},
		"destroyed, cut short":                 {destroyedLine[:200], nil},
		"destroyed, reason is not a word":      {strings.Replace(destroyedLine, "[SelfDestruct]", "[<b>]", 1), nil},

		"version":                 {"FileVersion: 4.10.201.48085", FileVersion{"4.10.201.48085"}},
		"version, strange":        {"FileVersion: 4.10 <b>", nil},
		"branch, strange":         {"Branch: sc alpha", nil},
		"branch":                  {"Branch: sc-alpha-4.10.0", Branch{"sc-alpha-4.10.0"}},
		"channel":                 {`Executable: D:\Games\StarCitizen\TECH-PREVIEW\Bin64\StarCitizen.exe`, Installation{"TECH-PREVIEW"}},
		"channel, with arguments": {`Executable: C:\A B\StarCitizen\LIVE\Bin64\StarCitizen.exe -x`, Installation{"LIVE"}},
		"not the game":            {`Executable: C:\Tools\Editor.exe`, nil},

		"character":    {fakegame.Login(fakegame.Vex), Login{fakegame.Vex.Name, fakegame.Vex.ID}},
		"4.x login":    {"[Notice] <Legacy login response> [CIG-net] User Login Success - Handle[Sample_Vex] - Time[123456] [Team_GameServices][Login]", Login{Name: "Sample_Vex"}},
		"5.x login":    {"[Notice] <CLoginSession> [CompleteAuthentication] {success} Fully authenticated : handle[Sample_Vex] hub[1] in 1.5s [Team_GameServices][Login]", Login{Name: "Sample_Vex"}},
		"failed login": {"[Notice] <CLoginSession> [CompleteAuthentication] {failure} Not authenticated : handle[Sample_Vex]", nil},

		"menu":            {fakegame.Mode("SC_Frontend"), Mode{Rules: "SC_Frontend"}},
		"universe":        {fakegame.Mode("SC_Default"), Mode{Rules: "SC_Default"}},
		"task finished":   {`[Notice] <ContextEstablisherTaskFinished> establisher="Network" message="CET completed" state=eCVS_Initial(0) map="megamap" gamerules="SC_Default" sessionId="x"`, Mode{Rules: "SC_Default"}},
		"arena commander": {"Loading GameModeRecord='EA_FreeFlight' with EGameModeId='EA_FreeFlight'", Mode{Rules: "EA_FreeFlight", Loading: true}},
		"join":            {"[Notice] <Join PU> address[192.0.2.1] port[64000] shard[pub_example_1_010] locationId[1] [Team_GameServices]", Mode{Rules: "SC_Default"}},

		"station":                    {fakegame.Station(fakegame.Vex, "RR_JP_NyxCastra"), Station{"RR_JP_NyxCastra"}},
		"landed":                     {fakegame.Landing(fakegame.Vex, "0", "55"), Landing{ID: "55", Location: "2"}},
		"left":                       {fakegame.Landing(fakegame.Vex, "55", "0"), Landing{ID: "0", Location: "2"}},
		"far from the landing":       {fakegame.Moving(fakegame.Vex, "55", "2", "3"), Landing{ID: "0", Location: "3"}},
		"landing, cut short":         {"[Notice] <Update Inventory Location> Player [Sample_Vex] is changing location. Landing [0] -> [55]", Landing{ID: "55"}},
		"grid":                       {fakegame.Grid("nyx1"), Body{Code: "nyx1"}},
		"planet loaded":              {fakegame.PlanetLoaded("nyx1"), PlanetLoaded{"nyx1"}},
		"planet with new technology": {"[Notice] <Planet Scatter Assets Loaded> Planet 'nyx1' (entity 900000000997): 1 veg assets [Team_PlanetTech][Planet]", nil}, // written far away from it too
		"something else loaded":      {fakegame.PlanetLoaded("Example_Rock"), nil},
		"door on a planet":           {fakegame.Door("nyx1"), Body{Code: "nyx1"}},
		"door on a moon":             {fakegame.Door("OOC_Stanton_2b_Daymar"), Body{Code: "OOC_Stanton_2b_Daymar"}},
		"door in a station":          {fakegame.Door("rs_ext_example"), nil},
		"door in open space":         {fakegame.Door("nyx"), nil},
		"grid of a moon":             {fakegame.Grid("OOC_Stanton_2b_Daymar"), Body{Code: "OOC_Stanton_2b_Daymar"}},
		"grid of a city":             {fakegame.Grid("Area18_central"), nil},
		"thrown out":                 {fakegame.ThrownOut(fakegame.Maru, ship, "pyro5a"), Body{"pyro5a", Vehicle{"RSI_Mantis", "900000000103"}}},
		"thrown out into a hangar":   {fakegame.ThrownOut(fakegame.Maru, ship, "Hangar_01"), nil},
		"route start":                {fakegame.RouteStart(mine, "Stanton Gateway"), RouteStart{"Stanton Gateway"}},
		"target":                     {fakegame.QuantumTarget(mine, "OOC_Stanton_1b_Aberdeen"), QuantumTarget{Vehicle{"AEGS_Gladius_Example", "900000000201"}, "OOC_Stanton_1b_Aberdeen"}},
		"arrival":                    {fakegame.QuantumArrival(mine), QuantumArrival{Vehicle{"AEGS_Gladius_Example", "900000000201"}}},
		"jump broken off":            {fakegame.QuantumBroken(mine), QuantumBroken{"900000000201"}},
		"jump broken off, reason":    {"[Notice] <QT Abort Reason Spool Changed> [QuantumDrive][AbortNotice] Spool status changed in QT. State: Flight_In_Progress Previous: Complete New: Off BlockingSpooling: 0 - HasAuthority: 0 Drive: 900000000999 Vehicle: 900000000201 [Team_CGP4][QuantumTravel]", QuantumBroken{"900000000201"}},
		"jump broken off, by hand":   {"[Notice] <QT Abort Reason Engage Toggle> [QuantumDrive][AbortNotice] Engage toggled during QT. State: Flight_In_Progress - HasAuthority: 0 Drive: 900000000999 Vehicle: 900000000201 [Team_CGP4][QuantumTravel]", QuantumBroken{"900000000201"}},
		"pulled out of the jump":     {strings.Replace(fakegame.QuantumBroken(mine), "LastExitReason: ", "LastExitReason: Interdiction Jammer Nearby", 1), QuantumBroken{"900000000201"}},
		"jump never begun":           {strings.Replace(fakegame.QuantumBroken(mine), "Flight_In_Progress", "Spooling", 1), nil},
		"map in the ship":            {fakegame.Starmap(mine), Flying{Vehicle{"AEGS_Gladius_Example", "900000000201"}}},
		"map without a ship":         {"[Notice] <Failed to get starmap route data!> [CL][1] | NULL ENTITY|CSCItemNavigation::GetStarmapRouteSegmentData|No Route loaded!", nil},
		"loading screen, Pyro":       {fakegame.LoadingScreen("Pyro"), System{"Pyro"}},
		"loading screen, Stanton":    {fakegame.LoadingScreen("pu"), System{"Stanton"}},
		"loading screen, menu":       {fakegame.LoadingScreen("Frontend_Main"), nil},
		"loading screen, arena":      {"Loading screen for EA_Kareah : EA_FreeFlight closed after 9.87 seconds", nil},
		"jump point":                 {fakegame.SystemChange(fakegame.Vex, "Stanton", "Pyro"), System{"Pyro"}},
		"jump point, 4.x":            {"[Notice] <Changing Solar System> Client entity Sample_Vex was found in tunnel zone JumpTunnelHost_1, changing system from Pyro to Stanton | CL1 | NOT AUTH | Pyro | JumpTunnelHost_1 [1] [Team_VehicleFeatures][JumpSystem]", System{"Stanton"}},
		"seat left":                  {fakegame.SeatLeft(mine), SeatLeft{Vehicle{"AEGS_Gladius_Example", "900000000201"}}},
		"jurisdiction":               {fakegame.Jurisdiction("People's Alliance"), Jurisdiction{"People's Alliance"}},
		"other message":              {`[Notice] <SHUDEvent_OnNotification> Added notification "Hangar Request Completed: " [1] to queue.`, nil},
		"message cut over two lines": {`[Notice] <SHUDEvent_OnNotification> Added notification "Crime Committed: Example`, nil},

		"noise, untagged": {fakegame.Noise(0), nil},
		"noise, tagged":   {fakegame.Noise(1), nil},
		"noise, error":    {fakegame.Noise(2), nil},
		"empty":           {"", nil},
		"open bracket":    {"[", nil},
		"open spam":       {"[SPAM 3", nil},
		"tag without end": {"[Notice] <Vehicle Destroyed", nil},
	}

	for name, test := range tests {
		t.Run(name, func(t *testing.T) {
			line := strings.TrimSuffix(fakegame.Line(at, test.text), "\r\n")
			entry, ok := Parse([]byte(line))
			if ok != (test.want != nil) || !reflect.DeepEqual(entry.Event, test.want) {
				t.Fatalf("got %#v, %v\nwant %#v", entry.Event, ok, test.want)
			}
			if ok && !entry.Time.Equal(at) {
				t.Fatalf("time is %v, want %v", entry.Time, at)
			}
		})
	}
}

func TestParseRefusesLinesWithoutAGoodTime(t *testing.T) {
	text := fakegame.Destroyed(ship, fakegame.Maru.ID, "Combat", fakegame.Vex)
	for _, line := range []string{"", text, "<> " + text, "<2026-13-02T03:04:05.678Z> " + text, "<2026-01-02 03:04:05.678Z> " + text} {
		if entry, ok := Parse([]byte(line)); ok {
			t.Errorf("%.40q was accepted as %#v", line, entry)
		}
	}
}

func TestParseNeverKeepsTheAccountID(t *testing.T) {
	entry, ok := Parse([]byte(strings.TrimSpace(fakegame.Line(at, fakegame.Login(fakegame.Vex)))))
	if !ok || strings.Contains(fmt.Sprintf("%#v", entry), "7654321") {
		t.Fatalf("got %#v, %v", entry, ok)
	}
}

func FuzzParse(f *testing.F) {
	for _, text := range []string{
		fakegame.Destroyed(ship, fakegame.Maru.ID, "Combat", fakegame.Vex), fakegame.Login(fakegame.Vex), fakegame.Mode("SC_Default"),
		fakegame.Station(fakegame.Vex, "RR_HUR_LEO"), fakegame.Landing(fakegame.Vex, "1", "0"), fakegame.Grid("nyx1"),
		fakegame.ThrownOut(fakegame.Maru, ship, "nyx1"), fakegame.RouteStart(mine, "Stanton Gateway"), fakegame.QuantumTarget(mine, "pyro3"),
		fakegame.QuantumArrival(mine), fakegame.SeatLeft(mine), fakegame.Jurisdiction("UEE"), "[SPAM 3] " + fakegame.Noise(1), "FileVersion: 5.0",
	} {
		f.Add([]byte(fakegame.Line(at, text)))
	}

	f.Fuzz(func(t *testing.T, line []byte) {
		entry, ok := Parse(line)
		if ok != (entry.Event != nil) {
			t.Fatalf("ok is %v for %#v", ok, entry.Event)
		}
		if kill, isKill := entry.Event.(Destroyed); isKill && (kill.Vehicle.ID == "" || kill.Vehicle.Class == "" || kill.KillerID == "" || kill.LevelTo < 0 || kill.LevelTo > 9) {
			t.Fatalf("incomplete: %#v", kill)
		}
	})
}

func BenchmarkParseNoise(b *testing.B) {
	lines := [][]byte{}
	for n := range 3 {
		lines = append(lines, []byte(strings.TrimSpace(fakegame.Line(at, fakegame.Noise(n)))))
	}
	b.ReportAllocs()
	for n := 0; b.Loop(); n++ {
		Parse(lines[n%3])
	}
}
