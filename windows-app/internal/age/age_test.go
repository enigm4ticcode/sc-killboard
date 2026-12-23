package age

import (
	"math"
	"testing"
	"time"
)

func TestTheRangesOfWindowsAreSorted(t *testing.T) {
	for _, c := range []struct {
		lower, upper int32
		want         Group
	}{
		{0, 0, Unknown}, {0, 9, Child}, {10, 12, Child}, {13, 15, Minor}, {16, 17, Minor}, {18, math.MaxInt32, Adult},
		// Nothing Windows says today. An answer the app does not understand says nothing about the person.
		{10, 15, Unknown}, {16, 20, Unknown}, {-1, 12, Unknown}, {12, 10, Unknown},
	} {
		if got := groupOf(c.lower, c.upper); got != c.want {
			t.Errorf("%d to %d is %q, want %q", c.lower, c.upper, got, c.want)
		}
	}
}

func TestOnlyWhomTheLawMeansIsAsked(t *testing.T) {
	before, after := Since.Add(-time.Second), Since
	for _, c := range []struct {
		now     time.Time
		country string
		want    bool
	}{{after, "US", true}, {after.AddDate(3, 0, 0), "US", true}, {before, "US", false}, {after, "DE", false}, {after, "", false}} {
		if got := Required(c.now, c.country); got != c.want {
			t.Errorf("%s in %q: %v, want %v", c.now, c.country, got, c.want)
		}
	}
}
