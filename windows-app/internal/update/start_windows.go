package update

import (
	"os/exec"
	"syscall"

	"golang.org/x/sys/windows"
)

// Supported tells whether the app can install an update itself on this system.
const Supported = true

// Start runs a downloaded installer without questions (/S, build/installer.nsi). It needs no administrator: the app
// is installed for one person. The installer closes this app (--quit), puts the new version in place and starts it.
// done receives the end of the installer; if this app still runs by then, the update failed.
//
// The file was written by the app, not by a browser, so it carries no mark of the internet and Windows SmartScreen
// does not stop it the way it stops a downloaded installer that is opened by hand.
func Start(path string) (done <-chan error, err error) {
	// The installer has to outlive the app it closes. A job the app may run in could end it together with the app,
	// so it leaves that job where the job allows it.
	command := installer(path, windows.CREATE_NEW_PROCESS_GROUP|windows.CREATE_BREAKAWAY_FROM_JOB)
	if err := command.Start(); err != nil {
		command = installer(path, windows.CREATE_NEW_PROCESS_GROUP)
		if err := command.Start(); err != nil {
			return nil, err
		}
	}

	finished := make(chan error, 1)
	go func() { finished <- command.Wait() }()

	return finished, nil
}

func installer(path string, flags uint32) *exec.Cmd {
	command := exec.Command(path, "/S")
	command.SysProcAttr = &syscall.SysProcAttr{CreationFlags: flags}

	return command
}
