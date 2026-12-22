package engine

import (
	"errors"
	"fmt"
	"io/fs"
	"net/http"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/settings"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/update"
)

var (
	// The first look for a newer version waits until the start is over. After that it is one small request now and
	// then: nothing that a game would notice.
	firstUpdateCheck = 15 * time.Second
	updateEvery      = 6 * time.Hour
	updateRetry      = 30 * time.Minute
	// A good installer closes the app within seconds.
	installTimeout = 3 * time.Minute
)

// The steps of an update, in Update.State.
const (
	UpdateReady       = "ready"
	UpdateDownloading = "downloading"
	UpdateInstalling  = "installing"
	UpdateFailed      = "failed"
)

// Why an update failed, in Update.Failure, and what the person can do.
const (
	UpdateFailedOffline = "offline" // the download stopped: try again
	UpdateFailedDamaged = "damaged" // the download did not match its checksum and was deleted: try again
	UpdateFailedInstall = "install" // it cannot be downloaded, or did not run to the end: download it from the website
)

// ErrNoUpdate means that there is no update the app can install itself.
var ErrNoUpdate = errors.New("there is no update the app can install itself")

// errStillForced answers kills while this version may not report them. The site is not asked.
var errStillForced = &api.UpdateRequiredError{Message: "this version has to be updated first"}

// keepUpdated asks the site which version is the newest: soon after the start, then every few hours, and at once
// when the site has refused this version or an update has failed.
func (e *Engine) keepUpdated() {
	e.options.Updates.Clean()

	wait := firstUpdateCheck
	for {
		select {
		case <-e.ctx.Done():
			return
		case <-e.checkUpdate:
		case <-time.After(wait):
		}

		newest, err := e.api.Newest(e.ctx)
		if e.ctx.Err() != nil {
			return
		}
		if err != nil {
			e.log.Warn("the newest version is not known", "error", err)
			wait = updateRetry
			continue
		}
		e.tellNewest(newest)
		wait = updateEvery
	}
}

func (e *Engine) tellNewest(newest api.Newest) {
	e.mu.Lock()
	before := e.forced()
	if e.updateStep == UpdateFailed && (e.newest == nil || *e.newest != newest) {
		// It was another installer that failed.
		e.updateStep, e.updateProgress, e.updateFailure = "", 0, ""
	}
	e.newest = &newest
	after := e.forced()
	e.mu.Unlock()

	e.forcedChanged(before, after)
	e.change()
}

// forcedChanged starts or stops the work when this version stops or starts being allowed to report kills.
func (e *Engine) forcedChanged(before, after bool) {
	if before == after {
		return
	}
	e.log.Info("this version may report kills", "allowed", !after)
	signal(e.look)
	if !after {
		e.sender.Restart()
	}
}

// forced tells whether this version may no longer report kills: the site has refused it, or names a newer minimum.
// Then the app sends nothing, stops following the game, and shows only the update. e.mu is held.
func (e *Engine) forced() bool {
	return e.updateRequired != nil || e.newest != nil && update.Newer(e.newest.MinimumVersion, e.options.Version)
}

func (e *Engine) isForced() bool {
	e.mu.Lock()
	defer e.mu.Unlock()

	return e.forced()
}

// installer is the newest version's installer. e.mu is held and e.newest is set.
func (e *Engine) installer() update.Installer {
	return update.Installer{Version: e.newest.Version, URL: e.newest.URL, SHA256: e.newest.SHA256}
}

// updatePage is where the person can download the update by hand. e.mu is held.
func (e *Engine) updatePage() string {
	switch {
	case e.newest != nil && e.newest.PageURL != "":
		return e.newest.PageURL
	case e.updateRequired != nil && e.updateRequired.Latest != nil:
		return e.updateRequired.Latest.URL
	default:
		return ""
	}
}

// updateStatus is the update there is to make, or nil. e.mu is held.
func (e *Engine) updateStatus() *Update {
	forced := e.forced()
	newer := e.newest != nil && update.Newer(e.newest.Version, e.options.Version)
	if !newer && !forced {
		return nil
	}

	status := &Update{Forced: forced, URL: e.updatePage(), State: UpdateReady}
	switch latest := e.updateRequired; {
	case newer:
		status.Version = e.newest.Version
		status.Automatic = e.options.StartInstaller != nil && e.options.Updates.Offers(e.installer())
	case latest != nil && latest.Latest != nil && update.Newer(latest.Latest.Version, e.options.Version):
		status.Version = latest.Latest.Version
	}
	if e.updateStep != "" {
		status.State, status.Progress, status.Failure = e.updateStep, e.updateProgress, e.updateFailure
	}

	return status
}

// Update downloads the newest version, checks it against its SHA-256 and starts its installer, which closes the app
// and starts the new version. It returns at once: Status().Update follows the steps, and says why one failed.
// Kills that wait stay on disk; the new version sends them.
func (e *Engine) Update() error {
	e.mu.Lock()
	defer e.mu.Unlock()
	status := e.updateStatus()
	switch {
	case status == nil || !status.Automatic:
		return ErrNoUpdate
	case status.State == UpdateDownloading || status.State == UpdateInstalling:
		return nil
	}

	installer := e.installer()
	e.updateStep, e.updateProgress, e.updateFailure = UpdateDownloading, 0, ""
	e.change()
	e.work.Go(func() { e.install(installer) })

	return nil
}

func (e *Engine) install(installer update.Installer) {
	e.log.Info("downloading an update", "version", installer.Version)
	path, err := e.options.Updates.Download(e.ctx, installer, func(percent int) {
		e.mu.Lock()
		e.updateProgress = percent
		e.mu.Unlock()
		e.change()
	})
	if e.ctx.Err() != nil {
		return
	}
	if err != nil {
		e.updateFailed(downloadFailure(err), err)
		return
	}

	done, err := e.options.StartInstaller(path)
	if err != nil {
		e.updateFailed(UpdateFailedInstall, err)
		return
	}
	e.log.Info("the installer runs; it closes the app", "version", installer.Version)
	e.mu.Lock()
	e.updateStep = UpdateInstalling
	e.mu.Unlock()
	e.change()

	select {
	case <-e.ctx.Done(): // the installer closes the app, as it should
	case err := <-done:
		e.updateFailed(UpdateFailedInstall, fmt.Errorf("the installer ended and the app still runs: %v", err))
	case <-time.After(installTimeout):
		e.updateFailed(UpdateFailedInstall, errors.New("the installer has not closed the app"))
	}
}

// downloadFailure tells a download that can simply be tried again from one that needs the website. An answer such as
// "not found" or "forbidden" stays what it is; "too many requests", a timeout and a fault of the server pass.
func downloadFailure(err error) string {
	var (
		disk   *fs.PathError
		answer *update.StatusError
	)
	switch {
	case errors.Is(err, update.ErrDamaged):
		return UpdateFailedDamaged
	case errors.Is(err, update.ErrNotOffered), errors.As(err, &disk):
		return UpdateFailedInstall
	case errors.As(err, &answer) && answer.Status >= 400 && answer.Status < 500 &&
		answer.Status != http.StatusRequestTimeout && answer.Status != http.StatusTooManyRequests:
		return UpdateFailedInstall
	default:
		return UpdateFailedOffline
	}
}

func (e *Engine) updateFailed(failure string, err error) {
	e.log.Error("the update failed", "failure", failure, "error", err)
	e.mu.Lock()
	e.updateStep, e.updateFailure = UpdateFailed, failure
	e.mu.Unlock()
	e.change()
	// Perhaps this version was withdrawn, and there is another one already.
	signal(e.checkUpdate)
}

// TellAboutUpdate is true once for each version: the first time it is ready, and the first time it is needed.
func (e *Engine) TellAboutUpdate(version string, forced bool) bool {
	e.mu.Lock()
	told := e.settings.ToldUpdate
	if forced {
		told = e.settings.ToldForcedUpdate
	}
	e.mu.Unlock()

	return version != "" && told != version && e.choose(func(s *settings.Settings) {
		if forced {
			s.ToldForcedUpdate = version
		} else {
			s.ToldUpdate = version
		}
	}) == nil
}
