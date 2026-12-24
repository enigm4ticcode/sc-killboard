package queue

import (
	"context"
	"errors"
	"math/rand/v2"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
)

const (
	firstRetry = 2 * time.Second
	lastRetry  = 5 * time.Minute
	// How often the app looks whether a name dispute is settled: often while the person may be settling it, then
	// once in a while.
	nameTakenRetry   = time.Minute
	nameTakenPatient = 30 // tries
	// How long a kill waits that the site cannot make sense of. An update of the site may help.
	refusedRetry = time.Hour
	// So many errors of the site in a row may be the fault of one kill. From then on they travel one by one.
	suspicious = 3
	// The site does not take kills older than 14 days (killboard.ingest.max_age_days). The day more leaves the
	// answer to the site.
	tooOld = 15 * 24 * time.Hour
)

// Sender delivers the queue: right away when a kill arrives, later when the site cannot be reached.
type Sender struct {
	Queue *Queue

	// Send delivers one request.
	Send func(ctx context.Context, reports []api.Report) ([]api.Result, error)

	// OnAnswer hears about every attempt: what the site said about the kills, or why it failed. A kill whose result is
	// not final stays in the queue.
	OnAnswer func(sent []api.Report, results []api.Result, err error)

	// OnGivenUp hears of kills that were too old to be sent any more. It may be nil.
	OnGivenUp func(old []api.Report)

	wake     chan struct{}
	restart  chan struct{}
	disputed int // tries in a row that ended in a name dispute
	broken   int // tries in a row that ended in an error of the site
	// Kills that were put off because the site may trip over them. It may as well have been down.
	blamed []api.Report
}

// NewSender prepares a sender. Run does the work.
func NewSender(queue *Queue, send func(context.Context, []api.Report) ([]api.Result, error), onAnswer func([]api.Report, []api.Result, error)) *Sender {
	return &Sender{
		Queue:    queue,
		Send:     send,
		OnAnswer: onAnswer,
		wake:     make(chan struct{}, 1),
		restart:  make(chan struct{}, 1),
	}
}

// Wake tells the sender that a kill was added.
func (s *Sender) Wake() { signal(s.wake) }

// Restart makes the sender try everything again at once, for example after the person connected this PC.
func (s *Sender) Restart() { signal(s.restart) }

func signal(c chan struct{}) {
	select {
	case c <- struct{}{}:
	default:
	}
}

// Run delivers kills until ctx ends.
func (s *Sender) Run(ctx context.Context) {
	failures := 0

	for {
		// Kills added before this moment are part of the coming delivery.
		select {
		case <-s.wake:
		default:
		}
		wait, hold := s.deliver(ctx, &failures)

		// While the site needs the person to do something first, new kills do not start another try.
		wake := s.wake
		if hold {
			wake = nil
		}
		var due <-chan time.Time
		if wait > 0 {
			due = time.After(wait)
		}

		select {
		case <-ctx.Done():
			return
		case <-due:
		case <-wake:
		case <-s.restart:
			failures, s.disputed, s.broken, s.blamed = 0, 0, 0, nil
			s.Queue.clearPostponed()
		}
	}
}

// deliver sends until nothing is due any more or something is in the way. It returns how long to wait before
// the next try (0: until something happens) and whether new kills have to wait as well.
func (s *Sender) deliver(ctx context.Context, failures *int) (wait time.Duration, hold bool) {
	limit := api.MaxKills
	if old := s.Queue.removeOlder(time.Now().Add(-tooOld)); len(old) > 0 && s.OnGivenUp != nil {
		s.OnGivenUp(old)
	}
	if s.broken >= suspicious {
		limit = 1
	}

	for ctx.Err() == nil {
		batch, nextDue := s.Queue.next(time.Now(), limit)
		if len(batch) == 0 {
			return nextDue, false
		}

		results, err := s.Send(ctx, batch)
		if ctx.Err() != nil {
			return 0, false
		}

		var (
			nameTaken   *api.NameTakenError
			rateLimited *api.RateLimitedError
			refused     *api.RefusedError
			update      *api.UpdateRequiredError
			broken      *api.StatusError
		)
		switch {
		case err == nil:
			*failures, s.disputed, s.broken = 0, 0, 0
			s.settle(batch, results)
			// The site works. If it was down before, the others were put off for nothing.
			s.Queue.hasten(s.blamed, time.Now().Add(lastRetry))
			s.blamed = nil
		case errors.As(err, &refused) && len(batch) > 1:
			// One bad kill must not hold up the others: find it by sending them one by one.
			limit = 1
		case errors.As(err, &refused):
			s.Queue.postpone(batch, time.Now().Add(refusedRetry))
			s.OnAnswer(batch, nil, err)
		case errors.As(err, &nameTaken):
			pause := nameTakenRetry
			if s.disputed++; s.disputed > nameTakenPatient {
				pause = refusedRetry
			}
			s.Queue.postpone(batch, time.Now().Add(pause))
			s.OnAnswer(batch, nil, err)
		case errors.Is(err, api.ErrUnauthorized), errors.Is(err, api.ErrTermsRequired), errors.As(err, &update):
			s.OnAnswer(batch, nil, err)
			return 0, true
		case errors.As(err, &rateLimited):
			s.OnAnswer(batch, nil, err)
			// Nothing cuts this short, not even Restart.
			select {
			case <-ctx.Done():
			case <-time.After(max(rateLimited.RetryAfter, time.Second) + jitter(time.Second)):
			}
		default:
			s.OnAnswer(batch, nil, err)
			*failures++
			if errors.As(err, &broken) {
				s.broken++
				if limit == 1 && s.Queue.othersDue(batch[0], time.Now()) {
					// Perhaps the site trips over this very kill, so the next try is for another one. This one is
					// put off until every other had its turn: there may be more like it, and they would only take
					// turns with each other.
					turns := time.Duration(len(s.Queue.Waiting()) + 1)
					s.Queue.postpone(batch, time.Now().Add(turns*lastRetry))
					s.blamed = append(s.blamed, batch...)
				}
			}
			return retryDelay(*failures), false
		}
	}

	return 0, false
}

// settle removes the kills the site is done with. Kills it did not mention, or gave an unknown answer for,
// stay and are tried again later.
func (s *Sender) settle(batch []api.Report, results []api.Result) {
	var keys []string
	for _, result := range results {
		if result.Final() {
			keys = append(keys, result.Key)
		}
	}

	s.Queue.postpone(batch, time.Now().Add(lastRetry))
	// If the disk refuses, the kills are sent again after a restart and the site calls them duplicates.
	_ = s.Queue.settled(batch, keys)
	s.OnAnswer(batch, results, nil)
}

func retryDelay(failures int) time.Duration {
	delay := lastRetry
	if failures < 10 {
		delay = min(firstRetry<<(failures-1), lastRetry)
	}

	return min(delay+jitter(delay/2), lastRetry)
}

// jitter keeps all apps from coming back at the same moment after the site was down.
func jitter(limit time.Duration) time.Duration {
	return rand.N(limit)
}
