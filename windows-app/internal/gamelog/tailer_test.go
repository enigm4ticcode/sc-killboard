package gamelog

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"reflect"
	"runtime"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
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

// The game moves the finished log into logbackups and starts a new one, at its start and for each session. What it
// wrote into the old one after the last look is read from that copy, before the new log begins.
func TestTailerFinishesThePreviousLogFromItsCopy(t *testing.T) {
	folder := t.TempDir()
	path := filepath.Join(folder, "Game.log")
	copies := filepath.Join(folder, "logbackups")
	if err := os.Mkdir(copies, 0o700); err != nil {
		t.Fatal(err)
	}
	tailer := NewTailer(path)

	write(t, path, "session 1 started\nfirst\nhalf a ", 0)
	expect(t, poll(t, tailer), "session 1 started", "first")

	// Written after the last look, then moved away; an older copy and another program's file lie beside it.
	write(t, filepath.Join(copies, "Game Build(1) older.log"), "session 0 started\nsomething else entirely\n", 0)
	write(t, filepath.Join(copies, "notes.txt"), "session 1 started\nfirst\nhalf a ", 0)
	write(t, path, "line\nthe kill\nno line ending", os.O_APPEND)
	if err := os.Rename(path, filepath.Join(copies, "Game Build(1) newest.log")); err != nil {
		t.Fatal(err)
	}
	write(t, path, "session 2 started\n", 0)
	expect(t, poll(t, tailer), "half a line", "the kill", "no line ending", "NEW", "session 2 started")

	// Without a copy, the new log simply begins.
	write(t, path, "session 3 started\n", os.O_TRUNC)
	expect(t, poll(t, tailer), "NEW", "session 3 started")
}

// The lines that tell which run of the game a log belongs to.
var (
	program = `Executable: C:\Games\StarCitizen\LIVE\Bin64\StarCitizen.exe`
	login   = fakegame.Login(fakegame.Vex)
	menu    = fakegame.Mode("SC_Frontend")
	playing = fakegame.Mode("SC_Default")
)

// stamped makes lines of the texts, with the game's time stamp.
func stamped(at time.Time, texts ...string) string {
	var log strings.Builder
	for _, text := range texts {
		log.WriteString(fakegame.Line(at, text))
	}

	return log.String()
}

// moved puts a finished log into logbackups, last written at a time.
func moved(t *testing.T, path, name, content string, changed time.Time) {
	t.Helper()
	folder := filepath.Join(filepath.Dir(path), "logbackups")
	if err := os.MkdirAll(folder, 0o700); err != nil {
		t.Fatal(err)
	}
	write(t, filepath.Join(folder, name), content, os.O_TRUNC)
	if err := os.Chtimes(filepath.Join(folder, name), changed, changed); err != nil {
		t.Fatal(err)
	}
}

// texts are the lines of a Poll without their time stamps.
func texts(lines []string) []string {
	for i, line := range lines {
		if Stamped([]byte(line)) {
			lines[i] = line[len("<"+timeLayout+"> "):]
		}
	}

	return lines
}

// The app may be started, or updated, when the game is several logs into its run. The pilot and the channel are named at
// the start of the run, and kills of the earlier sessions are in those logs too.
func TestTailerStartsWithTheFirstLogOfTheRun(t *testing.T) {
	now := time.Now()
	for name, test := range map[string]struct {
		earlier [][]string // from the newest to the oldest, half an hour each
		current []string
		want    []string
	}{
		"the first log of a run":   {[][]string{{program, login, "older"}}, []string{program, login, "now"}, []string{program, login, "now"}},
		"named once":               {[][]string{{"second"}, {program, login, "first"}, {program, login, "older"}}, []string{"now"}, []string{program, login, "first", "NEW", "second", "NEW", "now"}},
		"the program in every log": {[][]string{{program, "second"}, {program, login, "first"}, {program, login, "older"}}, []string{program, playing, "now"}, []string{program, login, "first", "NEW", program, "second", "NEW", program, playing, "now"}},
		"the pilot in the second":  {[][]string{{login, "second"}, {program, "first"}, {program, login, "older"}}, []string{"now"}, []string{program, "first", "NEW", login, "second", "NEW", "now"}},
		"the pilot in every log":   {[][]string{{login, "second"}, {program, login, "first"}, {"older"}}, []string{login, "now"}, []string{program, login, "first", "NEW", login, "second", "NEW", login, "now"}},
		"the pilot nowhere":        {[][]string{{"second"}, {program, "first"}}, []string{"now"}, []string{"now"}},
		"the program nowhere":      {[][]string{{"second"}, {login, "first"}}, []string{"now"}, []string{"now"}},
		"nothing written yet":      {[][]string{{"second"}, {program, login, "first"}}, nil, []string{program, login, "first", "NEW", "second", "NEW"}},
		"no earlier logs":          {nil, []string{"now"}, []string{"now"}},
		"too many logs":            {slices.Concat(slices.Repeat([][]string{{"later"}}, mostEarlier), [][]string{{program, login}}), []string{"now"}, []string{"now"}},
	} {
		t.Run(name, func(t *testing.T) {
			path := filepath.Join(t.TempDir(), "Game.log")
			for i, log := range test.earlier {
				end := now.Add(-time.Duration(i) * 30 * time.Minute)
				// Their names are in another order than their times.
				moved(t, path, fmt.Sprintf("Game Build(1) %d.log", (i+3)%5+i/5*5), stamped(end.Add(-30*time.Minute), log...), end)
			}
			moved(t, path, "notes.log", "what somebody wrote\n", now.Add(-time.Minute))
			write(t, path, stamped(now, test.current...), 0)

			tailer := NewTailer(path)
			expect(t, texts(poll(t, tailer)), test.want...)

			// From then on only what is new is read.
			write(t, path, stamped(now, "later"), os.O_APPEND)
			expect(t, texts(poll(t, tailer)), "later")
		})
	}
}

// Logs of another run are not read, even when only they name a pilot: it may be somebody else.
func TestTailerLeavesOtherRunsAlone(t *testing.T) {
	now := time.Now()
	path := filepath.Join(t.TempDir(), "Game.log")
	yesterday := now.Add(-20 * time.Hour)
	moved(t, path, "yesterday.log", stamped(yesterday.Add(-time.Hour), program, login, "a kill"), yesterday)
	write(t, path, stamped(now, program, playing, "no pilot yet"), 0)
	expect(t, texts(poll(t, NewTailer(path))), program, playing, "no pilot yet")

	// However long a session is, the run goes on: the next log began when the one before it ended.
	long := filepath.Join(t.TempDir(), "Game.log")
	moved(t, long, "first.log", stamped(yesterday.Add(-time.Hour), program, login, "a kill"), yesterday)
	moved(t, long, "long.log", stamped(yesterday, "all night"), now.Add(-time.Minute))
	write(t, long, stamped(now, "the next session"), 0)
	expect(t, texts(poll(t, NewTailer(long))), program, login, "a kill", "NEW", "all night", "NEW", "the next session")

	if runtime.GOOS == "windows" || os.Geteuid() == 0 {
		return // there the mode of a file does not keep anybody from reading it
	}
	// A log Windows does not let the app open may be the one that starts the run.
	blocked := filepath.Join(t.TempDir(), "Game.log")
	moved(t, blocked, "older.log", stamped(now, program, login, "a kill"), now.Add(-time.Hour))
	moved(t, blocked, "blocked.log", stamped(now, program, login), now.Add(-time.Minute))
	if err := os.Chmod(filepath.Join(filepath.Dir(blocked), "logbackups", "blocked.log"), 0); err != nil {
		t.Fatal(err)
	}
	write(t, blocked, stamped(now, "now"), 0)
	expect(t, texts(poll(t, NewTailer(blocked))), "now")
}

// The app may be opened while the game starts. Its log then names the program and not yet the pilot, like that of a later
// session, but the logs before it are those of another run, perhaps of another pilot an hour ago.
func TestTailerWaitsUntilTheGameHasStarted(t *testing.T) {
	now := time.Now()
	start := func(t *testing.T, began time.Time) (path string, tailer *Tailer) {
		path = filepath.Join(t.TempDir(), "Game.log")
		moved(t, path, "before.log", stamped(now.Add(-2*time.Hour), program, login, "a kill"), now.Add(-time.Hour))
		write(t, path, stamped(began, program, menu), 0)
		tailer = NewTailer(path)
		tailer.GameRuns = true

		return path, tailer
	}

	t.Run("the pilot logs in", func(t *testing.T) {
		path, tailer := start(t, now)
		expect(t, poll(t, tailer))
		write(t, path, stamped(now, "still loading"), os.O_APPEND)
		expect(t, poll(t, tailer))
		other := fakegame.Login(fakegame.Maru)
		write(t, path, stamped(now, other), os.O_APPEND)
		expect(t, texts(poll(t, tailer)), program, menu, "still loading", other)
	})
	t.Run("it was a later session", func(t *testing.T) {
		path, tailer := start(t, now)
		expect(t, poll(t, tailer))
		write(t, path, stamped(now, playing), os.O_APPEND)
		expect(t, texts(poll(t, tailer)), program, login, "a kill", "NEW", program, menu, playing)
	})
	t.Run("a menu for a long time", func(t *testing.T) {
		_, tailer := start(t, now.Add(-stillStarting-time.Second))
		expect(t, texts(poll(t, tailer)), program, login, "a kill", "NEW", program, menu)
	})
	t.Run("the game is closed", func(t *testing.T) {
		_, tailer := start(t, now)
		tailer.GameRuns = false
		expect(t, texts(poll(t, tailer)), program, login, "a kill", "NEW", program, menu)
	})
	t.Run("what the log says about the game", func(t *testing.T) {
		_, tailer := start(t, now)
		var told []any
		tailer.OnHeader = func(entry Entry) { told = append(told, entry.Event) }
		expect(t, poll(t, tailer))
		expect(t, poll(t, tailer))
		if !reflect.DeepEqual(told, []any{Installation{"LIVE"}}) {
			t.Fatalf("got %+v", told)
		}
	})
	t.Run("a line in two parts", func(t *testing.T) {
		path, tailer := start(t, now)
		line := stamped(now, login)
		write(t, path, line[:60], os.O_APPEND)
		expect(t, poll(t, tailer))
		write(t, path, line[60:], os.O_APPEND)
		expect(t, texts(poll(t, tailer)), program, menu, login)
	})
	t.Run("the game was started again", func(t *testing.T) {
		path, tailer := start(t, now)
		expect(t, poll(t, tailer))
		write(t, path, stamped(now, login), os.O_TRUNC)
		expect(t, texts(poll(t, tailer)), program, login, "a kill", "NEW", login)
	})
}

// Long logs take a while to read, and the game does not wait: it starts its next log meanwhile.
func TestTailerReadsALogThatIsMovedWhileItReadsTheEarlierOnes(t *testing.T) {
	now := time.Now()
	path := filepath.Join(t.TempDir(), "Game.log")
	moved(t, path, "first.log", stamped(now, program, login, "first"), now.Add(-time.Minute))
	write(t, path, stamped(now, "second"), 0)

	var got []string
	tailer := NewTailer(path)
	err := tailer.Poll(context.Background(), func() { got = append(got, "NEW") }, func(line []byte) {
		got = append(got, string(line))
		if len(got) > 1 {
			return
		}
		write(t, path, stamped(now, "the end of the second"), os.O_APPEND)
		if err := os.Rename(path, filepath.Join(filepath.Dir(path), "logbackups", "second.log")); err != nil {
			t.Fatal(err)
		}
		write(t, path, stamped(now, "third"), 0)
	})
	if err != nil {
		t.Fatal(err)
	}
	expect(t, texts(got), program, login, "first", "NEW", "second", "the end of the second", "NEW", "third")
	expect(t, poll(t, tailer))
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
