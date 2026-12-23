package engine

import (
	"context"
	"errors"
	"os"
	"regexp"
	"slices"
	"testing"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/settings"
)

// waitingKill is a PC that was connected with an app from before the terms, and has a kill in the log since.
func waitingKill(t *testing.T, b *board) *pc {
	t.Helper()
	p := startPC(t, b, nil)
	log := install(t, p, "LIVE")
	p.connect(t, b)
	p.Stop()
	saved, err := settings.Load(p.settingsPath())
	if err != nil {
		t.Fatal(err)
	}
	saved.AgreedTerms = ""
	if err := settings.Save(p.settingsPath(), saved); err != nil {
		t.Fatal(err)
	}
	write(t, log, evening(fakegame.Version4, "sc-alpha-4.10.0")+fakegame.Line(time.Now(), fakegame.Destroyed(victim("01"), fakegame.Maru.ID, "Combat", fakegame.Vex)))
	b.set(func() { b.requests, b.terms = nil, map[string]any{"version": TermsVersion, "agreed": false} })

	return p
}

func TestNothingIsReadOrSentBeforeThePersonAgrees(t *testing.T) {
	b := newBoard(t)
	p := waitingKill(t, b)
	p.undecided = true
	p.start(t, b, nil)
	p.Retry() // as the window does when it opens
	if _, err := p.StartLink(context.Background()); !errors.Is(err, api.ErrTermsRequired) {
		t.Errorf("connecting answers %v", err)
	}
	time.Sleep(10 * lookEvery)

	status := p.Status()
	if status.Terms != (Terms{}) || status.Problem == nil || status.Problem.Code != ProblemTerms {
		t.Errorf("the terms are %+v, the problem %+v", status.Terms, status.Problem)
	}
	if status.GameLog.State != LogSearching || status.GameLog.Path != "" || status.Pilot != nil || len(status.Kills) != 0 {
		t.Errorf("the app has read %+v, %+v and %d kills", status.GameLog, status.Pilot, len(status.Kills))
	}
	b.set(func() {
		if len(b.requests) != 0 {
			t.Errorf("the app has asked the site: %q", b.requests)
		}
	})

	if err := p.AgreeToTerms(); err != nil {
		t.Fatal(err)
	}
	p.until(t, "the kill is sent", func(s Status) bool { return s.Terms.Agreed && len(s.Kills) == 1 && allSent(s) })
	b.set(func() {
		if want := []string{TermsVersion + " in 1.9.0"}; !slices.Equal(b.agreements, want) {
			t.Errorf("the site has heard %q, want %q", b.agreements, want)
		}
	})
	p.Stop()

	// The answer is remembered.
	p.start(t, b, nil)
	p.until(t, "connected again", func(s Status) bool { return s.Terms.Agreed && s.Account.KillsURL != "" })
	b.set(func() {
		if len(b.agreements) != 1 {
			t.Errorf("the site has heard it %d times", len(b.agreements))
		}
	})
}

func TestNewTermsAreAskedAboutAndKillsWaitForTheAnswer(t *testing.T) {
	const later = "2999-01-01"
	for name, agree := range map[string]func(*testing.T, *board, *pc){
		"in the app": func(t *testing.T, _ *board, p *pc) {
			if err := p.AgreeToTerms(); err != nil {
				t.Fatal(err)
			}
		},
		"on the website": func(_ *testing.T, b *board, p *pc) {
			b.set(func() { b.terms["agreed"] = true })
			signal(p.refreshSession)
		},
		"on the website and then in the app": func(t *testing.T, b *board, p *pc) {
			b.set(func() { b.terms["agreed"] = true })
			if err := p.AgreeToTerms(); err != nil {
				t.Fatal(err)
			}
		},
		"in the app, and the site's answer is lost": func(t *testing.T, b *board, p *pc) {
			b.set(func() { b.loseAnswer = true })
			if err := p.AgreeToTerms(); err != nil {
				t.Fatal(err)
			}
			p.until(t, "the site knows", func(Status) bool { b.mu.Lock(); defer b.mu.Unlock(); return b.terms["agreed"] == true })
			signal(p.refreshSession)
		},
	} {
		t.Run(name, func(t *testing.T) {
			b := newBoard(t)
			p := waitingKill(t, b)
			b.set(func() { b.terms["version"] = later })
			p.start(t, b, nil) // agrees to the terms this app knows

			status := p.untilProblem(t, ProblemTerms)
			if status.Terms != (Terms{Changed: true}) {
				t.Errorf("the terms are %+v", status.Terms)
			}
			p.until(t, "the kill waits", func(s Status) bool { return s.Waiting == 1 })
			if got := len(b.recorded()); got != 0 {
				t.Fatalf("%d kills are on the board", got)
			}

			agree(t, b, p)
			p.until(t, "the kill is sent", func(s Status) bool { return s.Terms.Agreed && len(s.Kills) == 1 && allSent(s) })
		})
	}
}

// The site may have later terms than an app that is out, never earlier ones.
func TestTheAppAsksAboutTheTermsOfTheSite(t *testing.T) {
	config, err := os.ReadFile("../../../config/killboard.php")
	if err != nil {
		t.Fatal(err)
	}
	site := regexp.MustCompile(`'terms_version' => '(\d{4}-\d\d-\d\d)'`).FindSubmatch(config)
	if site == nil || TermsVersion > string(site[1]) {
		t.Errorf("the app asks about the terms of %s, the site has %s", TermsVersion, site)
	}
}
