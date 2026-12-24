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
	// AtControls says that the reporting pilot, whom the game credits, had let go of this ship's controls only a
	// moment before: they blew it up or crashed it themselves, and it is no kill. It is sent all the same, because
	// the other pilots' apps send the same explosion and only this PC knows better. The site then keeps it off the
	// board. Left out of every other report.
	AtControls bool `json:"at_controls,omitempty"`
}

// Place is where the reporting pilot was at that moment.
type Place struct {
	Source       string       `json:"source"` // "log" or "telemetry"
	System       Text         `json:"system"` // the star system, e.g. "Pyro"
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
	RoleWitness Role = "witness"
)

// Role of the reporting pilot. A ship credited to its own owner never becomes a report (tracker.Flush), so the
// killer is always somebody other than the owner. A report with Kill.AtControls has the role of the killer too, and
// is no kill: whoever shows or counts kills leaves it out.
func (r Report) Role() Role {
	switch r.Pilot.GameID {
	case r.Kill.Killer.GameID:
		return RoleKiller
	case r.Kill.OwnerID:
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

// StatusHeld is no final answer: the site has the kill, and shows it to everybody later. The app shows nothing of it
// until then, and says nothing about it. It asks again like for a kill the site has said nothing about.
const StatusHeld = "held"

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
	// The secret half of the key made for this connection (sign.go). The site has the public half.
	seed []byte
}

// Session is what the site knows about this connection.
type Session struct {
	Account        Account        `json:"account"`
	Pilots         []ClaimedPilot `json:"pilots"`
	MinimumVersion string         `json:"minimum_version"`
	Latest         *Release       `json:"latest"`
	KillsURL       string         `json:"kills_url"`
	// Terms is nil when the site says nothing about them.
	Terms *Terms `json:"terms"`
	// LogOnly tells every app to leave the game's telemetry alone, whatever the person chose.
	LogOnly bool `json:"log_only"`
	Ban     *Ban `json:"ban"`
}

// Ban says that nothing counts for now that is reported, and until when.
type Ban struct {
	Until *time.Time `json:"until"` // nil when it has no end
	// Pilot is the name when the ban is on the pilot alone, whichever account reports for them, and "" when it is on
	// the account.
	Pilot string `json:"pilot"`
	URL   string `json:"url"` // the page that says more
}

// Active tells whether the ban still lasts.
func (b *Ban) Active() bool { return b != nil && (b.Until == nil || time.Now().Before(*b.Until)) }

// Account is the person's account on the site.
type Account struct {
	Name string `json:"name"`
}

// Terms are the terms of use as the site has them now.
type Terms struct {
	Version string `json:"version"` // their date, such as "2026-12-23"; a later one is greater
	Agreed  bool   `json:"agreed"`  // whether the account has agreed to them, on the site or in an app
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

// Newest is what the site says about the versions of the app (GET /release). Fields the site does not know are "".
type Newest struct {
	Version string `json:"version"`
	// URL is the installer of Version, and SHA256 its checksum in hexadecimal.
	URL    string `json:"url"`
	SHA256 string `json:"sha256"`
	// MinimumVersion is the oldest version that may report kills. An older one has to update first.
	MinimumVersion string `json:"minimum_version"`
	// PageURL is the download page, for an update the app cannot install itself.
	PageURL string `json:"page_url"`
}
