// Command resources prepares what build/Dockerfile needs besides the code: the icon, version and manifest that
// become part of the .exe, and the texts of the installer in every language.
//
//	go run ./build/resources 1.0.0
package main

import (
	"fmt"
	"log"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strings"

	"github.com/tc-hib/winres"
	"github.com/tc-hib/winres/version"

	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
)

const (
	iconFile   = "cmd/sc-killboard/icons/app.ico"
	objectFile = "cmd/sc-killboard/rsrc_windows_amd64.syso" // "go build" adds it to the .exe

	textsFolder = "build/texts" // for build/installer.nsi

	// Wails looks for the icon of its windows under this number.
	iconID = winres.ID(3)
)

func main() {
	if len(os.Args) != 2 {
		log.Fatal("usage: resources <version>")
	}
	if err := writeObject(os.Args[1]); err != nil {
		log.Fatal(err)
	}
	if err := writeInstallerTexts(); err != nil {
		log.Fatal(err)
	}
}

func writeObject(appVersion string) error {
	file, err := os.Open(iconFile)
	if err != nil {
		return err
	}
	defer file.Close()
	icon, err := winres.LoadICO(file)
	if err != nil {
		return err
	}

	var resources winres.ResourceSet
	if err := resources.SetIcon(iconID, icon); err != nil {
		return err
	}
	resources.SetManifest(winres.AppManifest{
		Identity:            winres.AssemblyIdentity{Name: "SC.Killboard"},
		Compatibility:       winres.Win10AndAbove,
		ExecutionLevel:      winres.AsInvoker,
		DPIAwareness:        winres.DPIPerMonitorV2,
		UseCommonControlsV6: true,
	})

	var info version.Info
	info.SetFileVersion(appVersion)
	info.SetProductVersion(appVersion)
	for name, value := range map[string]string{
		version.ProductName:      frontend.Text("app.name"),
		version.FileDescription:  frontend.Text("app.name"), // the name in the task manager
		version.ProductVersion:   appVersion,
		version.FileVersion:      appVersion,
		version.OriginalFilename: "SC Killboard.exe",
		version.Comments:         frontend.Text("settings.fan_project"),
	} {
		if err := info.Set(version.LangDefault, name, value); err != nil {
			return err
		}
	}
	resources.SetVersionInfo(info)

	object, err := os.Create(objectFile)
	if err != nil {
		return err
	}
	if err := resources.WriteObject(object, winres.ArchAMD64); err != nil {
		return err
	}

	return object.Close()
}

// The languages of the installer by the names NSIS has for them, first the one for a Windows in none of these. Windows
// has more kinds of Chinese than these two, and gets the first.
var installerLanguages = []struct{ code, name string }{
	{"en", "English"},
	{"de", "German"},
	{"es", "Spanish"},
	{"fr", "French"},
	{"ko", "Korean"},
	{"ru", "Russian"},
	{"uk", "Ukrainian"},
	{"zh-TW", "TradChinese"},
	{"zh-CN", "SimpChinese"},
}

// writeInstallerTexts writes texts.nsh, which gives installer.nsi its languages and a string for every text
// "installer.<name>", and what the installer shows in each language: the terms of use in short,
// and the notice the fankit asks for.
func writeInstallerTexts() error {
	if err := os.MkdirAll(textsFolder, 0o755); err != nil {
		return err
	}

	if len(installerLanguages) != len(frontend.Languages()) {
		return fmt.Errorf("the installer has %d languages and the app %d", len(installerLanguages), len(frontend.Languages()))
	}

	var script strings.Builder
	for _, language := range installerLanguages {
		texts := frontend.Texts(language.code)
		constant := "${LANG_" + strings.ToUpper(language.name) + "}"
		notice := "notice-" + language.code + ".txt"

		fmt.Fprintf(&script, "!insertmacro MUI_LANGUAGE \"%s\"\n", language.name)
		fmt.Fprintf(&script, "LicenseLangString notice %s \"%s\"\n", constant, notice)
		for _, key := range slices.Sorted(maps.Keys(texts)) {
			if name, found := strings.CutPrefix(key, "installer."); found {
				fmt.Fprintf(&script, "LangString %s %s \"%s\"\n", name, constant, quoted(texts[key]))
			}
		}

		// What the app asks when the person has not answered here (Consent.vue).
		var shown []string
		for _, key := range []string{"consent.reads", "consent.public", "consent.risk", "consent.age", "consent.address", "settings.fan_project", "settings.fan"} {
			shown = append(shown, texts[key])
		}
		if err := writeText(notice, strings.Join(shown, "\n\n")+"\n"); err != nil {
			return err
		}
	}

	return writeText("texts.nsh", script.String())
}

// quoted is a text between double quotes in a script of NSIS.
func quoted(text string) string {
	return strings.NewReplacer("$", "$$", `"`, `$\"`, "\n", `$\n`).Replace(text)
}

// writeText writes a file the way NSIS reads it: Windows lines, and a mark that says the text is UTF-8.
func writeText(name, text string) error {
	return os.WriteFile(filepath.Join(textsFolder, name), []byte("\ufeff"+strings.ReplaceAll(text, "\n", "\r\n")), 0o644)
}
