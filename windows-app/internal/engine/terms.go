package engine

import (
	"context"
	"errors"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/age"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/settings"
)

// TermsVersion is the date of the terms of use the app asks about (config/killboard.php, terms_version). The site may
// have later ones: it says so once the app is connected, and the app asks again.
const TermsVersion = "2026-12-24"

// Terms is how the person stands with the terms of use. Until they have agreed the window shows nothing but the question,
// and the app neither reads nor sends anything.
type Terms struct {
	Agreed bool `json:"agreed"`
	// Asking means that Windows has not answered yet how old the person is. Nobody can agree before that.
	Asking bool `json:"asking"`
	// Changed means that they have agreed to earlier terms, and are asked because there are new ones.
	Changed bool `json:"changed"`
	// Age is age.Child when Windows says that the person is under 13: they cannot agree, and the app does nothing for them.
	// It is age.Minor when a parent or guardian has to agree for them, and otherwise "".
	Age age.Group `json:"age"`
	// Account is what happens to the account of a child: AccountDeleting, AccountDeleted, or "" when this PC has none.
	Account string `json:"account"`
}

// The values of Terms.Account.
const (
	AccountDeleting = "deleting"
	AccountDeleted  = "deleted"
)

// Windows answers at once when it knows the age group. It may have to ask Microsoft first.
var askAgeFor = 10 * time.Second

// askAge asks Windows for the age group of the person, where the law requires it, and then begins the work. It asks at
// every start and keeps the answer only as long as the app runs. Without an answer the terms of use ask the person.
func (e *Engine) askAge() {
	ctx, cancel := context.WithTimeout(e.ctx, askAgeFor)
	defer cancel()
	group, err := e.options.AgeGroup(ctx)
	if e.ctx.Err() != nil {
		return // the app is closing, and that is no answer
	}
	if err != nil {
		e.log.Info("Windows does not tell the age group", "error", err)
	}

	e.mu.Lock()
	e.age = group
	if e.agreedEarly && group != age.Minor && group != age.Child {
		// Before anybody hears that the age is settled: they would find the terms not agreed to.
		if err := e.save(func(s *settings.Settings) { s.AgreedTerms = max(s.AgreedTerms, e.termsWanted()) }); err != nil {
			e.log.Error("the agreement to the terms cannot be saved", "error", err)
		}
	}
	close(e.ageAsked)
	token := e.token
	if group == age.Child && token != "" {
		e.childsAccount = AccountDeleting
	}
	e.mu.Unlock()
	if group == age.Child {
		e.change()
		e.deleteChildsAccount(token)
		return
	}
	e.begin()
	e.change()
}

// deleteChildsAccount has the site delete the account this PC is connected to, and forgets it here. It tries until the site
// has answered; an app that is closed before goes on at its next start.
func (e *Engine) deleteChildsAccount(token string) {
	if token == "" {
		return
	}
	outcome := AccountDeleted
	for {
		err := e.api.DeleteAccount(e.ctx, token)
		if err == nil {
			break
		}
		if errors.Is(err, api.ErrUnauthorized) {
			outcome = "" // the account is gone, or this PC was disconnected on the website: the app cannot tell which
			break
		}
		if e.ctx.Err() != nil {
			return
		}
		// Not logged: only a child's app comes here, and the log says nothing about the age.
		select {
		case <-e.ctx.Done():
			return
		case <-time.After(sessionRetry):
		}
	}

	if err := e.store.Delete(); err != nil {
		e.log.Error("the saved connection cannot be deleted", "error", err)
	}
	var waiting []string
	for _, report := range e.queue.Waiting() {
		waiting = append(waiting, report.Kill.Key)
	}
	if err := e.queue.Remove(waiting...); err != nil {
		e.log.Error("the waiting kills cannot be deleted", "error", err)
	}
	e.mu.Lock()
	e.token, e.kills, e.childsAccount = "", nil, outcome
	clear(e.held)
	clear(e.unsent)
	e.mu.Unlock()
	e.change()
}

// ageKnown tells whether the question is settled, with an answer or without one.
func (e *Engine) ageKnown() bool {
	select {
	case <-e.ageAsked:
		return true
	default:
		return false
	}
}

// WaitForAge waits until Windows has answered how old the person is, or until it is clear that it does not. It fails when
// the app closes before.
func (e *Engine) WaitForAge(ctx context.Context) error {
	e.mu.Lock()
	running := e.ctx
	e.mu.Unlock()
	if running == nil {
		running = ctx
	}
	select {
	case <-e.ageAsked:
		return nil
	case <-ctx.Done():
		return ctx.Err()
	case <-running.Done():
		return running.Err()
	}
}

// terms is how the person stands with the terms of use. e.mu is held.
func (e *Engine) terms() Terms {
	terms := Terms{Agreed: e.termsAgreed(), Asking: !e.ageKnown(), Account: e.childsAccount}
	terms.Changed = !terms.Asking && e.age != age.Child && e.settings.AgreedTerms != "" && e.settings.AgreedTerms < e.termsWanted()
	if e.age != age.Adult {
		terms.Age = e.age
	}

	return terms
}

// AgreeToTerms remembers that the person has agreed, and lets the work begin. The site hears of it as soon as this PC is
// connected to an account. The window offers it once the age is known; an answer from before that waits for it, and does
// not count for somebody under 18, who has not seen that a parent or guardian has to agree.
func (e *Engine) AgreeToTerms() error {
	e.mu.Lock()
	known, group := e.ageKnown(), e.age
	e.agreedEarly = e.agreedEarly || !known
	e.mu.Unlock()
	if !known || group == age.Child {
		return nil
	}
	if err := e.choose(func(s *settings.Settings) {
		s.AgreedTerms = max(s.AgreedTerms, e.termsWanted())
		if group == age.Minor {
			s.ParentAgreedTerms = s.AgreedTerms
		}
	}); err != nil {
		return err
	}
	if !e.begin() {
		signal(e.refreshSession)
	}

	return nil
}

// AgreedInInstaller takes the installer's word that the person has agreed. The installer does not know their age: when
// Windows says that they are under 18, the window asks again, so that a parent or guardian can answer for them.
func (e *Engine) AgreedInInstaller() error {
	e.mu.Lock()
	minor := e.age == age.Minor
	e.mu.Unlock()
	if minor {
		return nil
	}

	return e.AgreeToTerms()
}

// begin starts what waits for the person to agree and for the answer about their age, once. It returns whether it did.
func (e *Engine) begin() bool {
	e.mu.Lock()
	ready := e.ctx != nil && e.ctx.Err() == nil && !e.begun && e.ageKnown() && e.termsAgreed()
	e.begun = e.begun || ready
	e.mu.Unlock()
	if !ready {
		return false
	}

	e.work.Go(e.followGame)
	e.work.Go(e.keepSession)
	e.work.Go(e.keepUpdated)
	e.work.Go(func() { e.sender.Run(e.ctx) })

	return true
}

// termsWanted is the date of the terms the person has to agree to. e.mu is held.
func (e *Engine) termsWanted() string {
	if terms := e.session.Terms; terms != nil && !terms.Agreed {
		return max(TermsVersion, terms.Version)
	}

	return TermsVersion
}

// termsAgreed tells whether they have. A child under 13 cannot, and for a minor only the answer counts that was given when
// the window asked for a parent or guardian. e.mu is held.
func (e *Engine) termsAgreed() bool {
	switch e.age {
	case age.Child:
		return false
	case age.Minor:
		return e.settings.ParentAgreedTerms >= e.termsWanted()
	default:
		return e.settings.AgreedTerms >= e.termsWanted()
	}
}

// reportTerms tells the site that the person has agreed in this app, when it does not know yet that this account has. It
// returns false when that has to be tried again.
func (e *Engine) reportTerms(token string) bool {
	e.mu.Lock()
	terms, agreed := e.session.Terms, e.settings.AgreedTerms
	due := token == e.token && terms != nil && !terms.Agreed && agreed >= terms.Version
	e.mu.Unlock()
	if !due {
		return true
	}

	now, err := e.api.AgreeToTerms(e.ctx, token, agreed)
	if err != nil {
		e.log.Warn("the site does not know yet that the terms are agreed to", "error", err)
		return false
	}
	e.mu.Lock()
	if token == e.token {
		e.session.Terms = &now
		e.releaseKills()
	}
	e.mu.Unlock()
	e.change()

	return true
}

// releaseKills sends the kills that waited for the terms of use, once both the person here and the site say that they
// are agreed to. e.mu is held.
func (e *Engine) releaseKills() {
	if e.termsHeld && e.termsAgreed() && (e.session.Terms == nil || e.session.Terms.Agreed) {
		e.termsHeld = false
		e.sender.Restart()
	}
}

// mayNotSend is the reason why the app sends no kills now, or nil. e.mu is held.
func (e *Engine) mayNotSend() error {
	switch {
	case e.forced():
		return errStillForced
	case !e.termsAgreed():
		return api.ErrTermsRequired
	default:
		return nil
	}
}
