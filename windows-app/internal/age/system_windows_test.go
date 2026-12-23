package age

import (
	"context"
	"errors"
	"os"
	"testing"
	"time"
)

// Asks this PC. The checks on GitHub let a policy of Windows pretend each age group, and say in AGE_GROUP which answer
// has to come: "unsupported", "unknown" or a group. Without it any answer is good, as long as there is one.
func TestWindowsAnswers(t *testing.T) {
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	begun := time.Now()
	group, err := Ask(ctx)
	t.Logf("answered after %s", time.Since(begun).Round(time.Millisecond))

	switch want := os.Getenv("AGE_GROUP"); {
	case want == "unsupported":
		if !errors.Is(err, ErrUnsupported) || group != Unknown {
			t.Errorf("got %q, %v", group, err)
		}
	case want == "unknown":
		if err != nil || group != Unknown {
			t.Errorf("got %q, %v", group, err)
		}
	case want != "":
		if err != nil || group != Group(want) {
			t.Errorf("got %q, %v, want %q", group, err, want)
		}
	case errors.Is(err, context.DeadlineExceeded):
		t.Error("no answer")
	}
	if len(Country()) != 2 {
		t.Errorf("the country is %q", Country())
	}
}
