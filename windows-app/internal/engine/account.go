package engine

import (
	"context"
	"errors"
	"os"
	"strings"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/settings"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/update"
)

// StartLink asks the site for a code. The person approves it on the page at ConnectURL, and the engine connects
// by itself. While a code is still good, calling it again returns the same one.
func (e *Engine) StartLink(ctx context.Context) (Link, error) {
	e.mu.Lock()
	if !e.termsAgreed() {
		defer e.mu.Unlock()
		return Link{}, api.ErrTermsRequired
	}
	if e.link != nil && time.Now().Before(e.link.ExpiresAt) {
		defer e.mu.Unlock()
		return *e.link, nil
	}
	e.mu.Unlock()

	device, err := os.Hostname()
	if err != nil || device == "" {
		device = "Windows PC"
	}
	if name := []rune(device); len(name) > 64 {
		device = string(name[:64])
	}
	created, err := e.api.CreateLink(ctx, device)
	if err != nil {
		var update *api.UpdateRequiredError
		if errors.As(err, &update) {
			e.refused(update)
		}
		return Link{}, err
	}

	if e.ctx.Err() != nil {
		return Link{}, e.ctx.Err() // the app is closing
	}

	link := Link{Code: created.UserCode, ConnectURL: created.ConnectURL, ExpiresAt: created.ExpiresAt}
	e.mu.Lock()
	if e.cancelLink != nil {
		e.cancelLink()
	}
	linkContext, cancel := context.WithCancel(e.ctx)
	e.link, e.cancelLink, e.linkExpired = &link, cancel, false
	e.mu.Unlock()
	e.change()
	e.work.Go(func() { e.waitForApproval(linkContext, created) })

	return link, nil
}

// CancelLink stops waiting for the approval.
func (e *Engine) CancelLink() {
	e.mu.Lock()
	e.endLink()
	e.mu.Unlock()
	e.change()
}

// endLink forgets the code. e.mu is held.
func (e *Engine) endLink() {
	if e.cancelLink != nil {
		e.cancelLink()
	}
	e.link, e.cancelLink = nil, nil
}

func (e *Engine) waitForApproval(ctx context.Context, link api.Link) {
	wait := link.Interval
	for {
		select {
		case <-ctx.Done():
			return
		case <-time.After(wait):
		}

		token, name, err := e.api.FetchToken(ctx, link)
		if ctx.Err() != nil {
			return
		}

		var slower *api.RateLimitedError
		switch {
		case token != "":
			e.connected(token, name)
			return
		case errors.Is(err, api.ErrLinkExpired), time.Now().After(link.ExpiresAt):
			e.mu.Lock()
			e.endLink()
			e.linkExpired = true
			e.mu.Unlock()
			e.change()
			return
		case errors.As(err, &slower):
			wait = max(slower.RetryAfter, link.Interval)
		default:
			// Approval is still missing, or the site cannot be reached for a moment.
			wait = link.Interval
		}
	}
}

func (e *Engine) connected(token, accountName string) {
	if err := e.store.Save(token); err != nil {
		e.log.Error("the connection cannot be saved, it lasts until the app closes", "error", err)
	}

	e.mu.Lock()
	e.endLink()
	e.token, e.revoked = token, false
	e.session = api.Session{Account: api.Account{Name: accountName}}
	e.nameTaken, e.updateRequired, e.pilotBan = nil, nil, nil
	e.mu.Unlock()

	e.log.Info("connected to the site")
	e.change()
	e.sender.Restart()
	signal(e.refreshSession)
}

// Disconnect forgets the account on this PC and tells the site, if it can be reached. Kills that are not sent
// yet stay until a PC is connected again.
func (e *Engine) Disconnect(ctx context.Context) error {
	e.mu.Lock()
	token := e.token
	e.endLink()
	e.token, e.revoked, e.linkExpired = "", false, false
	e.session, e.nameTaken, e.pilotBan = api.Session{}, nil, nil
	e.mu.Unlock()
	e.change()

	err := e.store.Delete()
	if token != "" {
		ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
		defer cancel()
		if err := e.api.Revoke(ctx, token); err != nil {
			e.log.Warn("the site does not know yet that this PC is disconnected", "error", err)
		}
	}

	return err
}

// keepSession asks the site now and then who this PC belongs to and whether there is a newer app.
func (e *Engine) keepSession() {
	for {
		wait := sessionEvery
		if token := e.currentToken(); token != "" {
			session, err := e.api.Session(e.ctx, token)
			if e.ctx.Err() != nil {
				return
			}
			e.tellSession(token, session, err)
			if err != nil || !e.reportTerms(token) {
				wait = sessionRetry
			}
		}

		select {
		case <-e.ctx.Done():
			return
		case <-e.refreshSession:
		case <-time.After(wait):
		}
	}
}

func (e *Engine) tellSession(token string, session api.Session, err error) {
	e.mu.Lock()
	defer e.change()
	defer e.mu.Unlock()
	if token != e.token {
		return // connected to another account in the meantime
	}

	var update *api.UpdateRequiredError
	switch {
	case err == nil:
		waited := !e.termsAgreed()
		e.session = session
		if waited && e.termsAgreed() {
			e.sender.Restart() // they have agreed on the website
		}
		e.obey(session.LogOnly)
		if e.sessionKnowsMore(session) {
			signal(e.checkUpdate)
		}
	case errors.Is(err, api.ErrUnauthorized):
		e.revoked = true
	case errors.As(err, &update):
		before := e.forced()
		e.updateRequired = update
		signal(e.checkUpdate)
		defer e.forcedChanged(before, true)
	}
}

// sessionKnowsMore tells whether the session names a newer version, or a higher minimum, than the last answer about
// the versions. Before the first answer it does not matter: that comes soon after the start anyway. e.mu is held.
func (e *Engine) sessionKnowsMore(session api.Session) bool {
	if e.newest == nil {
		return false
	}
	latest := ""
	if session.Latest != nil {
		latest = session.Latest.Version
	}

	return update.Newer(latest, e.newest.Version) || update.Newer(session.MinimumVersion, e.newest.MinimumVersion)
}

// refused learns that the site no longer takes kills from this version, and asks at once which one it wants. That
// lasts until the app is updated or started again, whatever later answers say, so that the two can never take turns.
func (e *Engine) refused(answer *api.UpdateRequiredError) {
	e.mu.Lock()
	before := e.forced()
	e.updateRequired = answer
	e.mu.Unlock()

	signal(e.checkUpdate)
	e.forcedChanged(before, true)
	e.change()
}

// obey remembers whether the site lets the app use telemetry. e.mu is held.
func (e *Engine) obey(logOnly bool) {
	if e.settings.TelemetryAllowed == !logOnly {
		return
	}
	e.settings.TelemetryAllowed = !logOnly
	if err := settings.Save(e.settingsPath(), e.settings); err != nil {
		e.log.Error("the site's choice about telemetry cannot be saved, it lasts until the app closes", "error", err)
	}
	signal(e.look)
}

// currentToken is empty while there is no token the site accepts.
func (e *Engine) currentToken() string {
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.revoked {
		return ""
	}

	return e.token
}

// send delivers kills for the queue.
func (e *Engine) send(ctx context.Context, reports []api.Report) ([]api.Result, error) {
	token := e.currentToken()
	if token == "" {
		return nil, api.ErrUnauthorized
	}
	e.mu.Lock()
	reason := e.mayNotSend()
	e.mu.Unlock()
	if reason != nil {
		return nil, reason
	}

	results, ban, err := e.api.SendKills(ctx, token, reports)
	e.mu.Lock()
	defer e.mu.Unlock()
	switch {
	case e.token != token: // connected to another account in the meantime
	case errors.Is(err, api.ErrUnauthorized):
		e.revoked = true
	case err == nil:
		e.learnBan(ban, reports[0].Pilot.Name)
	}

	return results, err
}

// learnBan keeps what an answer about kills of this pilot says about bans. e.mu is held.
func (e *Engine) learnBan(ban *api.Ban, pilot string) {
	switch {
	case ban == nil:
		e.session.Ban = nil
		if e.pilotBan != nil && strings.EqualFold(e.pilotBan.Pilot, pilot) {
			e.pilotBan = nil
		}
	case ban.Pilot == "":
		e.session.Ban = ban
	default:
		e.pilotBan = ban
	}
}

// answered learns from what the site said about kills.
func (e *Engine) answered(sent []api.Report, results []api.Result, err error) {
	var news []Kill

	e.mu.Lock()
	var (
		nameTaken   *api.NameTakenError
		update      *api.UpdateRequiredError
		rateLimited *api.RateLimitedError
		refused     *api.RefusedError
	)
	pilot := sent[0].Pilot.Name
	tooOld := false
	switch {
	case errors.Is(err, errStillForced): // nothing was sent
	case err == nil:
		e.offline, e.updateRequired = false, nil
		if e.nameTakenPilot == pilot {
			e.nameTaken = nil
		}
		for _, result := range results {
			if kill, fresh := e.settleKill(result); fresh && e.settings.Notifications {
				news = append(news, kill)
			}
		}
	case errors.As(err, &nameTaken):
		e.offline, e.nameTaken, e.nameTakenPilot = false, nameTaken, pilot
	case errors.As(err, &update):
		e.offline, tooOld = false, true
	case errors.Is(err, api.ErrUnauthorized):
		e.offline = false
	case errors.Is(err, api.ErrTermsRequired):
		e.offline = false
		signal(e.refreshSession) // it says which terms
	case errors.As(err, &refused), errors.As(err, &rateLimited):
		e.offline = false
		e.log.Warn("kills have to wait", "count", len(sent), "error", err)
	default:
		e.offline = true
		e.log.Warn("the site cannot be reached", "error", err)
	}
	e.mu.Unlock()
	if tooOld {
		e.refused(update)
	}
	e.change()

	for _, kill := range news {
		e.options.OnKill(kill)
	}
}

// settleKill writes the site's answer on the list. fresh is true for news about the pilot. e.mu is held.
func (e *Engine) settleKill(result api.Result) (kill Kill, fresh bool) {
	for i := range e.kills {
		if e.kills[i].Key != result.Key {
			continue
		}
		e.kills[i].Status, e.kills[i].URL, e.kills[i].Message = result.Status, result.KillURL, result.Message
		kill = e.kills[i]
		accepted := kill.Status == api.StatusRecorded || kill.Status == api.StatusConfirmed
		about := kill.Role == api.RoleKiller || kill.Role == api.RoleVictim

		return kill, accepted && about && time.Since(kill.At) < newsAge
	}

	return Kill{}, false
}

// givenUp says on the list that kills are too old for the site.
func (e *Engine) givenUp(keys []string) {
	e.log.Warn("kills were too old to be sent any more", "count", len(keys))

	e.mu.Lock()
	for _, key := range keys {
		e.settleKill(api.Result{Key: key, Status: api.StatusIgnored, Message: e.options.TooOld()})
	}
	e.mu.Unlock()
	e.change()
}

// Retry sends waiting kills now instead of later. A version the site has refused sends nothing until it is updated.
func (e *Engine) Retry() {
	e.sender.Restart()
	signal(e.refreshSession)
}
