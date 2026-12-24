package engine

import (
	"reflect"
	"strings"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/telemetry"
)

// Status is everything the window and the tray icon show.
type Status struct {
	Terms            Terms     `json:"terms"`
	Account          Account   `json:"account"`
	Pilot            *Pilot    `json:"pilot"` // null until the log says who is playing
	GameRunning      bool      `json:"gameRunning"`
	GameStarting     bool      `json:"gameStarting"` // it runs, and nobody is logged in yet
	GameLog          GameLog   `json:"gameLog"`
	Telemetry        Telemetry `json:"telemetry"`
	Waiting          int       `json:"waiting"` // kills that could not be sent so far
	Kills            []Kill    `json:"kills"`   // newest first, at most 20
	Problem          *Problem  `json:"problem"` // the one thing to show, or null
	Update           *Update   `json:"update"`  // a newer version, or null
	StartWithWindows bool      `json:"startWithWindows"`
	Notifications    bool      `json:"notifications"`
	LanguageChoice   string    `json:"languageChoice"` // "" is the language of Windows
	SetupDone        bool      `json:"setupDone"`      // the person has been through the first start
}

// AccountState is how this PC stands with the site.
type AccountState string

const (
	Disconnected AccountState = "disconnected"
	Linking      AccountState = "linking"   // Link is set; the person has to approve it in the browser
	Connected    AccountState = "connected" // Name is "" until the site answered for the first time
)

// Account is the person's account on the site.
type Account struct {
	State    AccountState `json:"state"`
	Name     string       `json:"name"`
	KillsURL string       `json:"killsUrl"`
	Link     *Link        `json:"link"`
}

// Link is the code the person approves in the browser.
type Link struct {
	Code       string    `json:"code"`
	ConnectURL string    `json:"connectUrl"`
	ExpiresAt  time.Time `json:"expiresAt"`
}

// Pilot is who is playing.
type Pilot struct {
	Name     string `json:"name"`
	Verified bool   `json:"verified"`
}

// LogState is what the app can do with Game.log.
type LogState string

const (
	LogSearching  LogState = "searching"  // the app has just started; a disk that sleeps takes a moment
	LogNotFound   LogState = "not_found"  // no game folder
	LogWaiting    LogState = "waiting"    // the folder is there, the file comes when the game starts
	LogReading    LogState = "reading"    // all is well, also while the game is closed
	LogUnreadable LogState = "unreadable" // Windows refuses to open it
)

// GameLog is the file the kills come from.
type GameLog struct {
	State     LogState `json:"state"`
	Path      string   `json:"path"`
	Automatic bool     `json:"automatic"` // false when the person picked it
	Channel   string   `json:"channel"`   // "LIVE", "PTU", ... or ""
	Version   string   `json:"version"`
}

// Telemetry is the live data of the game. Kills are reported without it too, with less detail.
type Telemetry struct {
	State telemetry.State `json:"state"`
	// SwitchedOn means that the game serves telemetry from its next start on.
	SwitchedOn bool `json:"switchedOn"`
	// CanSwitchOn means that EnableTelemetry would work.
	CanSwitchOn bool `json:"canSwitchOn"`
	// LogOnly means that the app does not use telemetry: Game.log is the only source.
	LogOnly bool `json:"logOnly"`
	// LogOnlyForAll means that the site has not allowed telemetry. Then the window does not mention it at all, and the
	// person's own choice changes nothing.
	LogOnlyForAll bool `json:"logOnlyForAll"`
	// Paused means that the telemetry is switched on and did not answer, so the app stopped asking until RetryTelemetry.
	Paused bool `json:"paused"`
}

// Kill is one line of the list of last kills. The site has answered about each of them.
type Kill struct {
	Key         string    `json:"key"`
	At          time.Time `json:"at"`
	Role        api.Role  `json:"role"` // "killer", "victim" or "witness"
	ShipClass   string    `json:"shipClass"`
	Killer      string    `json:"killer"`
	Environment string    `json:"environment"`
	Status      string    `json:"status"` // "recorded", "confirmed", "duplicate" or "ignored"
	URL         string    `json:"url"`
	Message     string    `json:"message"`
}

// Problem is something the person should know or do. Optional problems do not stop kills from being reported.
type Problem struct {
	Code     string `json:"code"`
	Message  string `json:"message"` // the site's own words, often ""
	URL      string `json:"url"`     // the page that solves it, or ""
	Optional bool   `json:"optional"`
	// Until is when the problem ends by itself, or nil when that is not known or never.
	Until *time.Time `json:"until"`
}

// The codes of Problem, most important first. The package comment says what each one asks for.
const (
	ProblemUpdateRequired   = "update_required"
	ProblemTerms            = "terms"
	ProblemLinkExpired      = "link_expired"
	ProblemReconnect        = "reconnect"
	ProblemNotConnected     = "not_connected"
	ProblemBanned           = "banned"
	ProblemPilotBanned      = "pilot_banned"
	ProblemGameNotFound     = "game_not_found"
	ProblemLogUnreadable    = "log_unreadable"
	ProblemLogUnknown       = "log_unknown"
	ProblemLogNotUnderstood = "log_not_understood"
	ProblemNameTaken        = "name_taken"
	ProblemOffline          = "offline"
	ProblemRestartGame      = "restart_game"
	ProblemTelemetryOff     = "telemetry_off"
	ProblemTelemetryLocked  = "telemetry_locked"
	ProblemTelemetryLost    = "telemetry_lost"
)

// Update is a newer version of the app, or the update the site asks for.
type Update struct {
	Version string `json:"version"` // "" when the site asks for an update and names no version
	// Forced means that this version may no longer report kills. Nothing but the update is shown then.
	Forced bool `json:"forced"`
	// Automatic means that Update installs it. Otherwise URL is the page to download it from by hand.
	Automatic bool   `json:"automatic"`
	URL       string `json:"url"`
	State     string `json:"state"`    // UpdateReady, UpdateDownloading, UpdateInstalling or UpdateFailed
	Progress  int    `json:"progress"` // percent of the download
	Failure   string `json:"failure"`  // after UpdateFailed: UpdateFailedOffline, UpdateFailedDamaged or UpdateFailedInstall
}

// Status returns the current state.
func (e *Engine) Status() Status {
	reports := e.queue.Waiting()

	e.mu.Lock()
	defer e.mu.Unlock()

	// What is sent only to be kept off the board is no kill, and nobody waits for it. Nor for a kill the site has and
	// shows later. A kill that is just on its way does not wait: the site answers in a moment.
	waiting := 0
	for _, report := range reports {
		tried := e.sendingFailed || e.unsent[report.Kill.Key]
		if tried && !report.Kill.AtControls && !e.held[report.Kill.Key] {
			waiting++
		}
	}

	status := Status{
		Terms:        e.terms(),
		Account:      Account{State: Disconnected, KillsURL: e.session.KillsURL},
		GameRunning:  e.gameRunning,
		GameStarting: e.gameStarting(),
		GameLog: GameLog{
			State:     e.logState,
			Path:      e.logPath,
			Automatic: e.settings.GameLogPath == "",
			Channel:   e.tracker.Environment(),
			Version:   e.tracker.Version(),
		},
		Telemetry: Telemetry{
			State:      e.telemetryState,
			SwitchedOn: e.telemetryOn,
			// Some players have switched it on in another way. Then it answers, and there is nothing to do.
			CanSwitchOn: !e.logOnly() && e.gameFolder != "" && e.tracker.Release() != "" && !e.telemetryOn &&
				(e.telemetryState == telemetry.Off || e.telemetryState == telemetry.NotOffered),
			LogOnly:       e.logOnly(),
			LogOnlyForAll: !e.settings.TelemetryAllowed,
			Paused:        e.settings.TelemetryPaused && !e.logOnly(),
		},
		Waiting:          waiting,
		Kills:            append([]Kill{}, e.kills...),
		StartWithWindows: e.settings.StartWithWindows,
		Notifications:    e.settings.Notifications,
		LanguageChoice:   e.settings.Language,
		SetupDone:        e.settings.SetupDone,
	}

	switch {
	case e.link != nil:
		status.Account.State, status.Account.Link = Linking, new(*e.link)
	case e.token != "" && !e.revoked:
		status.Account.State, status.Account.Name = Connected, e.session.Account.Name
	}

	if name := e.tracker.Pilot().Name; name != "" {
		status.Pilot = &Pilot{Name: name}
		for _, claimed := range e.session.Pilots {
			if strings.EqualFold(claimed.Name, name) {
				status.Pilot.Verified = claimed.Verified
			}
		}
	}

	status.Update = e.updateStatus()

	status.Problem = e.problem(status, e.restartNeeded())

	return status
}

// problem picks the one thing to show. e.mu is held.
func (e *Engine) problem(status Status, restartNeeded bool) *Problem {
	switch {
	case e.forced():
		problem := &Problem{Code: ProblemUpdateRequired, URL: e.updatePage()}
		if e.updateRequired != nil {
			problem.Message = e.updateRequired.Message
		}
		return problem
	case !status.Terms.Agreed:
		return &Problem{Code: ProblemTerms}
	case status.Account.State == Linking:
		return nil // one thing at a time: the person is in the browser now
	case e.linkExpired:
		return &Problem{Code: ProblemLinkExpired}
	case e.revoked:
		return &Problem{Code: ProblemReconnect}
	case status.Account.State == Disconnected:
		return &Problem{Code: ProblemNotConnected}
	case e.session.Ban.Active():
		return &Problem{Code: ProblemBanned, URL: e.session.Ban.URL, Until: e.session.Ban.Until}
	case e.pilotBan.Active() && (status.Pilot == nil || strings.EqualFold(status.Pilot.Name, e.pilotBan.Pilot)):
		return &Problem{Code: ProblemPilotBanned, URL: e.pilotBan.URL, Until: e.pilotBan.Until}
	case e.logState == LogNotFound:
		return &Problem{Code: ProblemGameNotFound}
	case e.logState == LogUnreadable:
		return &Problem{Code: ProblemLogUnreadable}
	case e.logUnknown:
		return &Problem{Code: ProblemLogUnknown}
	case e.tracker.Held() > 0:
		return &Problem{Code: ProblemLogNotUnderstood}
	case e.nameTaken != nil && (status.Pilot == nil || status.Pilot.Name == e.nameTakenPilot):
		return &Problem{Code: ProblemNameTaken, Message: e.nameTaken.Message, URL: e.nameTaken.VerifyURL}
	case e.offline && status.Waiting > 0:
		return &Problem{Code: ProblemOffline, Optional: true}
	case status.Telemetry.LogOnly:
		return nil // the rest is about telemetry
	case status.Telemetry.CanSwitchOn:
		return &Problem{Code: ProblemTelemetryOff, Optional: true}
	case e.gameRunning && e.telemetryOn && e.telemetryState == telemetry.Off && restartNeeded:
		return &Problem{Code: ProblemRestartGame, Optional: true}
	case e.telemetryState == telemetry.Locked:
		return &Problem{Code: ProblemTelemetryLocked, Optional: true}
	case status.Telemetry.Paused:
		return &Problem{Code: ProblemTelemetryLost, Optional: true}
	default:
		return nil
	}
}

// publish hands every new status to the shell, from one goroutine and never twice the same.
func (e *Engine) publish(done <-chan struct{}) {
	var last Status
	first := true
	for {
		if status := e.Status(); first || !reflect.DeepEqual(status, last) {
			last, first = status, false
			e.options.OnStatus(status)
		}

		select {
		case <-done:
			return
		case <-e.changed:
		}
	}
}

// change asks for a new status. Many changes at once lead to one status.
func (e *Engine) change() { signal(e.changed) }

func signal(c chan struct{}) {
	select {
	case c <- struct{}{}:
	default:
	}
}
