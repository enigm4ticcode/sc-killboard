package update

import (
	"errors"
	"os"
	"os/exec"
	"slices"
	"testing"
	"time"
)

const playInstaller = "SC_KILLBOARD_PLAY_INSTALLER"

// TestMain lets this test program stand in for the installer: started with the variable set, it ends at once and
// tells by its exit code whether it was asked to install without questions.
func TestMain(m *testing.M) {
	if os.Getenv(playInstaller) != "" {
		if slices.Equal(os.Args[1:], []string{"/S"}) {
			os.Exit(3)
		}
		os.Exit(4)
	}
	os.Exit(m.Run())
}

func TestStartRunsTheInstallerWithoutQuestionsAndHearsItsEnd(t *testing.T) {
	t.Setenv(playInstaller, "1")

	done, err := Start(os.Args[0])
	if err != nil {
		t.Fatal(err)
	}

	select {
	case err := <-done:
		var exit *exec.ExitError
		if !errors.As(err, &exit) || exit.ExitCode() != 3 {
			t.Fatalf("the installer ended with %v, want exit code 3 (it was started with /S)", err)
		}
	case <-time.After(time.Minute):
		t.Fatal("the end of the installer was never heard")
	}
}
