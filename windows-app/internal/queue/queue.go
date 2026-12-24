// Package queue keeps finished kills on disk until the site has them, so none is lost when the PC is offline,
// restarts or crashes.
package queue

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"slices"
	"sync"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/api"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/files"
)

// Queue is the list of kills the site does not have yet, oldest first.
type Queue struct {
	path string

	mu        sync.Mutex
	reports   []api.Report
	postponed map[string]time.Time // key of a kill: not before this time
	unsaved   bool                 // the disk refused the last change
}

// Open reads the kills that were waiting when the app stopped. A file that cannot be read as a queue is kept
// beside the new one and its kills are lost to the app, unless the current Game.log still has them.
func Open(path string) (*Queue, error) {
	q := &Queue{path: path, postponed: map[string]time.Time{}}

	content, err := files.Read(path)
	if errors.Is(err, fs.ErrNotExist) {
		return q, nil
	}
	if err != nil {
		return nil, err
	}

	if err := json.Unmarshal(content, &q.reports); err != nil {
		q.reports = nil
		if err := os.Rename(path, path+".broken"); err != nil {
			return nil, fmt.Errorf("set the broken queue aside: %w", err)
		}
	}

	return q, nil
}

// Add puts kills at the end, except the ones already waiting. They stay in memory even if the disk is full.
//
// One exception: a report that says the pilot had been at the ship's controls takes the place of the same explosion
// waiting as a kill. An older version of the app can have left it there, and the site must not hear of it as a kill.
func (q *Queue) Add(reports ...api.Report) error {
	q.mu.Lock()
	defer q.mu.Unlock()

	waiting := make(map[string]int, len(q.reports))
	for i, report := range q.reports {
		waiting[report.Kill.Key] = i
	}

	changed := false
	for _, report := range reports {
		at, known := waiting[report.Kill.Key]
		switch {
		case !known:
			waiting[report.Kill.Key], changed = len(q.reports), true
			q.reports = append(q.reports, report)
		case report.Kill.AtControls && !q.reports[at].Kill.AtControls:
			q.reports[at], changed = report, true
		}
	}
	if !changed && !q.unsaved {
		return nil
	}

	return q.save()
}

// Remove forgets kills the site is done with.
func (q *Queue) Remove(keys ...string) error { return q.remove(keys, nil) }

// settled forgets the kills of a request that the site is done with. One stays, and is due at once: a kill that
// turned out to be the pilot's own doing while the request was on its way (Add). The site has it as a kill.
func (q *Queue) settled(sent []api.Report, keys []string) error { return q.remove(keys, sent) }

func (q *Queue) remove(keys []string, sent []api.Report) error {
	q.mu.Lock()
	defer q.mu.Unlock()

	done := make(map[string]bool, len(keys))
	for _, key := range keys {
		done[key] = true
		delete(q.postponed, key)
	}
	sentAsKill := make(map[string]bool, len(sent))
	for _, report := range sent {
		sentAsKill[report.Kill.Key] = !report.Kill.AtControls
	}

	var left []api.Report
	for _, report := range q.reports {
		if !done[report.Kill.Key] || report.Kill.AtControls && sentAsKill[report.Kill.Key] {
			left = append(left, report)
		}
	}
	if len(left) == len(q.reports) && !q.unsaved {
		return nil
	}
	q.reports = left

	return q.save()
}

// removeOlder forgets kills from before a time and returns them.
func (q *Queue) removeOlder(than time.Time) []api.Report {
	var old []api.Report
	var keys []string
	for _, report := range q.Waiting() {
		if at, err := time.Parse(time.RFC3339, report.Kill.DestroyedAt); err == nil && at.Before(than) {
			old, keys = append(old, report), append(keys, report.Kill.Key)
		}
	}
	// Also without any: a change the disk refused before is tried again. If it still refuses, the next one is.
	_ = q.Remove(keys...)

	return old
}

// Waiting returns a copy of all waiting kills.
func (q *Queue) Waiting() []api.Report {
	q.mu.Lock()
	defer q.mu.Unlock()

	return append([]api.Report(nil), q.reports...)
}

// next returns the oldest kills that may be sent now and fit in one request. Without any, wait is the time
// until the first postponed one is due, or 0 if nothing is waiting at all.
func (q *Queue) next(now time.Time, limit int) (batch []api.Report, wait time.Duration) {
	q.mu.Lock()
	defer q.mu.Unlock()

	for _, report := range q.reports {
		if due := q.postponed[report.Kill.Key]; due.After(now) {
			if left := due.Sub(now); wait == 0 || left < wait {
				wait = left
			}
			continue
		}
		if len(batch) < limit && (len(batch) == 0 || batch[0].SameRequest(report)) {
			batch = append(batch, report)
		}
	}

	return batch, wait
}

// othersDue tells whether any other kill may be sent now.
func (q *Queue) othersDue(than api.Report, now time.Time) bool {
	q.mu.Lock()
	defer q.mu.Unlock()

	return slices.ContainsFunc(q.reports, func(report api.Report) bool {
		return report.Kill.Key != than.Kill.Key && !q.postponed[report.Kill.Key].After(now)
	})
}

// postpone keeps kills from being sent before a time.
func (q *Queue) postpone(reports []api.Report, until time.Time) {
	q.mu.Lock()
	defer q.mu.Unlock()

	for _, report := range reports {
		q.postponed[report.Kill.Key] = until
	}
}

// hasten makes postponed kills due at a time, unless they are before it.
func (q *Queue) hasten(reports []api.Report, latest time.Time) {
	q.mu.Lock()
	defer q.mu.Unlock()

	for _, report := range reports {
		if q.postponed[report.Kill.Key].After(latest) {
			q.postponed[report.Kill.Key] = latest
		}
	}
}

// clearPostponed makes every kill due.
func (q *Queue) clearPostponed() {
	q.mu.Lock()
	defer q.mu.Unlock()
	clear(q.postponed)
}

func (q *Queue) save() error {
	content, err := json.Marshal(q.reports)
	if err == nil {
		err = files.WriteAtomic(q.path, content)
	}
	q.unsaved = err != nil

	return err
}
