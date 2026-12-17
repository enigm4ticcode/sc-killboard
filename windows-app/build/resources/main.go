// Command resources prepares what build/Dockerfile needs besides the code: the icon, version and manifest that
// become part of the .exe, and the text on the installer's first page.
//
//	go run ./build/resources 1.0.0
package main

import (
	"log"
	"os"
	"strings"

	"github.com/tc-hib/winres"
	"github.com/tc-hib/winres/version"

	"github.com/enigm4ticcode/sc-killboard/windows-app/frontend"
)

const (
	iconFile   = "cmd/sc-killboard/icons/app.ico"
	objectFile = "cmd/sc-killboard/rsrc_windows_amd64.syso" // "go build" adds it to the .exe
	noticeFile = "build/notice.txt"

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
	if err := writeNotice(); err != nil {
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

// writeNotice writes the notice the fankit asks for, in the form the installer reads: Windows lines, and a mark
// that says the text is UTF-8.
func writeNotice() error {
	notice := frontend.Text("settings.fan_project") + "\n\n" + frontend.Text("settings.fan") + "\n"

	return os.WriteFile(noticeFile, []byte("\ufeff"+strings.ReplaceAll(notice, "\n", "\r\n")), 0o644)
}
