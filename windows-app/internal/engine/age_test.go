package engine

import (
	"context"
	"errors"
	"net/http"
	"slices"
	"testing"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/age"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/settings"
)

// windowsSays lets Windows answer with a group.
func windowsSays(group age.Group) func(*Options) {
	return func(o *Options) {
		o.AgeGroup = func(context.Context) (age.Group, error) { return group, nil }
	}
}

// savedTerms are the terms agreed to in the settings on disk, by the person and by a parent.
func savedTerms(t *testing.T, p *pc) [2]string {
	t.Helper()
	saved, err := settings.Load(p.settingsPath())
	if err != nil {
		t.Fatal(err)
	}

	return [2]string{saved.AgreedTerms, saved.ParentAgreedTerms}
}

func TestTheAppDoesNothingForAChild(t *testing.T) {
	b := newBoard(t)
	p := &pc{root: t.TempDir(), data: t.TempDir(), undecided: true}
	p.start(t, b, windowsSays(age.Child))
	p.until(t, "the age is known", func(s Status) bool { return s.Terms.Age == age.Child })

	for _, agree := range []func() error{p.AgreeToTerms, p.AgreedInInstaller} {
		if err := agree(); err != nil {
			t.Fatal(err)
		}
	}
	p.Retry()
	if _, err := p.StartLink(context.Background()); !errors.Is(err, api.ErrTermsRequired) {
		t.Errorf("connecting answers %v", err)
	}
	time.Sleep(10 * lookEvery)

	status := p.Status()
	if status.Terms != (Terms{Age: age.Child}) || status.Problem == nil || status.Problem.Code != ProblemTerms {
		t.Errorf("the terms are %+v, the problem %+v", status.Terms, status.Problem)
	}
	if status.GameLog.State != LogSearching || savedTerms(t, p) != [2]string{} {
		t.Errorf("the app has read %+v and saved %q", status.GameLog, savedTerms(t, p))
	}
	b.set(func() {
		if len(b.requests) != 0 {
			t.Errorf("the app has asked the site: %q", b.requests)
		}
	})
}

func TestTheAccountOfAChildIsDeleted(t *testing.T) {
	const request = "DELETE /api/app/v1/account"
	for name, prepare := range map[string]func(*board) (requests int, outcome string){
		"at once": func(*board) (int, string) { return 1, AccountDeleted },
		"after the site was out of reach": func(b *board) (int, string) {
			failures := 2
			b.refuse = func(w http.ResponseWriter) bool {
				if failures--; failures < 0 {
					return false
				}
				reply(w, 503, nil)
				return true
			}
			return 3, AccountDeleted
		},
		"and the answer is lost":                         func(b *board) (int, string) { b.loseAnswer = true; return 2, "" },
		"unless this PC was disconnected on the website": func(b *board) (int, string) { b.token = ""; return 1, "" },
	} {
		t.Run(name, func(t *testing.T) {
			b := newBoard(t)
			p := waitingKill(t, b) // connected, with a kill in the log
			var want int
			var outcome string
			b.set(func() { want, outcome = prepare(b) })
			p.start(t, b, windowsSays(age.Child)) // somebody who has agreed before
			status := p.until(t, "the site has answered", func(s Status) bool { return s.Terms.Age == age.Child && s.Terms.Account == outcome })
			time.Sleep(5 * lookEvery)

			if status.Terms != (Terms{Age: age.Child, Account: outcome}) || status.Account.State != Disconnected {
				t.Errorf("the terms are %+v, the account %+v", status.Terms, status.Account)
			}
			b.set(func() {
				if len(b.requests) != want || slices.ContainsFunc(b.requests, func(r string) bool { return r != request }) {
					t.Errorf("the app has asked the site: %q, want %d times %s", b.requests, want, request)
				}
			})
			if token, err := p.store.Load(); token != "" || err != nil {
				t.Errorf("the connection is still saved: %v", err)
			}

			// The next start has nothing left to delete.
			p.Stop()
			b.set(func() { b.requests = nil })
			p.start(t, b, windowsSays(age.Child))
			p.until(t, "the age is known", func(s Status) bool { return s.Terms == Terms{Age: age.Child} })
			b.set(func() {
				if len(b.requests) != 0 {
					t.Errorf("the app has asked the site: %q", b.requests)
				}
			})
		})
	}
}

func TestAnAnswerFromBeforeTheAgeIsKnownIsNotEnoughForAMinor(t *testing.T) {
	for where, agree := range map[string]func(*pc) error{
		"in the installer": (*pc).agreedInInstaller,
		"in the window":    (*pc).agreeToTerms,
	} {
		for group, agreed := range map[age.Group]bool{age.Unknown: true, age.Adult: true, age.Minor: false, age.Child: false} {
			t.Run(where+", age "+string(group), func(t *testing.T) {
				b := newBoard(t)
				p := &pc{root: t.TempDir(), data: t.TempDir(), undecided: true}
				answer := make(chan struct{})
				p.start(t, b, func(o *Options) {
					o.AgeGroup = func(context.Context) (age.Group, error) { <-answer; return group, nil }
				})
				if err := agree(p); err != nil {
					t.Fatal(err)
				}
				if got := p.Status().Terms; got != (Terms{Asking: true}) || savedTerms(t, p) != [2]string{} {
					t.Errorf("before Windows has answered the terms are %+v, saved %q", got, savedTerms(t, p))
				}
				close(answer)
				if err := p.WaitForAge(context.Background()); err != nil {
					t.Fatal(err)
				}
				p.until(t, "the answer counts, or not", func(s Status) bool { return s.Terms.Agreed == agreed })
				if saved := savedTerms(t, p); (saved != [2]string{}) != agreed {
					t.Errorf("saved %q", saved)
				}
			})
		}
	}
}

func (p *pc) agreedInInstaller() error { return p.AgreedInInstaller() }
func (p *pc) agreeToTerms() error      { return p.AgreeToTerms() }

func TestAMinorWhoHasAgreedBeforeIsAskedForAParent(t *testing.T) {
	b := newBoard(t)
	p := startPC(t, b, nil) // agrees, before the app asks for the age
	p.connect(t, b)
	p.Stop()
	b.set(func() { b.requests = nil })

	p.undecided = true
	p.start(t, b, windowsSays(age.Minor))
	p.until(t, "a parent is asked for", func(s Status) bool { return s.Terms == Terms{Age: age.Minor} })
	time.Sleep(5 * lookEvery)
	b.set(func() {
		if len(b.requests) != 0 {
			t.Errorf("the app has asked the site: %q", b.requests)
		}
	})

	if err := p.AgreeToTerms(); err != nil { // the parent
		t.Fatal(err)
	}
	p.until(t, "the work begins", func(s Status) bool { return s.Terms.Agreed && s.Account.KillsURL != "" })
	if saved := savedTerms(t, p); saved != [2]string{TermsVersion, TermsVersion} {
		t.Errorf("saved %q", saved)
	}

	// The parent is asked once, and somebody who has come of age needs none.
	for _, group := range []age.Group{age.Minor, age.Adult, age.Unknown} {
		p.Stop()
		p.start(t, b, windowsSays(group))
		p.until(t, "the work begins again", func(s Status) bool { return s.Terms.Agreed && !s.Terms.Asking })
	}
}

// Whoever waits for the age finds the answer from before it in place: nobody is told to agree to what they have agreed to.
func TestAnAnswerFromBeforeTheAgeIsKnownCountsAtOnce(t *testing.T) {
	for range 40 {
		b := newBoard(t)
		p := &pc{root: t.TempDir(), data: t.TempDir(), undecided: true}
		answer := make(chan struct{})
		p.start(t, b, func(o *Options) {
			o.AgeGroup = func(context.Context) (age.Group, error) { <-answer; return age.Unknown, age.ErrUnsupported }
		})
		if err := p.AgreeToTerms(); err != nil {
			t.Fatal(err)
		}
		linked := make(chan error, 1)
		go func() {
			_, err := p.StartLink(context.Background())
			linked <- err
		}()
		close(answer)
		terms := p.Status().Terms
		for terms.Asking { // without a pause, to see the very first moment
			terms = p.Status().Terms
		}
		if terms != (Terms{Agreed: true}) {
			t.Fatalf("as soon as the age is settled the terms are %+v", terms)
		}
		if err := <-linked; err != nil {
			t.Fatalf("connecting answers %v", err)
		}
		p.Stop()
	}
}

// Closing the app while Windows is asked says nothing about the age, and turns no "no" into a "yes".
func TestClosingTheAppIsNoAnswer(t *testing.T) {
	b := newBoard(t)
	p := &pc{root: t.TempDir(), data: t.TempDir(), undecided: true}
	p.start(t, b, func(o *Options) {
		o.AgeGroup = func(ctx context.Context) (age.Group, error) { <-ctx.Done(); return age.Unknown, ctx.Err() }
	})
	if err := p.AgreedInInstaller(); err != nil {
		t.Fatal(err)
	}
	linked := make(chan error, 1)
	go func() {
		_, err := p.StartLink(context.Background())
		linked <- err
	}()
	time.Sleep(5 * lookEvery)
	p.Stop()

	if err := <-linked; !errors.Is(err, context.Canceled) {
		t.Errorf("connecting answers %v", err)
	}
	if saved := savedTerms(t, p); saved != [2]string{} {
		t.Errorf("saved %q", saved)
	}
	b.set(func() {
		if len(b.requests) != 0 {
			t.Errorf("the app has asked the site: %q", b.requests)
		}
	})
}

func TestTheAppGoesOnWhenWindowsDoesNotTellTheAge(t *testing.T) {
	defer func(d time.Duration) { askAgeFor = d }(askAgeFor)
	askAgeFor = 50 * time.Millisecond
	for name, answer := range map[string]func(context.Context) (age.Group, error){
		"no such function": func(context.Context) (age.Group, error) { return age.Unknown, age.ErrUnsupported },
		"no answer":        func(ctx context.Context) (age.Group, error) { <-ctx.Done(); return age.Unknown, ctx.Err() },
	} {
		t.Run(name, func(t *testing.T) {
			b := newBoard(t)
			p := startPC(t, b, func(o *Options) { o.AgeGroup = answer })
			p.connect(t, b) // waits for the question to be settled
			if got := p.Status().Terms; got != (Terms{Agreed: true}) {
				t.Errorf("the terms are %+v", got)
			}
		})
	}
}
