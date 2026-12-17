package gamelog

import (
	"bytes"
	"context"
	"errors"
	"io"
	"unicode/utf8"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/files"
)

const (
	// headSize bytes at the start of a log tell it apart from the next one: they hold the launch time.
	headSize  = 256
	chunkSize = 64 << 10
	// maxLine is far above any real line. The rest of a longer line is skipped.
	maxLine = 32 << 10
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
