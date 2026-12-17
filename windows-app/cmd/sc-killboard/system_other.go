//go:build !windows

package main

import (
	"fmt"
	"os"
)

func allowForeground() {}

func showError(text string) { fmt.Fprintln(os.Stderr, text) }
