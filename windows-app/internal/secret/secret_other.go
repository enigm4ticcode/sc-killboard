//go:build !windows

package secret

import (
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"strings"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/files"
)

type file struct{ path string }

// New returns the store for one killboard. A token never goes to another host than the one it came from.
func New(folder, host string) Store {
	return file{path: filepath.Join(folder, "token-"+strings.ReplaceAll(host, ":", "-"))}
}

func (f file) Load() (string, error) {
	content, err := os.ReadFile(f.path)
	if errors.Is(err, fs.ErrNotExist) {
		return "", nil
	}

	return string(content), err
}

func (f file) Save(token string) error { return files.WriteAtomic(f.path, []byte(token)) }

func (f file) Delete() error {
	err := os.Remove(f.path)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}

	return err
}
