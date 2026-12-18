//go:build !windows

package files

import "os"

// OpenShared reads a file the game is writing to. Only Windows needs more than os.Open for that.
func OpenShared(path string) (*os.File, error) {
	return os.Open(path)
}
