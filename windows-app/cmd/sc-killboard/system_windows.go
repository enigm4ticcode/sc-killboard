package main

import (
	"golang.org/x/sys/windows"
)

// allowForeground lets a copy that runs already bring its window to the front. Only the program the person has
// just started may do that, and it may pass the right on.
func allowForeground() {
	const anyProcess = ^uintptr(0)
	_, _, _ = windows.NewLazySystemDLL("user32.dll").NewProc("AllowSetForegroundWindow").Call(anyProcess)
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
