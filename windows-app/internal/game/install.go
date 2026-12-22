// Package game finds Star Citizen on this PC and works with the few files of the game the app needs. It never
// touches the running game itself.
package game

import (
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

// Channels are the folders the launcher installs the game into. The site accepts the same names.
var Channels = []string{"LIVE", "HOTFIX", "PTU", "EPTU", "TECH-PREVIEW"}

const logName = "Game.log"

// ErrNotTheGame means that a picked folder or file does not belong to Star Citizen.
var ErrNotTheGame = errors.New("this is not a Star Citizen folder or a Game.log file")

// Channel returns the official spelling of a channel's folder name, or "" for any other folder.
func Channel(folder string) string {
	for _, channel := range Channels {
		if strings.EqualFold(folder, channel) {
			return channel
		}
	}

	return ""
}

// Installs returns the channel folders below the given StarCitizen folders.
func Installs(roots []string) []string {
	var found []string
	for _, root := range roots {
		for _, channel := range Channels {
			if folder := filepath.Join(root, channel); isInstall(folder) {
				found = append(found, folder)
			}
		}
	}

	return found
}

// isInstall tells a channel folder by the game's own files: its program, or its one big data file while the
// launcher replaces the program. Game.log alone proves nothing: the game writes it only once it runs, and any other
// program may write a file of that name.
func isInstall(folder string) bool {
	return isFile(filepath.Join(folder, "Bin64", "StarCitizen.exe")) || isFile(filepath.Join(folder, "Data.p4k"))
}

// FolderOf returns the channel folder a Game.log belongs to, or "" when the file is not in one.
func FolderOf(log string) string {
	folder := filepath.Dir(log)
	if !isInstall(folder) {
		return ""
	}

	return folder
}

func isFile(path string) bool {
	info, err := os.Stat(path)

	return err == nil && info.Mode().IsRegular()
}

// NewestLog returns the Game.log that was written last: the channel being played, or played most recently. When
// no channel has one yet it is the first channel's, which appears as soon as the game starts. It is "" without
// any folder.
func NewestLog(installs []string) string {
	var newest string
	var newestTime time.Time
	for _, folder := range installs {
		log := filepath.Join(folder, logName)
		info, err := os.Stat(log)
		if newest == "" || err == nil && info.ModTime().After(newestTime) {
			newest = log
			if err == nil {
				newestTime = info.ModTime()
			}
		}
	}

	return newest
}

// LogFor returns the Game.log for something a person picked: the file itself, a channel's folder, or a folder
// with the channels in it. A Game.log counts only in a folder of the game: a copy somewhere else would never grow,
// and another program's file of that name holds no kills.
func LogFor(picked string) (string, error) {
	picked = filepath.Clean(picked)
	if isFile(picked) {
		if strings.EqualFold(filepath.Base(picked), logName) && FolderOf(picked) != "" {
			return picked, nil
		}

		return "", ErrNotTheGame
	}

	if isInstall(picked) {
		return filepath.Join(picked, logName), nil
	}
	if log := NewestLog(Installs([]string{picked, filepath.Join(picked, "StarCitizen")})); log != "" {
		return log, nil
	}

	return "", ErrNotTheGame
}

// AllChannels returns the folder above the channels when somebody picked one of them, or its Game.log. CIG moves
// players from channel to channel, and the app has to follow. Anything else is returned as it is.
func AllChannels(picked string) string {
	picked = filepath.Clean(picked)
	folder := picked
	if strings.EqualFold(filepath.Base(picked), logName) {
		folder = filepath.Dir(picked)
	}
	if Channel(filepath.Base(folder)) != "" && isInstall(folder) {
		return filepath.Dir(folder)
	}

	return picked
}

// Places below a drive where people install the game.
var commonFolders = []string{
	`Program Files\Roberts Space Industries\StarCitizen`,
	`Program Files (x86)\Roberts Space Industries\StarCitizen`,
	`Roberts Space Industries\StarCitizen`,
	`Games\Roberts Space Industries\StarCitizen`,
	`Games\StarCitizen`,
	`StarCitizen`,
}

var launcherPath = regexp.MustCompile(`(?i)([a-z]:\\[^"'<>|*?\r\n]*?\\StarCitizen)\\(?:LIVE|HOTFIX|PTU|EPTU|TECH-PREVIEW)\b`)

// launcherFolders reads the install folders out of the launcher's log.
func launcherFolders(log []byte) []string {
	// The log is JSON in places, where every backslash is doubled.
	text := strings.ReplaceAll(string(log), `\\`, `\`)

	var found []string
	seen := map[string]bool{}
	for _, match := range launcherPath.FindAllStringSubmatch(text, -1) {
		if key := strings.ToLower(match[1]); !seen[key] {
			seen[key] = true
			found = append(found, match[1])
		}
	}

	return found
}
