package engine

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net/http"
	"net/http/httptest"
	"os"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/update"
)

const installerPath = "/releases/download/windows-v1.10.0/SC-Killboard-Setup-1.10.0.exe"

// releases plays GitHub: it serves the installer of 1.10.0 with the content served, and the board names the SHA-256
// of announced. It returns the downloader that trusts it, and a function that takes it off the network.
func releases(t *testing.T, b *board, served, announced string) (update.Downloader, func()) {
	t.Helper()
	server := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != installerPath {
			http.NotFound(w, r)
			return
		}
		_, _ = io.WriteString(w, served)
	}))
	t.Cleanup(server.Close)
	sum := sha256.Sum256([]byte(announced))
	b.set(func() { b.newest["url"], b.newest["sha256"] = server.URL+installerPath, hex.EncodeToString(sum[:]) })

	return update.Downloader{Origin: server.URL + "/releases/download/windows-v", Client: server.Client()}, server.Close
}

func (b *board) count(request string) int {
	b.mu.Lock()
	defer b.mu.Unlock()

	return len(slices.DeleteFunc(slices.Clone(b.requests), func(r string) bool { return r != request }))
}

func received[T any](t *testing.T, from <-chan T, what string) T {
	t.Helper()
	select {
	case value := <-from:
		return value
	case <-time.After(10 * time.Second):
		t.Fatalf("never happened: %s", what)
		panic("unreachable")
	}
}

func TestAnUpdateIsDownloadedCheckedAndInstalledWhenThePersonAsks(t *testing.T) {
	b := newBoard(t)
	started, ended := make(chan string, 1), make(chan error, 1)
	p := startPC(t, b, func(o *Options) {
		o.Updates, _ = releases(t, b, "the installer of 1.10.0", "the installer of 1.10.0")
		o.StartInstaller = func(path string) (<-chan error, error) {
			started <- path
			return ended, nil
		}
	})

	status := p.until(t, "an update is offered", func(s Status) bool { return s.Update != nil && s.Update.Automatic })
	if got := *status.Update; got.Version != "1.10.0" || got.Forced || got.State != UpdateReady || got.URL != b.URL+"/app" {
		t.Fatalf("the update is %+v", got)
	}
	if entries, _ := os.ReadDir(p.options.Updates.Folder); len(entries) != 0 {
		t.Fatalf("downloaded before the person asked: %v", entries)
	}

	if err := p.Update(); err != nil {
		t.Fatal(err)
	}
	path := received(t, started, "the installer starts")
	if content, err := os.ReadFile(path); err != nil || string(content) != "the installer of 1.10.0" {
		t.Fatalf("the installer is %q, %v", content, err)
	}
	p.until(t, "installing", func(s Status) bool {
		return s.Update.State == UpdateInstalling && s.Update.Progress == 100
	})

	// A good installer closes the app. This one ends without doing so.
	ended <- errors.New("exit status 2")
	if got := p.until(t, "failed", func(s Status) bool { return s.Update.State == UpdateFailed }); got.Update.Failure != UpdateFailedInstall {
		t.Fatalf("the failure is %q", got.Update.Failure)
	}

	if err := p.Update(); err != nil {
		t.Fatal(err)
	}
	received(t, started, "the installer starts again")
}

func TestADownloadThatFailsIsNeverInstalled(t *testing.T) {
	for name, test := range map[string]struct {
		served  string
		offline bool
		want    string
	}{
		"damaged": {served: "something else arrived", want: UpdateFailedDamaged},
		"offline": {served: "the installer of 1.10.0", offline: true, want: UpdateFailedOffline},
	} {
		t.Run(name, func(t *testing.T) {
			b := newBoard(t)
			p := startPC(t, b, func(o *Options) {
				var stop func()
				o.Updates, stop = releases(t, b, test.served, "the installer of 1.10.0")
				if test.offline {
					stop()
				}
				o.StartInstaller = func(string) (<-chan error, error) {
					t.Error("a failed download was installed")
					return nil, errors.New("not allowed")
				}
			})
			p.until(t, "an update is offered", func(s Status) bool { return s.Update != nil && s.Update.Automatic })

			if err := p.Update(); err != nil {
				t.Fatal(err)
			}
			got := p.until(t, "failed", func(s Status) bool { return s.Update.State == UpdateFailed })
			if got.Update.Failure != test.want {
				t.Fatalf("the failure is %q, want %q", got.Update.Failure, test.want)
			}
			if entries, _ := os.ReadDir(p.options.Updates.Folder); len(entries) != 0 {
				t.Fatalf("left behind: %v", entries)
			}
		})
	}
}

func TestAForcedUpdateStopsTheOldVersionAndTheNewOneSendsTheKills(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	log := install(t, p, "LIVE")
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0"))
	signal(p.look)
	p.connect(t, b)
	p.until(t, "the pilot is known", func(s Status) bool { return s.Pilot != nil })

	// The site is down when a kill happens. Then the owner forces an update.
	b.set(func() { b.refuse = func(w http.ResponseWriter) bool { reply(w, 503, nil); return true } })
	write(t, log, fakegame.Line(time.Now(), fakegame.Destroyed(victim("01"), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	if got := p.untilProblem(t, ProblemOffline); got.Waiting != 1 {
		t.Fatalf("%d kills wait", got.Waiting)
	}
	b.set(func() { b.refuse, b.newest["minimum_version"] = nil, "1.10.0" })
	signal(p.checkUpdate)

	status := p.untilProblem(t, ProblemUpdateRequired)
	if got := status.Update; got == nil || !got.Forced || got.Version != "1.10.0" || got.URL != b.URL+"/app" {
		t.Fatalf("the update is %+v", got)
	}

	// The old version sends nothing, not even when asked to, and finds no more kills.
	time.Sleep(5 * pollEvery)
	write(t, log, fakegame.Line(time.Now(), fakegame.Destroyed(victim("02"), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	p.Retry()
	time.Sleep(10 * pollEvery)
	if got := p.Status(); got.Waiting != 1 || len(got.Kills) != 0 || got.Update == nil || !got.Update.Forced {
		t.Fatalf("%d waiting, %d listed, update %+v", got.Waiting, len(got.Kills), got.Update)
	}
	if got := b.count("POST /api/app/v1/kills"); got != 1 {
		t.Fatalf("%d requests with kills, want the one before the update was forced", got)
	}

	// The person plays on. The next session has its own log, which does not name the pilot again, and one more kill.
	// Then they leave for the menu, which gets the last log.
	for i, session := range []string{
		fakegame.Line(time.Now(), fakegame.Mode("SC_Default")) + fakegame.Line(time.Now(), fakegame.Destroyed(victim("03"), fakegame.Maru.ID, "Combat", fakegame.Vex)),
		fakegame.Line(time.Now(), fakegame.Mode("SC_Frontend")),
	} {
		finished, err := os.ReadFile(log)
		if err != nil {
			t.Fatal(err)
		}
		backUp(t, log, fmt.Sprintf("Game %d.log", 2-i), string(finished), time.Now().Add(time.Duration(i-2)*time.Second))
		if err := os.WriteFile(log, []byte(session), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	time.Sleep(5 * pollEvery)
	if got := p.Status(); got.Waiting != 1 || len(got.Kills) != 0 {
		t.Fatalf("a stopped version found something: %d waiting, listed %+v", got.Waiting, got.Kills)
	}

	// The new version sends the kill that waited, and finds the others in the logs since the game's start.
	p.Stop()
	p.start(t, b, func(o *Options) { o.Version = "1.10.0" })
	status = p.until(t, "all kills sent", func(s Status) bool { return allSent(s) && len(s.Kills) == 3 && s.Update == nil })
	if got := len(b.recorded()); got != 3 || status.Pilot == nil || status.Problem != nil && !status.Problem.Optional {
		t.Fatalf("%d kills on the board, want 3; pilot %+v, problem %+v", got, status.Pilot, status.Problem)
	}
}

// What went wrong with one version says nothing about the next.
func TestAFailedUpdateIsForgottenWhenThereIsANewerOne(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, func(o *Options) {
		o.Updates, _ = releases(t, b, "the installer of 1.10.0", "the installer of 1.10.0")
		o.StartInstaller = func(string) (<-chan error, error) { return nil, errors.New("blocked") }
	})
	p.until(t, "an update is offered", func(s Status) bool { return s.Update != nil && s.Update.Automatic })
	if err := p.Update(); err != nil {
		t.Fatal(err)
	}
	p.until(t, "failed", func(s Status) bool { return s.Update.State == UpdateFailed })

	// The app asks the site again right after a failure, and the answer is still the same version.
	time.Sleep(10 * pollEvery)
	if got := p.Status().Update; got.State != UpdateFailed || got.Failure != UpdateFailedInstall {
		t.Fatalf("got %+v", got)
	}

	b.set(func() {
		b.newest["version"], b.newest["url"] = "1.11.0", strings.ReplaceAll(b.newest["url"].(string), "1.10.0", "1.11.0")
	})
	signal(p.checkUpdate)
	got := p.until(t, "the next version", func(s Status) bool { return s.Update.Version == "1.11.0" }).Update
	if got.State != UpdateReady || got.Failure != "" || got.Progress != 0 || !got.Automatic {
		t.Fatalf("got %+v", got)
	}
}

func TestAWithdrawnInstallerIsReplacedAtOnce(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, func(o *Options) {
		o.Updates, _ = releases(t, b, "the installer of 1.10.0", "the installer of 1.10.0")
		// GitHub does not have this one.
		b.set(func() {
			b.newest["version"], b.newest["url"] = "1.10.1", strings.ReplaceAll(b.newest["url"].(string), "1.10.0", "1.10.1")
		})
		o.StartInstaller = func(string) (<-chan error, error) {
			t.Error("an installer that is gone was started")
			return nil, errors.New("not allowed")
		}
	})
	p.until(t, "an update is offered", func(s Status) bool { return s.Update != nil && s.Update.Version == "1.10.1" && s.Update.Automatic })

	// The site knows by now, and the app asks it again only because the download fails.
	b.set(func() {
		b.newest["version"], b.newest["url"] = "1.10.0", strings.ReplaceAll(b.newest["url"].(string), "1.10.1", "1.10.0")
	})
	if err := p.Update(); err != nil {
		t.Fatal(err)
	}
	p.until(t, "the version there is", func(s Status) bool { return s.Update.Version == "1.10.0" && s.Update.State == UpdateReady })
}

func TestWhichDownloadsAreWorthAnotherTry(t *testing.T) {
	for want, failures := range map[string][]error{
		UpdateFailedOffline: {
			context.Canceled, errors.New("connection reset"), &update.StatusError{Status: 408}, &update.StatusError{Status: 429},
			&update.StatusError{Status: 500}, &update.StatusError{Status: 503},
		},
		UpdateFailedInstall: {
			&update.StatusError{Status: 403}, &update.StatusError{Status: 404}, &update.StatusError{Status: 451},
			update.ErrNotOffered, &fs.PathError{Op: "open", Path: "x", Err: fs.ErrPermission},
		},
		UpdateFailedDamaged: {update.ErrDamaged},
	} {
		for _, failure := range failures {
			if got := downloadFailure(fmt.Errorf("wrapped: %w", failure)); got != want {
				t.Errorf("%v is %q, want %q", failure, got, want)
			}
		}
	}
}

func TestARefusalOfTheSiteForcesTheUpdateAtOnce(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	log := install(t, p, "LIVE")
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0"))
	signal(p.look)
	p.connect(t, b)
	p.until(t, "the versions are known", func(s Status) bool { return s.Update != nil })
	asked := b.count("GET /api/app/v1/release")

	b.set(func() {
		b.refuse = func(w http.ResponseWriter) bool {
			reply(w, 426, map[string]any{"error": "update_required", "latest": map[string]any{"version": "1.10.0", "url": b.URL + "/setup.exe"}})
			return true
		}
		b.newest["minimum_version"] = "1.10.0"
	})
	write(t, log, fakegame.Line(time.Now(), fakegame.Destroyed(victim("01"), fakegame.Maru.ID, "Combat", fakegame.Vex)))

	if got := p.untilProblem(t, ProblemUpdateRequired); got.Update == nil || !got.Update.Forced || got.Waiting != 1 {
		t.Fatalf("got %+v with %d waiting", got.Update, got.Waiting)
	}
	p.until(t, "asked which version the site wants", func(Status) bool { return b.count("GET /api/app/v1/release") > asked })
}

func TestTheVersionsAreAskedSoonAfterTheStartAndThenRarely(t *testing.T) {
	b := newBoard(t)
	answer := map[string]any{}
	b.set(func() { answer, b.newest = b.newest, nil })
	p := startPC(t, b, nil) // not connected: that needs no account
	if err := p.Update(); !errors.Is(err, ErrNoUpdate) {
		t.Fatalf("got %v before anything is known", err)
	}

	p.until(t, "asked again after a failure", func(Status) bool { return b.count("GET /api/app/v1/release") >= 2 })
	b.set(func() { b.newest = answer })
	p.until(t, "an update is offered", func(s Status) bool { return s.Update != nil })
	asked := b.count("GET /api/app/v1/release")

	time.Sleep(10 * updateRetry)
	if got := b.count("GET /api/app/v1/release"); got != asked {
		t.Fatalf("asked %d times more within moments", got-asked)
	}
}

func TestEachVersionIsToldOnce(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil)
	if !p.TellAboutUpdate("1.10.0", false) || p.TellAboutUpdate("1.10.0", false) {
		t.Error("a new version has to be told exactly once")
	}
	if !p.TellAboutUpdate("1.10.0", true) || p.TellAboutUpdate("", true) {
		t.Error("that the version is needed is news of its own")
	}

	p.Stop()
	p.start(t, b, nil)
	if p.TellAboutUpdate("1.10.0", false) || p.TellAboutUpdate("1.10.0", true) || !p.TellAboutUpdate("1.11.0", false) {
		t.Error("forgotten after a restart")
	}
}
