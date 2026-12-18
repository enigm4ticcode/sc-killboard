// Package tracker turns what the game writes and sends into finished kill reports. It joins the log and the
// telemetry by time: who the pilot is, what they were flying and where they were when a ship blew up.
package tracker

import (
	"crypto/sha256"
	"encoding/hex"
	"regexp"
	"strings"
	"time"
	"unicode"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/game"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/gamelog"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/telemetry"
)

const (
	// Telemetry this far from a kill still describes the same moment.
	fresh = 30 * time.Second
	// A pilot leaves the seat a moment before the log says that the ship is gone.
	seatMemory = 5 * time.Second
	// Lines that belong to one explosion are written within this time.
	sameExplosion = 5 * time.Second

	menu           = "SC_Frontend"
	destroyedLevel = 2
	maxPlaceLevels = 8
	maxText        = 96
	timeLayout     = "2006-01-02T15:04:05.000Z"
)

// Tracker follows one Game.log. It is not safe for use by several goroutines at once.
type Tracker struct {
	pilot       api.Pilot
	environment string
	fileVersion string
	branch      string
	mode        string
	place       place
	ship        ship
	quantum     gamelog.QuantumTarget
	waiting     []*kill

	// From the telemetry. These stay when a new log starts.
	telemetryShip  telemetry.Snapshot // the last one with a ship
	telemetryPlace telemetry.Snapshot // the last one with a place
	telemetryMode  telemetry.Snapshot // the last one with a game mode
	telemetryName  string
}

// place is where the log says that the pilot is.
type place struct {
	body, station, stationName, jurisdiction string
	stationLanding, landing                  string
	atStation                                bool

	// The destination that was chosen when a landing last put the pilot at a station. Empty once they left or chose
	// the next one.
	headingFor gamelog.QuantumTarget
}

// ship is the last one the log shows the pilot at the controls of. left is zero while they still are.
type ship struct {
	gamelog.Vehicle
	left time.Time
}

// kill is a destroyed ship that is not reported yet.
type kill struct {
	report api.Report
	at     time.Time
	mode   string
	looked bool // Flush has seen it once without knowing the place
}

// Reset forgets everything from the log, because the game started a new one. Kills that only waited for their
// place stay and are ready now.
func (t *Tracker) Reset() {
	var ready []*kill
	for _, k := range t.waiting {
		if k.complete() {
			k.looked = true
			ready = append(ready, k)
		}
	}

	*t = Tracker{
		waiting:        ready,
		telemetryShip:  t.telemetryShip,
		telemetryPlace: t.telemetryPlace,
		telemetryMode:  t.telemetryMode,
		telemetryName:  t.telemetryName,
	}
}

// Pilot is who is playing, as far as it is known.
func (t *Tracker) Pilot() api.Pilot {
	if t.pilot.Name == "" {
		return api.Pilot{Name: t.telemetryName}
	}

	return t.pilot
}

// Environment is the channel being played, e.g. "LIVE", or "".
func (t *Tracker) Environment() string { return t.environment }

// Version is the game's version number, or "".
func (t *Tracker) Version() string { return t.fileVersion }

// Release names the version in the way that tells 4.x from 5.x even for hotfix builds, which count differently.
func (t *Tracker) Release() string {
	if t.branch != "" {
		return t.branch
	}

	return t.fileVersion
}

// Held is the number of kills that cannot be reported because the log does not say who is playing, or on which
// server, or in which mode.
func (t *Tracker) Held() int {
	held := 0
	for _, k := range t.waiting {
		if !k.complete() {
			held++
		}
	}

	return held
}

// Telemetry takes in what the game is sending right now.
func (t *Tracker) Telemetry(s telemetry.Snapshot) {
	if s.ShipClass != "" {
		t.telemetryShip = s
	}
	if len(s.Path) > 0 || s.Jurisdiction != "" {
		t.telemetryPlace = s
	}
	if s.Mode != "" {
		t.telemetryMode = s
	}
	if s.PilotName != "" {
		t.telemetryName = s.PilotName
	}
}

// ForgetTelemetry makes the log the only source from now on.
func (t *Tracker) ForgetTelemetry() {
	t.telemetryShip, t.telemetryPlace, t.telemetryMode = telemetry.Snapshot{}, telemetry.Snapshot{}, telemetry.Snapshot{}
	t.telemetryName = ""
}

// Log takes in the next useful line.
func (t *Tracker) Log(entry gamelog.Entry) {
	switch event := entry.Event.(type) {
	case gamelog.Installation:
		t.environment = game.Channel(event.Channel)
	case gamelog.FileVersion:
		t.fileVersion = event.Number
	case gamelog.Branch:
		t.branch = event.Name
	case gamelog.Login:
		if event.Name != t.pilot.Name {
			t.pilot = api.Pilot{Name: event.Name}
		}
		if event.GameID != "" {
			t.pilot.GameID = event.GameID
		}
	case gamelog.Mode:
		// Arena Commander ends in the menu or with the loading of another mode. Any other line that names the
		// universe meanwhile is not believed.
		ended := event.Loading || event.Rules == menu || isArena(event.Rules)
		if event.Rules != t.mode && (ended || !isArena(t.mode)) {
			t.mode, t.place, t.ship = event.Rules, place{}, ship{}
		}
	case gamelog.Station:
		t.arriveAtStation(event.Code)
	case gamelog.Landing:
		t.land(event.ID)
	case gamelog.RouteStart:
		t.nameStation(event.Name)
	case gamelog.Body:
		t.place.body = event.Code
		t.placeExplosion(entry.Time, event)
	case gamelog.Jurisdiction:
		t.place.jurisdiction = event.Name
	case gamelog.QuantumTarget:
		t.ship, t.quantum, t.place.headingFor = ship{Vehicle: event.Ship}, event, gamelog.QuantumTarget{}
	case gamelog.QuantumArrival:
		t.arriveByQuantum(event.Ship)
	case gamelog.SeatLeft:
		t.ship = ship{Vehicle: event.Ship, left: entry.Time}
	case gamelog.Destroyed:
		t.destroyed(entry.Time, event)
	}
}

func (t *Tracker) arriveAtStation(code string) {
	if code != t.place.station {
		t.place.station, t.place.stationName, t.place.body = code, "", ""
	}
	t.place.stationLanding, t.place.atStation = t.place.landing, true
}

func (t *Tracker) land(id string) {
	if id == "0" {
		t.place.atStation, t.place.headingFor = false, gamelog.QuantumTarget{}
		return
	}

	t.place.landing, t.place.atStation, t.place.headingFor = id, true, t.quantum
	if id != t.place.stationLanding {
		// The station's code follows in a line of its own.
		t.place.station, t.place.stationName, t.place.body = "", "", ""
	}
}

// nameStation learns the display name of a jump point station. At any other place the route starts from a
// planet, whose name must not end up on the station.
func (t *Tracker) nameStation(name string) {
	if strings.HasPrefix(t.place.station, "RR_JP_") && strings.HasSuffix(name, " Gateway") {
		t.place.stationName = name
	}
}

// arriveByQuantum forgets the station the ship left. The log names the next one only when the pilot lands there,
// maybe much later, and a kill without a place is better than one at the wrong place. The jurisdiction stays: its
// notice is written when a border is crossed, during the jump, and not again on arrival.
func (t *Tracker) arriveByQuantum(arrived gamelog.Vehicle) {
	if arrived != t.quantum.Ship {
		return
	}

	// 5.x writes a number instead of the destination's code. Then the old body is wrong and the new one unknown.
	t.place.body = ""
	if gamelog.IsBody(t.quantum.Destination) {
		t.place.body = t.quantum.Destination
	}

	// Two kinds of arrival are at the station itself: the destination is the station's own code, or the pilot landed
	// at the station after the destination was chosen and no line said that they left. 5.x writes the lines of a
	// jump point's station before the arrival. The line with the station's code does not count as landing: the game
	// asks for the inventory at other moments too.
	cameOnThisJump := t.place.headingFor == t.quantum
	if t.quantum.Destination != t.place.station && !cameOnThisJump {
		t.place = place{body: t.place.body, jurisdiction: t.place.jurisdiction}
	}
}

// placeExplosion uses the line about people thrown out of a destroyed ship: it names the body right there.
func (t *Tracker) placeExplosion(at time.Time, event gamelog.Body) {
	for _, k := range t.waiting {
		if k.report.Kill.VehicleID == event.Vehicle.ID && at.Sub(k.at).Abs() <= sameExplosion {
			if k.report.Kill.Place == nil {
				k.report.Kill.Place = &api.Place{Source: "log", Hierarchy: []api.PlaceLevel{}}
			}
			k.report.Kill.Place.Body = api.Text(event.Code)
		}
	}
}

// destroyed keeps the kills of the product rules: one player's ship, destroyed for good, credited to a player.
func (t *Tracker) destroyed(at time.Time, event gamelog.Destroyed) {
	if event.LevelTo != destroyedLevel {
		return
	}
	flying := t.shipAt(at)
	if event.Vehicle.ID == t.ship.ID {
		t.ship = ship{}
	}
	// The number of the pilot at this PC is a player's, however much the name looks like a computer's.
	isPilot := event.KillerID == t.pilot.GameID && playerName.MatchString(event.KillerName)
	if event.OwnerID == "0" || event.KillerID == "0" || !isPilot && !isPlayer(event.KillerName) {
		return
	}

	destroyedAt := at.UTC().Format(timeLayout)
	t.waiting = append(t.waiting, &kill{
		at:   at,
		mode: t.modeAt(at),
		report: api.Report{
			Environment: t.environment,
			GameVersion: api.Text(t.fileVersion),
			Pilot:       t.pilot,
			Kill: api.Kill{
				Key:            key(t.environment, event.Vehicle.ID, destroyedAt),
				DestroyedAt:    destroyedAt,
				VehicleID:      event.Vehicle.ID,
				VehicleClass:   event.Vehicle.Class,
				OwnerID:        event.OwnerID,
				Killer:         api.Pilot{Name: event.KillerName, GameID: event.KillerID},
				Reason:         event.Reason,
				PilotShipClass: api.Text(flying),
				Place:          t.placeAt(at, event.Zone),
			},
		},
	})
}

func key(environment, vehicleID, destroyedAt string) string {
	sum := sha256.Sum256([]byte(environment + "|" + vehicleID + "|" + destroyedAt))

	return hex.EncodeToString(sum[:])
}

func isFresh(s telemetry.Snapshot, at time.Time) bool {
	return !s.Time.IsZero() && at.Sub(s.Time).Abs() <= fresh
}

// modeAt lets the telemetry veto: its mode is only used to keep Arena Commander out.
func (t *Tracker) modeAt(at time.Time) string {
	if isFresh(t.telemetryMode, at) && isArena(t.telemetryMode.Mode) {
		return t.telemetryMode.Mode
	}

	return t.mode
}

func (t *Tracker) shipAt(at time.Time) string {
	// The site takes a class in the game's own form only, and a kill must not fail because of a ship's name.
	if isFresh(t.telemetryShip, at) && className.MatchString(t.telemetryShip.ShipClass) {
		return t.telemetryShip.ShipClass
	}
	if t.ship.left.IsZero() || at.Sub(t.ship.left) <= seatMemory {
		return t.ship.Class
	}

	return ""
}

func (t *Tracker) placeAt(at time.Time, zone string) *api.Place {
	if zone == "" {
		zone = t.place.body
	}
	result := api.Place{
		Source:       "log",
		Body:         api.Text(zone),
		Station:      api.Text(t.place.station),
		StationName:  api.Text(t.place.stationName),
		AtStation:    t.place.atStation && t.place.station != "",
		Hierarchy:    []api.PlaceLevel{},
		Jurisdiction: api.Text(t.place.jurisdiction),
	}

	if isFresh(t.telemetryPlace, at) {
		result.Source = "telemetry"
		for _, spot := range t.telemetryPlace.Path[:min(len(t.telemetryPlace.Path), maxPlaceLevels)] {
			result.Hierarchy = append(result.Hierarchy, api.PlaceLevel{ID: clean(spot.ID), Name: clean(spot.Name)})
		}
		if name := clean(t.telemetryPlace.Jurisdiction); name != "" {
			result.Jurisdiction = api.Text(name)
		}
	} else if result.Body == "" && result.Station == "" && result.Jurisdiction == "" {
		return nil
	}

	return &result
}

// clean makes a text from the telemetry fit what the site accepts.
func clean(text string) string {
	kept := []rune(strings.Map(func(r rune) rune {
		if unicode.IsControl(r) {
			return -1
		}

		return r
	}, strings.ToValidUTF8(text, "")))

	return string(kept[:min(len(kept), maxText)])
}

// Flush returns the reports that are ready. Call it after each batch of lines: a kill without a body waits for
// one more batch, because the line that names it is written a moment after the explosion.
func (t *Tracker) Flush() []api.Report {
	var ready []api.Report
	var waiting []*kill

	for _, k := range t.waiting {
		t.fillIn(k)
		switch {
		case !k.complete():
			waiting = append(waiting, k)
		case !inUniverse(k.mode) || k.report.Kill.Killer.GameID == k.report.Kill.OwnerID:
			// Arena Commander, or a ship nobody else destroyed. The game credits a crash, and a self-destruct that
			// nobody caused, to the ship's own owner: that is nobody's kill and nobody's loss. When a pilot
			// self-destructs after being shot, the game names whoever shot, and that one counts.
		case !k.looked && (k.report.Kill.Place == nil || k.report.Kill.Place.Source == "log" && k.report.Kill.Place.Body == ""):
			k.looked = true
			waiting = append(waiting, k)
		default:
			ready = append(ready, k.report)
		}
	}
	t.waiting = waiting

	return ready
}

// fillIn completes a kill that was seen before the lines that say who is playing, and where. The mode is never filled
// in: a later line tells what is played then, and a kill in Arena Commander would pass for one in the universe.
func (t *Tracker) fillIn(k *kill) {
	if k.report.Pilot.GameID == "" {
		k.report.Pilot = t.pilot
	}
	if k.report.Environment == "" && t.environment != "" {
		k.report.Environment = t.environment
		k.report.Kill.Key = key(t.environment, k.report.Kill.VehicleID, k.report.Kill.DestroyedAt)
	}
	if k.report.GameVersion == "" {
		k.report.GameVersion = api.Text(t.fileVersion)
	}
}

func (k *kill) complete() bool {
	return k.report.Pilot.GameID != "" && k.report.Environment != "" && k.mode != ""
}

// inUniverse accepts the persistent universe and neither Arena Commander nor the menu.
func inUniverse(mode string) bool {
	return strings.HasPrefix(mode, "SC_") && mode != menu
}

// isArena recognizes the modes of Arena Commander.
func isArena(mode string) bool { return strings.HasPrefix(mode, "EA_") }

var (
	className = regexp.MustCompile(`^[A-Za-z0-9_-]{1,96}$`)
	// The characters of a player's name. Names of computer-controlled killers can have others.
	playerName = regexp.MustCompile(`^[A-Za-z0-9_-]{1,60}$`)
	// The site decides with the same patterns (App\Services\Kills\NpcNames). This one must not be stricter, or
	// kills of real players would be lost without a trace.
	computer = regexp.MustCompile(`^(?i:none|unknown)$|^(?:PU|AI|NPC)_|^AIModule|_NPC_|-Human-|^(?i:Citizen)-\d+$|_\d{6,}$|(?i:Turret)|PDC|^(?i:NineTails|XenoThreat|Crusader|ArcCorp|Hurston)_`)
)

func isPlayer(name string) bool {
	return playerName.MatchString(name) && !computer.MatchString(name)
}
