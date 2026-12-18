//go:build !windows

package main

import (
	"fmt"
	"os"
)

func allowForeground() {}

func stayBehind() {}

func asUsual(start func() error) error { return start() }

func rest(bool) {}

func showError(text string) { fmt.Fprintln(os.Stderr, text) }
