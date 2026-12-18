package game

import (
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"syscall"
	"time"
	"unsafe"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/files"
	"golang.org/x/sys/windows"
)

// Roots returns every folder the game may be installed in: where the launcher says, then the usual places on
// each drive of this PC. It may take a moment when a disk is asleep.
func Roots() []string {
	roots := slices.Clone(foldersOfLauncher())

	for letter := 'A'; letter <= 'Z'; letter++ {
		drive := string(letter) + `:\`
		// Network and CD drives can block for a long time.
		if kind := driveType(drive); kind != windows.DRIVE_FIXED && kind != windows.DRIVE_REMOVABLE {
			continue
		}
		for _, folder := range commonFolders {
			roots = append(roots, drive+folder)
		}
	}

	seen := map[string]bool{}
	unique := roots[:0]
	for _, root := range roots {
		if key := strings.ToLower(root); !seen[key] {
			seen[key] = true
			unique = append(unique, root)
		}
	}

	return unique
}

func driveType(drive string) uint32 {
	name, err := windows.UTF16PtrFromString(drive)
	if err != nil {
		return windows.DRIVE_UNKNOWN
	}

	return windows.GetDriveType(name)
}

// launcher remembers what its log said, so that the log is read again only after the launcher wrote to it.
var launcher struct {
	sync.Mutex
	path    string
	size    int64
	changed time.Time
	folders []string
}

// foldersOfLauncher returns the folders named at the end of the launcher's log, or nothing.
func foldersOfLauncher() []string {
	launcher.Lock()
	defer launcher.Unlock()

	const enough = 2 << 20
	folder := filepath.Join(os.Getenv("APPDATA"), "rsilauncher")
	for _, path := range []string{filepath.Join(folder, "logs", "log.log"), filepath.Join(folder, "log.log")} {
		info, err := os.Stat(path)
		if err != nil {
			continue
		}
		if path == launcher.path && info.Size() == launcher.size && info.ModTime().Equal(launcher.changed) {
			return launcher.folders
		}
		file, err := files.OpenShared(path)
		if err != nil {
			continue
		}
		defer file.Close()

		if info.Size() > enough {
			_, _ = file.Seek(-enough, io.SeekEnd)
		}
		content, _ := io.ReadAll(io.LimitReader(file, enough))
		launcher.path, launcher.size, launcher.changed = path, info.Size(), info.ModTime()
		launcher.folders = launcherFolders(content)

		return launcher.folders
	}

	return nil
}

// Running tells whether the game is open. It looks at the list of program names only and never opens the game's
// process, which its anti-cheat could take for an attack.
func Running() bool {
	snapshot, err := syscall.CreateToolhelp32Snapshot(syscall.TH32CS_SNAPPROCESS, 0)
	if err != nil {
		return false
	}
	defer syscall.CloseHandle(snapshot)

	var entry syscall.ProcessEntry32
	entry.Size = uint32(unsafe.Sizeof(entry))
	for err = syscall.Process32First(snapshot, &entry); err == nil; err = syscall.Process32Next(snapshot, &entry) {
		if strings.EqualFold(syscall.UTF16ToString(entry.ExeFile[:]), "StarCitizen.exe") {
			return true
		}
	}

	return false
}
