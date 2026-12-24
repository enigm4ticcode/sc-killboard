// Package tracker turns what the game writes and sends into finished kill reports. It joins the log and the
// telemetry by time: who the pilot is, what they were flying and where they were when a ship blew up.
package tracker

import (
	"crypto/sha256"
	"encoding/hex"
	"regexp"
	"slices"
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
	// A ship that blows up this long after the pilot let go of its controls is still the pilot's own doing. The
	// longest self-destruct countdown in the game's data runs for two minutes.
	controlsMemory = 150 * time.Second
	// More ships than a pilot takes the controls of within controlsMemory.
	mostReleased = 8
	// A kill without a body waits this many reads for the line that names it, which the game writes a moment after
	// the explosion.
	bodyReads = 1
	// A ship the game credits to the pilot at this PC waits this many reads for a line saying that they let go of its
	// controls. The game stamps that line within milliseconds of the explosion, but may write it after the line about
	// the explosion, and nothing says how long after its stamp a line reaches the file. The app reads twice a
	// second, so this is two seconds: that much later the pilot's own kills reach the site.
	releaseReads = 4
	// As many kills are kept while the log does not say who is playing, on which server or in which mode. They leave
	// only when it says so after all, so without a limit a log that never does would cost more memory with every
	// ship that blows up, for as long as the game runs.
	mostHeld = 64

	// The reason the game gives when it removes a ship itself, and the end of the class name of the wrecks it puts
	// out for salvage contracts. It credits the removal of such a wreck to whoever held the contract.
	removedByGame = "GameRules"
	salvageWreck  = "_Unmanned_Salvage"

	// How many stations are remembered by their numbers, and as many areas on planets. The game has about a hundred
	// stations.
	mostStations = 1000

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
	released    [mostReleased]ship // the ships whose controls the pilot let go of lately, in no order
	quantum     gamelog.QuantumTarget
	loaded      bool              // the universe is loaded: the loading screen has closed
	stations    map[string]string // the code of each station by the number of its landing place
	bodies      map[string]string // the code of the planet or moon, likewise
	waiting     []*kill

	// From the telemetry. These stay when a new log starts.
	telemetryShip  telemetry.Snapshot // the last one with a ship
	telemetryPlace telemetry.Snapshot // the last one with a place
	telemetryMode  telemetry.Snapshot // the last one with a game mode
	telemetryName  string
}

// place is where the log says that the pilot is.
type place struct {
	system                                   string // stays when a ship travels on, until something names another one
	body, station, stationName, jurisdiction string
	stationLanding, landing                  string
	around                                   string // the number of the space the pilot got to when they left a landing place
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
	reads  uint8 // how often Flush has seen it and kept it for the next batch of lines; never above releaseReads
	// The pilot at this PC let go of the controls of this ship a moment before it blew up, or right then.
	released bool
}

// Reset forgets everything from the log, because another one is followed now. Kills that only waited for a line
// about their place or about the controls stay and are ready now: that line was in the old log, if anywhere. The old
// log may also have said who is playing only after them, and no Flush has seen that yet.
func (t *Tracker) Reset() {
	var ready []*kill
	for _, k := range t.waiting {
		t.fillIn(k)
		if k.complete() {
			k.reads = releaseReads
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

// NextLog starts over with the next log of the same game. The game starts one for each session, in the menu, in
// Arena Commander and in the universe, and another when it is started again. Who is playing, the channel and the
// version stay until the new log names others: the game writes them once when it starts, not for every session. The
// numbers of the stations and of the areas on planets stay too.
// The mode does not stay: a kill in Arena Commander must never pass for one in the universe.
func (t *Tracker) NextLog() {
	pilot, environment, fileVersion, branch := t.pilot, t.environment, t.fileVersion, t.branch
	stations, bodies := t.stations, t.bodies
	t.Reset()
	t.pilot, t.environment, t.fileVersion, t.branch = pilot, environment, fileVersion, branch
	t.stations, t.bodies = stations, bodies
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
			// The next session can go on in the same log, with another ship and maybe in another star system.
			t.mode, t.place, t.ship, t.quantum, t.loaded = event.Rules, place{}, ship{}, gamelog.QuantumTarget{}, false
		}
	case gamelog.System:
		t.loaded = true
		t.enterSystem(event.Name)
	case gamelog.PlanetLoaded:
		// 5.0 writes nothing else on the way through a jump point. The planet says no more than the system: in the open
		// space it is one that is far away.
		if t.loaded {
			t.enterSystem(systemOf(event.Code))
		}
	case gamelog.Station:
		t.arriveAtStation(event.Code)
	case gamelog.Landing:
		t.land(event)
	case gamelog.RouteStart:
		t.nameStation(event.Name)
	case gamelog.Body:
		t.enterSystem(systemOf(event.Code))
		t.place.body = event.Code
		if t.place.atStation && isBody(event.Code) {
			remember(&t.bodies, t.place.landing, event.Code)
		}
		t.placeExplosion(entry.Time, event)
	case gamelog.Jurisdiction:
		t.place.jurisdiction = event.Name
	case gamelog.QuantumTarget:
		t.ship, t.quantum, t.place.headingFor = ship{Vehicle: event.Ship}, event, gamelog.QuantumTarget{}
	case gamelog.QuantumArrival:
		t.arriveByQuantum(event.Ship)
	case gamelog.QuantumBroken:
		if t.mayFly(event.ShipID) {
			t.leaveBehind()
		}
	case gamelog.Flying:
		t.ship = ship{Vehicle: event.Ship}
	case gamelog.SeatLeft:
		t.ship = ship{Vehicle: event.Ship, left: entry.Time}
		t.letGo(t.ship)
	case gamelog.Destroyed:
		t.destroyed(entry.Time, event)
	}
}

// enterSystem notes the star system. What was known about the place in another one is wrong now.
func (t *Tracker) enterSystem(name string) {
	if name == "" || name == t.place.system {
		return
	}
	if t.place.system != "" {
		t.leaveBehind()
	}
	t.place.system = name
}

// leaveBehind forgets the station and the planet a ship has jumped away from. The star system stays: only a jump
// point leads out of it. So does the jurisdiction: its notice is written when a border is crossed, during the jump,
// and not again on arrival.
func (t *Tracker) leaveBehind() {
	t.place = place{system: t.place.system, jurisdiction: t.place.jurisdiction}
}

// mayFly tells whether a jump may be the one of the pilot at this PC. The log has the jumps of ships nearby too, and
// does not always name the pilot's own before it jumps. Then a pilot who is at no station is taken to be on that
// ship: a kill that names the star system alone is right, and one at the station they left may be wrong.
func (t *Tracker) mayFly(shipID string) bool {
	if t.ship.ID == "" || !t.ship.left.IsZero() {
		return shipID == t.ship.ID || !t.place.atStation
	}

	return shipID == t.ship.ID
}

func (t *Tracker) arriveAtStation(code string) {
	t.enterSystem(systemOf(code))
	if code != t.place.station {
		t.place.station, t.place.stationName, t.place.body = code, "", ""
	}
	if t.place.atStation {
		remember(&t.stations, t.place.landing, code)
	}
	t.place.stationLanding, t.place.atStation = t.place.landing, true
}

// remember notes the code of the landing place with this number. The numbers mean the same in every session.
func remember(codes *map[string]string, landing, code string) {
	if landing == "" || len(*codes) >= mostStations && (*codes)[landing] == "" {
		return
	}
	if *codes == nil {
		*codes = map[string]string{}
	}
	(*codes)[landing] = code
}

// land follows the pilot from one landing place to the next. A pilot who leaves one is still near it, in the space
// around it. The next change of place without a landing means that they are far away: a jump causes it within seconds,
// and in 5.0 often no other line tells of the jump.
func (t *Tracker) land(event gamelog.Landing) {
	if event.ID == "0" {
		if t.place.around != "" && event.Location != t.place.around {
			t.leaveBehind()
		}
		t.place.atStation, t.place.around, t.place.headingFor = false, event.Location, gamelog.QuantumTarget{}

		return
	}

	t.place.landing, t.place.atStation, t.place.around, t.place.headingFor = event.ID, true, "", t.quantum
	if event.ID != t.place.stationLanding {
		// The station's code follows in a line of its own, but only when the pilot opens the inventory there.
		body := t.place.body
		t.place.station, t.place.stationName, t.place.body = "", "", ""
		if code := t.stations[event.ID]; code != "" {
			t.arriveAtStation(code)
		} else if code := t.bodies[event.ID]; code != "" {
			t.enterSystem(systemOf(code))
			t.place.body = code
		} else if t.ship.Vehicle != (gamelog.Vehicle{}) && t.ship.left.IsZero() {
			// Every area on a planet has a number of its own. Whoever flies from one to the next without a jump is still
			// at the same planet. Without a ship they may have died and woken up far away.
			t.place.body = body
		}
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
// maybe much later, and a kill that names the star system alone is better than one at the wrong place.
func (t *Tracker) arriveByQuantum(arrived gamelog.Vehicle) {
	if arrived != t.quantum.Ship {
		// 5.x often does not say which destination was chosen. A pilot who is at a station then landed there on this
		// jump: whoever leaves one is at none until the next landing.
		if t.mayFly(arrived.ID) && !t.place.atStation {
			t.leaveBehind()
		}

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
		body := t.place.body
		t.leaveBehind()
		t.place.body = body
	}
}

// placeExplosion uses the line about people thrown out of a destroyed ship: it names the body right there.
func (t *Tracker) placeExplosion(at time.Time, event gamelog.Body) {
	for _, k := range t.waiting {
		if k.report.Kill.VehicleID == event.Vehicle.ID && at.Sub(k.at).Abs() <= sameExplosion {
			if k.report.Kill.Place == nil {
				k.report.Kill.Place = &api.Place{Source: "log", Hierarchy: []api.PlaceLevel{}}
			}
			if system := systemOf(event.Code); system != "" {
				k.report.Kill.Place.System = api.Text(system)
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
	// Nobody destroyed what the game took away itself, whoever it names.
	if event.Reason == removedByGame || strings.HasSuffix(event.Vehicle.Class, salvageWreck) {
		return
	}
	// The number of the pilot at this PC is a player's, however much the name looks like a computer's.
	isPilot := event.KillerID == t.pilot.GameID && playerName.MatchString(event.KillerName)
	if event.OwnerID == "0" || event.KillerID == "0" || !isPilot && !isPlayer(event.KillerName) {
		return
	}

	destroyedAt := at.UTC().Format(timeLayout)
	found := &kill{
		at:       at,
		mode:     t.modeAt(at),
		released: t.releasedBefore(event.Vehicle.ID, at),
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
	}
	if !found.complete() {
		t.makeRoom()
	}
	t.waiting = append(t.waiting, found)
}

// makeRoom gives up the kill that has been held the longest when as many are held as the app keeps. Nothing is lost
// by that which is not lost anyway: held kills go when the game starts a new log, and a version of the app that
// understands the logs reads those since the game's start again. Kills that lack nothing are never given up, however
// many of them one read brings.
func (t *Tracker) makeRoom() {
	held, longest := 0, 0
	for i, k := range t.waiting {
		if !k.complete() {
			if held == 0 {
				longest = i
			}
			held++
		}
	}
	if held >= mostHeld {
		t.waiting = slices.Delete(t.waiting, longest, longest+1)
	}
}

// letGo remembers a ship whose controls the pilot released, in place of what it knew about that ship or else of
// the release longest ago. The game writes the line also when a ship blows up with its pilot seated, and may write
// it a moment after the line about the explosion.
func (t *Tracker) letGo(left ship) {
	slot := &t.released[0]
	for i := range t.released {
		if t.released[i].ID == left.ID {
			slot = &t.released[i]
			break
		}
		if t.released[i].left.Before(slot.left) {
			slot = &t.released[i]
		}
	}
	*slot = left

	for _, k := range t.waiting {
		if k.report.Kill.VehicleID == left.ID && left.left.Sub(k.at).Abs() <= sameExplosion {
			k.released = true
		}
	}
}

// releasedBefore tells whether the pilot let go of this ship's controls so shortly before that its end is their
// own doing: a self-destruct they started runs on after they left the seat.
func (t *Tracker) releasedBefore(vehicleID string, at time.Time) bool {
	for i := range t.released {
		since := at.Sub(t.released[i].left)
		if t.released[i].ID == vehicleID && since >= -sameExplosion && since <= controlsMemory {
			return true
		}
	}

	return false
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
	system := t.place.system
	if of := systemOf(zone); of != "" {
		system = of
	}
	result := api.Place{
		Source:       "log",
		System:       api.Text(system),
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
	} else if result.System == "" && result.Body == "" && result.Station == "" && result.Jurisdiction == "" {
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

// Flush returns the reports that are ready. Call it after each read of the log, also when the read brought nothing:
// a kill without a body waits for one more read (bodyReads), because the line that names it is written a moment
// after the explosion. A ship the game credits to the pilot at this PC waits a few reads (releaseReads), as long as
// no line says that they let go of its controls: that line may follow the one about the explosion, and a read can
// end between the two. A release that reaches the file later still is missed, and the pilot's own doing is sent as
// a kill; the app puts that right only when it reads the same log again from its first line.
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
		case k.reads < bodyReads && k.lacksBody(), k.reads < releaseReads && !k.released && k.creditsPilot():
			k.reads++
			waiting = append(waiting, k)
		default:
			// Decided only now, like the ship credited to its own owner above: the line that says who is playing
			// can come after the explosion. The game credits the pilot at this PC, who had just been at the controls
			// of that very ship. Blown up or crashed by themselves, it is no kill. The log cannot tell this from a
			// ship that was disabled in a fight, boarded and blown up from its pilot seat, so that is none either.
			// Only this PC knows, and the other pilots' apps report the same explosion: it is sent with a mark, and
			// the site keeps it off the board.
			k.report.Kill.AtControls = k.released && k.creditsPilot()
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

// lacksBody tells whether the log has not named the body the ship blew up at.
func (k *kill) lacksBody() bool {
	return k.report.Kill.Place == nil || k.report.Kill.Place.Source == "log" && k.report.Kill.Place.Body == ""
}

// creditsPilot tells whether the game credits the pilot at this PC. Only a complete kill knows who that is.
func (k *kill) creditsPilot() bool {
	return k.report.Kill.Killer.GameID == k.report.Pilot.GameID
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
