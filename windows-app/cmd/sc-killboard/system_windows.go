package main

import (
	"unsafe"

	"golang.org/x/sys/windows"
)

var setProcessInformation = windows.NewLazySystemDLL("kernel32.dll").NewProc("SetProcessInformation")

// stayBehind gives the app, and the browser processes of its window, a lower priority than programs usually have:
// when the PC is busy, the game goes first.
func stayBehind() {
	_ = windows.SetPriorityClass(windows.CurrentProcess(), windows.BELOW_NORMAL_PRIORITY_CLASS)
}

// asUsual runs start with the priority programs usually have. A program started from here gets the priority of
// this one, and the person's browser must not be slower for having been opened by the app.
func asUsual(start func() error) error {
	process := windows.CurrentProcess()
	_ = windows.SetPriorityClass(process, windows.NORMAL_PRIORITY_CLASS)
	defer func() { _ = windows.SetPriorityClass(process, windows.BELOW_NORMAL_PRIORITY_CLASS) }()

	return start()
}

// rest switches on or off what Windows 11 calls "efficiency mode": the app's work is done on the slow cores, at a
// low clock. It is on whenever there is no window, so all the time somebody plays. Older versions of Windows do
// not know it, which changes nothing else.
func rest(on bool) {
	const (
		processPowerThrottling = 4 // in PROCESS_INFORMATION_CLASS
		executionSpeed         = 1 // PROCESS_POWER_THROTTLING_EXECUTION_SPEED
	)
	if setProcessInformation.Find() != nil {
		return
	}

	// PROCESS_POWER_THROTTLING_STATE
	state := struct{ Version, ControlMask, StateMask uint32 }{Version: 1, ControlMask: executionSpeed}
	if on {
		state.StateMask = executionSpeed
	}
	_, _, _ = setProcessInformation.Call(uintptr(windows.CurrentProcess()), processPowerThrottling,
		uintptr(unsafe.Pointer(&state)), unsafe.Sizeof(state))
}

// allowForeground lets a copy that runs already bring its window to the front. Only the program the person has
// just started may do that, and it may pass the right on.
func allowForeground() {
	const anyProcess = ^uintptr(0)
	_, _, _ = windows.NewLazySystemDLL("user32.dll").NewProc("AllowSetForegroundWindow").Call(anyProcess)
}

// systemLanguages are the languages Windows shows its own windows in, the best first, such as "de-DE".
func systemLanguages() []string {
	languages, err := windows.GetUserPreferredUILanguages(windows.MUI_LANGUAGE_NAME)
	if err != nil {
		return nil
	}

	return languages
}

// showError tells about an error when there is no window to show it in.
func showError(text string) {
	message, err := windows.UTF16PtrFromString(text)
	if err != nil {
		return
	}
	title, err := windows.UTF16PtrFromString(appName)
	if err != nil {
		return
	}
	_, _ = windows.MessageBox(0, message, title, windows.MB_OK|windows.MB_ICONERROR|windows.MB_SETFOREGROUND)
}
