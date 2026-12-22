package frontend

import (
	"embed"
	"encoding/json"
	"maps"
	"regexp"
	"slices"
	"strings"
	"sync/atomic"
)

// English has every text. The other languages leave out what is the same in all of them, such as the name of the app
// and the notice in the words of Cloud Imperium.
const English = "en"

//go:embed src/languages.json src/texts/*.json
var textFiles embed.FS

// names are the languages of the app, the same as the website's, each by its own name.
var names = read("src/languages.json")

type language struct {
	code  string
	texts map[string]string
}

// spoken is the language of the app now. The window, the tray icon and the notifications run side by side.
var spoken atomic.Pointer[language]

func init() { Speak(English) }

func read(file string) map[string]string {
	content, err := textFiles.ReadFile(file)
	if err != nil {
		panic(err) // the file is part of the program
	}
	var read map[string]string
	if err := json.Unmarshal(content, &read); err != nil {
		panic(err) // the file is part of the program, and a test reads it
	}

	return read
}

// Languages returns the codes of all languages, in a fixed order.
func Languages() []string { return slices.Sorted(maps.Keys(names)) }

// Speaks tells whether the app has this language.
func Speaks(code string) bool { return names[code] != "" }

// Speak makes Text answer in this language from now on.
func Speak(code string) {
	if now := spoken.Load(); !Speaks(code) || now != nil && now.code == code {
		return
	}
	spoken.Store(&language{code, Texts(code)})
}

// Language is the code of the language Text answers in.
func Language() string { return spoken.Load().code }

// Texts returns every text in one language.
func Texts(code string) map[string]string {
	texts := read("src/texts/" + English + ".json")
	if code != English {
		maps.Copy(texts, read("src/texts/"+code+".json"))
	}

	return texts
}

var traditional = regexp.MustCompile(`(?i)TW|HK|MO|Hant`)

// Closest returns the language of the app for somebody who prefers these, the best first, such as "de-AT". The website
// chooses in the same way (app/Http/Middleware/SetLocale.php).
func Closest(preferred []string) string {
	for _, tag := range preferred {
		code, _, _ := strings.Cut(strings.ToLower(strings.ReplaceAll(tag, "_", "-")), "-")
		switch {
		case code == "zh" && traditional.MatchString(tag):
			return "zh-TW"
		case code == "zh":
			return "zh-CN"
		case Speaks(code):
			return code
		}
	}

	return English
}

// Text returns a text from src/texts in the language of Speak. Values replace placeholders:
// Text("notify.kill", "ship", "RSI Mantis").
func Text(key string, values ...string) string {
	text, found := spoken.Load().texts[key]
	if !found {
		return key
	}
	for i := 0; i+1 < len(values); i += 2 {
		text = strings.ReplaceAll(text, "{"+values[i]+"}", values[i+1])
	}

	return text
}
