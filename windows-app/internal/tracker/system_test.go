package tracker

import (
	"testing"

	. "github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
)

// placeOfKill is where a kill is reported after these lines.
func placeOfKill(t *testing.T, lines ...string) string {
	t.Helper()
	s := playing()
	s.read(lines...)
	s.read(Destroyed(mantis, Maru.ID, "Combat", Vex))

	return placeText(one(t, s.flush()).Kill.Place)
}

func TestTheStarSystemIsAlwaysKnown(t *testing.T) {
	for name, test := range map[string]struct {
		lines []string
		want  string
	}{
		"from the loading screen":      {[]string{LoadingScreen("Pyro")}, "log||||false||Pyro"},
		"Stanton is called pu there":   {[]string{LoadingScreen("pu")}, "log||||false||Stanton"},
		"a system nobody knows yet":    {[]string{LoadingScreen("Castra")}, "log||||false||Castra"},
		"after a jump point":           {[]string{LoadingScreen("Pyro"), SystemChange(Vex, "Pyro", "Nyx")}, "log||||false||Nyx"},
		"through it, station is gone":  {[]string{LoadingScreen("Pyro"), Station(Vex, "RR_P3_LEO"), Grid("pyro3"), Landing(Vex, "5", "0"), SystemChange(Vex, "Pyro", "Nyx")}, "log||||false||Nyx"},
		"next station came first":      {[]string{LoadingScreen("Pyro"), Station(Vex, "RR_JP_NyxPyro"), SystemChange(Vex, "Pyro", "Nyx")}, "log||RR_JP_NyxPyro||true||Nyx"},
		"a station tells it":           {[]string{Station(Vex, "RR_P3_LEO")}, "log||RR_P3_LEO||true||Pyro"},
		"a station corrects it":        {[]string{LoadingScreen("pu"), Station(Vex, "Nyx_Levski")}, "log||Nyx_Levski||true||Nyx"},
		"a gateway is where it stands": {[]string{LoadingScreen("Nyx"), Station(Vex, "RR_JP_StantonPyro")}, "log||RR_JP_StantonPyro||true||Stanton"},
		"a city's code tells it":       {[]string{Station(Vex, "Hospital_Stanton1_Lorville")}, "log||Hospital_Stanton1_Lorville||true||Stanton"},
		"a code that tells nothing":    {[]string{LoadingScreen("Nyx"), Station(Vex, "TransitPoint_Example")}, "log||TransitPoint_Example||true||Nyx"},
		"a planet tells it":            {[]string{Grid("OOC_Stanton_2b_Daymar")}, "log|OOC_Stanton_2b_Daymar|||false||Stanton"},
		"not from the last session":    {[]string{LoadingScreen("Pyro"), Mode("SC_Frontend"), Mode("SC_Default")}, "nowhere"},
	} {
		t.Run(name, func(t *testing.T) {
			if got := placeOfKill(t, test.lines...); got != test.want {
				t.Fatalf("got  %s\nwant %s", got, test.want)
			}
		})
	}
}

// The pilot leaves a station and drops out of the jump far away from everything: the kill is in Pyro, not near the
// station. Nor is it at the one where the pilot wakes up a moment later.
func TestAJumpThatIsBrokenOffLeavesTheStationBehind(t *testing.T) {
	leave := []string{LoadingScreen("Pyro"), Landing(Vex, "0", "5"), Station(Vex, "RR_P3_LEO"), Grid("pyro3"), Starmap(gladius), Landing(Vex, "5", "0")}
	for name, test := range map[string]struct {
		lines []string
		want  string
	}{
		"own ship":                           {[]string{QuantumBroken(gladius)}, "log||||false||Pyro"},
		"somebody else's":                    {[]string{QuantumBroken(mantis)}, "log|pyro3|RR_P3_LEO||false||Pyro"},
		"own ship arrives":                   {[]string{QuantumArrival(gladius)}, "log||||false||Pyro"},
		"another arrives":                    {[]string{QuantumArrival(mantis)}, "log|pyro3|RR_P3_LEO||false||Pyro"},
		"landed on the jump":                 {[]string{Landing(Vex, "0", "6"), Station(Vex, "RR_P2_L4"), QuantumArrival(gladius)}, "log||RR_P2_L4||true||Pyro"},
		"in the next ship, map never opened": {[]string{SeatLeft(gladius), QuantumBroken(mantis)}, "log||||false||Pyro"},
		"in the next ship":                   {[]string{SeatLeft(gladius), Starmap(mantis), QuantumBroken(mantis)}, "log||||false||Pyro"},
	} {
		t.Run(name, func(t *testing.T) {
			if got := placeOfKill(t, append(append([]string{}, leave...), test.lines...)...); got != test.want {
				t.Fatalf("got  %s\nwant %s", got, test.want)
			}
		})
	}

	s := playing()
	s.read(append(leave, QuantumBroken(gladius), SeatLeft(gladius), Destroyed(gladius, Vex.ID, "Combat", Maru), Landing(Vex, "0", "6"), Station(Vex, "RR_P2_L4"))...)
	if got := placeText(one(t, s.flush()).Kill.Place); got != "log||||false||Pyro" {
		t.Fatalf("a loss in deep space is reported at %s, where the pilot woke up", got)
	}
}

// As long as the log has not named the pilot's ship, a jump may be theirs. Away from a station it is taken for that:
// the system alone is right, and the station may be wrong.
func TestAJumpOfAnUnknownShip(t *testing.T) {
	at := []string{LoadingScreen("Pyro"), Landing(Vex, "0", "5"), Station(Vex, "RR_P3_LEO")}
	if got := placeOfKill(t, append(at, QuantumBroken(gladius), QuantumArrival(gladius))...); got != "log||RR_P3_LEO||true||Pyro" {
		t.Fatalf("a jump took a pilot away who stands in the station: %s", got)
	}
	for _, jump := range []string{QuantumBroken(gladius), QuantumArrival(gladius)} {
		if got := placeOfKill(t, append(append([]string{}, at...), Landing(Vex, "5", "0"), jump)...); got != "log||||false||Pyro" {
			t.Fatalf("the station stays after a jump: %s", got)
		}
	}
}

// 5.0 writes nothing about a jump that arrives. The pilot's own change of place shows it: from the station to the space
// around it, and from there to the open space, seconds after the jump begins.
func TestAPilotWhoIsFarAwayIsNotNearTheStation(t *testing.T) {
	at := []string{LoadingScreen("Pyro"), Landing(Vex, "0", "5"), Station(Vex, "RR_P3_LEO"), Grid("pyro3")}
	for name, test := range map[string]struct {
		lines []string
		want  string
	}{
		"just outside":         {[]string{Moving(Vex, "5", "5", "71")}, "log|pyro3|RR_P3_LEO||false||Pyro"},
		"still there":          {[]string{Moving(Vex, "5", "5", "71"), Moving(Vex, "5", "71", "71")}, "log|pyro3|RR_P3_LEO||false||Pyro"},
		"in the open space":    {[]string{Moving(Vex, "5", "5", "71"), Moving(Vex, "5", "71", "72")}, "log||||false||Pyro"},
		"and near a planet":    {[]string{Moving(Vex, "5", "5", "71"), Moving(Vex, "5", "71", "72"), Moving(Vex, "5", "72", "73"), Grid("pyro2")}, "log|pyro2|||false||Pyro"},
		"back at the station":  {[]string{Moving(Vex, "5", "5", "71"), Moving(Vex, "5", "71", "72"), Landing(Vex, "0", "5")}, "log||RR_P3_LEO||true||Pyro"},
		"at one nobody named":  {[]string{Moving(Vex, "5", "5", "71"), Moving(Vex, "5", "71", "72"), Landing(Vex, "0", "6")}, "log||||false||Pyro"},
		"at the first again":   {[]string{Landing(Vex, "5", "6"), Station(Vex, "RR_P2_L4"), Landing(Vex, "6", "5")}, "log||RR_P3_LEO||true||Pyro"},
		"in the next session":  {[]string{Mode("SC_Frontend"), Mode("SC_Default"), LoadingScreen("Pyro"), Landing(Vex, "0", "5")}, "log||RR_P3_LEO||true||Pyro"},
		"woke up in a station": {[]string{Moving(Vex, "5", "5", "71"), Moving(Vex, "5", "71", "72"), Landing(Vex, "0", "5"), Moving(Vex, "5", "5", "71")}, "log||RR_P3_LEO||false||Pyro"},
	} {
		t.Run(name, func(t *testing.T) {
			if got := placeOfKill(t, append(append([]string{}, at...), test.lines...)...); got != test.want {
				t.Fatalf("got  %s\nwant %s", got, test.want)
			}
		})
	}
}

// 5.0 writes no line about the way through a jump point. The planet that is loaded at its other end shows it.
func TestTheWayThroughAJumpPoint(t *testing.T) {
	loading := []string{PlanetLoaded("OOC_Stanton_1b_Aberdeen"), PlanetLoaded("nyx1"), PlanetLoaded("pyro5"), PlanetLoaded("OOC_Stanton_4_Microtech")}
	gateway := append(append([]string{}, loading...), LoadingScreen("Pyro"), Landing(Vex, "0", "7"), Station(Vex, "RR_JP_PyroNyx"))
	for name, test := range map[string]struct {
		lines []string
		want  string
	}{
		"while the universe loads":   {loading, "nowhere"},
		"after loading":              {append(append([]string{}, loading...), LoadingScreen("Pyro")), "log||||false||Pyro"},
		"another planet of the same": {append(append([]string{}, gateway...), PlanetLoaded("pyro3")), "log||RR_JP_PyroNyx||true||Pyro"},
		"through to Nyx":             {append(append([]string{}, gateway...), PlanetLoaded("nyx1"), Moving(Vex, "7", "7", "8"), Landing(Vex, "7", "9")), "log||||false||Nyx"},
		"and named there":            {append(append([]string{}, gateway...), PlanetLoaded("nyx1"), Moving(Vex, "7", "7", "8"), Landing(Vex, "7", "9"), Station(Vex, "RR_JP_NyxPyro")), "log||RR_JP_NyxPyro||true||Nyx"},
		"the next session loads":     {append(append(append([]string{}, gateway...), Mode("SC_Frontend"), Mode("SC_Default")), loading...), "nowhere"},
	} {
		t.Run(name, func(t *testing.T) {
			if got := placeOfKill(t, test.lines...); got != test.want {
				t.Fatalf("got  %s\nwant %s", got, test.want)
			}
		})
	}
}

func TestTheNextLogStillKnowsTheStationsByTheirNumbers(t *testing.T) {
	s := playing()
	s.read(Landing(Vex, "0", "5"), Station(Vex, "RR_P3_LEO"))
	s.NextLog()
	s.read(Mode("SC_Default"), Landing(Vex, "0", "5"), Destroyed(mantis, Maru.ID, "Combat", Vex))
	if got := placeText(one(t, s.flush()).Kill.Place); got != "log||RR_P3_LEO||true||Pyro" {
		t.Fatalf("got %s", got)
	}

	// Another game, maybe the test server, whose numbers may differ.
	s.Reset()
	if s.stations != nil {
		t.Fatal("the numbers of another game are kept")
	}
}

// On a planet every area has a number of its own, and the pilot gets from one to the next without a jump. The planet is
// remembered for each area where a line named it. For another one it is known only when the pilot flew there: a pilot who
// died wakes up at a number too, maybe far away.
func TestThePlanetIsRememberedForEachAreaOnIt(t *testing.T) {
	arrive := []string{LoadingScreen("Nyx"), Landing(Vex, "0", "5"), Door("nyx1")}
	for name, test := range map[string]struct {
		lines []string
		want  string
	}{
		"there":                         {nil, "log|nyx1|||false||Nyx"},
		"in an area nobody named yet":   {[]string{Landing(Vex, "5", "6")}, "log||||false||Nyx"},
		"flown there":                   {[]string{Starmap(gladius), Landing(Vex, "5", "6")}, "log|nyx1|||false||Nyx"},
		"flown there after a jump":      {[]string{Starmap(gladius), Moving(Vex, "5", "5", "7"), Moving(Vex, "0", "7", "8"), Landing(Vex, "0", "6")}, "log||||false||Nyx"},
		"on foot":                       {[]string{Starmap(gladius), SeatLeft(gladius), Landing(Vex, "5", "6")}, "log||||false||Nyx"},
		"woke up after losing the ship": {[]string{Starmap(gladius), Destroyed(gladius, Vex.ID, "Crash", Vex), Landing(Vex, "5", "6")}, "log||||false||Nyx"},
		"back in the first one":         {[]string{Landing(Vex, "5", "6"), Landing(Vex, "6", "5")}, "log|nyx1|||false||Nyx"},
		"above it":                      {[]string{Landing(Vex, "5", "6"), Landing(Vex, "6", "5"), Moving(Vex, "5", "5", "7")}, "log|nyx1|||false||Nyx"},
		"far away":                      {[]string{Moving(Vex, "5", "5", "7"), Moving(Vex, "0", "7", "8")}, "log||||false||Nyx"},
		"space keeps no planet":         {[]string{Moving(Vex, "5", "5", "7"), Grid("nyx1"), Moving(Vex, "0", "7", "8"), Moving(Vex, "0", "8", "7")}, "log||||false||Nyx"},
		"back in another log":           {[]string{Landing(Vex, "5", "6"), Mode("SC_Frontend"), Mode("SC_Default"), Landing(Vex, "0", "5")}, "log|nyx1|||false||Nyx"},
		"a system alone says no planet": {[]string{Landing(Vex, "5", "6"), Grid("nyx"), Landing(Vex, "6", "9"), Landing(Vex, "9", "6")}, "log||||false||Nyx"},
	} {
		t.Run(name, func(t *testing.T) {
			if got := placeOfKill(t, append(append([]string{}, arrive...), test.lines...)...); got != test.want {
				t.Fatalf("got  %s\nwant %s", got, test.want)
			}
		})
	}
}

func TestTheMapTellsWhichShipThePilotFlies(t *testing.T) {
	s := playing()
	s.read(LoadingScreen("Pyro"), Starmap(gladius), Destroyed(mantis, Maru.ID, "Combat", Vex))
	if got := one(t, s.flush()).Kill.PilotShipClass; got != "AEGS_Gladius" {
		t.Fatalf("flies %q", got)
	}
}
