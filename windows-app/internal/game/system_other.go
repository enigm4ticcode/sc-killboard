//go:build !windows

package game

// Roots is empty: the game only runs on Windows. Whoever tries the app elsewhere picks a Game.log by hand.
func Roots() []string { return nil }

// Running is always true: there is no game to look for, and a picked log should be read as if somebody played.
func Running() bool { return true }
