// Package files reads and writes the app's own small files, so that a crash or a power cut never leaves half a file.
package files

import (
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"time"
)

// Another program, such as a backup or a virus scanner, holds a small file for a moment only.
const readTries = 10

var readPause = 300 * time.Millisecond

// Read reads a whole file. When the file is there and cannot be opened, it tries again for a few seconds: the app reads
// its files when Windows starts, and other programs are busy with them at that time.
func Read(path string) ([]byte, error) {
	for try := 1; ; try++ {
		content, err := os.ReadFile(path)
		if err == nil || errors.Is(err, fs.ErrNotExist) || try == readTries {
			return content, err
		}
		time.Sleep(readPause)
	}
}

// WriteAtomic replaces the file at path in one step. Only the current user can read the result.
func WriteAtomic(path string, data []byte) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}

	// CreateTemp makes the file with mode 0600.
	temporary, err := os.CreateTemp(filepath.Dir(path), filepath.Base(path)+".*.tmp")
	if err != nil {
		return err
	}
	defer os.Remove(temporary.Name())

	if _, err = temporary.Write(data); err == nil {
		err = temporary.Sync()
	}
	if closeErr := temporary.Close(); err == nil {
		err = closeErr
	}
	if err != nil {
		return err
	}

	return os.Rename(temporary.Name(), path)
}
