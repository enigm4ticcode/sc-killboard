package update

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"sync/atomic"
	"testing"
	"time"
)

func TestNewer(t *testing.T) {
	for _, test := range []struct {
		version, than string
		want          bool
	}{
		{"1.10.0", "1.9.2", true}, {"1.0.0", "1.0.0", false}, {"1.0.0", "1.0.1", false}, {"v2.0", "1.9.9", true},
		{"", "1.0.0", false}, {"1.0.0", "dev", true}, {"1.2.0+abc", "1.2.0", false}, {"1.2.0-beta", "1.1.9", true},
		{"1.0.0.1", "1.0.0", true},
	} {
		if got := Newer(test.version, test.than); got != test.want {
			t.Errorf("%q newer than %q: %v", test.version, test.than, got)
		}
	}
}

// release plays GitHub: it serves the installer of version 1.2.3 under the app's path.
type release struct {
	*httptest.Server
	content  []byte
	requests atomic.Int32
}

func newRelease(t *testing.T, routes func(*release, *http.ServeMux)) *release {
	t.Helper()
	r := &release{content: []byte("an installer, as far as this test knows")}
	mux := http.NewServeMux()
	mux.HandleFunc("/file", func(w http.ResponseWriter, _ *http.Request) { _, _ = w.Write(r.content) })
	if routes != nil {
		routes(r, mux)
	} else {
		mux.HandleFunc(installerPath, func(w http.ResponseWriter, _ *http.Request) { _, _ = w.Write(r.content) })
	}
	r.Server = httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, request *http.Request) {
		r.requests.Add(1)
		mux.ServeHTTP(w, request)
	}))
	t.Cleanup(r.Close)

	return r
}

const installerPath = "/releases/download/windows-v1.2.3/SC-Killboard-Setup-1.2.3.exe"

func (r *release) downloader(t *testing.T) Downloader {
	return Downloader{Folder: t.TempDir(), Origin: r.URL + "/releases/download/windows-v", Client: r.Client()}
}

func (r *release) installer() Installer {
	sum := sha256.Sum256(r.content)

	return Installer{Version: "1.2.3", URL: r.URL + installerPath, SHA256: hex.EncodeToString(sum[:])}
}

func filesIn(t *testing.T, folder string) []string {
	t.Helper()
	entries, err := os.ReadDir(folder)
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, entry := range entries {
		names = append(names, entry.Name())
	}

	return names
}

func TestDownloadKeepsTheInstallerThatMatchesItsChecksum(t *testing.T) {
	r := newRelease(t, nil)
	d := r.downloader(t)
	var shown []int

	path, err := d.Download(context.Background(), r.installer(), func(percent int) { shown = append(shown, percent) })
	if err != nil {
		t.Fatal(err)
	}

	if content, err := os.ReadFile(path); err != nil || string(content) != string(r.content) {
		t.Fatalf("got %q, %v", content, err)
	}
	if got := filesIn(t, d.Folder); !slices.Equal(got, []string{"SC-Killboard-Setup-1.2.3.exe"}) {
		t.Errorf("the folder holds %v", got)
	}
	if len(shown) == 0 || shown[len(shown)-1] != 100 {
		t.Errorf("progress was %v", shown)
	}
}

func TestDownloadRefusesADamagedInstaller(t *testing.T) {
	r := newRelease(t, nil)
	d := r.downloader(t)
	installer := r.installer()
	other := sha256.Sum256([]byte("the installer that should have arrived"))
	installer.SHA256 = hex.EncodeToString(other[:])

	if _, err := d.Download(context.Background(), installer, nil); !errors.Is(err, ErrDamaged) {
		t.Fatalf("got %v, want ErrDamaged", err)
	}
	if got := filesIn(t, d.Folder); len(got) != 0 {
		t.Errorf("a damaged download was kept: %v", got)
	}
}

func TestDownloadTakesInstallersFromTheOriginOnly(t *testing.T) {
	r := newRelease(t, nil)
	d := r.downloader(t)
	good := r.installer()

	for name, installer := range map[string]Installer{
		"another address":      {Version: "1.2.3", URL: "https://example.com/SC-Killboard-Setup-1.2.3.exe", SHA256: good.SHA256},
		"another version":      {Version: "1.2.4", URL: good.URL, SHA256: good.SHA256},
		"a version with paths": {Version: "1.2.3/../1.2.3", URL: good.URL, SHA256: good.SHA256},
		"no checksum":          {Version: "1.2.3", URL: good.URL},
		"a short checksum":     {Version: "1.2.3", URL: good.URL, SHA256: good.SHA256[:62]},
	} {
		t.Run(name, func(t *testing.T) {
			if d.Offers(installer) {
				t.Error("offered")
			}
			if _, err := d.Download(context.Background(), installer, nil); !errors.Is(err, ErrNotOffered) {
				t.Errorf("got %v, want ErrNotOffered", err)
			}
		})
	}
	if got := r.requests.Load(); got != 0 {
		t.Errorf("%d requests for installers that are not offered", got)
	}

	if (Downloader{}).Offers(Installer{Version: "1.2.3", URL: Origin + "1.2.3/SC-Killboard-Setup-1.2.3.exe", SHA256: good.SHA256}) != true {
		t.Error("the real origin is not offered")
	}
}

func TestDownloadFollowsEncryptedRedirectsOnly(t *testing.T) {
	r := newRelease(t, func(r *release, mux *http.ServeMux) {
		mux.HandleFunc(installerPath, func(w http.ResponseWriter, request *http.Request) {
			http.Redirect(w, request, "https://"+request.Host+"/file", http.StatusFound)
		})
	})
	if _, err := r.downloader(t).Download(context.Background(), r.installer(), nil); err != nil {
		t.Fatalf("an encrypted redirect: %v", err)
	}

	plain := newRelease(t, func(r *release, mux *http.ServeMux) {
		mux.HandleFunc(installerPath, func(w http.ResponseWriter, request *http.Request) {
			http.Redirect(w, request, "http://"+request.Host+"/file", http.StatusFound)
		})
	})
	if _, err := plain.downloader(t).Download(context.Background(), plain.installer(), nil); err == nil {
		t.Fatal("followed a redirect to an address without encryption")
	}
}

func TestDownloadSaysWhyItStopped(t *testing.T) {
	r := newRelease(t, func(r *release, mux *http.ServeMux) {
		mux.HandleFunc(installerPath, func(w http.ResponseWriter, _ *http.Request) { http.Error(w, "gone", http.StatusNotFound) })
	})
	d := r.downloader(t)

	var status *StatusError
	if _, err := d.Download(context.Background(), r.installer(), nil); !errors.As(err, &status) || status.Status != http.StatusNotFound {
		t.Fatalf("got %v", err)
	}

	cancelled, cancel := context.WithCancel(context.Background())
	cancel()
	if _, err := d.Download(cancelled, r.installer(), nil); !errors.Is(err, context.Canceled) {
		t.Fatalf("got %v", err)
	}
	if got := filesIn(t, d.Folder); len(got) != 0 {
		t.Errorf("left behind: %v", got)
	}
}

func TestADownloadThatStandsStillIsGivenUp(t *testing.T) {
	usual := stalledAfter
	stalledAfter = 500 * time.Millisecond
	t.Cleanup(func() { stalledAfter = usual })

	for name, arrives := range map[string]bool{"before the answer": false, "in the middle of the file": true} {
		t.Run(name, func(t *testing.T) {
			r := newRelease(t, func(r *release, mux *http.ServeMux) {
				mux.HandleFunc(installerPath, func(w http.ResponseWriter, request *http.Request) {
					if arrives {
						w.Header().Set("Content-Length", strconv.Itoa(len(r.content)))
						_, _ = w.Write(r.content[:len(r.content)/2])
						_ = http.NewResponseController(w).Flush()
					}
					<-request.Context().Done()
				})
			})
			d := r.downloader(t)

			ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
			defer cancel()
			if _, err := d.Download(ctx, r.installer(), nil); err == nil || ctx.Err() != nil {
				t.Fatalf("got %v, and the time was up: %v", err, ctx.Err())
			}
			if got := filesIn(t, d.Folder); len(got) != 0 {
				t.Errorf("left behind: %v", got)
			}
		})
	}
}

func TestASlowDownloadIsNotGivenUp(t *testing.T) {
	usual := stalledAfter
	stalledAfter = 2 * time.Second
	t.Cleanup(func() { stalledAfter = usual })

	r := newRelease(t, func(r *release, mux *http.ServeMux) {
		mux.HandleFunc(installerPath, func(w http.ResponseWriter, _ *http.Request) {
			for part := range slices.Chunk(r.content, len(r.content)/5+1) {
				time.Sleep(stalledAfter / 4)
				_, _ = w.Write(part)
				_ = http.NewResponseController(w).Flush()
			}
		})
	})
	if _, err := r.downloader(t).Download(context.Background(), r.installer(), nil); err != nil {
		t.Fatal(err)
	}
}

func TestCleanRemovesWhatDownloadsLeft(t *testing.T) {
	d := Downloader{Folder: t.TempDir()}
	for _, name := range []string{"SC-Killboard-Setup-1.2.3.exe", "SC-Killboard-Setup-1.2.4.exe.part", "notes.txt"} {
		if err := os.WriteFile(filepath.Join(d.Folder, name), nil, 0o600); err != nil {
			t.Fatal(err)
		}
	}

	d.Clean()
	(Downloader{Folder: filepath.Join(d.Folder, "missing")}).Clean()

	if got := filesIn(t, d.Folder); !slices.Equal(got, []string{"notes.txt"}) {
		t.Errorf("the folder holds %v", got)
	}
}
