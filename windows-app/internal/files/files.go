// Package files writes the app's own small files so that a crash or a power cut never leaves half a file.
package files

import (
	"os"
	"path/filepath"
)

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
