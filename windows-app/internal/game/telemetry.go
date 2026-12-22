package game

import (
	"bytes"
	"encoding/binary"
	"encoding/xml"
	"errors"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"unicode/utf16"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/files"
)

const (
	key4 = "grpc.client.server.enabled"
	key5 = "server.game.telemetry.enabled"

	keyPassphrase = "server.game.telemetry.passphrase" // 5.x
	// The player's choices in the game's own options.
	optionEnabled    = "GameTelemetryEnabled"
	optionPassphrase = "GameTelemetryPassphrase"

	backupSuffix = ".before-sc-killboard"
)

var versionNumber = regexp.MustCompile(`(\d+)\.\d+`)

// telemetryKey is the setting that switches telemetry on in a version such as "sc-alpha-5.0.0" or "4.10.201.48085".
func telemetryKey(version string) string {
	if m := versionNumber.FindStringSubmatch(version); m != nil {
		if major, err := strconv.Atoi(m[1]); err == nil && major >= 5 {
			return key5
		}
	}

	return key4
}

// TelemetryEnabled tells whether the game will serve telemetry the next time it starts from this channel folder.
func TelemetryEnabled(folder, version string) bool {
	key := telemetryKey(version)
	if content, err := os.ReadFile(filepath.Join(folder, "user.cfg")); err == nil {
		if value, found := readConfig(decodeConfig(content).text, key); found {
			return value == "1"
		}
	}

	return key == key5 && options(folder)[optionEnabled] == "1"
}

// EnableTelemetry writes the one setting this version of the game needs into the channel's user.cfg. Everything
// else in the file stays as it is, and the previous file is kept beside it. The game reads it when it starts.
func EnableTelemetry(folder, version string) error {
	path := filepath.Join(folder, "user.cfg")
	content, err := os.ReadFile(path)
	if err != nil && !errors.Is(err, fs.ErrNotExist) {
		return err
	}
	if err == nil {
		if err := keep(path+backupSuffix, content); err != nil {
			return err
		}
	}

	config := decodeConfig(content)
	config.text = writeConfig(config.text, telemetryKey(version), "1")

	// Written in place: players link one user.cfg into several channels, and a replaced file would break the link.
	return os.WriteFile(path, config.encode(), 0o644)
}

// keep writes a backup unless there is one: the first holds the file as the person made it.
func keep(path string, content []byte) error {
	file, err := os.OpenFile(path, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o644)
	if errors.Is(err, fs.ErrExist) {
		return nil
	}
	if err != nil {
		return err
	}
	_, err = file.Write(content)

	return errors.Join(err, file.Close())
}

// TelemetryPassphrases reads the passphrases of 5.x that the game may want, the likeliest first. People who switch the
// telemetry on in user.cfg write one there, and the game keeps the one it makes in the player's profile. When both are
// there and differ, only the game knows which one it took. Callers keep them in memory, send them to the game on this PC
// and nowhere else, and never log them.
func TelemetryPassphrases(folder string) []string {
	var found []string
	if content, err := os.ReadFile(filepath.Join(folder, "user.cfg")); err == nil {
		found = append(found, readPassphrase(decodeConfig(content).text))
	}
	found = append(found, options(folder)[optionPassphrase])

	return slices.DeleteFunc(slices.Compact(found), func(passphrase string) bool {
		return passphrase == "" || len(passphrase) > 128 || strings.ContainsFunc(passphrase, func(r rune) bool { return r < ' ' || r > '~' })
	})
}

// options reads the telemetry choices from the game's options file.
func options(folder string) map[string]string {
	found := map[string]string{}
	file, err := files.OpenShared(filepath.Join(folder, "USER", "Client", "0", "Profiles", "default", "attributes.xml"))
	if err != nil {
		return found
	}
	defer file.Close()

	decoder := xml.NewDecoder(io.LimitReader(file, 4<<20))
	decoder.Strict = false
	for {
		token, err := decoder.Token()
		if err != nil {
			return found
		}
		element, isStart := token.(xml.StartElement)
		if !isStart || element.Name.Local != "Attr" {
			continue
		}
		var name, value string
		for _, attribute := range element.Attr {
			switch attribute.Name.Local {
			case "name":
				name = attribute.Value
			case "value":
				value = attribute.Value
			}
		}
		if name == optionEnabled || name == optionPassphrase {
			found[name] = value
		}
	}
}

type byteOrder interface {
	binary.ByteOrder
	binary.AppendByteOrder
}

// config is the text of a user.cfg and how it was stored.
type config struct {
	text  string
	order byteOrder // only for UTF-16
}

// decodeConfig understands UTF-16 with a byte order mark, as Notepad can write it. Any other file is passed
// through byte by byte, whatever its encoding is: the settings themselves are plain ASCII.
func decodeConfig(content []byte) config {
	var order byteOrder
	switch {
	case bytes.HasPrefix(content, []byte{0xFF, 0xFE}):
		order = binary.LittleEndian
	case bytes.HasPrefix(content, []byte{0xFE, 0xFF}):
		order = binary.BigEndian
	default:
		return config{text: string(content)}
	}

	units := make([]uint16, len(content)/2)
	for i := range units {
		units[i] = order.Uint16(content[2*i:])
	}

	return config{text: string(utf16.Decode(units)), order: order}
}

func (c config) encode() []byte {
	if c.order == nil {
		return []byte(c.text)
	}

	var content []byte
	for _, unit := range utf16.Encode([]rune(c.text)) {
		content = c.order.AppendUint16(content, unit)
	}

	return content
}

func configLine(key string) *regexp.Regexp {
	return regexp.MustCompile(`(?im)^(\x{FEFF}?[ \t]*` + regexp.QuoteMeta(key) + `[ \t]*=[ \t]*)"?([^"\s;]*)"?`)
}

// readConfig returns the value the game ends up with: the last line wins.
func readConfig(text, key string) (value string, found bool) {
	matches := configLine(key).FindAllStringSubmatch(text, -1)
	if len(matches) == 0 {
		return "", false
	}

	return matches[len(matches)-1][2], true
}

var passphraseLine = regexp.MustCompile(`(?im)^\x{FEFF}?[ \t]*` + regexp.QuoteMeta(keyPassphrase) + `[ \t]*=[ \t]*(?:"([^"\r\n]*)"|([^\r\n]*))`)

// readPassphrase returns the passphrase in a user.cfg, or "". Unlike the other values it may hold spaces and semicolons:
// it is all that stands between the quotes, or without them the rest of the line.
func readPassphrase(text string) string {
	matches := passphraseLine.FindAllStringSubmatch(text, -1)
	if len(matches) == 0 {
		return ""
	}
	last := matches[len(matches)-1]

	return last[1] + strings.TrimSpace(last[2])
}

func writeConfig(text, key, value string) string {
	line := configLine(key)
	if line.MatchString(text) {
		return line.ReplaceAllString(text, "${1}"+value)
	}

	ending := "\r\n"
	if strings.Contains(text, "\n") && !strings.Contains(text, "\r\n") {
		ending = "\n"
	}
	if text != "" && text != "\uFEFF" && !strings.HasSuffix(text, "\n") {
		text += ending
	}

	return text + key + " = " + value + ending
}
