// Package gamelog reads Star Citizen's Game.log while the game writes it and turns the few lines the
// killboard needs into events. Every other line is dropped unread. Nothing from this package is ever sent
// anywhere as text.
package gamelog

import (
	"bytes"
	"regexp"
	"time"
)

// Entry is one useful line: when the game wrote it, and what it says (one of the event types below).
type Entry struct {
	Time  time.Time
	Event any
}

type (
	// FileVersion is the version of the game, e.g. "4.10.201.48085".
	FileVersion struct{ Number string }

	// Branch names the release the build belongs to, e.g. "sc-alpha-4.10.0".
	Branch struct{ Name string }

	// Installation is the folder name of the channel the game was started from, e.g. "LIVE".
	Installation struct{ Channel string }

	// Login tells who is playing. Some lines have only the name, then GameID is empty.
	Login struct{ Name, GameID string }

	// Mode is the kind of game being loaded: "SC_Frontend" (menu), "SC_Default" (persistent universe) or
	// "EA_..." (Arena Commander). Loading marks the line that starts a mode, which is the surest one.
	Mode struct {
		Rules   string
		Loading bool
	}

	// Destroyed is a vehicle that was disabled (LevelTo 1) or destroyed (LevelTo 2).
	Destroyed struct {
		Vehicle    Vehicle
		OwnerID    string
		Reason     string
		LevelTo    int
		KillerName string
		KillerID   string
		Zone       string // body code, often empty
	}

	// Station is the code of the place whose inventory is in reach, e.g. "RR_HUR_LEO".
	Station struct{ Code string }

	// Landing is the landing place the player belongs to now. ID "0" means that they left it. Location is the part
	// of the universe they are in, which changes on without a landing place too. Both are numbers that mean the same
	// place in every session.
	Landing struct{ ID, Location string }

	// Body is the code of the planet, moon or zone around the player. Vehicle is set when the line is about
	// people thrown out of that destroyed vehicle.
	Body struct {
		Code    string
		Vehicle Vehicle
	}

	// RouteStart is the display name of the place a quantum route starts from.
	RouteStart struct{ Name string }

	// Jurisdiction is the display name of the jurisdiction the player entered.
	Jurisdiction struct{ Name string }

	// QuantumTarget is a destination chosen in the player's own ship.
	QuantumTarget struct {
		Ship        Vehicle
		Destination string
	}

	// QuantumArrival is a ship that reached its destination.
	QuantumArrival struct{ Ship Vehicle }

	// QuantumBroken is a ship that dropped out of a jump before it reached its destination.
	QuantumBroken struct{ ShipID string }

	// Flying is the ship the player's map belongs to: the one they sit in.
	Flying struct{ Ship Vehicle }

	// System is the star system the player is in, e.g. "Pyro".
	System struct{ Name string }

	// PlanetLoaded is a planet or moon the game loads: every one there is while the universe loads, and afterwards the
	// one the player gets close to.
	PlanetLoaded struct{ Code string }

	// SeatLeft is the player leaving the pilot seat of a ship, also because it blew up.
	SeatLeft struct{ Ship Vehicle }
)

// Vehicle is the class and the entity id the game writes as "RSI_Mantis_900000000103".
type Vehicle struct{ Class, ID string }

// The patterns take no more than the site accepts: one odd value would make it refuse the whole report.
var (
	executable  = regexp.MustCompile(`(?i)^Executable: .*[\\/]([^\\/]+)[\\/]Bin64[\\/]StarCitizen\.exe`)
	fileVersion = regexp.MustCompile(`^FileVersion: ([A-Za-z0-9._+-]{1,32})\s*$`)
	branch      = regexp.MustCompile(`^Branch: ([A-Za-z0-9._+-]{1,64})\s*$`)
	character   = regexp.MustCompile(`- geid (\d{1,24}) -.* name ([A-Za-z0-9_-]{1,60}) - state `)
	handle      = regexp.MustCompile(`^\[CIG-net\] User Login Success - Handle\[([A-Za-z0-9_-]{1,60})\]|^\[CompleteAuthentication\] \{success\} Fully authenticated : handle\[([A-Za-z0-9_-]{1,60})\]`)
	modeRecord  = regexp.MustCompile(`^Loading GameModeRecord='([A-Za-z0-9_]+)'`)
	gameRules   = regexp.MustCompile(` gamerules="([A-Za-z0-9_]+)"`)
	destroyed   = regexp.MustCompile(`^Vehicle '[^']*' \[(\d{1,24})\](?: in zone '([^']*)')? class '([A-Za-z0-9_-]{1,96})' \(owner player \[(\d{1,24})\], driver \[\d+\]\) destroyed: reason \[(\w{1,32})\] level \[\d\] -> \[(\d)\] flags \[\d+\] killer '([^']*)' \[(\d{1,24})\]`)
	station     = regexp.MustCompile(` requested inventory for Location\[([A-Za-z0-9_-]{1,96})\]`)
	landing     = regexp.MustCompile(` is changing location\. Landing \[\d+\] -> \[(\d{1,24})\](?:\. Location \[\d+\] -> \[(\d{1,24})\])?`)
	grid        = regexp.MustCompile(` in grid of ([A-Za-z0-9_]{1,96})$`)
	door        = regexp.MustCompile(`(?i), helper is being made in zone \[.*/(OOC_[a-z0-9_]{1,90}|(?:stanton|pyro|nyx)\d{1,3}[a-z]?)\.socpak\)\]`)
	thrownOut   = regexp.MustCompile(` ejected from zone '([A-Za-z0-9_-]+)_(\d+)' .*to zone '([A-Za-z0-9_]{1,96})'`)
	routeStart  = regexp.MustCompile(`\|Projected Start Location is (.{1,80}?) for route to destination `)
	entered     = regexp.MustCompile(`^Added notification "Entered (.{1,90}?) Jurisdiction: "`)
	navigation  = regexp.MustCompile(`\| ([A-Za-z0-9_-]{1,96})_(\d+)\[\d+\]\|`)
	target      = regexp.MustCompile(`\|Player has selected point (\S{1,96}) as their destination`)
	inFlight    = regexp.MustCompile(`(?i)\bstate: Flight_In_Progress .* Vehicle: (\d{1,24})\b`)
	loaded      = regexp.MustCompile(`^Loading screen for ([A-Za-z0-9]{1,32}) : SC_Frontend closed`)
	planet      = regexp.MustCompile(`^Planet '([A-Za-z0-9_]{1,96})' `)
	changed     = regexp.MustCompile(` changing system from [A-Za-z0-9]{1,32} to ([A-Za-z0-9]{1,32})\b`)
	seatLeft    = regexp.MustCompile(`::ClearDriver: Local client node \[\d+\] releasing control token for '([A-Za-z0-9_-]{1,96})_(\d+)'`)

	// The codes the game uses for planets, moons and the open space around them. Ships, hangars and city
	// blocks are zones too, but say nothing about where in the universe they are.
	body = regexp.MustCompile(`(?i)^(?:OOC_[a-z0-9_]+|(?:stanton|pyro|nyx)\d*[a-z]?)$`)
)

const timeLayout = "2006-01-02T15:04:05.000Z"

// Stamped tells whether a line starts as the game starts its lines, with the time in angle brackets. A log with
// many lines and not one like that is not the game's, or the game writes it in a way this version does not know.
func Stamped(line []byte) bool {
	_, ok := stamp(line)

	return ok
}

// stamp reads the time a line starts with.
func stamp(line []byte) (at time.Time, ok bool) {
	const textStart = len("<" + timeLayout + "> ")
	if len(line) < textStart-1 || line[0] != '<' || line[textStart-2] != '>' {
		return time.Time{}, false
	}
	at, err := time.Parse(timeLayout, string(line[1:textStart-2]))

	return at, err == nil
}

// Parse reads one line without its line ending. ok is false for every line the killboard does not use, which
// is nearly all of them: they are told apart by their first bytes, before any pattern is tried.
func Parse(line []byte) (entry Entry, ok bool) {
	// <2026-01-02T03:04:05.678Z> text
	const textStart = len("<" + timeLayout + "> ")
	if len(line) <= textStart || line[0] != '<' || line[textStart-2] != '>' {
		return Entry{}, false
	}

	event := parseText(line[textStart:])
	if event == nil {
		return Entry{}, false
	}

	at, err := time.Parse(timeLayout, string(line[1:textStart-2]))
	if err != nil {
		return Entry{}, false
	}

	return Entry{Time: at, Event: event}, true
}

func parseText(text []byte) any {
	// The game's rate limiter marks repeated lines as [SPAM 12].
	if bytes.HasPrefix(text, []byte("[SPAM ")) {
		_, rest, found := bytes.Cut(text, []byte("]"))
		if !found {
			return nil
		}
		text = bytes.TrimLeft(rest, " ")
	}

	if !bytes.HasPrefix(text, []byte("[")) {
		return parseUntagged(text)
	}

	// [Notice] <Tag> message
	_, text, found := bytes.Cut(text, []byte("] <"))
	if !found {
		return nil
	}
	tag, message, found := bytes.Cut(text, []byte("> "))
	if !found {
		return nil
	}

	return parseTagged(tag, message)
}

func parseUntagged(text []byte) any {
	switch {
	case bytes.HasPrefix(text, []byte("FileVersion: ")):
		if m := fileVersion.FindSubmatch(text); m != nil {
			return FileVersion{string(m[1])}
		}
	case bytes.HasPrefix(text, []byte("Branch: ")):
		if m := branch.FindSubmatch(text); m != nil {
			return Branch{string(m[1])}
		}
	case bytes.HasPrefix(text, []byte("Executable: ")):
		if m := executable.FindSubmatch(text); m != nil {
			return Installation{string(m[1])}
		}
	case bytes.HasPrefix(text, []byte("Loading GameModeRecord=")):
		if m := modeRecord.FindSubmatch(text); m != nil {
			return Mode{Rules: string(m[1]), Loading: true}
		}
	case bytes.HasPrefix(text, []byte("Loading screen for ")):
		// Arena Commander has another word after the colon, and the menu's name has a character no system has.
		if m := loaded.FindSubmatch(text); m != nil {
			return systemNamed(string(m[1]))
		}
	case bytes.HasPrefix(text, []byte("SURROGATE ")):
		if m := grid.FindSubmatch(text); m != nil && body.Match(m[1]) {
			return Body{Code: string(m[1])}
		}
	}

	return nil
}

func parseTagged(tag, message []byte) any {
	switch string(tag) {
	case "Vehicle Destroyed":
		return parseDestroyed(message)
	case "AccountLoginCharacterStatus_Character":
		// The line also has the account's id. It is never taken out of the line.
		if m := character.FindSubmatch(message); m != nil {
			return Login{Name: string(m[2]), GameID: string(m[1])}
		}
	case "Legacy login response", "CLoginSession":
		if m := handle.FindSubmatch(message); m != nil {
			return Login{Name: string(m[1]) + string(m[2])}
		}
	case "Context Establisher Done", "ContextEstablisherTaskFinished":
		if m := gameRules.FindSubmatch(message); m != nil {
			return Mode{Rules: string(m[1])}
		}
	case "Join PU":
		return Mode{Rules: "SC_Default"}
	case "RequestLocationInventory":
		if m := station.FindSubmatch(message); m != nil {
			return Station{string(m[1])}
		}
	case "Update Inventory Location":
		if m := landing.FindSubmatch(message); m != nil {
			return Landing{ID: string(m[1]), Location: string(m[2])}
		}
	case "ProximitySensorMakingLocalHelper":
		// A door with a sensor in a building near the player. Its last file is that of the planet it stands on.
		if m := door.FindSubmatch(message); m != nil {
			return Body{Code: string(m[1])}
		}
	case "[ActorState] Dead":
		if m := thrownOut.FindSubmatch(message); m != nil && body.Match(m[3]) {
			return Body{Code: string(m[3]), Vehicle: Vehicle{string(m[1]), string(m[2])}}
		}
	case "Calculate Route":
		if m := routeStart.FindSubmatch(message); m != nil {
			return RouteStart{string(m[1])}
		}
	case "SHUDEvent_OnNotification":
		if m := entered.FindSubmatch(message); m != nil {
			return Jurisdiction{string(m[1])}
		}
	case "Player Selected Quantum Target - Local":
		ship, to := navigation.FindSubmatch(message), target.FindSubmatch(message)
		if ship != nil && to != nil {
			return QuantumTarget{Ship: Vehicle{string(ship[1]), string(ship[2])}, Destination: string(to[1])}
		}
	case "Quantum Drive Arrived - Arrived at Final Destination":
		if m := navigation.FindSubmatch(message); m != nil {
			return QuantumArrival{Vehicle{string(m[1]), string(m[2])}}
		}
	case "QT Replica Abort In Flight", "QT Abort Reason Spool Changed", "QT Abort Reason Engage Toggle":
		if m := inFlight.FindSubmatch(message); m != nil {
			return QuantumBroken{string(m[1])}
		}
	case "Failed to get starmap route data!":
		if m := navigation.FindSubmatch(message); m != nil {
			return Flying{Vehicle{string(m[1]), string(m[2])}}
		}
	case "Changing Solar System":
		if m := changed.FindSubmatch(message); m != nil {
			return systemNamed(string(m[1]))
		}
	case "Planet CPU Maps Loaded":
		if m := planet.FindSubmatch(message); m != nil && body.Match(m[1]) {
			return PlanetLoaded{string(m[1])}
		}
	case "Vehicle Control Flow":
		if m := seatLeft.FindSubmatch(message); m != nil {
			return SeatLeft{Vehicle{string(m[1]), string(m[2])}}
		}
	}

	return nil
}

func parseDestroyed(message []byte) any {
	m := destroyed.FindSubmatch(message)
	if m == nil {
		return nil
	}

	event := Destroyed{
		Vehicle:    Vehicle{Class: string(m[3]), ID: string(m[1])},
		OwnerID:    string(m[4]),
		Reason:     string(m[5]),
		LevelTo:    int(m[6][0] - '0'),
		KillerName: string(m[7]),
		KillerID:   string(m[8]),
	}
	if body.Match(m[2]) {
		event.Zone = string(m[2])
	}

	return event
}

// systemNamed gives a star system the name players know. The game still loads Stanton as "pu", the persistent
// universe, from the time when there was no other system.
func systemNamed(name string) System {
	if name == "pu" {
		name = "Stanton"
	}

	return System{name}
}

// IsBody tells whether a destination or zone code names a planet, a moon or the space around them.
func IsBody(code string) bool {
	return body.MatchString(code)
}
