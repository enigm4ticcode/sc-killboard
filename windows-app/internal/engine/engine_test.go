package engine

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"runtime"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/age"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/game"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/settings"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/telemetry"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/update"
)

func init() {
	pollEvery, lookEvery, sessionRetry, frameEvery = 20*time.Millisecond, 60*time.Millisecond, 50*time.Millisecond, 10*time.Millisecond
	telemetryStartup = time.Second
	firstUpdateCheck, updateRetry = 10*time.Millisecond, 50*time.Millisecond
	// A test that is about the age says what Windows answers. The others never ask the real one, whatever day it is.
	age.Since = time.Date(9999, time.January, 1, 0, 0, 0, 0, time.UTC)
}

// board plays the killboard.
type board struct {
	*httptest.Server
	mu       sync.Mutex
	token    string // the one it accepts
	approved bool
	expired  bool
	logOnly  bool                             // the site has switched telemetry off for everybody
	held     bool                             // the site has the kills it is sent, and shows them later
	ban      map[string]any                   // the ban on the account; nil when there is none
	refuse   func(w http.ResponseWriter) bool // answers /kills instead of the board when it returns true
	newest   map[string]any                   // the answer about the versions; nil answers 503
	kills    map[string]api.Kill
	requests []string

	terms      map[string]any // the terms of use and whether the account has agreed; nil when the site says nothing
	loseAnswer bool           // the site writes the agreement down, and its answer never arrives
	deleted    bool           // the account the token belonged to
	agreements []string       // which terms an app says somebody agreed to, and in which version of the app
}

func newBoard(t *testing.T) *board {
	t.Helper()
	b := &board{token: "1|made-up-token", kills: map[string]api.Kill{}}
	routes := http.NewServeMux()
	routes.HandleFunc("GET /api/app/v1/release", func(w http.ResponseWriter, r *http.Request) {
		if b.newest == nil {
			reply(w, 503, nil)
			return
		}
		reply(w, 200, b.newest)
	})
	routes.HandleFunc("POST /api/app/v1/links", func(w http.ResponseWriter, r *http.Request) {
		reply(w, 201, map[string]any{"device_code": "device", "user_code": "KRT-4921", "connect_url": b.URL + "/connect?code=KRT-4921", "interval": 0, "expires_in": 900})
	})
	routes.HandleFunc("POST /api/app/v1/links/token", func(w http.ResponseWriter, r *http.Request) {
		switch {
		case b.expired:
			reply(w, 410, map[string]any{"status": "expired"})
		case b.approved:
			b.approved = false
			reply(w, 200, map[string]any{"status": "connected", "token": b.token, "account": map[string]any{"name": "Sample"}})
		default:
			reply(w, 202, map[string]any{"status": "waiting"})
		}
	})
	routes.HandleFunc("/api/app/v1/session", b.private(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodDelete {
			b.token = ""
			w.WriteHeader(204)
			return
		}
		reply(w, 200, map[string]any{
			"account": map[string]any{"name": "Sample"}, "pilots": []any{map[string]any{"name": "sample_vex", "verified": true}},
			"minimum_version": "0.1.0", "latest": map[string]any{"version": "1.10.0", "url": b.URL + "/app"}, "kills_url": b.URL + "/players/Sample_Vex",
			"log_only": b.logOnly, "ban": b.ban, "terms": b.terms,
		})
	}))
	routes.HandleFunc("DELETE /api/app/v1/account", b.private(func(w http.ResponseWriter, _ *http.Request) {
		if b.refuse != nil && b.refuse(w) {
			return
		}
		b.token, b.deleted = "", true
		if b.loseAnswer {
			reply(w, 502, nil)
			return
		}
		w.WriteHeader(204)
	}))
	routes.HandleFunc("POST /api/app/v1/terms", b.private(func(w http.ResponseWriter, r *http.Request) {
		var request map[string]string
		if err := json.NewDecoder(r.Body).Decode(&request); err != nil {
			t.Error(err)
		}
		b.agreements = append(b.agreements, request["version"]+" in "+request["app_version"])
		b.terms["agreed"] = request["version"] >= b.terms["version"].(string)
		if b.loseAnswer {
			reply(w, 502, nil)
			return
		}
		reply(w, 200, map[string]any{"terms": b.terms})
	}))
	routes.HandleFunc("POST /api/app/v1/kills", b.private(func(w http.ResponseWriter, r *http.Request) {
		if b.refuse != nil && b.refuse(w) {
			return
		}
		if b.terms != nil && b.terms["agreed"] == false {
			reply(w, 403, map[string]any{"error": "terms_required"})
			return
		}
		var request struct {
			Pilot api.Pilot
			Kills []api.Kill
		}
		if err := json.NewDecoder(r.Body).Decode(&request); err != nil {
			t.Error(err)
		}
		var results []any
		for _, kill := range request.Kills {
			status := api.StatusRecorded
			if _, known := b.kills[kill.Key]; known {
				status = api.StatusDuplicate
			}
			b.kills[kill.Key] = kill
			if b.held {
				results = append(results, map[string]any{"key": kill.Key, "status": api.StatusHeld, "kill_url": nil, "message": nil})
				continue
			}
			if kill.AtControls {
				// As the site answers for what it keeps off the board.
				results = append(results, map[string]any{"key": kill.Key, "status": api.StatusIgnored, "kill_url": nil, "message": "The pilot credited with this ship had just been at its controls, so it is not on the board."})
				continue
			}
			results = append(results, map[string]any{"key": kill.Key, "status": status, "kill_url": b.URL + "/kills/1", "message": nil})
		}
		reply(w, 200, map[string]any{"results": results})
	}))
	b.Server = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b.mu.Lock()
		defer b.mu.Unlock()
		b.requests = append(b.requests, r.Method+" "+r.URL.Path)
		routes.ServeHTTP(w, r)
	}))
	t.Cleanup(b.Close)
	b.set(func() {
		b.newest = map[string]any{
			"version": "1.10.0", "url": update.Origin + "1.10.0/SC-Killboard-Setup-1.10.0.exe", "sha256": strings.Repeat("a", 64),
			"minimum_version": "0.1.0", "page_url": b.URL + "/app",
		}
	})

	return b
}

func (b *board) private(next http.HandlerFunc) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		if b.token == "" || r.Header.Get("Authorization") != "Bearer "+b.token {
			reply(w, 401, map[string]any{"message": "Unauthenticated."})
			return
		}
		next(w, r)
	}
}

func reply(w http.ResponseWriter, status int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(body)
}

func (b *board) set(change func()) {
	b.mu.Lock()
	defer b.mu.Unlock()
	change()
}

func (b *board) recorded() []api.Kill {
	b.mu.Lock()
	defer b.mu.Unlock()
	var kills []api.Kill
	for _, kill := range b.kills {
		kills = append(kills, kill)
	}
	slices.SortFunc(kills, func(a, b api.Kill) int { return strings.Compare(a.DestroyedAt, b.DestroyedAt) })

	return kills
}

// pc is a PC with the app and, in root, the game.
type pc struct {
	*Engine
	root, data string
	undecided  bool // the person has not answered the question about the terms of use
	mu         sync.Mutex
	news       []Kill
}

func startPC(t *testing.T, b *board, change func(*Options)) *pc {
	t.Helper()
	p := &pc{root: filepath.Join(t.TempDir(), "StarCitizen"), data: t.TempDir()}
	p.start(t, b, change)

	return p
}

func (p *pc) start(t *testing.T, b *board, change func(*Options)) {
	t.Helper()
	options := Options{
		Version: "1.9.0", Folder: p.data, BaseURL: b.URL, TelemetryAddress: "127.0.0.1:1",
		GameRunning: func() bool { return false },
		GameRoots:   func() []string { return []string{p.root} },
		OnKill: func(kill Kill) {
			p.mu.Lock()
			defer p.mu.Unlock()
			p.news = append(p.news, kill)
		},
	}
	if change != nil {
		change(&options)
	}
	e, err := New(options)
	if err != nil {
		t.Fatal(err)
	}
	p.Engine = e
	if !p.undecided {
		if err := e.AgreeToTerms(); err != nil {
			t.Fatal(err)
		}
	}
	e.Start()
	t.Cleanup(e.Stop)
}

// connect links the PC to the account on the board.
func (p *pc) connect(t *testing.T, b *board) {
	t.Helper()
	b.set(func() { b.approved = true })
	if _, err := p.StartLink(context.Background()); err != nil {
		t.Fatal(err)
	}
	p.until(t, "connected", func(s Status) bool { return s.Account.State == Connected && s.Account.KillsURL != "" })
}

func (p *pc) until(t *testing.T, what string, reached func(Status) bool) Status {
	t.Helper()
	for deadline := time.Now().Add(10 * time.Second); time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
		if status := p.Status(); reached(status) {
			return status
		}
	}
	state, _ := json.MarshalIndent(p.Status(), "", "  ")
	t.Fatalf("never reached: %s\n%s", what, state)

	return Status{}
}

func (p *pc) untilProblem(t *testing.T, code string) Status {
	t.Helper()

	return p.until(t, "problem "+code, func(s Status) bool {
		return s.Problem == nil && code == "" || s.Problem != nil && s.Problem.Code == code
	})
}

// allSent tells whether nothing is known to wait. A kill is listed with the site's answer, so whoever wants to be sure
// that a kill was sent looks for it on the list as well.
func allSent(s Status) bool { return s.Waiting == 0 }

func install(t *testing.T, p *pc, channel string) string {
	t.Helper()
	path, err := fakegame.Install(p.root, channel)
	if err != nil {
		t.Fatal(err)
	}

	return path
}

func write(t *testing.T, path, text string) {
	t.Helper()
	if err := fakegame.Append(path, text); err != nil {
		t.Fatal(err)
	}
}

// evening is a log up to the moment where kills can happen.
func evening(version, branch string) string {
	now := time.Now()

	return fakegame.Header(now, "LIVE", version, branch) + fakegame.Line(now, fakegame.Login(fakegame.Vex)) + fakegame.Line(now, fakegame.Mode("SC_Default")) + fakegame.Line(now, fakegame.Grid("nyx1"))
}

// backUp moves a finished log into logbackups, as the game does when it starts the next one. It was written last at a time.
func backUp(t *testing.T, log, name, text string, changed time.Time) {
	t.Helper()
	path := filepath.Join(filepath.Dir(log), "logbackups", name)
	if err := errors.Join(os.MkdirAll(filepath.Dir(path), 0o755), os.WriteFile(path, []byte(text), 0o644), os.Chtimes(path, changed, changed)); err != nil {
		t.Fatal(err)
	}
}

func victim(n string) fakegame.Ship { return fakegame.Ship{Class: "RSI_Mantis", ID: "9000000009" + n} }

func TestTheWholeEvening(t *testing.T) {
	for _, version := range []string{fakegame.Version4, fakegame.Version5} {
		t.Run(version, func(t *testing.T) {
			b := newBoard(t)
			server := &fakegame.Telemetry{}
			if version == fakegame.Version5 {
				server.Passphrase = "made up"
			}
			address, err := server.Start("127.0.0.1:0", true)
			if err != nil {
				t.Fatal(err)
			}
			defer server.Stop()

			var running atomic.Bool
			p := startPC(t, b, func(o *Options) {
				o.TelemetryAddress = address
				o.GameRunning = running.Load
			})
			p.untilProblem(t, ProblemNotConnected)
			p.connect(t, b)
			p.untilProblem(t, ProblemGameNotFound)

			log := install(t, p, "LIVE")
			profile := filepath.Join(filepath.Dir(log), "USER", "Client", "0", "Profiles", "default")
			if err := errors.Join(os.MkdirAll(profile, 0o755), os.WriteFile(filepath.Join(profile, "attributes.xml"), []byte(`<Attributes><Attr name="GameTelemetryPassphrase" value="made up"/></Attributes>`), 0o644)); err != nil {
				t.Fatal(err)
			}
			signal(p.look)
			p.until(t, "waiting for the log", func(s Status) bool { return s.GameLog.State == LogWaiting })
			running.Store(true)
			p.until(t, "connected to the game", func(s Status) bool { return s.GameRunning && s.Telemetry.State == telemetry.Waiting })

			if err := fakegame.Play(log, version, server, 60*time.Millisecond, nil); err != nil {
				t.Fatal(err)
			}
			if problem := p.Status().Problem; problem != nil {
				t.Errorf("telemetry answers, but the problem is %+v", problem)
			}
			status := p.until(t, "all kills sent", func(s Status) bool { return len(s.Kills) == fakegame.StoryReports && allSent(s) })

			if status.Pilot == nil || *status.Pilot != (Pilot{"Sample_Vex", true}) || status.GameLog.Channel != "LIVE" || status.GameLog.Version != version || !status.GameLog.Automatic {
				t.Errorf("got %+v and %+v", status.Pilot, status.GameLog)
			}
			if status.Update == nil || status.Update.Version != "1.10.0" || status.Update.Forced || status.Update.URL != b.URL+"/app" {
				t.Errorf("the update is %+v", status.Update)
			}
			for i, want := range []api.Role{api.RoleVictim, api.RoleKiller, api.RoleWitness, api.RoleKiller} {
				if got := status.Kills[i]; got.Role != want || got.Status != api.StatusRecorded || got.URL != b.URL+"/kills/1" {
					t.Errorf("kill %d is %+v, want %s", i, got, want)
				}
			}

			p.mu.Lock()
			if len(p.news) != 3 {
				t.Errorf("%d notifications, want 3: the two kills and the loss", len(p.news))
			}
			p.mu.Unlock()

			first := b.recorded()[0]
			wantSource := "log"
			if version == fakegame.Version5 {
				wantSource = "telemetry"
			}
			if first.VehicleClass != "RSI_Mantis" || first.Reason != "SelfDestruct" || first.PilotShipClass != "AEGS_Gladius" ||
				first.Place == nil || first.Place.Source != wantSource || first.Place.Body != "OOC_Stanton_3a_Lyria" || first.Place.Station != "" {
				t.Errorf("got %+v %+v", first, first.Place)
			}
			if version == fakegame.Version5 && (len(first.Place.Hierarchy) != 2 || first.Place.Hierarchy[1].Name != "Lyria") {
				t.Errorf("hierarchy is %+v", first.Place.Hierarchy)
			}
		})
	}
}

func TestKillsWaitForTheConnectionAndSurviveARestart(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	log := install(t, p, "LIVE")
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0")+fakegame.Line(time.Now(), fakegame.Destroyed(victim("01"), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	signal(p.look)
	p.until(t, "one waiting kill", func(s Status) bool { return s.Waiting == 1 && s.Problem.Code == ProblemNotConnected })
	p.Stop()

	// The game starts a new log before the app runs again.
	if err := os.WriteFile(log, []byte(evening(fakegame.Version4, "sc-alpha-4.10.0")), 0o644); err != nil {
		t.Fatal(err)
	}
	p.start(t, b, nil)
	if status := p.until(t, "one waiting kill after the restart", func(s Status) bool { return s.Waiting == 1 }); len(status.Kills) != 0 {
		t.Fatalf("listed before the site has it: %+v", status.Kills)
	}
	p.connect(t, b)
	p.until(t, "sent", func(s Status) bool {
		return s.Waiting == 0 && len(s.Kills) == 1 && s.Kills[0].Status == api.StatusRecorded
	})
	p.Stop()

	// The connection is remembered, and nothing is sent twice.
	p.start(t, b, nil)
	p.until(t, "connected again", func(s Status) bool { return s.Account.State == Connected && s.Account.Name == "Sample" })
	if got := len(b.recorded()); got != 1 {
		t.Fatalf("%d kills on the board", got)
	}
}

func TestAShipBlownUpFromItsOwnControlsIsSentAndShownNowhere(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	log := install(t, p, "LIVE")
	boarded := fakegame.Ship{Class: "AEGS_Reclaimer", ID: "900000000301"}
	now := time.Now()
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0")+
		fakegame.Line(now, fakegame.SeatLeft(boarded))+
		fakegame.Line(now, fakegame.Destroyed(boarded, fakegame.Maru.ID, "SelfDestruct", fakegame.Vex))+
		fakegame.Line(now, fakegame.Destroyed(victim("01"), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	signal(p.look)

	// Both wait for the connection, and only the kill is a kill.
	onlyTheKill := func(s Status) bool { return len(s.Kills) == 1 && s.Kills[0].ShipClass == "RSI_Mantis" }
	status := p.until(t, "the kill", func(s Status) bool { return s.Waiting > 0 && s.Problem != nil && s.Problem.Code == ProblemNotConnected })
	if status.Waiting != 1 {
		t.Fatalf("%d waiting", status.Waiting)
	}
	p.Stop()

	// The game starts a new log before the app runs again: what waits comes from the disk.
	if err := os.WriteFile(log, []byte(evening(fakegame.Version4, "sc-alpha-4.10.0")), 0o644); err != nil {
		t.Fatal(err)
	}
	p.start(t, b, nil)
	p.until(t, "one waits after the restart", func(s Status) bool { return s.Waiting == 1 })

	p.connect(t, b)
	status = p.until(t, "both sent", func(s Status) bool { return len(p.queue.Waiting()) == 0 && onlyTheKill(s) })
	if status.Kills[0].Status != api.StatusRecorded || len(b.recorded()) != 2 {
		t.Fatalf("listed %+v", status.Kills)
	}
	for _, sent := range b.recorded() {
		if sent.AtControls != (sent.VehicleID == boarded.ID) {
			t.Errorf("%s was sent with at_controls %v", sent.VehicleClass, sent.AtControls)
		}
	}

	// The site is done with it, so it is not sent again.
	p.Retry()
	time.Sleep(10 * pollEvery)
	if left := p.queue.Waiting(); len(left) != 0 {
		t.Fatalf("still waiting to be sent: %+v", left)
	}
	p.mu.Lock()
	defer p.mu.Unlock()
	if len(p.news) != 1 || p.news[0].ShipClass != "RSI_Mantis" {
		t.Fatalf("notifications: %+v", p.news)
	}
}

func TestAKillLeftWaitingByAnOlderAppIsSentAsThePilotsOwnDoing(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	log := install(t, p, "LIVE")
	boarded := fakegame.Ship{Class: "AEGS_Reclaimer", ID: "900000000301"}
	now := time.Now()
	blownUp := fakegame.Line(now, fakegame.Destroyed(boarded, fakegame.Maru.ID, "SelfDestruct", fakegame.Vex))

	// What an app that knew nothing of the controls made of this log: a kill, which could not be sent.
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0")+blownUp)
	signal(p.look)
	if p.until(t, "the kill", func(s Status) bool { return s.Waiting > 0 }); p.queue.Waiting()[0].Kill.AtControls {
		t.Fatalf("waiting %+v", p.queue.Waiting())
	}
	p.Stop()

	// The game is not started again before the new app runs: the same log, in which the pilot let go of the controls
	// of that ship 70 seconds before it blew up.
	released := fakegame.Line(now.Add(-70*time.Second), fakegame.SeatLeft(boarded))
	if err := os.WriteFile(log, []byte(evening(fakegame.Version4, "sc-alpha-4.10.0")+released+blownUp), 0o644); err != nil {
		t.Fatal(err)
	}
	p.start(t, b, nil)
	p.until(t, "no kill any more", func(s Status) bool {
		left := p.queue.Waiting()
		return s.Waiting == 0 && len(left) == 1 && left[0].Kill.AtControls
	})

	p.connect(t, b)
	status := p.until(t, "sent", func(Status) bool { return len(b.recorded()) == 1 && len(p.queue.Waiting()) == 0 })
	if sent := b.recorded()[0]; !sent.AtControls || sent.VehicleID != boarded.ID || len(status.Kills) != 0 {
		t.Fatalf("sent %+v, listed %+v", sent, status.Kills)
	}
	p.mu.Lock()
	defer p.mu.Unlock()
	if len(p.news) != 0 {
		t.Fatalf("notifications: %+v", p.news)
	}
}

func TestLinkingCanFailAndBeCancelled(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)

	link, err := p.StartLink(context.Background())
	if err != nil || link.Code != "KRT-4921" || link.ConnectURL != b.URL+"/connect?code=KRT-4921" {
		t.Fatalf("got %+v, %v", link, err)
	}
	status := p.Status()
	if status.Account.State != Linking || *status.Account.Link != link || status.Problem != nil {
		t.Fatalf("got %+v", status.Account)
	}
	if again, err := p.StartLink(context.Background()); err != nil || again != link {
		t.Fatalf("a second click gave %+v, %v", again, err)
	}

	p.CancelLink()
	p.untilProblem(t, ProblemNotConnected)

	b.set(func() { b.expired = true })
	if _, err := p.StartLink(context.Background()); err != nil {
		t.Fatal(err)
	}
	p.untilProblem(t, ProblemLinkExpired)

	b.set(func() { b.expired = false })
	p.connect(t, b)

	b.Close()
	if err := p.Disconnect(context.Background()); err != nil {
		t.Fatalf("disconnecting works without the site: %v", err)
	}
	p.untilProblem(t, ProblemNotConnected)
	if _, err := p.StartLink(context.Background()); err == nil {
		t.Fatal("expected an error: the site is gone")
	}
}

func TestProblemsWithTheSite(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	log := install(t, p, "LIVE")
	write(t, log, evening(fakegame.Version5, "sc-alpha-5.0.0"))
	if err := p.SetGameLogPath(p.root); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(filepath.Dir(log), "user.cfg"), []byte("server.game.telemetry.enabled = 1\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	p.connect(t, b)
	signal(p.look)
	p.untilProblem(t, "")

	refuse := func(status int, body map[string]any) {
		b.set(func() { b.refuse = func(w http.ResponseWriter) bool { reply(w, status, body); return true } })
	}
	accept := func() {
		b.set(func() { b.refuse = nil })
		p.Retry()
		p.until(t, "sent", func(s Status) bool { return s.Waiting == 0 && s.Problem == nil })
	}
	kill := func(n string) {
		write(t, log, fakegame.Line(time.Now(), fakegame.Destroyed(victim(n), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	}

	refuse(409, map[string]any{"error": "name_taken", "message": "Somebody else uses Sample_Vex.", "verify_url": b.URL + "/verify"})
	kill("01")
	if got := p.untilProblem(t, ProblemNameTaken); got.Problem.URL != b.URL+"/verify" || got.Problem.Message == "" || got.Waiting != 1 {
		t.Fatalf("got %+v, %d waiting", got.Problem, got.Waiting)
	}
	accept()

	refuse(500, nil)
	kill("02")
	if got := p.untilProblem(t, ProblemOffline); !got.Problem.Optional {
		t.Fatalf("got %+v", got.Problem)
	}
	accept()

	refuse(426, map[string]any{"error": "update_required", "message": "Please update.", "latest": map[string]any{"version": "2.0.0", "url": b.URL + "/app"}})
	kill("03")
	if got := p.untilProblem(t, ProblemUpdateRequired); got.Problem.URL != b.URL+"/app" || got.Update == nil || !got.Update.Forced {
		t.Fatalf("got %+v and %+v", got.Problem, got.Update)
	}
	// A refused version waits for its update. The next start sends the kill, with those it reads in the log again.
	b.set(func() { b.refuse = nil })
	p.Retry()
	if got := p.Status(); got.Waiting != 1 || got.Problem == nil || got.Problem.Code != ProblemUpdateRequired {
		t.Fatalf("a refused version goes on: %+v with %d waiting", got.Problem, got.Waiting)
	}
	p.Stop()
	p.start(t, b, nil)
	p.until(t, "sent after the start", func(s Status) bool { return len(s.Kills) == 3 && allSent(s) && s.Problem == nil })

	b.set(func() { b.token = "2|another-token" })
	kill("04")
	if got := p.untilProblem(t, ProblemReconnect); got.Waiting != 1 || got.Account.State != Disconnected {
		t.Fatalf("got %+v", got)
	}
	p.connect(t, b)
	p.until(t, "sent after connecting again", allSent)
	if got := len(b.recorded()); got != 4 {
		t.Fatalf("%d kills on the board, want 4", got)
	}
}

func TestABanIsShownUntilItIsOver(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	log := install(t, p, "LIVE")
	write(t, log, evening(fakegame.Version5, "sc-alpha-5.0.0"))
	if err := p.SetGameLogPath(p.root); err != nil {
		t.Fatal(err)
	}
	p.connect(t, b)
	kill := func(n string) {
		write(t, log, fakegame.Line(time.Now(), fakegame.Destroyed(victim(n), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	}
	// What the site answers during a ban: it is done with these kills.
	ignore := func(ban map[string]any) {
		b.set(func() {
			b.refuse = func(w http.ResponseWriter) bool {
				var results []any
				for _, report := range p.queue.Waiting() {
					results = append(results, map[string]any{"key": report.Kill.Key, "status": api.StatusIgnored, "kill_url": nil, "message": "You are banned."})
				}
				reply(w, 200, map[string]any{"results": results, "ban": ban})
				return true
			}
		})
	}
	notBanned := func(s Status) bool {
		return s.Problem == nil || s.Problem.Code != ProblemBanned && s.Problem.Code != ProblemPilotBanned
	}

	// The site says it when it is asked about the account, long before the next kill.
	end := time.Now().Add(time.Hour)
	b.set(func() { b.ban = map[string]any{"until": end, "url": b.URL + "/account"} })
	p.Retry()
	if got := p.untilProblem(t, ProblemBanned).Problem; got.Optional || got.URL != b.URL+"/account" || got.Until == nil || !got.Until.Equal(end) {
		t.Fatalf("got %+v", got)
	}
	// It was taken back.
	b.set(func() { b.ban = nil })
	p.Retry()
	p.until(t, "no ban any more", notBanned)

	// The answer about a kill says it as well, and the kill does not wait for the end of the ban.
	ignore(map[string]any{"until": time.Now().Add(400 * time.Millisecond), "pilot": nil, "url": b.URL + "/account"})
	kill("01")
	if got := p.until(t, "banned with a kill", func(s Status) bool { return !notBanned(s) && len(s.Kills) == 1 && allSent(s) }); got.Kills[0].Status != api.StatusIgnored || got.Kills[0].Message == "" {
		t.Fatalf("got %+v", got.Kills[0])
	}
	p.until(t, "over by itself", notBanned)

	// A ban on the pilot, which another account has.
	ignore(map[string]any{"until": nil, "pilot": "sample_vex", "url": b.URL + "/legal"})
	kill("02")
	if got := p.untilProblem(t, ProblemPilotBanned).Problem; got.Until != nil || got.URL != b.URL+"/legal" {
		t.Fatalf("got %+v", got)
	}
	// What the site says about the account is no news about the pilot. The next kill that counts is.
	p.Retry()
	b.set(func() { b.refuse = nil })
	kill("03")
	p.until(t, "the pilot counts again", func(s Status) bool { return notBanned(s) && len(s.Kills) == 3 && allSent(s) })
	if got := len(b.recorded()); got != 1 {
		t.Fatalf("%d kills on the board, want 1", got)
	}
}

func TestChoosingTheGameByHand(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	live := install(t, p, "LIVE")
	ptu := install(t, p, "PTU")
	write(t, live, evening(fakegame.Version4, "sc-alpha-4.10.0"))
	old := time.Now().Add(-time.Hour)
	if err := os.Chtimes(live, old, old); err != nil {
		t.Fatal(err)
	}
	write(t, ptu, strings.ReplaceAll(evening(fakegame.Version5, "sc-alpha-5.0.0"), "LIVE", "PTU"))
	p.connect(t, b)
	signal(p.look)
	p.until(t, "the newest log", func(s Status) bool { return s.GameLog.Path == ptu && s.GameLog.Channel == "PTU" })

	if err := p.SetGameLogPath(p.data); !errors.Is(err, game.ErrNotTheGame) {
		t.Fatalf("got %v", err)
	}
	// The game's folder, picked by hand: a channel, or its Game.log, stands for every channel, or the next one would
	// be missed.
	if err := p.SetGameLogPath(p.root); err != nil {
		t.Fatal(err)
	}
	p.until(t, "the picked folder", func(s Status) bool { return s.GameLog.Path == ptu && !s.GameLog.Automatic })
	for _, picked := range []string{filepath.Dir(live), live} {
		if err := p.UseAutomaticPath(); err != nil {
			t.Fatal(err)
		}
		p.until(t, "found again", func(s Status) bool { return s.GameLog.Automatic })
		if err := p.SetGameLogPath(picked); err != nil {
			t.Fatal(err)
		}
		p.until(t, "the newest log beside the picked one", func(s Status) bool { return s.GameLog.Path == ptu && !s.GameLog.Automatic })
	}
	now := time.Now().Add(time.Minute)
	if err := os.Chtimes(live, now, now); err != nil {
		t.Fatal(err)
	}
	p.until(t, "the other channel, once it is played", func(s Status) bool { return s.GameLog.Path == live })
	if err := os.Chtimes(live, old, old); err != nil {
		t.Fatal(err)
	}

	if err := os.Rename(p.root, p.root+"-moved"); err != nil {
		t.Fatal(err)
	}
	p.untilProblem(t, ProblemGameNotFound)
	if err := os.Rename(p.root+"-moved", p.root); err != nil {
		t.Fatal(err)
	}
	if err := p.UseAutomaticPath(); err != nil {
		t.Fatal(err)
	}
	p.until(t, "the newest log again", func(s Status) bool { return s.GameLog.Path == ptu && s.GameLog.Automatic })

	if err := errors.Join(p.SetNotifications(false), p.SetStartWithWindows(false), p.SetLanguage("de")); err != nil {
		t.Fatal(err)
	}
	p.Stop()
	p.start(t, b, nil)
	if status := p.Status(); status.Notifications || status.StartWithWindows || status.LanguageChoice != "de" {
		t.Fatal("the choices are not remembered")
	}
}

func TestWhatIsToldOnceStaysTold(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	if p.Status().SetupDone {
		t.Error("a new installation starts with the setup")
	}
	if err := p.FinishSetup(); err != nil {
		t.Fatal(err)
	}
	if !p.TellAboutTray() || p.TellAboutTray() {
		t.Error("the tray has to be explained exactly once")
	}

	p.Stop()
	p.start(t, b, nil)
	if !p.Status().SetupDone || p.TellAboutTray() {
		t.Error("forgotten after a restart")
	}
}

func TestSwitchingTelemetryOn(t *testing.T) {
	b := newBoard(t)
	var running atomic.Bool
	running.Store(true)
	p := startPC(t, b, func(o *Options) { o.GameRunning = running.Load })
	if err := p.EnableTelemetry(); !errors.Is(err, ErrNoGameFolder) {
		t.Fatalf("got %v", err)
	}
	log := install(t, p, "LIVE")
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0"))
	p.connect(t, b)
	signal(p.look)
	if status := p.untilProblem(t, ProblemTelemetryOff); !status.Telemetry.CanSwitchOn || !status.Problem.Optional {
		t.Fatalf("got %+v", status.Telemetry)
	}

	config := filepath.Join(filepath.Dir(log), "user.cfg")
	if _, err := os.Stat(config); !os.IsNotExist(err) {
		t.Fatal("user.cfg was touched before anybody asked")
	}
	if err := p.EnableTelemetry(); err != nil {
		t.Fatal(err)
	}
	if content, _ := os.ReadFile(config); string(content) != "grpc.client.server.enabled = 1\r\n" {
		t.Fatalf("got %q", content)
	}
	p.untilProblem(t, ProblemRestartGame)

	// The app waits for the restart, however long it takes, and a new session of the same game is no restart.
	if err := os.WriteFile(log, []byte(fakegame.Line(time.Now(), fakegame.Mode("SC_Default"))), 0o644); err != nil {
		t.Fatal(err)
	}
	time.Sleep(telemetryStartup + 5*lookEvery)
	if status := p.Status(); status.Problem == nil || status.Problem.Code != ProblemRestartGame || status.Telemetry.Paused {
		t.Fatalf("got %+v, %+v", status.Problem, status.Telemetry)
	}

	// After the restart nothing answers: the app stops asking and records from Game.log alone.
	running.Store(false)
	p.until(t, "the game closed", func(s Status) bool { return !s.GameRunning })
	if err := os.WriteFile(log, []byte(fakegame.Header(time.Now(), "LIVE", fakegame.Version4, "sc-alpha-4.10.0")), 0o644); err != nil {
		t.Fatal(err)
	}
	running.Store(true)
	status := p.untilProblem(t, ProblemTelemetryLost)
	if !status.Problem.Optional || !status.Telemetry.Paused || !status.Telemetry.SwitchedOn || status.Telemetry.State != telemetry.Off {
		t.Fatalf("got %+v", status.Telemetry)
	}
}

// Telemetry that does not answer is not asked for in vain: after a while the app records from Game.log alone, says so
// once, and asks again only when the person wants it to, also after a restart of the app.
func TestTheAppStopsAskingForTelemetryThatDoesNotAnswer(t *testing.T) {
	without := &fakegame.Telemetry{}
	silent, err := without.Start("127.0.0.1:0", false)
	if err != nil {
		t.Fatal(err)
	}
	defer without.Stop()
	with := &fakegame.Telemetry{}
	working, err := with.Start("127.0.0.1:0", true)
	if err != nil {
		t.Fatal(err)
	}
	defer with.Stop()

	b := newBoard(t)
	var lost atomic.Int32
	inGame := func(address string) func(*Options) {
		return func(o *Options) {
			o.TelemetryAddress, o.GameRunning = address, func() bool { return true }
			o.OnTelemetryLost = func() { lost.Add(1) }
		}
	}
	p := startPC(t, b, inGame(silent))
	log := install(t, p, "LIVE")
	config := filepath.Join(filepath.Dir(log), "user.cfg")
	long := time.Now().Add(-time.Hour)
	if err := errors.Join(os.WriteFile(config, []byte("grpc.client.server.enabled = 1\r\n"), 0o644), os.Chtimes(config, long, long)); err != nil {
		t.Fatal(err)
	}
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0"))
	p.connect(t, b)
	signal(p.look)

	status := p.untilProblem(t, ProblemTelemetryLost)
	if !status.Problem.Optional || !status.Telemetry.Paused || status.Telemetry.State != telemetry.Off {
		t.Fatalf("got %+v", status.Telemetry)
	}
	time.Sleep(5 * lookEvery)
	if got := lost.Load(); got != 1 {
		t.Fatalf("said %d times", got)
	}

	// The app starts again, with a game whose telemetry would answer: it is not asked for until the person wants it.
	p.Stop()
	p.start(t, b, inGame(working))
	time.Sleep(5 * lookEvery)
	if status := p.Status(); !status.Telemetry.Paused || status.Telemetry.State != telemetry.Off ||
		status.Problem == nil || status.Problem.Code != ProblemTelemetryLost {
		t.Fatalf("telemetry is asked for again: %+v %+v", status.Telemetry, status.Problem)
	}

	if err := p.RetryTelemetry(); err != nil {
		t.Fatal(err)
	}
	p.until(t, "telemetry again", func(s Status) bool {
		return !s.Telemetry.Paused && s.Telemetry.State == telemetry.Waiting && s.Problem == nil
	})
	// It answers, so the app goes on asking.
	time.Sleep(telemetryStartup + 5*lookEvery)
	if status := p.Status(); status.Telemetry.Paused || status.Problem != nil || lost.Load() != 1 {
		t.Fatalf("got %+v %+v, said %d times", status.Telemetry, status.Problem, lost.Load())
	}
}

// Telemetry that was never switched on does not answer either. That is what the person chose, or was not asked about:
// the app says nothing and does not remember it, so it finds the telemetry once it is switched on in the game.
func TestTelemetryThatIsNotSwitchedOnIsLeftAloneQuietly(t *testing.T) {
	without := &fakegame.Telemetry{}
	address, err := without.Start("127.0.0.1:0", false)
	if err != nil {
		t.Fatal(err)
	}

	b := newBoard(t)
	var running atomic.Bool
	var lost atomic.Int32
	p := startPC(t, b, func(o *Options) {
		o.TelemetryAddress, o.GameRunning = address, running.Load
		o.OnTelemetryLost = func() { lost.Add(1) }
	})
	p.connect(t, b)
	log := install(t, p, "LIVE")
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0"))
	signal(p.look)
	p.until(t, "the version is known", func(s Status) bool { return s.GameLog.Version != "" })

	asksAndStops := func() {
		t.Helper()
		running.Store(true)
		p.until(t, "asked", func(s Status) bool { return s.Telemetry.State == telemetry.NotOffered })
		p.until(t, "left alone", func(s Status) bool { return s.Telemetry.State == telemetry.Off })
		time.Sleep(5 * lookEvery)
		status := p.Status()
		if status.Telemetry.State != telemetry.Off || status.Telemetry.Paused || status.Problem == nil || status.Problem.Code != ProblemTelemetryOff || lost.Load() != 0 {
			t.Fatalf("got %+v, %+v, said %d times", status.Telemetry, status.Problem, lost.Load())
		}
		if saved, err := settings.Load(p.settingsPath()); err != nil || saved.TelemetryPaused {
			t.Fatalf("remembered: %+v, %v", saved, err)
		}
	}
	asksAndStops()

	// Each start of the game gets a try of its own.
	running.Store(false)
	p.until(t, "the game closed", func(s Status) bool { return !s.GameRunning })
	asksAndStops()

	without.Stop()
	with := &fakegame.Telemetry{}
	if _, err := with.Start(address, true); err != nil {
		t.Fatal(err)
	}
	defer with.Stop()
	config := filepath.Join(filepath.Dir(log), "user.cfg")
	long := time.Now().Add(-time.Hour)
	if err := errors.Join(os.WriteFile(config, []byte("grpc.client.server.enabled = 1\r\n"), 0o644), os.Chtimes(config, long, long)); err != nil {
		t.Fatal(err)
	}
	signal(p.look)
	p.until(t, "telemetry", func(s Status) bool { return s.Telemetry.State == telemetry.Waiting && s.Problem == nil })
}

// Version 0.5.0 saved that it had stopped asking also when the telemetry was never switched on.
func TestAPauseFromTelemetryThatIsNotSwitchedOnIsForgotten(t *testing.T) {
	b := newBoard(t)
	p := &pc{root: filepath.Join(t.TempDir(), "StarCitizen"), data: t.TempDir()}
	path := filepath.Join(p.data, "settings.json")
	if err := settings.Save(path, settings.Settings{SetupDone: true, TelemetryAllowed: true, TelemetryPaused: true}); err != nil {
		t.Fatal(err)
	}
	p.start(t, b, nil)
	log := install(t, p, "LIVE")
	signal(p.look)
	p.until(t, "the game is found", func(s Status) bool { return s.GameLog.State == LogWaiting })
	time.Sleep(5 * lookEvery)
	if !p.Status().Telemetry.Paused {
		t.Fatal("forgotten before the app knows the game's version, and so its setting")
	}

	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0"))
	p.until(t, "forgotten", func(s Status) bool { return !s.Telemetry.Paused })
	if saved, err := settings.Load(path); err != nil || saved.TelemetryPaused || !saved.SetupDone {
		t.Fatalf("saved: %+v, %v", saved, err)
	}
}

// A game that refuses the passphrase does answer. The app says that a restart of the game helps, and then it does.
func TestARefusedPassphraseIsNoSilence(t *testing.T) {
	server := &fakegame.Telemetry{Passphrase: "the new one"}
	address, err := server.Start("127.0.0.1:0", true)
	if err != nil {
		t.Fatal(err)
	}
	defer server.Stop()

	b := newBoard(t)
	var running atomic.Bool
	var lost atomic.Int32
	running.Store(true)
	p := startPC(t, b, func(o *Options) {
		o.TelemetryAddress, o.GameRunning = address, running.Load
		o.OnTelemetryLost = func() { lost.Add(1) }
	})
	p.connect(t, b)
	log := install(t, p, "LIVE")
	profile := filepath.Join(filepath.Dir(log), "USER", "Client", "0", "Profiles", "default")
	passphrase := func(value string) {
		t.Helper()
		content := `<Attributes><Attr name="GameTelemetryEnabled" value="1"/><Attr name="GameTelemetryPassphrase" value="` + value + `"/></Attributes>`
		if err := errors.Join(os.MkdirAll(profile, 0o755), os.WriteFile(filepath.Join(profile, "attributes.xml"), []byte(content), 0o644)); err != nil {
			t.Fatal(err)
		}
	}
	passphrase("the old one")
	write(t, log, evening(fakegame.Version5, "sc-alpha-5.0.0"))
	signal(p.look)

	p.untilProblem(t, ProblemTelemetryLocked)
	time.Sleep(telemetryStartup + 5*lookEvery)
	if status := p.Status(); status.Problem == nil || status.Problem.Code != ProblemTelemetryLocked || status.Telemetry.Paused || lost.Load() != 0 {
		t.Fatalf("got %+v, %+v, said %d times", status.Problem, status.Telemetry, lost.Load())
	}

	running.Store(false)
	p.until(t, "the game closed", func(s Status) bool { return !s.GameRunning })
	passphrase("the new one")
	running.Store(true)
	p.until(t, "telemetry after the restart", func(s Status) bool { return s.Telemetry.State == telemetry.Waiting && s.Problem == nil })
}

// The app may be opened while the game loads. Then the logs before this one can be those of another pilot.
func TestTheAppIsOpenedWhileTheGameLoads(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, func(o *Options) { o.GameRunning = func() bool { return true } })
	p.connect(t, b)
	log := install(t, p, "LIVE")
	backUp(t, log, "Game 1.log", eveningOf(fakegame.Maru, 3*time.Hour), time.Now().Add(-2*time.Hour))
	now := time.Now()
	write(t, log, fakegame.Header(now, "LIVE", fakegame.Version4, "sc-alpha-4.10.0")+fakegame.Line(now, fakegame.Mode("SC_Frontend")))
	signal(p.look)

	// Known at once, because the first start of the app offers the telemetry by it.
	status := p.until(t, "the version is known", func(s Status) bool { return s.GameLog.Version != "" && s.Telemetry.CanSwitchOn })
	if status.Pilot != nil || len(status.Kills) != 0 {
		t.Fatalf("got %+v and %+v", status.Pilot, status.Kills)
	}
	write(t, log, fakegame.Line(now, fakegame.Login(fakegame.Vex))+fakegame.Line(now, fakegame.Mode("SC_Default")))
	status = p.until(t, "the pilot is known", func(s Status) bool { return s.Pilot != nil })
	if status.Pilot.Name != "Sample_Vex" || len(status.Kills) != 0 || len(b.recorded()) != 0 {
		t.Fatalf("got %+v, %+v and %+v", status.Pilot, status.Kills, b.recorded())
	}
}

// The first start of the app offers the telemetry while the game still loads. It answers only from the game's next start,
// so the app asks for that restart, however long the game takes to load, and does not give the telemetry up.
func TestTelemetryIsSwitchedOnWhileTheGameLoads(t *testing.T) {
	// Nothing listens there until the game is started again.
	server := &fakegame.Telemetry{}
	address, err := server.Start("127.0.0.1:0", true)
	if err != nil {
		t.Fatal(err)
	}
	server.Stop()
	b := newBoard(t)
	var running atomic.Bool
	running.Store(true)
	p := startPC(t, b, func(o *Options) { o.TelemetryAddress, o.GameRunning = address, running.Load })
	p.connect(t, b)
	log := install(t, p, "LIVE")
	loading := func() string {
		now := time.Now()

		return fakegame.Header(now, "LIVE", fakegame.Version4, "sc-alpha-4.10.0") + fakegame.Line(now, fakegame.Mode("SC_Frontend"))
	}
	write(t, log, loading())
	signal(p.look)
	p.until(t, "the telemetry is offered", func(s Status) bool { return s.Telemetry.CanSwitchOn })
	if err := p.EnableTelemetry(); err != nil {
		t.Fatal(err)
	}
	asksForRestart := func() {
		t.Helper()
		p.untilProblem(t, ProblemRestartGame)
		time.Sleep(telemetryStartup + 5*lookEvery)
		if status := p.Status(); status.Problem == nil || status.Problem.Code != ProblemRestartGame || status.Telemetry.Paused {
			t.Fatalf("got %+v, %+v", status.Problem, status.Telemetry)
		}
	}
	asksForRestart()
	write(t, log, fakegame.Line(time.Now(), fakegame.Login(fakegame.Vex))+fakegame.Line(time.Now(), fakegame.Mode("SC_Default")))
	p.until(t, "the pilot is known", func(s Status) bool { return s.Pilot != nil })
	asksForRestart()

	running.Store(false)
	p.until(t, "the game closed", func(s Status) bool { return !s.GameRunning })
	if _, err := server.Start(address, true); err != nil {
		t.Fatal(err)
	}
	defer server.Stop()
	if err := os.WriteFile(log, []byte(loading()), 0o644); err != nil {
		t.Fatal(err)
	}
	running.Store(true)
	p.until(t, "the telemetry answers", func(s Status) bool {
		return s.Telemetry.State == telemetry.Waiting && !s.Telemetry.Paused && s.Problem == nil
	})
}

// A person leaves for the menu, closes the game and updates the app. The last log is that of the menu, and it may name
// the program again. Nothing is starting then, so the evening's kills are read at once.
func TestTheAppIsUpdatedRightAfterTheGame(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, func(o *Options) { o.GameRunning = func() bool { return false } })
	p.connect(t, b)
	log := install(t, p, "LIVE")
	now := time.Now()
	backUp(t, log, "Game 1.log", eveningOf(fakegame.Vex, time.Hour), now.Add(-time.Minute))
	write(t, log, fakegame.Header(now, "LIVE", fakegame.Version4, "sc-alpha-4.10.0")+fakegame.Line(now, fakegame.Mode("SC_Frontend")))
	signal(p.look)
	status := p.until(t, "the kill is sent", func(s Status) bool { return len(s.Kills) == 1 && allSent(s) })
	if status.Pilot == nil || status.Pilot.Name != "Sample_Vex" {
		t.Fatalf("got %+v", status.Pilot)
	}
}

// eveningOf is the finished log of a pilot who started the game some time ago and destroyed one ship.
func eveningOf(pilot fakegame.Pilot, ago time.Duration) string {
	began := time.Now().Add(-ago)

	return fakegame.Header(began, "LIVE", fakegame.Version4, "sc-alpha-4.10.0") + fakegame.Line(began, fakegame.Login(pilot)) +
		fakegame.Line(began, fakegame.Mode("SC_Default")) + fakegame.Line(began.Add(time.Minute), fakegame.Destroyed(fakegame.OrrinCutty, fakegame.Orrin.ID, "Combat", pilot))
}

func TestAFolderOfTheGameTheAppMayNotWriteInto(t *testing.T) {
	if runtime.GOOS == "windows" || os.Geteuid() == 0 {
		t.Skip("there the mode of a folder does not keep anybody from writing into it")
	}
	b := newBoard(t)
	p := startPC(t, b, nil)
	log := install(t, p, "LIVE")
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0"))
	signal(p.look)
	p.until(t, "the version is known", func(s Status) bool { return s.GameLog.Version != "" })

	folder := filepath.Dir(log)
	if err := os.Chmod(folder, 0o500); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.Chmod(folder, 0o700) })
	if err := p.EnableTelemetry(); !errors.Is(err, ErrFolderNotWritable) {
		t.Fatalf("got %v", err)
	}

	// The app's own folder is another matter.
	if err := os.Chmod(p.data, 0o500); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.Chmod(p.data, 0o700) })
	if err := p.SetNotifications(false); err == nil || errors.Is(err, ErrFolderNotWritable) {
		t.Fatalf("got %v", err)
	}
}

// The game starts a new log for each session, in Arena Commander and in the universe. The new one goes on with the
// pilot, the channel and the version of the old one, which it does not name again.
func TestEverySessionHasItsOwnLog(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	p.connect(t, b)
	log := install(t, p, "LIVE")
	explode := func(n string) string {
		return fakegame.Line(time.Now(), fakegame.Destroyed(victim(n), fakegame.Maru.ID, "Combat", fakegame.Vex))
	}
	mode := func(rules string) string { return fakegame.Line(time.Now(), fakegame.Mode(rules)) }
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0")+explode("1"))
	signal(p.look)
	p.until(t, "the first kill", func(Status) bool { return len(b.recorded()) == 1 })

	// The game moves the finished log away, as it does, and starts Arena Commander, then the universe again.
	backups := filepath.Join(filepath.Dir(log), "logbackups")
	if err := os.MkdirAll(backups, 0o755); err != nil {
		t.Fatal(err)
	}
	write(t, log, explode("2"))
	if err := os.Rename(log, filepath.Join(backups, "Game Build(10000001) 01 Jan 26 (00 00 00).log")); err != nil {
		t.Fatal(err)
	}
	write(t, log, mode("EA_FreeFlight")+explode("3")+mode("SC_Frontend"))
	time.Sleep(5 * pollEvery)
	if err := os.WriteFile(log, []byte(mode("SC_Default")+explode("4")), 0o644); err != nil {
		t.Fatal(err)
	}

	status := p.until(t, "the kills of every session", func(s Status) bool { return len(s.Kills) == 3 && allSent(s) })
	if status.Problem != nil && !status.Problem.Optional || status.Pilot == nil || status.Pilot.Name != fakegame.Vex.Name || status.GameLog.Channel != "LIVE" {
		t.Fatalf("got %+v, %+v, %+v", status.Problem, status.Pilot, status.GameLog)
	}
	for _, kill := range status.Kills {
		if kill.Role != api.RoleKiller || kill.Environment != "LIVE" {
			t.Errorf("got %+v", kill)
		}
	}
	for _, kill := range b.recorded() {
		if kill.VehicleID == victim("3").ID {
			t.Error("a kill in Arena Commander was sent")
		}
	}
}

// The app may be started, or updated, when the game is several sessions into its run. Only the logs since the game's
// start say who is playing and on which channel, and they have the kills of the earlier sessions.
func TestAnAppStartedInALaterSessionReadsTheLogsSinceTheGamesStart(t *testing.T) {
	now := time.Now()
	ago := func(minutes int) time.Time { return now.Add(-time.Duration(minutes) * time.Minute) }
	header := func(at time.Time) string { return fakegame.Header(at, "LIVE", fakegame.Version4, "sc-alpha-4.10.0") }
	line := func(at time.Time, texts ...string) string {
		var log strings.Builder
		for _, text := range texts {
			log.WriteString(fakegame.Line(at, text))
		}
		return log.String()
	}
	universe := fakegame.Mode("SC_Default")
	kill := func(n string) string { return fakegame.Destroyed(victim(n), fakegame.Orrin.ID, "Combat", fakegame.Vex) }

	for name, test := range map[string]struct{ first, second, current string }{
		"named once": {
			header(ago(90)) + line(ago(90), fakegame.Login(fakegame.Vex), universe, kill("01")), line(ago(40), fakegame.Mode("EA_FreeFlight"), kill("02")), line(now, universe, kill("03")),
		},
		"the header in every log": {
			header(ago(90)) + line(ago(90), fakegame.Login(fakegame.Vex), universe, kill("01")), header(ago(40)) + line(ago(40), fakegame.Mode("EA_FreeFlight"), kill("02")), header(now) + line(now, universe, kill("03")),
		},
		"the pilot in the second log": {
			header(ago(90)), line(ago(40), fakegame.Login(fakegame.Vex), universe, kill("01"), fakegame.Mode("EA_FreeFlight"), kill("02")), line(now, universe, kill("03")),
		},
	} {
		t.Run(name, func(t *testing.T) {
			b := newBoard(t)
			p := startPC(t, b, nil)
			p.connect(t, b)
			log := install(t, p, "LIVE")
			// Somebody else played on this PC before, and that is not this account's.
			backUp(t, log, "Game 9.log", header(ago(200))+line(ago(200), fakegame.Login(fakegame.Maru), universe, fakegame.Destroyed(victim("09"), fakegame.Orrin.ID, "Combat", fakegame.Maru)), ago(100))
			backUp(t, log, "Game 1.log", test.first, ago(41))
			backUp(t, log, "Game 2.log", test.second, ago(1))
			write(t, log, test.current)
			signal(p.look)

			both := func(s Status) bool { return len(s.Kills) == 2 && allSent(s) }
			status := p.until(t, "the kills of both sessions", both)
			if status.Pilot == nil || status.Pilot.Name != fakegame.Vex.Name || status.GameLog.Channel != "LIVE" || status.GameLog.Version != fakegame.Version4 ||
				status.Problem != nil && !status.Problem.Optional {
				t.Fatalf("got %+v, %+v, %+v", status.Pilot, status.GameLog, status.Problem)
			}
			for i, sent := range b.recorded() {
				if want := []string{victim("01").ID, victim("03").ID}[i]; sent.VehicleID != want {
					t.Errorf("kill %d is %s, want %s", i, sent.VehicleID, want)
				}
			}

			// The app starts once more and reads all of it again: nothing is on the board, in the window or announced
			// twice, and the kill from long before the start is not announced at all.
			p.Stop()
			p.start(t, b, nil)
			p.until(t, "the same kills", both)
			time.Sleep(5 * pollEvery)
			if status := p.Status(); !both(status) || status.Kills[0].Status != api.StatusDuplicate || len(b.recorded()) != 2 {
				t.Fatalf("listed %+v, %d on the board", status.Kills, len(b.recorded()))
			}
			p.mu.Lock()
			defer p.mu.Unlock()
			if len(p.news) != 1 || p.news[0].ShipClass != victim("03").Class || time.Since(p.news[0].At) > newsAge {
				t.Fatalf("notifications: %+v", p.news)
			}
		})
	}
}

// What the telemetry needs depends on when the game started, not on when its present session did.
func TestAnAppStartedInALaterSessionKnowsWhenTheGameStarted(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, func(o *Options) { o.GameRunning = func() bool { return true } })
	p.connect(t, b)
	log := install(t, p, "LIVE")
	now := time.Now()
	hourAgo, between := now.Add(-time.Hour), now.Add(-30*time.Minute)
	header := func(at time.Time) string { return fakegame.Header(at, "LIVE", fakegame.Version4, "sc-alpha-4.10.0") }
	backUp(t, log, "Game 1.log", header(hourAgo)+fakegame.Line(hourAgo, fakegame.Login(fakegame.Vex)), now.Add(-time.Minute))

	// Switched on after the game started: it answers only once the game is started again.
	config := filepath.Join(filepath.Dir(log), "user.cfg")
	if err := errors.Join(os.WriteFile(config, []byte("grpc.client.server.enabled = 1\r\n"), 0o644), os.Chtimes(config, between, between)); err != nil {
		t.Fatal(err)
	}
	// In the menu the log looks like that of a game that has just started. The app does not give the telemetry up before
	// it knows better.
	write(t, log, header(now)+fakegame.Line(now, fakegame.Mode("SC_Frontend")))
	signal(p.look)
	p.until(t, "the version is known", func(s Status) bool { return s.GameLog.Version != "" })
	time.Sleep(telemetryStartup + 5*lookEvery)
	if status := p.Status(); status.Telemetry.Paused || status.Pilot != nil {
		t.Fatalf("got %+v, %+v", status.Telemetry, status.Pilot)
	}

	write(t, log, fakegame.Line(now, fakegame.Mode("SC_Default")))
	p.untilProblem(t, ProblemRestartGame)
	time.Sleep(telemetryStartup + 5*lookEvery)
	if status := p.Status(); status.Problem == nil || status.Problem.Code != ProblemRestartGame || status.Telemetry.Paused {
		t.Fatalf("got %+v, %+v", status.Problem, status.Telemetry)
	}
}

// A log in which no line looks like the game's would give no kills, and nobody would know why.
func TestALogInAnUnknownForm(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	p.connect(t, b)
	log := install(t, p, "LIVE")
	write(t, log, strings.Repeat("2026-01-02 03:04:05 something else\r\n", unknownAfter-1))
	signal(p.look)
	p.until(t, "read", func(s Status) bool { return s.GameLog.State == LogReading })
	if status := p.Status(); status.Problem != nil {
		t.Fatalf("too early: %+v", status.Problem)
	}
	write(t, log, "2026-01-02 03:04:05 something else\r\n")
	if status := p.untilProblem(t, ProblemLogUnknown); status.Problem.Optional {
		t.Fatal("this is no detail")
	}

	// A later line in the game's form shows that the app knows the log after all.
	write(t, log, fakegame.Line(time.Now(), fakegame.Mode("SC_Default")))
	p.untilProblem(t, "")
}

func TestGameLogOnly(t *testing.T) {
	tests := map[string]func(t *testing.T, b *board, p *pc, on bool){
		"chosen by the person": func(t *testing.T, _ *board, p *pc, on bool) {
			if err := p.SetLogOnly(on); err != nil {
				t.Fatal(err)
			}
		},
		"decided by the site": func(_ *testing.T, b *board, p *pc, on bool) {
			b.set(func() { b.logOnly = on })
			signal(p.refreshSession)
		},
	}
	for name, choose := range tests {
		t.Run(name, func(t *testing.T) {
			server := &fakegame.Telemetry{}
			server.Show(fakegame.Frame50(fakegame.Vex, fakegame.Ship{Class: "AEGS_Gladius", ID: "900000000001"}, "SC_Default", "UEE", "Stanton", "Lyria"))
			address, err := server.Start("127.0.0.1:0", true)
			if err != nil {
				t.Fatal(err)
			}
			defer server.Stop()
			b := newBoard(t)
			p := startPC(t, b, func(o *Options) {
				o.TelemetryAddress, o.GameRunning = address, func() bool { return true }
			})
			log := install(t, p, "LIVE")
			write(t, log, evening(fakegame.Version5, "sc-alpha-5.0.0"))
			p.connect(t, b)
			signal(p.look)
			p.until(t, "telemetry", func(s Status) bool { return s.Telemetry.State == telemetry.Live && s.GameLog.Channel == "LIVE" })

			choose(t, b, p, true)
			status := p.until(t, "log only", func(s Status) bool { return s.Telemetry.LogOnly && s.Telemetry.State == telemetry.Off })
			if status.Problem != nil || status.Telemetry.CanSwitchOn {
				t.Fatalf("asks for telemetry: %+v %+v", status.Problem, status.Telemetry)
			}
			explode := func(n string) string {
				return fakegame.Line(time.Now(), fakegame.Destroyed(victim(n), fakegame.Maru.ID, "Combat", fakegame.Vex))
			}
			mode := func(rules string) string { return fakegame.Line(time.Now(), fakegame.Mode(rules)) }
			write(t, log, explode("1")+mode("EA_SquadronBattle")+explode("2")+mode("SC_Frontend")+mode("SC_Default")+explode("3"))
			p.until(t, "the kills", func(Status) bool { return len(b.recorded()) == 2 })
			for _, kill := range b.recorded() {
				if kill.VehicleID == victim("2").ID {
					t.Error("a kill in Arena Commander was sent")
				}
				if place := kill.Place; kill.VehicleID == victim("1").ID && place == nil || place != nil && (place.Source != "log" || len(place.Hierarchy) > 0) {
					t.Errorf("the place is not from the log: %+v", place)
				}
			}

			choose(t, b, p, false)
			p.until(t, "telemetry again", func(s Status) bool { return !s.Telemetry.LogOnly && s.Telemetry.State == telemetry.Live })
		})
	}
}

func TestTheSitesChoiceAboutTelemetryOutlivesARestart(t *testing.T) {
	server := &fakegame.Telemetry{}
	address, err := server.Start("127.0.0.1:0", true)
	if err != nil {
		t.Fatal(err)
	}
	defer server.Stop()
	b := newBoard(t)
	b.set(func() { b.logOnly = true })
	withGame := func(o *Options) { o.TelemetryAddress, o.GameRunning = address, func() bool { return true } }
	p := startPC(t, b, withGame)
	log := install(t, p, "LIVE")
	write(t, log, evening(fakegame.Version5, "sc-alpha-5.0.0"))
	if err := os.WriteFile(filepath.Join(filepath.Dir(log), "user.cfg"), []byte("server.game.telemetry.enabled = 1\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	p.connect(t, b)
	signal(p.look)
	status := p.until(t, "log only", func(s Status) bool { return s.Telemetry.LogOnlyForAll && s.GameLog.Channel == "LIVE" })
	if status.Telemetry.SwitchedOn {
		t.Error("the game's settings were read")
	}
	if err := p.Disconnect(context.Background()); err != nil {
		t.Fatal(err)
	}
	p.Stop()

	b.Close()
	p.start(t, b, withGame)
	time.Sleep(5 * lookEvery)
	if status := p.Status(); !status.Telemetry.LogOnly || status.Telemetry.State != telemetry.Off {
		t.Fatalf("telemetry is read again: %+v", status.Telemetry)
	}
}

func TestAKillIsListedWithTheAnswerOfTheSite(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	p.connect(t, b)
	log := install(t, p, "LIVE")
	b.set(func() { b.refuse = func(w http.ResponseWriter) bool { reply(w, 503, nil); return true } })
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0")+fakegame.Line(time.Now(), fakegame.Destroyed(victim("01"), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	signal(p.look)

	if status := p.untilProblem(t, ProblemOffline); status.Waiting != 1 || len(status.Kills) != 0 {
		t.Fatalf("%d waiting, listed %+v", status.Waiting, status.Kills)
	}

	b.set(func() { b.refuse = nil })
	p.Retry()
	status := p.until(t, "listed", func(s Status) bool { return len(s.Kills) == 1 })
	if status.Waiting != 0 || status.Kills[0].Status != api.StatusRecorded || status.Kills[0].URL == "" {
		t.Fatalf("%d waiting, listed %+v", status.Waiting, status.Kills)
	}
}

func TestAHeldKillIsNowhereUntilTheSiteShowsIt(t *testing.T) {
	for role, explosion := range map[string]string{
		"killer": fakegame.Destroyed(victim("01"), fakegame.Maru.ID, "Combat", fakegame.Vex),
		"victim": fakegame.Destroyed(victim("01"), fakegame.Vex.ID, "Combat", fakegame.Maru),
	} {
		t.Run(role, func(t *testing.T) {
			b := newBoard(t)
			b.set(func() { b.held, b.logOnly = true, true })
			p := startPC(t, b, nil)
			p.connect(t, b)
			log := install(t, p, "LIVE")
			write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0")+fakegame.Line(time.Now(), explosion))
			signal(p.look)
			asked := func(times int) func(Status) bool {
				return func(Status) bool { return b.count("POST /api/app/v1/kills") >= times }
			}
			nothing := func(when string) {
				t.Helper()
				time.Sleep(5 * pollEvery)
				if status := p.Status(); len(status.Kills) != 0 || status.Waiting != 0 || status.Problem != nil {
					t.Fatalf("%s: %d waiting, listed %+v, problem %+v", when, status.Waiting, status.Kills, status.Problem)
				}
			}
			p.until(t, "the site has it", asked(1))
			nothing("held")
			p.Retry()
			p.until(t, "asked again", asked(2))
			nothing("still held")

			// It stays that way after a restart, and is no kill that waits while the site is away.
			p.Stop()
			p.start(t, b, nil)
			p.until(t, "asked after the restart", asked(3))
			nothing("after the restart")
			b.set(func() { b.refuse = func(w http.ResponseWriter) bool { reply(w, 503, nil); return true } })
			p.Retry()
			p.until(t, "asked in vain", asked(4))
			nothing("while the site is away")

			b.set(func() { b.refuse, b.held = nil, false })
			p.Retry()
			status := p.until(t, "listed", func(s Status) bool { return len(s.Kills) == 1 })
			if got := status.Kills[0]; got.Status != api.StatusDuplicate || got.URL != b.URL+"/kills/1" || string(got.Role) != role {
				t.Fatalf("listed %+v", got)
			}
			if left := p.queue.Waiting(); len(left) != 0 {
				t.Fatalf("still waiting: %+v", left)
			}
			p.mu.Lock()
			defer p.mu.Unlock()
			if len(p.news) != 0 {
				t.Fatalf("notifications: %+v", p.news)
			}
		})
	}
}

func TestAnAnswerDoesNotListWhatTurnedOutToBeThePilotsOwnDoing(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	report := api.Report{Pilot: api.Pilot{Name: "Sample_Vex", GameID: fakegame.Vex.ID}, Kill: api.Kill{Key: "a", DestroyedAt: time.Now().Format(time.RFC3339), Killer: api.Pilot{Name: "Sample_Vex", GameID: fakegame.Vex.ID}}}
	ownDoing := report
	ownDoing.Kill.AtControls = true

	// The report is on its way as a kill when the log says more about the ship.
	p.Engine.mu.Lock()
	p.noteControls([]api.Report{ownDoing})
	p.Engine.mu.Unlock()
	p.answered([]api.Report{report}, []api.Result{{Key: "a", Status: api.StatusRecorded}}, nil)

	if status := p.Status(); len(status.Kills) != 0 {
		t.Fatalf("listed %+v", status.Kills)
	}
}

func TestAKillTheSiteRefusesWaitsWhileOthersAreSent(t *testing.T) {
	p := startPC(t, newBoard(t), nil)
	report := func(key string) api.Report {
		return api.Report{Kill: api.Kill{Key: key, DestroyedAt: time.Now().Format(time.RFC3339)}}
	}
	if err := p.queue.Add(report("refused")); err != nil {
		t.Fatal(err)
	}
	if got := p.Status().Waiting; got != 0 {
		t.Fatalf("%d wait before the first try", got)
	}
	p.answered([]api.Report{report("refused")}, nil, &api.RefusedError{})
	p.answered([]api.Report{report("taken")}, []api.Result{{Key: "taken", Status: api.StatusRecorded}}, nil)

	if status := p.Status(); status.Waiting != 1 || len(status.Kills) != 1 || status.Kills[0].Key != "taken" {
		t.Fatalf("%d waiting, listed %+v", status.Waiting, status.Kills)
	}
}

func TestKillsTooOldForTheSiteDoNotWait(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	long := time.Now().Add(-20 * 24 * time.Hour)
	write(t, install(t, p, "LIVE"), fakegame.Header(long, "LIVE", fakegame.Version4, "sc-alpha-4.10.0")+
		fakegame.Line(long, fakegame.Login(fakegame.Vex))+fakegame.Line(long, fakegame.Mode("SC_Default"))+
		fakegame.Line(long, fakegame.Destroyed(victim("1"), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	signal(p.look)

	status := p.until(t, "the old kill", func(s Status) bool { return len(s.Kills) == 1 })
	if status.Kills[0].Status != api.StatusIgnored || status.Kills[0].Message == "" || status.Waiting != 0 {
		t.Fatalf("got %+v, %d waiting", status.Kills[0], status.Waiting)
	}
}

func TestALogNobodyUnderstands(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	write(t, install(t, p, "LIVE"), fakegame.Header(time.Now(), "LIVE", fakegame.Version4, "sc-alpha-4.10.0")+fakegame.Line(time.Now(), fakegame.Mode("SC_Default"))+fakegame.Line(time.Now(), fakegame.Destroyed(victim("01"), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	p.connect(t, b)
	signal(p.look)
	p.untilProblem(t, ProblemLogNotUnderstood)
	if got := len(b.recorded()); got != 0 {
		t.Fatalf("%d kills on the board", got)
	}
}

func TestOldKillsDoNotPopUp(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	p.connect(t, b)
	log := install(t, p, "LIVE")
	long := time.Now().Add(-time.Hour)
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0")+fakegame.Line(long, fakegame.Destroyed(victim("01"), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	signal(p.look)
	p.until(t, "sent", func(s Status) bool { return len(s.Kills) == 1 && allSent(s) })
	p.mu.Lock()
	defer p.mu.Unlock()
	if len(p.news) != 0 {
		t.Fatalf("got %+v", p.news)
	}
}

func TestTheStatusIsPublishedOncePerChange(t *testing.T) {
	b := newBoard(t)
	var mu sync.Mutex
	var seen []Status
	p := startPC(t, b, func(o *Options) {
		o.OnStatus = func(s Status) { mu.Lock(); defer mu.Unlock(); seen = append(seen, s) }
	})
	p.connect(t, b)
	for range 20 {
		p.change()
		time.Sleep(time.Millisecond)
	}
	time.Sleep(100 * time.Millisecond)

	mu.Lock()
	defer mu.Unlock()
	if len(seen) < 2 || seen[0].Account.State != Disconnected || seen[len(seen)-1].Account.State != Connected {
		t.Fatalf("got %d statuses", len(seen))
	}
	for i := 1; i < len(seen); i++ {
		a, _ := json.Marshal(seen[i-1])
		b, _ := json.Marshal(seen[i])
		if string(a) == string(b) {
			t.Fatalf("published twice: %s", a)
		}
	}
	if content, _ := json.Marshal(seen[0]); !strings.Contains(string(content), `"kills":[]`) {
		t.Fatalf("the window wants an empty list, got %s", content)
	}
}
