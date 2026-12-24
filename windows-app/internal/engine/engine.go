// Package engine is the whole app without a window: it finds the game, follows Game.log and the telemetry, and
// reports kills to the site.
//
// # For the shell
//
//	e, err := engine.New(engine.Options{
//		Version:  version,
//		OnStatus: func(s engine.Status) { ... }, // after every change, one call at a time
//		OnKill:   func(k engine.Kill) { ... },   // show a notification for this kill
//		OnTelemetryLost: func() { ... },        // telemetry that is switched on did not answer: say that the app
//		                                        // records from Game.log alone now
//	})
//	e.Start()
//	defer e.Stop()
//
// New fails only when the app cannot work at all: no folder for its files, or a wrong address of the site.
// OnStatus, OnKill and OnTelemetryLost run on the engine's own goroutines. They may call Status, but must not wait
// for Stop.
//
// Methods for the window; all are safe to call from any goroutine:
//
// Call Start before StartLink.
//
//	Status() Status                      the current state, the same value OnStatus gets
//	AgreeToTerms() error                 the person agrees to the terms of use. Before that nothing is read or sent
//	AgreedInInstaller() error            the same, when they have done so in the installer. May come before Start
//	WaitForAge(ctx) error                wait until Windows has said how old the person is, where the law wants the
//	                                     app to ask. Before that nobody can agree (Status.Terms.Asking)
//	StartLink(ctx) (Link, error)         ask the site for a code; open Link.ConnectURL in the browser right away.
//	                                     The status becomes "linking", then "connected" by itself
//	CancelLink()                         stop waiting for the approval
//	Disconnect(ctx) error                forget the account on this PC; waiting kills stay
//	SetGameLogPath(path) error           a Game.log, a channel folder or the StarCitizen folder picked by hand;
//	                                     game.ErrNotTheGame when it is none of these, and nothing changes
//	UseAutomaticPath() error             find the game again
//	SetLogOnly(bool) error               use Game.log alone and leave the telemetry out
//	EnableTelemetry() error              write the setting into the game's user.cfg. Only call it when the person
//	                                     clicked the button. The game has to be restarted afterwards
//	RetryTelemetry() error               ask the game for its telemetry again, after the app gave up on it
//	SetNotifications(bool) error
//	SetStartWithWindows(bool) error      only remembers the choice; the shell registers the app with Windows
//	SetLanguage(string) error            only remembers the choice; the shell speaks it
//	FinishSetup() error                  the person has been through the first start
//	TellAboutTray() bool                 true once: say that the app goes on without its window
//	TellAboutUpdate(version, forced) bool  true once per version: say that it is ready, or needed
//	Update() error                       download the newest version, check it and start its installer, which
//	                                     closes the app and starts the new one. Status.Update follows it
//	Retry()                              send waiting kills now, e.g. when the window opens
//
// Status.Update is a newer version. When it is Forced, this version may no longer report kills: the app sends
// nothing and stops following the game, its kills wait on disk, and the window shows nothing but the update.
//
// Status.Problem is the one thing to show. Its codes, and what the person can do:
//
//	update_required     this version is too old for the site           button: Update, or else URL (Status.Update)
//	terms               the person has not agreed to the terms of use  ask them, AgreeToTerms, or end the app. Shown
//	                                                                   instead of everything else (Status.Terms). A
//	                                                                   child under 13 is not asked: only end the app
//	link_expired        nobody approved the code in 15 minutes         button: StartLink
//	reconnect           the site forgot this PC ("Connect this PC again")  button: StartLink
//	not_connected       first start                                    button: StartLink
//	banned              the site counts nothing this account reports   button: URL, where it says more. Until is the end,
//	                                                                   or nil. It goes by itself when the ban is over
//	pilot_banned        the same for this pilot, whichever account reports   button: URL
//	game_not_found      no Star Citizen folder, or the picked one is gone  button: pick a folder, SetGameLogPath
//	log_unreadable      Windows does not let the app open Game.log     tell them to check the folder's permissions
//	log_not_understood  kills are held back, the log does not say who plays; a new version of the app is needed.
//	                    It finds those since the game's last start, because it reads the logs from there on
//	log_unknown         none of the log's lines looks like the game's; a new version of the app is needed
//	name_taken          another account uses this pilot name           button: URL, the page that settles it.
//	                                                                   Kills are kept, and go out when it is settled
//	offline             the site cannot be reached, kills wait         nothing to do          (optional)
//	restart_game        telemetry is on from the game's next start     restart the game       (optional)
//	telemetry_off       place and ship would be more exact with it     button: EnableTelemetry (optional)
//	telemetry_locked    the game refuses the saved passphrase          restart the game       (optional)
//	telemetry_lost      the telemetry did not answer, so the app stopped asking   button: RetryTelemetry (optional)
//
// URLs in Status come from the site and are https (or this computer during development), so they can be opened.
// Names of pilots contain only letters, digits, "_" and "-".
package engine

import (
	"context"
	"errors"
	"io/fs"
	"log/slog"
	"os"
	"path/filepath"
	"slices"
	"sync"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/age"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/game"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/gamelog"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/queue"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/secret"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/settings"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/telemetry"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/tracker"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/update"
)

var (
	pollEvery = 500 * time.Millisecond
	// How often to look which channel is played and whether the game runs.
	lookEvery = 5 * time.Second
	// How often to look for installed games and at the telemetry setting.
	searchEvery = time.Minute
	// A game that started this long ago would have its telemetry up. The app stops asking for it when it has not
	// answered for this long while the game runs.
	telemetryStartup = 2 * time.Minute
	// A game that started this long ago is up. When its log has not named the pilot by then, the app does not know the
	// line that does, and no longer says that the game is starting.
	gameStartup  = 10 * time.Minute
	sessionEvery = time.Hour
	sessionRetry = time.Minute
	// How often a frame of the telemetry is read.
	frameEvery = telemetry.SampleEvery
)

const (
	maxKills = 20
	// Older kills, e.g. from a log that is read late, do not pop up.
	newsAge = 10 * time.Minute
	// Opening the log may fail for a moment while the game replaces it.
	toleratedFailures = 6
	// A log with this many lines and none of them with the game's time stamp is in a form the app does not know.
	unknownAfter = 50
)

// Options configure an engine. Only Version is required.
type Options struct {
	// Version of this app: numbers with dots, e.g. "1.0.0". The site refuses anything else.
	Version string
	// Folder for settings and waiting kills. Default: %APPDATA%\SC Killboard.
	Folder string
	// BaseURL of the site. Default: the address built into the app.
	BaseURL string

	OnStatus func(Status)
	// OnKill is called once for each new kill by or of the pilot that the site accepted, while notifications are on.
	OnKill func(Kill)
	// OnTelemetryLost is called when telemetry that is switched on did not answer and the app stopped asking for it.
	OnTelemetryLost func()
	// Language is the language the site answers in where the window shows the site's own words. Default: English.
	Language func() string
	// TooOld says in that language that a kill is too old for the site. Default: in English.
	TooOld func() string
	// Logger gets technical messages without names, ids, passphrases or tokens. Default: none.
	Logger *slog.Logger

	// Updates downloads new versions. Default: into "updates" in Folder.
	Updates update.Downloader
	// StartInstaller runs a downloaded installer. Default: update.Start where the system supports it; without it
	// the person downloads updates from the website.
	StartInstaller func(path string) (done <-chan error, err error)

	// AgeGroup asks Windows for the age group of the person. Default: age.Ask, where the law requires the app to ask.
	AgeGroup func(context.Context) (age.Group, error)

	// For development without the game.
	TelemetryAddress string
	GameRunning      func() bool
	GameRoots        func() []string
}

// Engine is the app without a window.
type Engine struct {
	options Options
	log     *slog.Logger
	api     *api.Client
	store   secret.Store
	queue   *queue.Queue
	sender  *queue.Sender

	ctx    context.Context
	cancel context.CancelFunc
	work   sync.WaitGroup

	changed        chan struct{} // there may be a new status
	look           chan struct{} // look for the game now
	refreshSession chan struct{}
	checkUpdate    chan struct{}
	ageAsked       chan struct{} // closed once Windows has said what it says about the person's age

	mu       sync.Mutex
	settings settings.Settings
	begun    bool // the person has agreed to the terms of use, and the work has started
	age      age.Group

	childsAccount string // Terms.Account

	agreedEarly bool // somebody has agreed before Windows said how old the person is, such as in the installer

	termsHeld bool // kills wait because the terms of use are not agreed to, here or as far as the site knows

	token       string
	revoked     bool
	session     api.Session
	link        *Link
	cancelLink  context.CancelFunc
	linkExpired bool

	logPath     string
	logState    LogState
	gameFolder  string
	gameRunning bool
	gameStarted time.Time // the time of the first line of the game's log since it was started; zero while it is not running
	gameIdle    time.Time // when the game was last seen not running; zero when it has run ever since the app started
	loggedIn    time.Time // the time of the newest line that names the pilot
	logWaits    bool      // the log is not read yet, because the game may still be starting
	tracker     *tracker.Tracker
	logUnknown  bool // none of the first lines of the log looks like the game's
	// The lines of the current log, and those with the game's time stamp, counted until one has it. Only the
	// goroutine that follows the game uses them.
	logLines, stampedLines int

	telemetryState   telemetry.State
	telemetryOn      bool
	telemetryChanged time.Time // when user.cfg was last written
	telemetryAsked   time.Time // since when the telemetry is asked for and has not answered; zero while it is not
	telemetryQuiet   bool      // telemetry that is not switched on did not answer: it is left alone until the game ends

	kills          []Kill                   // those the site has answered about
	held           map[string]bool          // keys of those the site has and shows later: nothing here tells of them
	atControls     map[string]bool          // keys of ships that the pilot blew up from their own controls, which are no kills
	unsent         map[string]bool          // keys of those that were sent in vain
	sendingFailed  bool                     // the last try to send kills was in vain, so new ones wait as well
	updateRequired *api.UpdateRequiredError // the site refused this version
	nameTaken      *api.NameTakenError
	nameTakenPilot string
	offline        bool
	pilotBan       *api.Ban // on a pilot this PC reported for; the one on the account is in session

	newest         *api.Newest // what the site said last about the versions
	updateStep     string      // "" until Update, then UpdateDownloading, UpdateInstalling or UpdateFailed
	updateProgress int
	updateFailure  string
}

// New prepares an engine. Nothing happens before Start.
func New(options Options) (*Engine, error) {
	if options.Folder == "" {
		folder, err := settings.Folder()
		if err != nil {
			return nil, err
		}
		options.Folder = folder
	}
	if options.TelemetryAddress == "" {
		options.TelemetryAddress = telemetry.DefaultAddress
	}
	if options.GameRunning == nil {
		options.GameRunning = game.Running
	}
	if options.GameRoots == nil {
		options.GameRoots = game.Roots
	}
	if options.AgeGroup == nil && age.Required(time.Now(), age.Country()) {
		options.AgeGroup = age.Ask
	}
	if options.Logger == nil {
		options.Logger = slog.New(slog.DiscardHandler)
	}
	if options.OnStatus == nil {
		options.OnStatus = func(Status) {}
	}
	if options.OnTelemetryLost == nil {
		options.OnTelemetryLost = func() {}
	}
	if options.TooOld == nil {
		options.TooOld = func() string { return "This happened too long ago." }
	}
	if options.OnKill == nil {
		options.OnKill = func(Kill) {}
	}
	if options.Updates.Folder == "" {
		options.Updates.Folder = filepath.Join(options.Folder, "updates")
	}
	if options.StartInstaller == nil && update.Supported {
		options.StartInstaller = update.Start
	}

	client, err := api.New(options.BaseURL, options.Version)
	if err != nil {
		return nil, err
	}
	client.Language = options.Language
	waiting, err := queue.Open(filepath.Join(options.Folder, "queue.json"))
	if err != nil {
		return nil, err
	}

	e := &Engine{
		options:        options,
		log:            options.Logger,
		api:            client,
		store:          secret.New(options.Folder, client.Host()),
		queue:          waiting,
		held:           map[string]bool{},
		unsent:         map[string]bool{},
		atControls:     map[string]bool{},
		changed:        make(chan struct{}, 1),
		look:           make(chan struct{}, 1),
		refreshSession: make(chan struct{}, 1),
		checkUpdate:    make(chan struct{}, 1),
		ageAsked:       make(chan struct{}),
		logState:       LogSearching,
		telemetryState: telemetry.Off,
		tracker:        &tracker.Tracker{},
	}
	if options.AgeGroup == nil {
		close(e.ageAsked) // there is nothing to wait for
	}
	e.sender = queue.NewSender(waiting, e.send, e.answered)
	e.sender.OnGivenUp = e.givenUp

	if e.settings, err = settings.Load(e.settingsPath()); err != nil {
		e.log.Error("the settings cannot be read, using the defaults", "error", err)
	}
	if e.token, err = e.store.Load(); err != nil {
		e.log.Error("the saved connection cannot be read", "error", err)
	}

	return e, nil
}

// Page is the address of one of the site's own pages, such as "/terms".
func (e *Engine) Page(path string) string { return e.api.Page(path) }

func (e *Engine) settingsPath() string { return filepath.Join(e.options.Folder, "settings.json") }

// Start begins the work, or waits for AgreeToTerms with it: until the person has agreed to the terms of use, nothing is
// read and nothing is sent. Where the law requires it, it asks Windows for the person's age group before that. An engine
// runs once.
func (e *Engine) Start() {
	e.mu.Lock()
	e.ctx, e.cancel = context.WithCancel(context.Background())
	e.mu.Unlock()
	e.work.Go(func() { e.publish(e.ctx.Done()) })
	if e.options.AgeGroup != nil {
		e.work.Go(e.askAge)
	}
	e.begin()
}

// Stop ends all work and waits for it. Kills that are not sent yet are on disk.
func (e *Engine) Stop() {
	if e.cancel == nil {
		return
	}
	e.cancel()
	e.work.Wait()
}

// followGame finds the log, reads it as it grows and connects to the telemetry while the game runs.
func (e *Engine) followGame() {
	var (
		tailer        *gamelog.Tailer
		installs      []string
		lastSearch    time.Time
		lastLook      time.Time
		searchedFor   string
		failures      int
		stopTelemetry context.CancelFunc
	)
	ticker := time.NewTicker(pollEvery)
	defer ticker.Stop()
	defer func() {
		if stopTelemetry != nil {
			stopTelemetry()
		}
	}()

	for {
		// A version that may not report kills follows the game no further. Its successor reads all logs since the
		// game's start and finds this game's kills again; should the site take this version again, the log is read on
		// from where it stopped. Whether the game runs is still known: the window waits for its end before it shows
		// the update.
		paused := e.isForced()

		if time.Since(lastLook) >= lookEvery {
			lastLook = time.Now()
			if time.Since(lastSearch) >= searchEvery {
				lastSearch, searchedFor = time.Now(), ""
				installs = game.Installs(e.options.GameRoots())
			}

			path := e.findLog(installs)
			if tailer == nil || tailer.Path() != path {
				tailer, failures, searchedFor = gamelog.NewTailer(path), 0, ""
				// The first start of the app offers the telemetry, and for that it needs the version.
				tailer.OnHeader = func(entry gamelog.Entry) {
					e.mu.Lock()
					e.gameRanAt(entry.Time)
					e.tracker.Log(entry)
					e.mu.Unlock()
				}
				e.newLog(path)
			}

			running := e.options.GameRunning()
			tailer.GameRuns = running
			e.mu.Lock()
			e.gameRunning = running
			if !running {
				// The game's next start begins a new log, and that is when it starts.
				e.gameStarted, e.gameIdle = time.Time{}, time.Now()
			}
			logOnly := e.logOnly()
			if !running || logOnly {
				e.telemetryQuiet = false
			}
			gaveUp := e.settings.TelemetryPaused || e.telemetryQuiet
			e.mu.Unlock()
			switch wanted := running && !logOnly && !gaveUp && !paused; {
			case wanted && stopTelemetry == nil:
				stopTelemetry = e.startTelemetry()
			case !wanted && stopTelemetry != nil:
				stopTelemetry()
				stopTelemetry = nil
			}
			if stopTelemetry != nil && e.telemetryGoneTooLong(tailer.Waits()) {
				stopTelemetry()
				stopTelemetry = nil
				e.giveUpTelemetry()
			}
			if logOnly {
				e.mu.Lock()
				e.tracker.ForgetTelemetry()
				e.mu.Unlock()
			}
			e.change()
		}

		if tailer.Path() != "" && !paused {
			failures = e.readLog(tailer, failures)
		}

		// The setting depends on the game's version, which the log has just told.
		if release := e.release(); release != searchedFor {
			searchedFor = release
			e.checkTelemetrySetting()
		}

		select {
		case <-e.ctx.Done():
			return
		case <-e.look:
			lastLook, lastSearch = time.Time{}, time.Time{}
		case <-ticker.C:
		}
	}
}

// logOnly tells whether Game.log is the only source, by the person's choice or the site's. e.mu is held.
func (e *Engine) logOnly() bool { return e.settings.LogOnly || !e.settings.TelemetryAllowed }

// gameRanAt keeps the earliest time in the logs of the game's current run: that is when it started. While the app waits
// for the pilot it knows only the last of these logs, and the ones before it are read afterwards. e.mu is held.
func (e *Engine) gameRanAt(at time.Time) {
	if e.gameStarted.IsZero() || at.Before(e.gameStarted) {
		e.gameStarted = at
	}
}

// gameStarting tells whether the game runs but nobody can play yet: its log names the pilot only when they are logged in.
// A log from before this start names one too, which does not count. e.mu is held.
func (e *Engine) gameStarting() bool {
	if !e.gameRunning {
		return false
	}

	return e.logWaits || e.loggedIn.Before(e.gameIdle) && time.Since(e.gameIdle) < gameStartup
}

// restartNeeded tells whether the telemetry was switched on after the game started: then it answers only from the
// game's next start. e.mu is held.
func (e *Engine) restartNeeded() bool {
	return !e.gameStarted.IsZero() && e.telemetryChanged.After(e.gameStarted)
}

// telemetryGoneTooLong tells whether the telemetry has not answered for so long while the game runs that asking on
// is no use. It waits for a restart of the game that the telemetry needs, also when the game refuses the passphrase:
// that is an answer, and the next start of the game settles it.
//
// It waits as well while the log leaves open whether the game is still starting. A game that loads may not answer yet,
// and one that has run for hours may have started before the telemetry was switched on.
func (e *Engine) telemetryGoneTooLong(starting bool) bool {
	e.mu.Lock()
	defer e.mu.Unlock()

	switch e.telemetryState {
	case telemetry.Waiting, telemetry.Live, telemetry.Locked:
		e.telemetryAsked = time.Time{}
		return false
	}
	if e.telemetryAsked.IsZero() || starting || e.restartNeeded() {
		e.telemetryAsked = time.Now()
		return false
	}

	return time.Since(e.telemetryAsked) >= telemetryStartup
}

// giveUpTelemetry makes Game.log the only source until the person asks for the telemetry again. The choice is kept
// for the next start of the app, so that it does not ask in vain each time. Should it not be saved, the app asks
// again at its next start.
//
// Telemetry that is not switched on has no reason to answer. The app asks because some players switch it on in a way it
// cannot see. When that is not so, it stops until the game ends, and says and saves nothing: the person did not want
// telemetry, or was never asked, and may switch it on later.
func (e *Engine) giveUpTelemetry() {
	e.mu.Lock()
	// The person may have switched it on in this very moment. Then it answers from the game's next start.
	e.telemetryQuiet = !e.telemetryOn || e.restartNeeded()
	quiet := e.telemetryQuiet
	e.mu.Unlock()
	if quiet {
		e.log.Info("the telemetry is not switched on and does not answer, so the app leaves it alone until the game ends")
		return
	}

	e.log.Warn("the telemetry does not answer, so the app stopped asking for it")
	if err := e.choose(func(s *settings.Settings) { s.TelemetryPaused = true }); err != nil {
		e.mu.Lock()
		e.settings.TelemetryPaused = true
		e.mu.Unlock()
		e.change()
	}
	e.options.OnTelemetryLost()
}

func (e *Engine) release() string {
	e.mu.Lock()
	defer e.mu.Unlock()

	return e.tracker.Release()
}

func (e *Engine) findLog(installs []string) string {
	e.mu.Lock()
	picked := e.settings.GameLogPath
	e.mu.Unlock()
	if picked == "" {
		return game.NewestLog(installs)
	}

	path, err := game.LogFor(picked)
	if err != nil {
		return ""
	}

	return path
}

// newLog starts over with another file.
func (e *Engine) newLog(path string) {
	e.log.Info("reading another log", "found", path != "")

	e.mu.Lock()
	defer e.mu.Unlock()
	e.tracker.Reset()
	e.logPath, e.logState, e.gameFolder, e.gameStarted, e.telemetryOn = path, LogNotFound, "", time.Time{}, false
	e.logLines, e.stampedLines, e.logUnknown = 0, 0, false
	e.loggedIn, e.logWaits = time.Time{}, false
	if path != "" {
		e.logState, e.gameFolder = LogWaiting, game.FolderOf(path)
	}
}

// readLog reads what is new and returns how often in a row it failed.
func (e *Engine) readLog(tailer *gamelog.Tailer, failures int) int {
	news := false
	// The game starts a new log for each session, and when it is started again. The time it started stays for the
	// sessions: it tells whether the telemetry needs a restart of the game. An app that starts later gets it from the
	// first of the earlier logs, which the tailer reads before this one.
	onNewLog := func() {
		e.mu.Lock()
		defer e.mu.Unlock()
		e.tracker.NextLog()
		e.logLines, e.stampedLines, e.logUnknown, news = 0, 0, false, true
	}
	onLine := func(line []byte) {
		if e.stampedLines == 0 {
			e.countLine(line)
		}
		entry, ok := gamelog.Parse(line)
		if !ok {
			return
		}
		e.mu.Lock()
		defer e.mu.Unlock()
		e.gameRanAt(entry.Time)
		if _, ok := entry.Event.(gamelog.Login); ok {
			e.loggedIn = entry.Time
		}
		e.tracker.Log(entry)
		news = true
	}
	err := tailer.Poll(e.ctx, onNewLog, onLine)

	e.mu.Lock()
	before := e.logState
	switch {
	case err == nil:
		failures, e.logState = 0, LogReading
	case errors.Is(err, fs.ErrNotExist):
		failures, e.logState = 0, LogWaiting
	default:
		failures++
		if failures == toleratedFailures {
			e.logState = LogUnreadable
			e.log.Error("the log cannot be read", "error", err)
		}
	}
	reports := e.tracker.Flush()
	e.noteControls(reports)
	waits := tailer.Waits()
	news = news || len(reports) > 0 || e.logState != before || e.logWaits != waits
	e.logWaits = waits
	e.mu.Unlock()

	if len(reports) > 0 {
		if err := e.queue.Add(reports...); err != nil {
			e.log.Error("kills cannot be saved to disk, they are kept in memory", "error", err)
		}
		e.log.Info("kills found", "count", len(reports))
		e.sender.Wake()
	}
	if news {
		e.change()
	}

	return failures
}

// countLine counts a line of the log until one has the game's time stamp. A log without any is in a form this
// version does not know: it would find no kills in it, without a word.
func (e *Engine) countLine(line []byte) {
	e.logLines++
	stamped := gamelog.Stamped(line)
	if stamped {
		e.stampedLines++
	}
	if !stamped && e.logLines != unknownAfter {
		return
	}

	e.mu.Lock()
	changed := e.logUnknown == stamped
	e.logUnknown = !stamped
	e.mu.Unlock()
	if changed {
		if !stamped {
			e.log.Error("the log is in a form this version does not know")
		}
		e.change()
	}
}

// checkTelemetrySetting looks whether the game serves telemetry when it starts.
func (e *Engine) checkTelemetrySetting() {
	e.mu.Lock()
	folder, release := e.gameFolder, e.tracker.Release()
	if !e.settings.TelemetryAllowed {
		// Then the app does not open the game's settings at all.
		e.telemetryOn, e.telemetryChanged = false, time.Time{}
		e.mu.Unlock()
		return
	}
	e.mu.Unlock()

	on, changed := false, time.Time{}
	if folder != "" {
		on = game.TelemetryEnabled(folder, release)
		if info, err := os.Stat(filepath.Join(folder, "user.cfg")); err == nil {
			changed = info.ModTime()
		}
	}

	e.mu.Lock()
	e.telemetryOn, e.telemetryChanged = on, changed
	if on {
		e.telemetryQuiet = false // it may answer now
	}
	// Version 0.5.0 also stopped asking for good when the telemetry was not switched on. That choice would keep the app
	// from using it once the person switches it on in the game.
	leftOver := e.settings.TelemetryPaused && !on && folder != "" && release != ""
	e.mu.Unlock()
	if leftOver {
		if err := e.choose(func(s *settings.Settings) { s.TelemetryPaused = false }); err != nil {
			e.log.Error("the app cannot save that it may ask for the telemetry again", "error", err)
		}
	}
	e.change()
}

// startTelemetry connects to the game until the returned function is called.
func (e *Engine) startTelemetry() context.CancelFunc {
	ctx, cancel := context.WithCancel(e.ctx)
	setState := func(state telemetry.State) {
		e.mu.Lock()
		changed := e.telemetryState != state
		e.telemetryState = state
		e.mu.Unlock()
		if changed {
			e.log.Info("telemetry", "state", state)
			e.change()
		}
	}
	client := &telemetry.Client{
		Address: e.options.TelemetryAddress,
		Every:   frameEvery,
		Passphrases: func() []string {
			e.mu.Lock()
			folder := e.gameFolder
			e.mu.Unlock()
			if folder == "" {
				return nil
			}

			return game.TelemetryPassphrases(folder)
		},
		OnState: setState,
		OnSnapshot: func(s telemetry.Snapshot) {
			e.mu.Lock()
			before := e.tracker.Pilot()
			e.tracker.Telemetry(s)
			changed := e.tracker.Pilot() != before
			e.mu.Unlock()
			if changed {
				e.change()
			}
		},
	}

	done := make(chan struct{})
	e.work.Go(func() {
		defer close(done)
		if err := client.Run(ctx); err != nil && ctx.Err() == nil {
			e.log.Error("telemetry is not read", "error", err)
		}
	})

	return func() {
		cancel()
		<-done
		e.mu.Lock()
		e.telemetryAsked = time.Time{}
		e.mu.Unlock()
		setState(telemetry.Off)
	}
}

// noteControls remembers the ships the pilot blew up from their own controls. Such a ship is sent like a kill, so that
// the site can keep it off the board, but it is none: it is never listed, and so the site's answer about it announces
// nothing. One that is listed is taken off: the site was told of it before the log said more. e.mu is held.
func (e *Engine) noteControls(reports []api.Report) {
	for _, report := range reports {
		if report.Kill.AtControls {
			e.atControls[report.Kill.Key] = true
			e.kills = slices.DeleteFunc(e.kills, func(k Kill) bool { return k.Key == report.Kill.Key })
		}
	}
}

// listKill puts a kill on the list of last kills, newest first, with the site's answer about it. Without an answer
// nothing is listed: the site alone knows whether everybody may see the kill now. fresh is true for news about the
// pilot. e.mu is held.
func (e *Engine) listKill(report api.Report, answer api.Result) (kill Kill, fresh bool) {
	if report.Kill.AtControls || e.atControls[report.Kill.Key] {
		return Kill{}, false
	}

	at, _ := time.Parse(time.RFC3339, report.Kill.DestroyedAt)
	kill = Kill{
		Key:         report.Kill.Key,
		At:          at,
		Role:        report.Role(),
		ShipClass:   report.Kill.VehicleClass,
		Killer:      report.Kill.Killer.Name,
		Environment: report.Environment,
		Status:      answer.Status,
		URL:         answer.KillURL,
		Message:     answer.Message,
	}
	e.kills = slices.DeleteFunc(e.kills, func(k Kill) bool { return k.Key == kill.Key })
	e.kills = append(e.kills, kill)
	slices.SortStableFunc(e.kills, func(a, b Kill) int { return b.At.Compare(a.At) })
	e.kills = e.kills[:min(len(e.kills), maxKills)]

	accepted := kill.Status == api.StatusRecorded || kill.Status == api.StatusConfirmed
	about := kill.Role == api.RoleKiller || kill.Role == api.RoleVictim

	return kill, accepted && about && time.Since(kill.At) < newsAge
}
