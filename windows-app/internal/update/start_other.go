//go:build !windows

package update

import "errors"

// Supported tells whether the app can install an update itself on this system. Elsewhere than on Windows (the Mac
// build is for testing) the person downloads it from the website.
const Supported = false

// Start is only for Windows.
func Start(string) (<-chan error, error) {
	return nil, errors.New("this system installs updates by hand")
}
