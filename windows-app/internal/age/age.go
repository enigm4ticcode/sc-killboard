// Package age asks Windows for the age group of the person who uses this PC, as California's Digital Age Assurance Act
// (Civil Code 1798.500 to 1798.504) requires of an app in an app store from 2027 on. Windows takes it from the person's
// Microsoft account and answers with a group, never with an age or a date of birth.
//
// The answer decides what the app does, and that is all: it is not saved, not logged and not sent anywhere. The law
// forbids to ask where it is not required, to ask for more than this, to pass the answer on to others, and to prompt
// anybody to change their age in Windows.
package age

import (
	"context"
	"errors"
	"time"
)

// Group is as much as the app wants to know.
type Group string

const (
	// Unknown is the usual answer: no Microsoft account, no age in it, or a Windows that cannot tell. It says nothing
	// about the person, and the terms of use ask them instead.
	Unknown Group = ""
	// Child is somebody under 13, who may not use SC Killboard.
	Child Group = "child"
	// Minor is somebody from 13 to 17, for whom a parent or guardian agrees to the terms of use.
	Minor Group = "minor"
	// Adult is somebody of 18 or more.
	Adult Group = "adult"
)

// Since is the day from which the law applies.
var Since = time.Date(2027, time.January, 1, 0, 0, 0, 0, time.Local)

// ErrUnsupported means that this system has no such function: Windows has it since the updates of autumn 2026 for
// Windows 11 24H2 and 25H2.
var ErrUnsupported = errors.New("this system does not tell the age group")

// Required tells whether the law wants the app to ask. Windows knows the country somebody chose but not the state, so
// everybody in the United States is asked.
func Required(now time.Time, country string) bool { return country == "US" && !now.Before(Since) }

// Ask returns the age group, once Windows answers or ctx ends. With an error the group is Unknown.
func Ask(ctx context.Context) (Group, error) { return ask(ctx) }

// groupOf sorts the first and last year of an age range. Windows knows 0 to 9, 10 to 12, 13 to 15, 16 to 17, and 18 and
// more. A range that fits none of the app's groups says nothing, and neither does one that is empty.
func groupOf(lower, upper int32) Group {
	switch {
	case lower < 0 || upper < lower || upper == 0:
		return Unknown
	case upper < 13:
		return Child
	case lower >= 18:
		return Adult
	case lower >= 13 && upper < 18:
		return Minor
	default:
		return Unknown
	}
}
