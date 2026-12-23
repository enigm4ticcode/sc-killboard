//go:build !windows

package age

import "context"

// Country is only known on Windows.
func Country() string { return "" }

func ask(context.Context) (Group, error) { return Unknown, ErrUnsupported }
