package frontend

import (
	"os"
	"regexp"
	"slices"
	"strings"
	"testing"
	"unicode/utf16"
)

func TestText(t *testing.T) {
	if got := Text("notify.kill", "ship", "RSI Mantis"); got != "Kill recorded: RSI Mantis" {
		t.Errorf("got %q", got)
	}
	// Texts that only the Go side uses; the page's are checked by its compiler.
	for _, key := range []string{
		"tray.recording", "tray.starting", "tray.waiting", "tray.attention",
		"menu.recording", "menu.starting", "menu.waiting", "menu.attention",
		"menu.open", "menu.kills", "menu.settings", "menu.quit", "notify.kill", "notify.kill_text", "notify.loss",
		"notify.loss_text", "notify.tray", "notify.tray_text", "action.choose", "fatal.text", "tray.update_required",
		"menu.update_required", "notify.update", "notify.update_text", "notify.update_required", "notify.update_required_text",
		"notify.telemetry_lost", "notify.telemetry_lost_text", "notify.problem_text", "notify.banned_text", "kill.too_old",
	} {
		if Text(key) == key {
			t.Errorf("there is no text %s", key)
		}
	}
}

func TestSpeak(t *testing.T) {
	t.Cleanup(func() { Speak(English) })

	Speak("de")
	if got := Text("menu.quit"); got != "Beenden" || Language() != "de" {
		t.Errorf("got %q in %s", got, Language())
	}
	if got := Text("app.name"); got != "SC Killboard" {
		t.Errorf("a text that is the same in all languages is %q", got)
	}

	Speak("xx")
	if Language() != "de" {
		t.Errorf("a language the app does not have changed it to %s", Language())
	}
}

func TestClosest(t *testing.T) {
	for want, preferred := range map[string][]string{
		"en":    nil,
		"de":    {"de-AT", "en-US"},
		"fr":    {"nl-NL", "fr-BE"},
		"uk":    {"uk_UA.UTF-8"},
		"zh-TW": {"zh-Hant-HK"},
		"zh-CN": {"zh-CN", "en-US"},
	} {
		if got := Closest(preferred); got != want {
			t.Errorf("%v: got %s, want %s", preferred, got, want)
		}
	}
	if got := Closest([]string{"nl-NL"}); got != English {
		t.Errorf("without a language of the app: got %s", got)
	}
}

func TestEveryLanguageHasEveryText(t *testing.T) {
	// The name of the app, the name of a file, and a notice in the words of Cloud Imperium.
	sameInAll := []string{"app.name", "settings.log", "settings.fan"}
	placeholder := regexp.MustCompile(`\{\w+\}`)
	english := read("src/texts/en.json")

	for _, code := range Languages() {
		texts := read("src/texts/" + code + ".json")
		for key, text := range english {
			translated, found := texts[key]
			if code != English && found == slices.Contains(sameInAll, key) {
				t.Errorf("%s: %s is there: %v", code, key, found)
			}
			if !found {
				continue
			}
			want, got := placeholder.FindAllString(text, -1), placeholder.FindAllString(translated, -1)
			slices.Sort(want)
			slices.Sort(got)
			if strings.TrimSpace(translated) == "" || !slices.Equal(want, got) {
				t.Errorf("%s: %s is %q, which needs %v", code, key, translated, want)
			}
			// Windows cuts off a longer one.
			if strings.HasPrefix(key, "tray.") && len(utf16.Encode([]rune(translated))) > 127 {
				t.Errorf("%s: %s is too long", code, key)
			}
		}
		for key := range texts {
			if _, found := english[key]; !found {
				t.Errorf("%s: nothing uses %s", code, key)
			}
		}
	}
}

// A text that names a button names it as it is, also when the button is on the website, or the text.
func TestTextsNameTheButtonsRight(t *testing.T) {
	for _, code := range Languages() {
		texts := Texts(code)
		for key, button := range map[string]string{
			"problem.link_expired_text": texts["connect.button"],
			"notify.update_text":        texts["update.button"],
			"installer.press":           strings.TrimSuffix(strings.Replace(texts["installer.button"], "&", "", 1), "(I)"),
			"consent.statement":         texts["consent.yes"],
			"connect.compare":           websiteText(t, code, "connect.button"),
		} {
			if !strings.Contains(texts[key], button) {
				t.Errorf("%s: %s does not name %q: %q", code, key, button, texts[key])
			}
		}
		for _, key := range []string{"app.connect_text", "connect.missing_text", "connect.expired_text"} {
			if text := websiteText(t, code, key); !strings.Contains(text, texts["connect.button"]) {
				t.Errorf("%s: %s on the website does not name %q: %q", code, key, texts["connect.button"], text)
			}
		}
	}
}

// The arrow that Windows hides new icons behind, and the file of the game that the app changes, are the same everywhere.
func TestTextsNameTheArrowAndTheFile(t *testing.T) {
	for _, code := range Languages() {
		texts := Texts(code)
		for key, name := range map[string]string{
			"notify.tray_text":         "^",
			"setup.ready_tray":         "^",
			"setup.ready_tray_by_hand": "^",
			"settings.telemetry_file":  "user.cfg",
		} {
			if !strings.Contains(texts[key], name) {
				t.Errorf("%s: %s does not name %s: %q", code, key, name, texts[key])
			}
		}
	}
}

// French puts a narrow space before these signs and inside its quotation marks. It never breaks, so none of them starts
// a line alone.
func TestFrenchSpaces(t *testing.T) {
	wrong := regexp.MustCompile(`[^\x{202f}][:;?!»]|«[^\x{202f}]`)
	for key, text := range read("src/texts/fr.json") {
		if found := wrong.FindString(text); found != "" {
			t.Errorf("%s has %q: %q", key, found, text)
		}
	}
}

func TestTheWebsiteHasTheSameLanguages(t *testing.T) {
	config, err := os.ReadFile("../../config/killboard.php")
	if err != nil {
		t.Fatal(err)
	}
	list := regexp.MustCompile(`(?s)'locales' => \[(.*?)\]`).FindSubmatch(config)
	if list == nil {
		t.Fatal("the website's configuration has no languages")
	}

	website := map[string]string{}
	for _, language := range regexp.MustCompile(`'([^']+)' => '([^']+)'`).FindAllSubmatch(list[1], -1) {
		website[string(language[1])] = string(language[2])
	}
	if len(website) != len(names) {
		t.Errorf("the website has %d languages, the app %d", len(website), len(names))
	}
	for code, name := range website {
		if names[code] != name {
			t.Errorf("%s is %q on the website and %q in the app", code, name, names[code])
		}
	}
}

// websiteText is a text of the website from lang/<code>/site.php.
func websiteText(t *testing.T, code, key string) string {
	t.Helper()
	file, err := os.ReadFile("../../lang/" + code + "/site.php")
	if err != nil {
		t.Fatal(err)
	}
	text := regexp.MustCompile(`'` + regexp.QuoteMeta(key) + `' => '([^']+)'`).FindSubmatch(file)
	if text == nil {
		t.Fatalf("the website has no text %s in %s", key, code)
	}

	return string(text[1])
}
