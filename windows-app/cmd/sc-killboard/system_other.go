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

func systemLanguages() []string { return []string{os.Getenv("LANG")} }

func showError(text string) { fmt.Fprintln(os.Stderr, text) }
