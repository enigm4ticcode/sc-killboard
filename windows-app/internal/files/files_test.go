package files

import (
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"runtime"
	"testing"
	"time"
)

func TestReadWaitsForAFileThatAnotherProgramHolds(t *testing.T) {
	usual := readPause
	readPause = 20 * time.Millisecond
	t.Cleanup(func() { readPause = usual })

	path := filepath.Join(t.TempDir(), "data.json")
	if _, err := Read(path); !errors.Is(err, fs.ErrNotExist) {
		t.Fatalf("without a file: got %v", err)
	}

	// A folder in its place cannot be read as a file either, on every system.
	if err := os.Mkdir(path, 0o700); err != nil {
		t.Fatal(err)
	}
	if _, err := Read(path); err == nil || errors.Is(err, fs.ErrNotExist) {
		t.Fatalf("a file that stays unreadable: got %v", err)
	}

	if runtime.GOOS == "windows" || os.Geteuid() == 0 {
		return // there the mode of a file does not keep anybody from reading it
	}
	path = filepath.Join(t.TempDir(), "data.json")
	if err := os.WriteFile(path, []byte("content"), 0o000); err != nil {
		t.Fatal(err)
	}
	time.AfterFunc(2*readPause, func() { _ = os.Chmod(path, 0o600) })
	if got, err := Read(path); err != nil || string(got) != "content" {
		t.Fatalf("got %q, %v", got, err)
	}
}

func TestWriteAtomicReplacesTheFileAndLeavesNothingElse(t *testing.T) {
	path := filepath.Join(t.TempDir(), "new folder", "data.json")

	for _, content := range []string{"first, longer content", "second"} {
		if err := WriteAtomic(path, []byte(content)); err != nil {
			t.Fatal(err)
		}
		got, err := os.ReadFile(path)
		if err != nil || string(got) != content {
			t.Fatalf("got %q, %v; want %q", got, err, content)
		}
	}

	entries, err := os.ReadDir(filepath.Dir(path))
	if err != nil || len(entries) != 1 {
		t.Fatalf("temporary files were left behind: %v, %v", entries, err)
	}

	if info, _ := os.Stat(path); runtime.GOOS != "windows" && info.Mode().Perm() != 0o600 {
		t.Fatalf("mode is %v, want 0600", info.Mode().Perm())
	}
}

func TestWriteAtomicReportsAFolderItCannotUse(t *testing.T) {
	blocked := filepath.Join(t.TempDir(), "file")
	if err := os.WriteFile(blocked, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := WriteAtomic(filepath.Join(blocked, "data.json"), nil); err == nil {
		t.Fatal("expected an error: the parent is a file")
	}
}
