package api

import (
	"encoding/json"
	"time"
)

// Text is a string that is null in JSON when it is empty.
type Text string

func (t Text) MarshalJSON() ([]byte, error) {
	if t == "" {
		return []byte("null"), nil
	}

	return json.Marshal(string(t))
}

// Pilot is a player as the game knows them.
type Pilot struct {
	Name   string `json:"name"`
	GameID string `json:"game_id"`
}

// Kill is one destroyed ship, exactly as the site expects it.
type Kill struct {
	Key            string `json:"key"`
	DestroyedAt    string `json:"destroyed_at"`
	VehicleID      string `json:"vehicle_id"`
	VehicleClass   string `json:"vehicle_class"`
	OwnerID        string `json:"owner_id"`
	Killer         Pilot  `json:"killer"`
	Reason         string `json:"reason"`
	PilotShipClass Text   `json:"pilot_ship_class"`
	Place          *Place `json:"place"`
}

// Place is where the reporting pilot was at that moment.
type Place struct {
	Source       string       `json:"source"` // "log" or "telemetry"
	Body         Text         `json:"body"`
	Station      Text         `json:"station"`
	StationName  Text         `json:"station_name"`
	AtStation    bool         `json:"at_station"`
	Hierarchy    []PlaceLevel `json:"hierarchy"`
	Jurisdiction Text         `json:"jurisdiction"`
}

// PlaceLevel is one level of the place the telemetry reports, e.g. a star system or a moon.
type PlaceLevel struct {
	ID   string `json:"id"`
	Name string `json:"name"`
}

// Report is a kill with the circumstances it was seen in.
type Report struct {
	Environment string `json:"environment"`
	GameVersion Text   `json:"game_version"`
	Pilot       Pilot  `json:"pilot"`
	Kill        Kill   `json:"kill"`
}

// Role tells what the reporting pilot had to do with a kill.
type Role string

const (
	RoleKiller  Role = "killer"
	RoleVictim  Role = "victim"
	RoleOwnLoss Role = "own_loss" // the pilot lost the ship without anybody else's help: never reported
	RoleWitness Role = "witness"
)

// Role of the reporting pilot.
func (r Report) Role() Role {
	owner, killer := r.Kill.OwnerID == r.Pilot.GameID, r.Kill.Killer.GameID == r.Pilot.GameID
	switch {
	case owner && killer:
		return RoleOwnLoss
	case killer:
		return RoleKiller
	case owner:
		return RoleVictim
	default:
		return RoleWitness
	}
}

// SameRequest tells whether two reports can travel in one request.
func (r Report) SameRequest(other Report) bool {
	return r.Environment == other.Environment && r.GameVersion == other.GameVersion && r.Pilot == other.Pilot
}

// The final answers of the site about a kill. After one of these the app never sends the kill again.
const (
	StatusRecorded  = "recorded"
	StatusConfirmed = "confirmed"
	StatusDuplicate = "duplicate"
	StatusIgnored   = "ignored"
)

// Result is the site's answer about one kill.
type Result struct {
	Key     string `json:"key"`
	Status  string `json:"status"`
	KillURL string `json:"kill_url"`
	Message string `json:"message"`
}

// Final tells whether the site is done with the kill.
func (r Result) Final() bool {
	switch r.Status {
	case StatusRecorded, StatusConfirmed, StatusDuplicate, StatusIgnored:
		return true
	default:
		return false
	}
}

// Link is a request to connect this PC to an account. The person approves it in the browser.
type Link struct {
	DeviceCode string
	UserCode   string
	ConnectURL string
	Interval   time.Duration
	ExpiresAt  time.Time
}

// Session is what the site knows about this connection.
type Session struct {
	Account        Account        `json:"account"`
	Pilots         []ClaimedPilot `json:"pilots"`
	MinimumVersion string         `json:"minimum_version"`
	Latest         *Release       `json:"latest"`
	KillsURL       string         `json:"kills_url"`
	// LogOnly tells every app to leave the game's telemetry alone, whatever the person chose.
	LogOnly bool `json:"log_only"`
}

// Account is the person's account on the site.
type Account struct {
	Name string `json:"name"`
}

// ClaimedPilot is a pilot that belongs to the account.
type ClaimedPilot struct {
	Name     string `json:"name"`
	Verified bool   `json:"verified"`
}

// Release is a published version of this app.
type Release struct {
	Version string `json:"version"`
	URL     string `json:"url"`
}
