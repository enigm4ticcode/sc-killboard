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

	content, err := os.ReadFile(path)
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
func (q *Queue) Add(reports ...api.Report) error {
	q.mu.Lock()
	defer q.mu.Unlock()

	waiting := make(map[string]bool, len(q.reports))
	for _, report := range q.reports {
		waiting[report.Kill.Key] = true
	}

	added := false
	for _, report := range reports {
		if !waiting[report.Kill.Key] {
			waiting[report.Kill.Key], added = true, true
			q.reports = append(q.reports, report)
		}
	}
	if !added && !q.unsaved {
		return nil
	}

	return q.save()
}

// Remove forgets kills the site is done with.
func (q *Queue) Remove(keys ...string) error {
	q.mu.Lock()
	defer q.mu.Unlock()

	done := make(map[string]bool, len(keys))
	for _, key := range keys {
		done[key] = true
		delete(q.postponed, key)
	}

	var left []api.Report
	for _, report := range q.reports {
		if !done[report.Kill.Key] {
			left = append(left, report)
		}
	}
	if len(left) == len(q.reports) && !q.unsaved {
		return nil
	}
	q.reports = left

	return q.save()
}

// removeOlder forgets kills from before a time and returns their keys.
func (q *Queue) removeOlder(than time.Time) []string {
	var old []string
	for _, report := range q.Waiting() {
		if at, err := time.Parse(time.RFC3339, report.Kill.DestroyedAt); err == nil && at.Before(than) {
			old = append(old, report.Kill.Key)
		}
	}
	// Also without any: a change the disk refused before is tried again. If it still refuses, the next one is.
	_ = q.Remove(old...)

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
