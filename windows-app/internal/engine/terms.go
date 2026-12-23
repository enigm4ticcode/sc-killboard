package engine

import (
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/settings"
)

// TermsVersion is the date of the terms of use the app asks about (config/killboard.php, terms_version). The site may
// have later ones: it says so once the app is connected, and the app asks again.
const TermsVersion = "2026-12-23"

// Terms is how the person stands with the terms of use. Until they have agreed the window shows nothing but the question,
// and the app neither reads nor sends anything.
type Terms struct {
	Agreed bool `json:"agreed"`
	// Changed means that they have agreed to earlier terms, and are asked because there are new ones.
	Changed bool `json:"changed"`
}

// AgreeToTerms remembers that the person has agreed, and lets the work begin. The site hears of it as soon as this PC is
// connected to an account.
func (e *Engine) AgreeToTerms() error {
	if err := e.choose(func(s *settings.Settings) { s.AgreedTerms = max(s.AgreedTerms, e.termsWanted()) }); err != nil {
		return err
	}
	if !e.begin() {
		signal(e.refreshSession)
	}

	return nil
}

// begin starts what waits for the person to agree, once. It returns whether it did.
func (e *Engine) begin() bool {
	e.mu.Lock()
	ready := e.ctx != nil && e.ctx.Err() == nil && !e.begun && e.termsAgreed()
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

// termsAgreed tells whether they have. e.mu is held.
func (e *Engine) termsAgreed() bool { return e.settings.AgreedTerms >= e.termsWanted() }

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
