package tracker

import (
	"fmt"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	. "github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/gamelog"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/telemetry"
)

var (
	start   = time.Date(2026, 1, 2, 3, 0, 0, 0, time.UTC)
	mantis  = Ship{Class: "RSI_Mantis", ID: "900000000103"}
	gladius = Ship{Class: "AEGS_Gladius", ID: "900000000201"}
	// What is left of a ship for a salvage contract. The game removes it when the contract ends.
	wreck = Ship{Class: "RSI_Mantis_Unmanned_Salvage", ID: "900000000401"}
)

// session feeds a tracker with lines, one second apart, the way the engine does.
type session struct {
	*Tracker
	now time.Time
}

func newSession() *session { return &session{Tracker: &Tracker{}, now: start} }

func (s *session) read(texts ...string) {
	for _, text := range texts {
		s.now = s.now.Add(time.Second)
		s.readLog(Line(s.now, text))
	}
}

func (s *session) readLog(log string) {
	for line := range strings.Lines(log) {
		if entry, ok := gamelog.Parse([]byte(strings.TrimRight(line, "\r\n"))); ok {
			s.Log(entry)
		}
	}
}

// flush returns everything that is ready once no kill waits for a later line any more.
func (s *session) flush() []api.Report { return settled(s.Tracker) }

// settled reads on, without a new line, for as long as a kill waits for the line about its place or about the
// controls.
func settled(t *Tracker) []api.Report {
	var reports []api.Report
	for range releaseReads + 1 {
		reports = append(reports, t.Flush()...)
	}

	return reports
}

// playing starts a normal session of Sample_Vex on LIVE.
func playing() *session {
	s := newSession()
	s.readLog(Header(s.now, "LIVE", "4.10.201.48085", "sc-alpha-4.10.0"))
	s.read(Mode("SC_Frontend"), Login(Vex), Mode("SC_Default"))

	return s
}

func one(t *testing.T, reports []api.Report) api.Report {
	t.Helper()
	if len(reports) != 1 {
		t.Fatalf("got %d reports, want 1: %+v", len(reports), reports)
	}

	return reports[0]
}

func TestAKillIsReportedExactlyAsTheSiteExpectsIt(t *testing.T) {
	s := playing()
	s.read(
		Landing(Vex, "0", "55"), Station(Vex, "RR_JP_NyxCastra"), Jurisdiction("UEE"),
		QuantumTarget(gladius, "1234567"), RouteStart(gladius, "Stanton Gateway"), Landing(Vex, "55", "0"),
		Grid("nyx1"), Destroyed(mantis, Maru.ID, "SelfDestruct", Vex),
	)

	got := one(t, s.flush())
	want := api.Report{
		Environment: "LIVE",
		GameVersion: "4.10.201.48085",
		Pilot:       api.Pilot{Name: "Sample_Vex", GameID: "100000000001"},
		Kill: api.Kill{
			DestroyedAt:    "2026-01-02T03:00:11.000Z",
			VehicleID:      "900000000103",
			VehicleClass:   "RSI_Mantis",
			OwnerID:        "100000000002",
			Killer:         api.Pilot{Name: "Sample_Vex", GameID: "100000000001"},
			Reason:         "SelfDestruct",
			PilotShipClass: "AEGS_Gladius",
			Place: &api.Place{
				Source: "log", System: "Nyx", Body: "nyx1", Station: "RR_JP_NyxCastra", StationName: "Stanton Gateway",
				Hierarchy: []api.PlaceLevel{}, Jurisdiction: "UEE",
			},
		},
	}
	want.Kill.Key = key("LIVE", "900000000103", "2026-01-02T03:00:11.000Z")
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("got  %+v %+v\nwant %+v %+v", got, got.Kill.Place, want, want.Kill.Place)
	}
	if got.Role() != api.RoleKiller || len(s.flush()) != 0 {
		t.Fatalf("role %s, or reported twice", got.Role())
	}
}

func TestTheKeyIsTheOneOfTheContract(t *testing.T) {
	// printf 'LIVE|900000000103|2026-01-02T03:04:05.678Z' | shasum -a 256
	const want = "9bfba26f9b6b79cf99219a00109cd2e4f85038713ff2a9410d000f8e31e99648"
	if got := key("LIVE", "900000000103", "2026-01-02T03:04:05.678Z"); got != want {
		t.Fatalf("got %s", got)
	}
}

func TestWhatCountsAsAKill(t *testing.T) {
	computerKiller := func(name string) string {
		return Destroyed(mantis, Vex.ID, "Combat", Pilot{Name: name, ID: "900000000999"})
	}
	tests := map[string]struct {
		line string
		want api.Role // empty: not reported
	}{
		"my kill":                           {Destroyed(mantis, Maru.ID, "Combat", Vex), api.RoleKiller},
		"my kill, they self-destructed":     {Destroyed(mantis, Maru.ID, "SelfDestruct", Vex), api.RoleKiller},
		"my kill, they crashed":             {Destroyed(mantis, Maru.ID, "Collision", Vex), api.RoleKiller},
		"a reason nobody knows yet":         {Destroyed(mantis, Maru.ID, "SomethingNew", Vex), api.RoleKiller},
		"I was killed":                      {Destroyed(mantis, Vex.ID, "Combat", Maru), api.RoleVictim},
		"I crashed":                         {Destroyed(mantis, Vex.ID, "Collision", Vex), ""},
		"I self-destructed, nobody shot":    {Destroyed(mantis, Vex.ID, "SelfDestruct", Vex), ""},
		"I self-destructed under fire":      {Destroyed(mantis, Vex.ID, "SelfDestruct", Maru), api.RoleVictim},
		"a kill I saw":                      {Destroyed(mantis, Maru.ID, "Combat", Orrin), api.RoleWitness},
		"disabled, then destroyed":          {DestroyedLevel(mantis, Maru.ID, "Combat", 1, 2, Vex), api.RoleKiller},
		"only disabled":                     {DestroyedLevel(mantis, Maru.ID, "Combat", 0, 1, Vex), ""},
		"somebody else crashed":             {Destroyed(mantis, Maru.ID, "Collision", Maru), ""},
		"nobody's ship":                     {Destroyed(mantis, "0", "Combat", Vex), ""},
		"killed by nobody":                  {Destroyed(mantis, Vex.ID, "GameRules", Nobody), ""},
		"removed by the game":               {Destroyed(mantis, Maru.ID, "GameRules", Vex), ""},
		"a wreck put out for salvage":       {Destroyed(wreck, Maru.ID, "Combat", Vex), ""},
		"a wreck, removed by the game":      {Destroyed(wreck, "0", "GameRules", Vex), ""},
		"killed by a player without id":     {Destroyed(mantis, Vex.ID, "Combat", Pilot{Name: "Test-Maru", ID: "0"}), ""},
		"computer: PU":                      {computerKiller("PU_Human_Enemy_GroundCombat_NPC_Example"), ""},
		"computer: pilot":                   {computerKiller("PU_Pilots-Human-Criminal-Pilot_Light"), ""},
		"computer: AI":                      {computerKiller("AI_Example"), ""},
		"computer: module":                  {computerKiller("AIModule_Unmanned_PU_PDC"), ""},
		"computer: NPC":                     {computerKiller("NPC_Example"), ""},
		"computer: NPC inside":              {computerKiller("Example_NPC_Guard"), ""},
		"computer: citizen":                 {computerKiller("Citizen-123456"), ""},
		"computer: entity id":               {computerKiller("Example_Gunner_900000000777"), ""},
		"computer: turret":                  {computerKiller("Example_Turret_S3"), ""},
		"computer: faction":                 {computerKiller("XenoThreat_Example"), ""},
		"computer: spaces":                  {computerKiller("Security Guard"), ""},
		"computer: no name":                 {computerKiller(""), ""},
		"a player with a similar name":      {Destroyed(mantis, Vex.ID, "Combat", Pilot{Name: "Citizen_Example1", ID: Maru.ID}), api.RoleVictim},
		"a player named in small letters":   {Destroyed(mantis, Vex.ID, "Combat", Pilot{Name: "ai_example", ID: Maru.ID}), api.RoleVictim},
		"a player with a number at the end": {Destroyed(mantis, Vex.ID, "Combat", Pilot{Name: "Sample_2954", ID: Maru.ID}), api.RoleVictim},
	}

	for name, test := range tests {
		t.Run(name, func(t *testing.T) {
			s := playing()
			s.read(test.line)
			reports := s.flush()
			if test.want == "" {
				if len(reports) != 0 || s.Held() != 0 {
					t.Fatalf("got %+v, %d held", reports, s.Held())
				}
				return
			}
			if got := one(t, reports).Role(); got != test.want {
				t.Fatalf("got %s, want %s", got, test.want)
			}
		})
	}
}

func TestOnlyTheUniverseCounts(t *testing.T) {
	kill := Destroyed(mantis, Maru.ID, "Combat", Vex)
	for mode, want := range map[string]int{"SC_Default": 1, "EA_FreeFlight": 0, "EA_SquadronBattle": 0, "SC_Frontend": 0} {
		s := playing()
		s.read(Mode(mode), kill, Mode("SC_Default"))
		if got := len(s.flush()); got != want || s.Held() != 0 {
			t.Errorf("%s: %d reports and %d held, want %d", mode, got, s.Held(), want)
		}
	}

	s := playing()
	s.Telemetry(telemetry.Snapshot{Time: s.now, Mode: "EA_FreeFlight"})
	s.read(kill)
	if got := len(s.flush()); got != 0 {
		t.Errorf("the telemetry says Arena Commander, but %d kills were reported", got)
	}
}

func TestArenaCommanderEndsInTheMenuOrWithTheNextLoading(t *testing.T) {
	kill := Destroyed(mantis, Maru.ID, "Combat", Vex)
	loading := func(mode string) string { return fmt.Sprintf("Loading GameModeRecord='%s' with EGameModeId='x'", mode) }
	for name, test := range map[string]struct {
		lines []string
		want  int
	}{
		"a stray line":     {[]string{loading("EA_FreeFlight"), Mode("SC_Default"), kill}, 0},
		"through the menu": {[]string{loading("EA_FreeFlight"), Mode("SC_Frontend"), Mode("SC_Default"), kill}, 1},
		"straight back":    {[]string{loading("EA_FreeFlight"), loading("SC_Default"), kill}, 1},
		"the next match":   {[]string{Mode("EA_FreeFlight"), Mode("EA_SquadronBattle"), kill}, 0},
	} {
		s := playing()
		s.read(test.lines...)
		if got := len(s.flush()); got != test.want || s.Held() != 0 {
			t.Errorf("%s: %d reports and %d held, want %d", name, got, s.Held(), test.want)
		}
	}
}

func TestAPilotWhoseNameLooksLikeAComputersKeepsTheirKills(t *testing.T) {
	ace := Pilot{Name: "Turret_Ace", ID: Vex.ID}
	s := newSession()
	s.readLog(Header(s.now, "LIVE", "4.10.201.48085", "sc-alpha-4.10.0"))
	s.read(Login(ace), Mode("SC_Default"), Destroyed(mantis, Maru.ID, "Combat", ace))
	if got := one(t, s.flush()); got.Role() != api.RoleKiller || got.Kill.Killer.Name != "Turret_Ace" {
		t.Fatalf("got %+v", got)
	}
}

func TestAnOddShipFromTelemetryDoesNotSpoilTheKill(t *testing.T) {
	s := playing()
	s.read(QuantumTarget(gladius, "x"))
	s.Telemetry(telemetry.Snapshot{Time: s.now, ShipClass: "Some ship (new)"})
	s.read(Destroyed(mantis, Maru.ID, "Combat", Vex))
	if got := one(t, s.flush()).Kill.PilotShipClass; got != "AEGS_Gladius" {
		t.Fatalf("got %q", got)
	}
}

func TestKillsWaitUntilTheLogSaysWhoIsPlaying(t *testing.T) {
	s := newSession()
	s.read(Mode("SC_Default"), Destroyed(mantis, Maru.ID, "Combat", Vex), Destroyed(gladius, Orrin.ID, "Collision", Orrin))
	if len(s.flush()) != 0 || s.Held() != 2 {
		t.Fatalf("%d held, want 2", s.Held())
	}

	s.read(`Executable: D:\StarCitizen\PTU\Bin64\StarCitizen.exe`, "FileVersion: 5.0.1",
		"[Notice] <CLoginSession> [CompleteAuthentication] {success} Fully authenticated : handle[Sample_Vex] hub[1] in 1.5s")
	if len(s.flush()) != 0 || s.Held() != 2 || s.Pilot().Name != "Sample_Vex" {
		t.Fatalf("%d held for %+v: the id is still missing", s.Held(), s.Pilot())
	}

	s.read(Login(Vex))
	got := one(t, s.flush())
	if got.Pilot != (api.Pilot{Name: Vex.Name, GameID: Vex.ID}) || got.Environment != "PTU" || got.GameVersion != "5.0.1" ||
		got.Kill.Key != key("PTU", mantis.ID, got.Kill.DestroyedAt) || s.Held() != 0 {
		t.Fatalf("got %+v, %d held", got, s.Held())
	}
}

// A patch could reword the lines about Arena Commander and leave the ones about the universe alone.
func TestAKillInAnUnknownModeStaysOnHold(t *testing.T) {
	s := newSession()
	s.readLog(Header(s.now, "LIVE", Version5, "sc-alpha-5.0.0"))
	s.read(Login(Vex), Destroyed(mantis, Maru.ID, "Combat", Vex), Mode("SC_Default"))
	if reports := s.flush(); len(reports) != 0 || s.Held() != 1 {
		t.Fatalf("%d reported, %d held, want it held", len(reports), s.Held())
	}

	s.read(Destroyed(gladius, Maru.ID, "Combat", Vex))
	if got := one(t, s.flush()); got.Kill.VehicleID != gladius.ID {
		t.Fatalf("got %+v", got)
	}
}

// A log that never says who is playing, for example after a patch reworded that line, must not make the app keep
// more and more kills for as long as the game runs.
func TestOnlyTheNewestKillsAreHeld(t *testing.T) {
	const tooMany = 10
	ship := func(n int) Ship { return Ship{Class: "RSI_Mantis", ID: fmt.Sprint(900000001000 + n)} }

	for name, flushes := range map[string]bool{"read live": true, "read in one go": false} {
		s := newSession()
		s.read(Mode("SC_Default"))
		for n := range mostHeld + tooMany {
			s.read(Destroyed(ship(n), Maru.ID, "Combat", Vex))
			if flushes && len(s.Flush()) != 0 {
				t.Fatalf("%s: reported without a pilot", name)
			}
		}
		if s.Held() != mostHeld || len(s.waiting) != mostHeld {
			t.Fatalf("%s: %d held and %d kept, want %d", name, s.Held(), len(s.waiting), mostHeld)
		}

		// The ones given up are those held the longest: what the log tells in the end still completes the others.
		s.readLog(Header(s.now, "LIVE", "4.10.201.48085", "sc-alpha-4.10.0"))
		s.read(Login(Vex))
		reports := s.flush()
		if len(reports) != mostHeld || reports[0].Kill.VehicleID != ship(tooMany).ID || reports[mostHeld-1].Kill.VehicleID != ship(mostHeld+tooMany-1).ID || s.Held() != 0 {
			t.Fatalf("%s: %d reports and %d held", name, len(reports), s.Held())
		}
	}
}

// The limit is for kills that cannot be reported. The app reads a log from its first line when it starts, and
// then every kill of a long evening waits for the end of that one read.
func TestKillsThatCanBeReportedAreNeverGivenUp(t *testing.T) {
	// Somebody else's character logged in for a moment: kills that only lack the pilot's number, after one that
	// lacks nothing.
	s := playing()
	s.read(Destroyed(mantis, Maru.ID, "Combat", Orrin), "[Notice] <CLoginSession> [CompleteAuthentication] {success} Fully authenticated : handle[Test-Maru] hub[1] in 1.5s")
	for n := range 3 * mostHeld {
		s.read(Destroyed(Ship{Class: "AEGS_Gladius", ID: fmt.Sprint(900000002000 + n)}, Orrin.ID, "Combat", Vex))
	}
	if got := s.flush(); len(got) != 1 || got[0].Kill.VehicleID != mantis.ID || s.Held() != mostHeld {
		t.Fatalf("%d reports and %d held: %+v", len(got), s.Held(), got)
	}

	s = playing()
	for n := range 3 * mostHeld {
		s.read(Destroyed(Ship{Class: "AEGS_Gladius", ID: fmt.Sprint(900000002000 + n)}, Maru.ID, "Combat", Orrin))
	}
	if got := len(s.flush()); got != 3*mostHeld {
		t.Fatalf("%d of %d kills reported", got, 3*mostHeld)
	}
}

func TestAFolderTheSiteDoesNotKnowHoldsKills(t *testing.T) {
	s := newSession()
	s.readLog(Header(s.now, "MyCopy", "4.10", "sc-alpha-4.10.0"))
	s.read(Login(Vex), Mode("SC_Default"), Destroyed(mantis, Maru.ID, "Combat", Vex))
	if len(s.flush()) != 0 || s.Held() != 1 {
		t.Fatalf("%d held, want 1", s.Held())
	}
}

func TestANewLogIsANewSession(t *testing.T) {
	s := playing()
	s.read(Station(Vex, "RR_HUR_LEO"), QuantumTarget(gladius, "OOC_Stanton_1b_Aberdeen"), Destroyed(mantis, Maru.ID, "Combat", Vex))
	if len(s.Flush()) != 0 {
		t.Fatal("a kill without a body waits for one more batch")
	}
	s.Reset()
	if got := one(t, s.Flush()); got.Pilot.Name != Vex.Name || got.Kill.Place.Station != "RR_HUR_LEO" {
		t.Fatalf("got %+v", got)
	}

	s.readLog(Header(s.now, "PTU", "5.0.1", "sc-alpha-5.0.0"))
	s.read(Login(Maru), Mode("SC_Default"), Destroyed(gladius, Vex.ID, "Combat", Maru))
	got := one(t, s.flush())
	if got.Pilot.Name != Maru.Name || got.Environment != "PTU" || got.Kill.Place != nil || got.Kill.PilotShipClass != "" {
		t.Fatalf("something of the old session is left: %+v", got)
	}
}

// The game starts a new log for each session without naming the pilot, the channel or the version again.
func TestTheNextLogOfTheSameGameKeepsWhoIsPlaying(t *testing.T) {
	s := playing()
	s.read(Station(Vex, "RR_HUR_LEO"), QuantumTarget(gladius, "OOC_Stanton_1b_Aberdeen"))
	s.NextLog()

	// Arena Commander: the mode of the universe does not carry over, so this kill is never mistaken for one there.
	s.read(Destroyed(mantis, Maru.ID, "Combat", Vex))
	if len(s.flush()) != 0 || s.Held() != 1 {
		t.Fatalf("a kill before the new log names its mode is held: %d held", s.Held())
	}
	s.read(Mode("EA_FreeFlight"), Destroyed(Ship{Class: "AEGS_Gladius", ID: "900000000501"}, Maru.ID, "Combat", Vex))
	if got := s.flush(); len(got) != 0 {
		t.Fatalf("Arena Commander reported %+v", got)
	}

	// Back to the universe in yet another log.
	s.NextLog()
	s.read(Mode("SC_Default"), Destroyed(Ship{Class: "AEGS_Gladius", ID: "900000000502"}, Maru.ID, "Combat", Vex))
	got := one(t, s.flush())
	if got.Pilot != (api.Pilot{Name: Vex.Name, GameID: Vex.ID}) || got.Environment != "LIVE" || got.GameVersion == "" ||
		got.Kill.Place != nil || got.Kill.PilotShipClass != "" {
		t.Fatalf("got %+v, place %+v", got, got.Kill.Place)
	}

	// A new start of the game names its pilot again.
	s.NextLog()
	s.read(Login(Maru), Mode("SC_Default"), Destroyed(gladius, Vex.ID, "Combat", Maru))
	if got := one(t, s.flush()); got.Pilot.Name != Maru.Name || got.Pilot.GameID != Maru.ID {
		t.Fatalf("got %+v", got.Pilot)
	}
}

// Several logs are read in one go when the app starts late, so the next one can begin before the first Flush.
func TestAKillBeforeTheLogSaysWhoIsPlayingOutlivesThatLog(t *testing.T) {
	s := newSession()
	s.read(Mode("SC_Default"), Destroyed(mantis, Maru.ID, "Combat", Vex))
	s.readLog(Header(s.now, "LIVE", "4.10.201.48085", "sc-alpha-4.10.0"))
	s.read(Login(Vex))
	s.NextLog()
	s.read(Login(Orrin))
	if got := one(t, s.flush()); got.Pilot.Name != Vex.Name || got.Environment != "LIVE" || got.GameVersion == "" || got.Kill.VehicleID != mantis.ID {
		t.Fatalf("got %+v", got)
	}
}

func placeText(p *api.Place) string {
	if p == nil {
		return "nowhere"
	}

	return fmt.Sprintf("%s|%s|%s|%s|%v|%s|%s", p.Source, p.Body, p.Station, p.StationName, p.AtStation, p.Jurisdiction, p.System)
}

func TestThePlaceInTheLog(t *testing.T) {
	arrive := func(id, code string) string { return Landing(Vex, "1", id) + "\n" + Station(Vex, code) }
	tests := map[string]struct {
		lines []string
		want  string
	}{
		"nothing known":           {nil, "nowhere"},
		"in a city":               {[]string{arrive("5", "Stanton3_Area18"), Jurisdiction("ArcCorp")}, "log||Stanton3_Area18||true|ArcCorp|Stanton"},
		"left the city":           {[]string{arrive("5", "Stanton3_Area18"), Landing(Vex, "5", "0")}, "log||Stanton3_Area18||false||Stanton"},
		"came back":               {[]string{arrive("5", "Stanton3_Area18"), Landing(Vex, "5", "0"), Landing(Vex, "5", "5")}, "log||Stanton3_Area18||true||Stanton"},
		"next station, unnamed":   {[]string{arrive("5", "Stanton3_Area18"), Landing(Vex, "5", "6")}, "log||||false||Stanton"},
		"next station":            {[]string{Grid("nyx1"), arrive("5", "Stanton3_Area18"), arrive("6", "RR_ARC_LEO")}, "log||RR_ARC_LEO||true||Stanton"},
		"planet's name":           {[]string{arrive("6", "RR_ARC_LEO"), RouteStart(gladius, "ArcCorp")}, "log||RR_ARC_LEO||true||Stanton"},
		"gateway's name":          {[]string{arrive("6", "RR_JP_NyxCastra"), RouteStart(gladius, "Stanton Gateway"), RouteStart(gladius, "Nyx")}, "log||RR_JP_NyxCastra|Stanton Gateway|true||Nyx"},
		"quantum to a moon":       {[]string{arrive("6", "RR_HUR_LEO"), QuantumTarget(gladius, "OOC_Stanton_1b_Aberdeen"), Landing(Vex, "6", "0"), QuantumArrival(gladius)}, "log|OOC_Stanton_1b_Aberdeen|||false||Stanton"},
		"quantum, not there yet":  {[]string{Grid("OOC_Stanton_1_Hurston"), QuantumTarget(gladius, "OOC_Stanton_1b_Aberdeen")}, "log|OOC_Stanton_1_Hurston|||false||Stanton"},
		"quantum to a number":     {[]string{Grid("nyx1"), Jurisdiction("UEE"), QuantumTarget(gladius, "123456"), QuantumArrival(gladius)}, "log||||false|UEE|Nyx"},
		"somebody else's arrival": {[]string{Grid("nyx1"), QuantumTarget(gladius, "123456"), QuantumArrival(mantis)}, "log|nyx1|||false||Nyx"},
		"back in the menu":        {[]string{Grid("nyx1"), Mode("SC_Frontend"), Mode("SC_Default")}, "nowhere"},

		// A quantum jump leaves the station behind: the log names the next one only when the pilot lands there.
		"quantum to a city":    {[]string{arrive("5", "Stanton3_Area18"), Jurisdiction("ArcCorp"), QuantumTarget(gladius, "ObjectContainer_Lorville_City"), Landing(Vex, "5", "0"), Jurisdiction("UEE"), Jurisdiction("Hurston Dynamics"), QuantumArrival(gladius)}, "log||||false|Hurston Dynamics|Stanton"},
		"quantum, left unseen": {[]string{arrive("5", "Stanton3_Area18"), QuantumTarget(gladius, "123456"), QuantumArrival(gladius)}, "log||||false||Stanton"},
		"another ship arrives": {[]string{arrive("5", "RR_HUR_L5"), Landing(Vex, "5", "0"), QuantumTarget(gladius, "123456"), QuantumArrival(mantis)}, "log||RR_HUR_L5||false||Stanton"},
		"landed after quantum": {[]string{arrive("5", "Stanton3_Area18"), Landing(Vex, "5", "0"), QuantumTarget(gladius, "ObjectContainer_Lorville_City"), QuantumArrival(gladius), arrive("6", "Stanton1_Lorville")}, "log||Stanton1_Lorville||true||Stanton"},
		"quantum, old landing": {[]string{arrive("5", "Stanton3_Area18"), Landing(Vex, "5", "0"), QuantumTarget(gladius, "123456"), QuantumArrival(gladius), Station(Vex, "Stanton1_Lorville"), Landing(Vex, "0", "5")}, "log||Stanton3_Area18||true||Stanton"},
		"5.x, before arriving": {[]string{arrive("4", "RR_JP_NyxCastra"), QuantumTarget(gladius, "123456"), Landing(Vex, "4", "0"), Grid("nyx1")}, "log|nyx1|RR_JP_NyxCastra||false||Nyx"},
		"5.x, after arriving":  {[]string{arrive("4", "RR_JP_NyxCastra"), QuantumTarget(gladius, "123456"), Landing(Vex, "4", "0"), Grid("nyx1"), QuantumArrival(gladius), Grid("nyx1")}, "log|nyx1|||false||Nyx"},

		// Only a landing after the destination was chosen, with no leaving since, puts the arrival at the station.
		"quantum, named again": {[]string{arrive("5", "RR_ARC_LEO"), Landing(Vex, "5", "0"), QuantumTarget(gladius, "123456"), Station(Vex, "RR_ARC_LEO"), QuantumArrival(gladius)}, "log||||false||Stanton"},
		"quantum after a stop": {[]string{arrive("5", "Stanton3_Area18"), Landing(Vex, "5", "0"), QuantumTarget(gladius, "123456"), arrive("6", "RR_ARC_LEO"), Landing(Vex, "6", "0"), QuantumArrival(gladius)}, "log||||false||Stanton"},
		"same target again":    {[]string{QuantumTarget(gladius, "123456"), QuantumArrival(gladius), arrive("5", "Stanton3_Area18"), QuantumTarget(gladius, "123456"), QuantumArrival(gladius)}, "log||||false||Stanton"},

		// An arrival at the station itself forgets nothing.
		"quantum to a station": {[]string{arrive("5", "RR_ARC_LEO"), Landing(Vex, "5", "0"), QuantumTarget(gladius, "123456"), arrive("6", "RR_JP_StantonMagnus"), QuantumArrival(gladius)}, "log||RR_JP_StantonMagnus||true||Stanton"},
		"quantum back":         {[]string{arrive("5", "RR_ARC_LEO"), Landing(Vex, "5", "0"), QuantumTarget(gladius, "123456"), Landing(Vex, "0", "5"), QuantumArrival(gladius)}, "log||RR_ARC_LEO||true||Stanton"},
		"quantum to its code":  {[]string{arrive("5", "RR_HUR_L5"), Landing(Vex, "5", "0"), QuantumTarget(gladius, "RR_HUR_L5"), QuantumArrival(gladius)}, "log||RR_HUR_L5||false||Stanton"},
	}

	for name, test := range tests {
		t.Run(name, func(t *testing.T) {
			s := playing()
			for _, lines := range test.lines {
				s.read(strings.Split(lines, "\n")...)
			}
			s.read(Destroyed(mantis, Maru.ID, "Combat", Vex))
			if got := placeText(one(t, s.flush()).Kill.Place); got != test.want {
				t.Fatalf("got  %s\nwant %s", got, test.want)
			}
		})
	}
}

// Since a jump leaves no station behind, more kills name the system alone. They wait one batch for a place and no longer. Told
// with a ship the pilot lost: a kill of their own waits longer, for a line about the controls.
func TestAKillWithoutAPlaceWaitsOneBatchAndIsSent(t *testing.T) {
	for want, known := range map[string][]string{"log||||false||Stanton": nil, "log||||false|UEE|Stanton": {Jurisdiction("UEE")}} {
		s := playing()
		s.read(known...)
		s.read(Landing(Vex, "0", "5"), Station(Vex, "Stanton3_Area18"), Landing(Vex, "5", "0"), QuantumTarget(gladius, "123456"),
			QuantumArrival(gladius), Destroyed(mantis, Vex.ID, "Combat", Maru))
		if len(s.Flush()) != 0 {
			t.Fatalf("%s: reported before the next batch could name the place", want)
		}
		if got := placeText(one(t, s.Flush()).Kill.Place); got != want {
			t.Fatalf("got  %s\nwant %s", got, want)
		}
		if len(s.Flush()) != 0 || len(s.waiting) != 0 {
			t.Fatalf("%s: reported twice, or %d still wait", want, len(s.waiting))
		}
	}
}

func TestThePlaceOfTheExplosion(t *testing.T) {
	s := playing()
	s.read(Destroyed(mantis, Maru.ID, "Combat", Vex))
	if len(s.Flush()) != 0 {
		t.Fatal("reported before the next batch could name the place")
	}
	s.read(ThrownOut(Maru, gladius, "pyro3"), ThrownOut(Maru, mantis, "pyro5a"))
	if got := placeText(one(t, s.flush()).Kill.Place); got != "log|pyro5a|||false||Pyro" {
		t.Fatalf("got %s", got)
	}
}

func TestThePilotsShip(t *testing.T) {
	seen := func(age time.Duration) func(*session) {
		return func(s *session) {
			s.Telemetry(telemetry.Snapshot{Time: s.now.Add(-age), ShipClass: "ANVL_Arrow"})
			s.Telemetry(telemetry.Snapshot{Time: s.now})
		}
	}
	lines := func(texts ...string) func(*session) { return func(s *session) { s.read(texts...) } }

	tests := map[string]struct {
		before func(*session)
		want   api.Text
	}{
		"unknown":                 {func(*session) {}, ""},
		"telemetry":               {seen(0), "ANVL_Arrow"},
		"telemetry, a moment ago": {seen(20 * time.Second), "ANVL_Arrow"},
		"telemetry, long ago":     {seen(time.Minute), ""},
		"telemetry first":         {func(s *session) { s.read(QuantumTarget(gladius, "x")); seen(0)(s) }, "ANVL_Arrow"},
		"telemetry too old, log":  {func(s *session) { s.read(QuantumTarget(gladius, "x")); seen(time.Hour)(s) }, "AEGS_Gladius"},
		"quantum target":          {lines(QuantumTarget(gladius, "x")), "AEGS_Gladius"},
		"just left the seat":      {lines(SeatLeft(gladius)), "AEGS_Gladius"},
		"left the seat before":    {lines(SeatLeft(gladius), Noise(0), Noise(1), Noise(2), Noise(0), Noise(1)), ""},
		"lost that ship":          {lines(QuantumTarget(gladius, "x"), Destroyed(gladius, Vex.ID, "Combat", Nobody)), ""},
		"the game removed it":     {lines(QuantumTarget(gladius, "x"), Destroyed(gladius, Vex.ID, "GameRules", Nobody)), ""},
	}

	for name, test := range tests {
		t.Run(name, func(t *testing.T) {
			s := playing()
			test.before(s)
			s.flush()
			s.read(Destroyed(mantis, Maru.ID, "Combat", Vex))
			if got := one(t, s.flush()).Kill.PilotShipClass; got != test.want {
				t.Fatalf("got %q, want %q", got, test.want)
			}
		})
	}
}

func TestThePlaceFromTelemetry(t *testing.T) {
	if got := clean("Ex\x00ample\n" + strings.Repeat("ü", 200)); got != "Example"+strings.Repeat("ü", 89) {
		t.Fatalf("got %q", got)
	}

	path := []telemetry.Spot{}
	for n := range 10 {
		path = append(path, telemetry.Spot{ID: fmt.Sprint("id", n), Name: fmt.Sprint("Level ", n)})
	}
	s := playing()
	s.read(Grid("nyx1"), Jurisdiction("UEE"))
	s.Telemetry(telemetry.Snapshot{Time: s.now, Path: path, Jurisdiction: "Ungoverned"})

	s.read(Destroyed(mantis, Maru.ID, "Combat", Vex))
	got := one(t, s.flush()).Kill.Place
	if placeText(got) != "telemetry|nyx1|||false|Ungoverned|Nyx" || len(got.Hierarchy) != 8 || got.Hierarchy[0] != (api.PlaceLevel{ID: "id0", Name: "Level 0"}) {
		t.Fatalf("got %+v", got)
	}

	s.now = s.now.Add(time.Minute)
	s.read(Destroyed(gladius, Maru.ID, "Combat", Vex))
	if got := one(t, s.flush()).Kill.Place; placeText(got) != "log|nyx1|||false|UEE|Nyx" || len(got.Hierarchy) != 0 {
		t.Fatalf("old telemetry was used: %+v", got)
	}
}
