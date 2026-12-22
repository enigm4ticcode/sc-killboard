package gamelog

import (
	"bytes"
	"context"
	"errors"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/files"
)

const (
	// headSize bytes at the start of a log tell it apart from the next one: they hold the launch time.
	headSize  = 256
	chunkSize = 64 << 10
	// maxLine is far above any real line. The rest of a longer line is skipped.
	maxLine = 32 << 10

	// backups is the folder beside Game.log where the game moves the previous log when it starts a new one: at its
	// start, and for each new session in Arena Commander or the universe.
	backups = "logbackups"
	// The previous log is among the newest few files there: it was moved a moment ago.
	newestBackups = 3
	// So many finished logs are searched for the start of the game's current run. Each match in Arena Commander has one,
	// and so has the menu after it, so a long evening makes dozens.
	mostEarlier = 60
	// A game that runs keeps writing. When a log ended this long before the next one began, the game was closed in
	// between, and the older one belongs to another run.
	closedBetween = 12 * time.Hour
	// The game names its program at once and the pilot only when they are logged in. For so long after its first line, a
	// log without a pilot can be that of a game that is still starting.
	stillStarting = 10 * time.Minute
)

// Tailer reads a Game.log as it grows. It opens the file for every Poll and closes it again, because a file
// that stays open can get in the way of the game's log rotation.
type Tailer struct {
	path     string
	head     []byte
	offset   int64
	partial  []byte
	skipping bool
	chunk    []byte
	started  bool   // the logs before this one have been read
	start    looker // what is known about this one until then

	// GameRuns says whether the game is running. Only then it can still be starting.
	GameRuns bool
	// OnHeader gets what a log says about the game itself while Poll waits for the game to start. The lines come again
	// once it reads them. It may be nil.
	OnHeader func(Entry)
}

// NewTailer starts at the beginning of the game's current run, which can be several logs back: the app may be started,
// or updated, in the middle of an evening. The first Poll reads the finished logs of the run, then the file at path.
func NewTailer(path string) *Tailer {
	return &Tailer{path: path, chunk: make([]byte, chunkSize)}
}

// Path is the file being read.
func (t *Tailer) Path() string { return t.path }

// Waits tells whether nothing is read yet, because the game may still be starting: see mayBeStarting.
func (t *Tailer) Waits() bool { return !t.started && t.GameRuns && t.start.mayBeStarting() }

// Poll reads what was added since the last call. onNewLog is called when the game started another log, before
// its first line. onLine gets each complete line without its ending; the bytes are only valid during the call.
func (t *Tailer) Poll(ctx context.Context, onNewLog func(), onLine func(line []byte)) error {
	file, err := files.OpenShared(t.path)
	if err != nil {
		return err
	}
	defer file.Close()

	info, err := file.Stat()
	if err != nil {
		return err
	}

	head := make([]byte, headSize)
	n, err := file.ReadAt(head, 0)
	if err != nil && !errors.Is(err, io.EOF) {
		return err
	}
	head = head[:n]

	if !t.started {
		if info.Size() < t.start.offset {
			t.start = looker{}
		}
		if err := t.start.look(ctx, file); err != nil {
			return err
		}
		if t.Waits() {
			for _, entry := range t.start.header {
				if t.OnHeader != nil {
					t.OnHeader(entry)
				}
			}
			t.start.header = nil

			return nil
		}
		t.readEarlier(ctx, t.start.glimpse, onNewLog, onLine)
		t.head, t.started, t.start = head, true, looker{}
		// That can take a while, and the game may have moved this log away meanwhile: look again.
		return t.Poll(ctx, onNewLog, onLine)
	}

	if info.Size() < t.offset || !bytes.HasPrefix(head, t.head) {
		t.finishPrevious(ctx, onLine)
		t.offset, t.partial, t.skipping = 0, nil, false
		onNewLog()
	}
	t.head = head

	if _, err = file.Seek(t.offset, io.SeekStart); err != nil {
		return err
	}

	for ctx.Err() == nil {
		n, err := file.Read(t.chunk)
		t.offset += int64(n)
		t.split(t.chunk[:n], onLine)

		if errors.Is(err, io.EOF) || (n == 0 && err == nil) {
			return nil
		}
		if err != nil {
			return err
		}
	}

	return ctx.Err()
}

// readEarlier reads the finished logs of the game's current run, oldest first, before the first look at Game.log. The
// game names the pilot, the channel and the version when it starts, and not again for each session. An app that starts
// later finds them only there, together with the kills of the earlier sessions.
//
// Kills the app found before are found again. That does no harm: they keep their keys, so the window lists each one once
// and the site knows them.
func (t *Tailer) readEarlier(ctx context.Context, current glimpse, onNewLog func(), onLine func([]byte)) {
	for _, path := range t.earlier(ctx, current) {
		if ctx.Err() != nil {
			return
		}
		t.readRest(ctx, path, onLine)
		t.partial, t.skipping = nil, false
		onNewLog()
	}
}

// earlier lists the finished logs of the run of the game that the current log belongs to, oldest first.
//
// The run is known to start at the newest log from which on both the pilot and the program have been named. One of the
// two is not enough: a later log may repeat the lines about the program without the pilot, and the pilot may be named
// only in the second log.
//
// When that log is not found, no other is read either. Then nothing tells the logs of this run from those of another,
// which may have had another pilot, and their kills would go to the wrong account. The kills in the current log are held
// until it says who is playing.
func (t *Tailer) earlier(ctx context.Context, current glimpse) []string {
	login, program, nextBegan := current.login, current.program, current.began
	if login && program {
		return nil
	}
	if nextBegan.IsZero() {
		nextBegan = time.Now() // the game has just made it and written nothing yet
	}

	var paths []string
	logs := t.finished()
	for _, log := range logs[:min(len(logs), mostEarlier)] {
		if nextBegan.Sub(log.changed) > closedBetween {
			return nil
		}
		file, err := files.OpenShared(log.path)
		if err != nil {
			return nil // it may be the one that starts the run
		}
		var this looker
		err = this.look(ctx, file)
		file.Close()
		if err != nil {
			return nil
		}
		if this.began.IsZero() {
			continue // some other file
		}

		paths = append(paths, log.path)
		login, program, nextBegan = login || this.login, program || this.program, this.began
		if login && program {
			slices.Reverse(paths)
			return paths
		}
	}

	return nil
}

// glimpse is what tells which run of the game a log belongs to.
type glimpse struct {
	began   time.Time // the time of its first line; zero when no line has one
	login   bool      // it names the pilot, with their number
	program bool      // it names the game's program, whose folder is the channel
	playing bool      // it got further than the menu
}

// mayBeStarting tells whether the log can be the first one of a run whose pilot is not logged in yet. A later log that
// repeats the lines about the program looks the same until its session loads. Which of the two it is decides whether the
// logs before it belong to this run or to another one, perhaps of somebody else, so nothing is read until it is clear.
func (g glimpse) mayBeStarting() bool {
	return g.program && !g.login && !g.playing && time.Since(g.began) < stillStarting
}

// looker gets a glimpse of a log. When the log grows, it goes on where it stopped.
type looker struct {
	glimpse
	header []Entry // the channel and the version of the game
	reader *Tailer // for its lines only; it has no file
	offset int64
}

// look reads until it has seen all of a glimpse, or to the end.
func (seen *looker) look(ctx context.Context, log io.ReadSeeker) (err error) {
	if _, err := log.Seek(seen.offset, io.SeekStart); err != nil {
		return err
	}
	if seen.reader == nil {
		seen.reader = NewTailer("")
	}
	ctx, enough := context.WithCancel(ctx)
	defer enough()
	seen.reader.readToEnd(ctx, log, func(line []byte) {
		if seen.began.IsZero() {
			seen.began, _ = stamp(line)
		}
		// The raw lines, not what Parse makes of them: when a patch rewords the rest of the login line, its run still
		// starts here and not in an older one.
		seen.login = seen.login || bytes.Contains(line, []byte("<AccountLoginCharacterStatus_Character>"))
		seen.program = seen.program || bytes.Contains(line, []byte("> Executable: "))
		if entry, ok := Parse(line); ok {
			switch event := entry.Event.(type) {
			case Installation, FileVersion, Branch:
				seen.header = append(seen.header, entry)
			case Mode:
				seen.playing = seen.playing || event.Rules != "SC_Frontend"
			}
		}
		if seen.login && seen.program {
			enough()
		}
	})
	seen.offset, err = log.Seek(0, io.SeekCurrent)

	return err
}

// finishPrevious reads what the game wrote into the previous log after the last Poll, from its copy in logbackups.
// A kill a moment before the game started a new log is among those lines. Without the copy they are lost.
func (t *Tailer) finishPrevious(ctx context.Context, onLine func([]byte)) {
	if len(t.head) == 0 {
		return
	}

	found := slices.DeleteFunc(t.finished(), func(log finishedLog) bool { return log.size < t.offset })
	for _, log := range found[:min(len(found), newestBackups)] {
		if t.readRest(ctx, log.path, onLine) {
			return
		}
	}
}

// finishedLog is a log in logbackups.
type finishedLog struct {
	path    string
	size    int64
	changed time.Time
}

// finished lists the logs in logbackups, newest first, by the time they were last written: moving a file does not change
// it. Their names hold a date too, but in words and in the PC's own time. Without the folder there are none.
func (t *Tailer) finished() []finishedLog {
	folder := filepath.Join(filepath.Dir(t.path), backups)
	entries, err := os.ReadDir(folder)
	if err != nil {
		return nil
	}
	var logs []finishedLog
	for _, entry := range entries {
		if entry.IsDir() || !strings.EqualFold(filepath.Ext(entry.Name()), ".log") {
			continue
		}
		if info, err := entry.Info(); err == nil {
			logs = append(logs, finishedLog{filepath.Join(folder, entry.Name()), info.Size(), info.ModTime()})
		}
	}
	slices.SortFunc(logs, func(a, b finishedLog) int { return b.changed.Compare(a.changed) })

	return logs
}

// readRest reads a copy of the previous log from where Poll stopped, if it is that log: it starts with the same bytes.
func (t *Tailer) readRest(ctx context.Context, path string, onLine func([]byte)) bool {
	file, err := files.OpenShared(path)
	if err != nil {
		return false
	}
	defer file.Close()

	head := make([]byte, len(t.head))
	if _, err := io.ReadFull(file, head); err != nil || !bytes.Equal(head, t.head) {
		return false
	}
	if _, err := file.Seek(t.offset, io.SeekStart); err != nil {
		return false
	}
	t.readToEnd(ctx, file, onLine)

	return true
}

// readToEnd reads the rest of a finished log. Its last line counts even without a line ending.
func (t *Tailer) readToEnd(ctx context.Context, log io.Reader, onLine func([]byte)) {
	for ctx.Err() == nil {
		n, err := log.Read(t.chunk)
		t.split(t.chunk[:n], onLine)
		if err != nil || n == 0 {
			break
		}
	}
	if len(t.partial) > 0 && !t.skipping {
		emit(t.partial, onLine)
	}
}

// split hands out the complete lines in data and keeps an unfinished last line for the next call.
func (t *Tailer) split(data []byte, onLine func([]byte)) {
	for {
		end := bytes.IndexByte(data, '\n')
		if end < 0 {
			break
		}

		line := data[:end]
		if len(t.partial) > 0 {
			line = append(t.partial, line...)
			t.partial = line[:0]
		}
		if !t.skipping && len(line) <= maxLine {
			emit(line, onLine)
		}
		t.skipping = false
		data = data[end+1:]
	}

	if t.skipping || len(t.partial)+len(data) > maxLine {
		t.partial, t.skipping = t.partial[:0], true
		return
	}
	t.partial = append(t.partial, data...)
}

func emit(line []byte, onLine func([]byte)) {
	line = bytes.TrimSuffix(line, []byte("\r"))
	if !utf8.Valid(line) {
		line = bytes.ToValidUTF8(line, []byte("\uFFFD"))
	}
	onLine(line)
}
