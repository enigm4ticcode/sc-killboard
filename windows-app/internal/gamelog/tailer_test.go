package gamelog

import (
	"context"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
)

// poll returns the lines of one Poll; "NEW" marks a new log.
func poll(t *testing.T, tailer *Tailer) []string {
	t.Helper()
	var got []string
	err := tailer.Poll(context.Background(), func() { got = append(got, "NEW") }, func(line []byte) { got = append(got, string(line)) })
	if err != nil {
		t.Fatal(err)
	}

	return got
}

func write(t *testing.T, path, content string, flag int) {
	t.Helper()
	file, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|flag, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	defer file.Close()
	if _, err := file.WriteString(content); err != nil {
		t.Fatal(err)
	}
}

func expect(t *testing.T, got []string, want ...string) {
	t.Helper()
	if !(len(got) == 0 && len(want) == 0) && !reflect.DeepEqual(got, want) {
		t.Fatalf("got  %q\nwant %q", got, want)
	}
}

func TestTailerFollowsAGrowingFile(t *testing.T) {
	path := filepath.Join(t.TempDir(), "Game.log")
	tailer := NewTailer(path)

	write(t, path, "already here\r\nmixed endings\n", 0)
	expect(t, poll(t, tailer), "already here", "mixed endings")
	expect(t, poll(t, tailer))

	write(t, path, "half a ", os.O_APPEND)
	expect(t, poll(t, tailer))
	write(t, path, "line\r", os.O_APPEND)
	expect(t, poll(t, tailer))
	write(t, path, "\n\nnext\r\n", os.O_APPEND)
	expect(t, poll(t, tailer), "half a line", "", "next")
}

func TestTailerStartsAgainWithANewLog(t *testing.T) {
	path := filepath.Join(t.TempDir(), "Game.log")
	tailer := NewTailer(path)

	write(t, path, "started at 1\nold\nunfinish", 0)
	expect(t, poll(t, tailer), "started at 1", "old")

	write(t, path, "started at 2\n", os.O_TRUNC)
	expect(t, poll(t, tailer), "NEW", "started at 2")

	// A new log that is already longer than the old one is only recognised by its first line.
	write(t, path, "started at 3\nand much longer than before\n", os.O_TRUNC)
	expect(t, poll(t, tailer), "NEW", "started at 3", "and much longer than before")

	write(t, path, "", os.O_TRUNC)
	expect(t, poll(t, tailer), "NEW")
	write(t, path, "started at 4\n", os.O_APPEND)
	expect(t, poll(t, tailer), "started at 4")
}

func TestTailerSurvivesAMissingFile(t *testing.T) {
	path := filepath.Join(t.TempDir(), "Game.log")
	tailer := NewTailer(path)

	err := tailer.Poll(context.Background(), func() {}, func([]byte) {})
	if !errors.Is(err, fs.ErrNotExist) {
		t.Fatalf("got %v", err)
	}

	write(t, path, "one\n", 0)
	expect(t, poll(t, tailer), "one")

	if err := os.Rename(path, path+".backup"); err != nil {
		t.Fatal(err)
	}
	if err := tailer.Poll(context.Background(), func() {}, func([]byte) {}); !errors.Is(err, fs.ErrNotExist) {
		t.Fatalf("got %v", err)
	}
	write(t, path, "two\n", 0)
	expect(t, poll(t, tailer), "NEW", "two")
}

func TestTailerHandlesBrokenTextAndVeryLongLines(t *testing.T) {
	path := filepath.Join(t.TempDir(), "Game.log")
	tailer := NewTailer(path)

	write(t, path, "bad \xff\xfe byte\n"+strings.Repeat("x", 3*chunkSize)+"\nafter\n"+strings.Repeat("y", maxLine)+"\n", 0)
	expect(t, poll(t, tailer), "bad \uFFFD byte", "after", strings.Repeat("y", maxLine))

	// The same when the long line arrives in pieces.
	for range 5 {
		write(t, path, strings.Repeat("z", maxLine/2), os.O_APPEND)
		expect(t, poll(t, tailer))
	}
	if len(tailer.partial) > maxLine {
		t.Fatalf("%d bytes of a skipped line are kept", len(tailer.partial))
	}
	write(t, path, "\nend\n", os.O_APPEND)
	expect(t, poll(t, tailer), "end")
}

func TestTailerReadsLinesAcrossChunks(t *testing.T) {
	path := filepath.Join(t.TempDir(), "Game.log")
	var want []string
	for n := range 5000 {
		want = append(want, strings.Repeat(string(rune('a'+n%26)), n%97))
	}
	write(t, path, strings.Join(want, "\r\n")+"\r\n", 0)
	expect(t, poll(t, NewTailer(path)), want...)
}

func TestTailerStopsWhenAsked(t *testing.T) {
	path := filepath.Join(t.TempDir(), "Game.log")
	write(t, path, strings.Repeat("line\n", 100_000), 0)
	ctx, cancel := context.WithCancel(context.Background())
	lines := 0
	err := NewTailer(path).Poll(ctx, func() {}, func([]byte) { lines++; cancel() })
	if !errors.Is(err, context.Canceled) || lines >= 100_000 {
		t.Fatalf("read %d lines, %v", lines, err)
	}
}
