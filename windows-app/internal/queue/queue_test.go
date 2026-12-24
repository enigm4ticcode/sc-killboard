package queue

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"sync"
	"testing"
	"testing/synctest"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
)

func kill(pilot string, n int) api.Report {
	return api.Report{Environment: "LIVE", Pilot: api.Pilot{Name: pilot, GameID: "100000000001"}, Kill: api.Kill{Key: fmt.Sprintf("%s-%d", pilot, n)}}
}

func keys(reports []api.Report) (result []string) {
	for _, report := range reports {
		result = append(result, report.Kill.Key)
	}

	return result
}

func open(t *testing.T, path string) *Queue {
	t.Helper()
	q, err := Open(path)
	if err != nil {
		t.Fatal(err)
	}

	return q
}

func TestQueueSurvivesARestart(t *testing.T) {
	path := filepath.Join(t.TempDir(), "queue.json")
	q := open(t, path)
	if err := errors.Join(q.Add(kill("a", 1), kill("a", 2), kill("a", 1)), q.Add(kill("a", 2), kill("b", 3)), q.Remove("a-1", "unknown")); err != nil {
		t.Fatal(err)
	}

	for _, queue := range []*Queue{q, open(t, path)} {
		if got := keys(queue.Waiting()); !reflect.DeepEqual(got, []string{"a-2", "b-3"}) {
			t.Fatalf("got %v", got)
		}
	}
}

func TestAReportThatTellsOfTheControlsTakesThePlaceOfTheSameExplosionWaitingAsAKill(t *testing.T) {
	path := filepath.Join(t.TempDir(), "queue.json")
	q := open(t, path)
	boarded := kill("a", 2)
	boarded.Kill.AtControls = true
	// An older version of the app left the second one waiting as a kill. Nothing takes the mark away again.
	if err := errors.Join(q.Add(kill("a", 1), kill("a", 2), kill("a", 3)), q.Add(boarded), q.Add(kill("a", 2))); err != nil {
		t.Fatal(err)
	}

	for _, queue := range []*Queue{q, open(t, path)} {
		waiting := queue.Waiting()
		if got := keys(waiting); !reflect.DeepEqual(got, []string{"a-1", "a-2", "a-3"}) || waiting[0].Kill.AtControls || !waiting[1].Kill.AtControls {
			t.Fatalf("got %+v", waiting)
		}
	}
}

func TestABrokenQueueIsSetAside(t *testing.T) {
	path := filepath.Join(t.TempDir(), "queue.json")
	if err := os.WriteFile(path, []byte(`[{"kill":`), 0o600); err != nil {
		t.Fatal(err)
	}
	q := open(t, path)
	if err := q.Add(kill("a", 1)); err != nil || len(open(t, path).Waiting()) != 1 {
		t.Fatalf("the queue does not work after that: %v", err)
	}
	if content, err := os.ReadFile(path + ".broken"); err != nil || string(content) != `[{"kill":` {
		t.Fatalf("got %q, %v", content, err)
	}
}

func TestNextKeepsRequestsApart(t *testing.T) {
	q := open(t, filepath.Join(t.TempDir(), "queue.json"))
	ptu := kill("a", 3)
	ptu.Environment = "PTU"
	if err := q.Add(kill("a", 1), kill("b", 2), ptu, kill("a", 4), kill("a", 5)); err != nil {
		t.Fatal(err)
	}
	now := time.Now()

	batch, _ := q.next(now, 2)
	if got := keys(batch); !reflect.DeepEqual(got, []string{"a-1", "a-4"}) {
		t.Fatalf("got %v", got)
	}
	q.postpone(q.Waiting(), now.Add(time.Hour))
	q.postpone([]api.Report{ptu}, now.Add(time.Minute))
	if batch, wait := q.next(now, 50); len(batch) != 0 || wait != time.Minute {
		t.Fatalf("got %v, %v", keys(batch), wait)
	}
	if batch, _ := q.next(now.Add(time.Minute), 50); !reflect.DeepEqual(keys(batch), []string{"a-3"}) {
		t.Fatalf("got %v", keys(batch))
	}
}

// site plays the killboard: every request is answered by the next of its answers, then by "recorded".
type site struct {
	mu      sync.Mutex
	answers []func([]api.Report) ([]api.Result, error)
	log     []string
}

func (s *site) send(_ context.Context, reports []api.Report) ([]api.Result, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.log = append(s.log, strings.Join(keys(reports), " "))
	if len(s.answers) > 0 {
		answer := s.answers[0]
		s.answers = s.answers[1:]
		return answer(reports)
	}

	return status("recorded")(reports)
}

func (s *site) requests() []string {
	s.mu.Lock()
	defer s.mu.Unlock()

	return append([]string(nil), s.log...)
}

func status(status string) func([]api.Report) ([]api.Result, error) {
	return func(reports []api.Report) (results []api.Result, err error) {
		for _, report := range reports {
			results = append(results, api.Result{Key: report.Kill.Key, Status: status})
		}

		return results, nil
	}
}

func failing(err error) func([]api.Report) ([]api.Result, error) {
	return func([]api.Report) ([]api.Result, error) { return nil, err }
}

// deliver runs a sender with fake time. steps may add kills, wait and look at the requests.
func deliver(t *testing.T, answers []func([]api.Report) ([]api.Result, error), steps func(s *Sender, requests func() []string)) {
	t.Helper()
	folder := t.TempDir()
	synctest.Test(t, func(t *testing.T) {
		board := &site{answers: answers}
		sender := NewSender(open(t, filepath.Join(folder, "queue.json")), board.send, func([]api.Report, []api.Result, error) {})
		ctx, cancel := context.WithCancel(context.Background())
		defer synctest.Wait()
		defer cancel()
		go sender.Run(ctx)
		synctest.Wait()
		steps(sender, board.requests)
	})
}

func add(t *testing.T, s *Sender, reports ...api.Report) {
	t.Helper()
	if err := s.Queue.Add(reports...); err != nil {
		t.Fatal(err)
	}
	s.Wake()
	synctest.Wait()
}

func expect(t *testing.T, got []string, want ...string) {
	t.Helper()
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("requests are %q, want %q", got, want)
	}
}

func TestKillsAreSentAtOnce(t *testing.T) {
	deliver(t, nil, func(s *Sender, requests func() []string) {
		add(t, s, kill("a", 1))
		add(t, s, kill("a", 2), kill("b", 3))
		expect(t, requests(), "a-1", "a-2", "b-3")
		if left := s.Queue.Waiting(); len(left) != 0 {
			t.Fatalf("%v are still waiting", keys(left))
		}
	})
}

func TestEveryFinalAnswerEndsTheWait(t *testing.T) {
	for answer, left := range map[string]int{"recorded": 0, "confirmed": 0, "duplicate": 0, "ignored": 0, "something new": 1} {
		deliver(t, []func([]api.Report) ([]api.Result, error){status(answer)}, func(s *Sender, requests func() []string) {
			add(t, s, kill("a", 1))
			if got := len(s.Queue.Waiting()); got != left {
				t.Errorf("%s: %d left, want %d", answer, got, left)
			}
		})
	}
}

func TestAKillThatTurnsOutToBeThePilotsOwnDoingWhileItIsSentIsSentAgain(t *testing.T) {
	boarded := kill("a", 1)
	boarded.Kill.AtControls = true
	var queue *Queue
	var marks []bool
	// While each request is on its way, the log tells of the controls.
	answer := func(reports []api.Report) ([]api.Result, error) {
		marks = append(marks, reports[0].Kill.AtControls)
		if err := queue.Add(boarded); err != nil {
			return nil, err
		}

		return status("recorded")(reports)
	}
	deliver(t, []func([]api.Report) ([]api.Result, error){answer, answer}, func(s *Sender, requests func() []string) {
		queue = s.Queue
		add(t, s, kill("a", 1))
		// The site has it as a kill after the first request, so it hears the rest at once, and then it is done.
		expect(t, requests(), "a-1", "a-1")
		if left := s.Queue.Waiting(); !reflect.DeepEqual(marks, []bool{false, true}) || len(left) != 0 {
			t.Fatalf("sent with the mark: %v, still waiting: %+v", marks, left)
		}
	})
}

func TestAKillTheSiteForgotIsSentAgainLater(t *testing.T) {
	nothing := func([]api.Report) ([]api.Result, error) { return nil, nil }
	deliver(t, []func([]api.Report) ([]api.Result, error){nothing}, func(s *Sender, requests func() []string) {
		add(t, s, kill("a", 1))
		expect(t, requests(), "a-1")
		time.Sleep(lastRetry + time.Second)
		expect(t, requests(), "a-1", "a-1")
	})
}

func TestTheWaitGrowsWhileTheSiteIsAway(t *testing.T) {
	var down []func([]api.Report) ([]api.Result, error)
	for range 12 {
		down = append(down, failing(&api.StatusError{Status: 500}))
	}
	deliver(t, down, func(s *Sender, requests func() []string) {
		add(t, s, kill("a", 1))
		time.Sleep(1900 * time.Millisecond)
		expect(t, requests(), "a-1")
		time.Sleep(1200 * time.Millisecond)
		expect(t, requests(), "a-1", "a-1")

		// A new kill is worth a try at once.
		add(t, s, kill("a", 2))
		expect(t, requests(), "a-1", "a-1", "a-1 a-2")

		time.Sleep(time.Hour)
		if got := len(requests()); got != 14 || len(s.Queue.Waiting()) != 0 {
			t.Fatalf("%d requests, %d waiting", got, len(s.Queue.Waiting()))
		}
	})

	for failures := 1; failures < 100; failures++ {
		if delay := retryDelay(failures); delay < firstRetry || delay > lastRetry || failures > 8 && delay != lastRetry {
			t.Fatalf("%v after %d failures", delay, failures)
		}
	}
}

func TestAKillTheSiteTripsOverDoesNotHoldUpTheOthers(t *testing.T) {
	trips := func(reports []api.Report) ([]api.Result, error) {
		if slices.Contains(keys(reports), "a-1") {
			return nil, &api.StatusError{Status: 500}
		}

		return status("recorded")(reports)
	}
	var always []func([]api.Report) ([]api.Result, error)
	for range 1000 {
		always = append(always, trips)
	}
	deliver(t, always, func(s *Sender, requests func() []string) {
		add(t, s, kill("a", 1), kill("a", 2), kill("a", 3))
		time.Sleep(time.Minute)
		if got := keys(s.Queue.Waiting()); !reflect.DeepEqual(got, []string{"a-1"}) {
			t.Fatalf("waiting: %v after %q", got, requests())
		}
		add(t, s, kill("a", 4))
		time.Sleep(time.Minute)
		if got := keys(s.Queue.Waiting()); !reflect.DeepEqual(got, []string{"a-1"}) {
			t.Fatalf("waiting: %v after %q", got, requests())
		}
		time.Sleep(24 * time.Hour)
		if got := len(requests()); got > 400 {
			t.Fatalf("%d requests in a day", got)
		}

		// By now the app waits as long as it ever does before it tries again.
		add(t, s, kill("a", 5))
		time.Sleep(lastRetry + time.Minute)
		if got := keys(s.Queue.Waiting()); !reflect.DeepEqual(got, []string{"a-1"}) {
			t.Fatalf("waiting: %v", got)
		}
	})
}

// Kills that have the same thing in common can trip the site one like the other. They must not take all the turns.
func TestSeveralKillsTheSiteTripsOverDoNotHoldUpTheOthers(t *testing.T) {
	trips := func(reports []api.Report) ([]api.Result, error) {
		if slices.ContainsFunc(keys(reports), func(key string) bool { return key != "a-9" }) {
			return nil, &api.StatusError{Status: 500}
		}

		return status("recorded")(reports)
	}
	deliver(t, slices.Repeat([]func([]api.Report) ([]api.Result, error){trips}, 1000), func(s *Sender, requests func() []string) {
		add(t, s, kill("a", 1), kill("a", 2), kill("a", 3))
		time.Sleep(6 * time.Hour)
		add(t, s, kill("a", 9))
		time.Sleep(5 * lastRetry)
		if got := keys(s.Queue.Waiting()); !reflect.DeepEqual(got, []string{"a-1", "a-2", "a-3"}) {
			t.Fatalf("waiting: %v after %q", got, requests())
		}
	})
}

// While the site is down, every kill looks like one it trips over. Once it is back, none of them waits for long.
func TestGoodKillsAreSentSoonAfterTheSiteWasDown(t *testing.T) {
	for _, outage := range []time.Duration{2 * time.Minute, time.Hour} {
		var began time.Time
		down := func(reports []api.Report) ([]api.Result, error) {
			if began.IsZero() {
				began = time.Now()
			}
			if time.Since(began) < outage {
				return nil, &api.StatusError{Status: 503}
			}

			return status("recorded")(reports)
		}
		deliver(t, slices.Repeat([]func([]api.Report) ([]api.Result, error){down}, 1000), func(s *Sender, requests func() []string) {
			var kills []api.Report
			for n := range 20 {
				kills = append(kills, kill("a", n+1))
			}
			add(t, s, kills...)
			time.Sleep(outage + 2*lastRetry + time.Minute)
			if left := keys(s.Queue.Waiting()); len(left) != 0 {
				t.Fatalf("after %v: %q still wait after %d requests", outage, left, len(requests()))
			}
		})
	}
}

func TestKillsTooOldForTheSiteAreGivenUp(t *testing.T) {
	deliver(t, []func([]api.Report) ([]api.Result, error){failing(api.ErrUnauthorized)}, func(s *Sender, requests func() []string) {
		var givenUp []string
		s.OnGivenUp = func(old []api.Report) {
			for _, report := range old {
				givenUp = append(givenUp, report.Kill.Key)
			}
		}
		old, recent := kill("a", 1), kill("a", 2)
		old.Kill.DestroyedAt = time.Now().UTC().Format(time.RFC3339)
		recent.Kill.DestroyedAt = time.Now().UTC().Add(5 * 24 * time.Hour).Format(time.RFC3339)
		add(t, s, old, recent)
		time.Sleep(16 * 24 * time.Hour)
		s.Restart()
		synctest.Wait()
		expect(t, requests(), "a-1 a-2", "a-2")
		if !reflect.DeepEqual(givenUp, []string{old.Kill.Key}) {
			t.Fatalf("given up: %q", givenUp)
		}
	})
}

func TestADisputeNobodySettlesIsAskedAboutLessOften(t *testing.T) {
	var taken []func([]api.Report) ([]api.Result, error)
	for range 1000 {
		taken = append(taken, failing(&api.NameTakenError{}))
	}
	deliver(t, taken, func(s *Sender, requests func() []string) {
		add(t, s, kill("a", 1))
		time.Sleep(24 * time.Hour)
		if got := len(requests()); got < 50 || got > 60 {
			t.Fatalf("%d requests in a day", got)
		}
	})
}

func TestAKillIsSavedOnceTheDiskLetsIt(t *testing.T) {
	folder := filepath.Join(t.TempDir(), "data")
	path := filepath.Join(folder, "queue.json")
	q := open(t, path)
	if err := os.WriteFile(folder, nil, 0o600); err != nil { // a file where the folder should be
		t.Fatal(err)
	}
	if err := q.Add(kill("a", 1)); err == nil {
		t.Fatal("the disk was expected to refuse")
	}
	if err := os.Remove(folder); err != nil {
		t.Fatal(err)
	}
	if err := q.Add(kill("a", 1)); err != nil {
		t.Fatal(err)
	}
	if got := keys(open(t, path).Waiting()); !reflect.DeepEqual(got, []string{"a-1"}) {
		t.Fatalf("got %v", got)
	}
}

func TestRetryAfterIsHonoured(t *testing.T) {
	deliver(t, []func([]api.Report) ([]api.Result, error){failing(&api.RateLimitedError{RetryAfter: 90 * time.Second})}, func(s *Sender, requests func() []string) {
		add(t, s, kill("a", 1))
		time.Sleep(80 * time.Second)
		add(t, s, kill("a", 2))
		s.Restart()
		synctest.Wait()
		expect(t, requests(), "a-1")
		time.Sleep(12 * time.Second)
		expect(t, requests(), "a-1", "a-1 a-2")
	})
}

func TestNothingIsSentUntilThePersonConnectedAgain(t *testing.T) {
	for _, err := range []error{api.ErrUnauthorized, api.ErrTermsRequired, &api.UpdateRequiredError{}} {
		deliver(t, []func([]api.Report) ([]api.Result, error){failing(err)}, func(s *Sender, requests func() []string) {
			add(t, s, kill("a", 1))
			add(t, s, kill("a", 2))
			time.Sleep(24 * time.Hour)
			expect(t, requests(), "a-1")
			s.Restart()
			synctest.Wait()
			expect(t, requests(), "a-1", "a-1 a-2")
		})
	}
}

func TestATakenNameOnlyHoldsUpThatPilot(t *testing.T) {
	deliver(t, []func([]api.Report) ([]api.Result, error){failing(&api.NameTakenError{})}, func(s *Sender, requests func() []string) {
		add(t, s, kill("a", 1), kill("b", 2))
		expect(t, requests(), "a-1", "b-2")
		time.Sleep(nameTakenRetry + time.Second)
		expect(t, requests(), "a-1", "b-2", "a-1")
	})
}

func TestOneBadKillDoesNotHoldUpTheOthers(t *testing.T) {
	refused := failing(&api.RefusedError{})
	deliver(t, []func([]api.Report) ([]api.Result, error){refused, status("recorded"), refused, status("recorded")}, func(s *Sender, requests func() []string) {
		add(t, s, kill("a", 1), kill("a", 2), kill("a", 3))
		expect(t, requests(), "a-1 a-2 a-3", "a-1", "a-2", "a-3")
		if got := keys(s.Queue.Waiting()); !reflect.DeepEqual(got, []string{"a-2"}) {
			t.Fatalf("waiting: %v", got)
		}
		time.Sleep(refusedRetry + time.Second)
		if got := requests(); got[len(got)-1] != "a-2" {
			t.Fatalf("got %v", got)
		}
	})
}

func TestLongQueuesTravelInSeveralRequests(t *testing.T) {
	var many []api.Report
	for n := range 120 {
		many = append(many, kill("a", n))
	}
	deliver(t, nil, func(s *Sender, requests func() []string) {
		add(t, s, many...)
		var sizes []int
		for _, request := range requests() {
			sizes = append(sizes, len(strings.Fields(request)))
		}
		if !reflect.DeepEqual(sizes, []int{50, 50, 20}) {
			t.Fatalf("got %v", sizes)
		}
	})
}
