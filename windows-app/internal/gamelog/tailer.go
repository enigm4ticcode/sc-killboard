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
}

// NewTailer starts at the beginning of the file: the app may be started in the middle of a session.
func NewTailer(path string) *Tailer {
	return &Tailer{path: path, chunk: make([]byte, chunkSize)}
}

// Path is the file being read.
func (t *Tailer) Path() string { return t.path }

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

// finishPrevious reads what the game wrote into the previous log after the last Poll, from its copy in logbackups.
// A kill a moment before the game started a new log is among those lines. Without the copy they are lost.
func (t *Tailer) finishPrevious(ctx context.Context, onLine func([]byte)) {
	if t.offset == 0 || len(t.head) == 0 {
		return
	}

	folder := filepath.Join(filepath.Dir(t.path), backups)
	entries, err := os.ReadDir(folder)
	if err != nil {
		return
	}
	type candidate struct {
		path    string
		changed time.Time
	}
	var found []candidate
	for _, entry := range entries {
		if entry.IsDir() || !strings.EqualFold(filepath.Ext(entry.Name()), ".log") {
			continue
		}
		info, err := entry.Info()
		if err != nil || info.Size() < t.offset {
			continue
		}
		found = append(found, candidate{filepath.Join(folder, entry.Name()), info.ModTime()})
	}
	slices.SortFunc(found, func(a, b candidate) int { return b.changed.Compare(a.changed) })

	for _, c := range found[:min(len(found), newestBackups)] {
		if t.readRest(ctx, c.path, onLine) {
			return
		}
	}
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

	for ctx.Err() == nil {
		n, err := file.Read(t.chunk)
		t.split(t.chunk[:n], onLine)
		if err != nil || n == 0 {
			break
		}
	}
	// The log is finished: its last line counts even without a line ending.
	if len(t.partial) > 0 && !t.skipping {
		emit(t.partial, onLine)
	}

	return true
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
