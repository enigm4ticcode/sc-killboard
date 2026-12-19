package frontend

import "testing"

func TestText(t *testing.T) {
	if got := Text("notify.kill", "ship", "RSI Mantis"); got != "Kill recorded: RSI Mantis" {
		t.Errorf("got %q", got)
	}
	// Texts that only the Go side uses; the page's are checked by its compiler.
	for _, key := range []string{
		"tray.recording", "tray.waiting", "tray.attention", "menu.recording", "menu.waiting", "menu.attention",
		"menu.open", "menu.kills", "menu.settings", "menu.quit", "notify.kill", "notify.kill_text", "notify.loss",
		"notify.loss_text", "notify.tray", "notify.tray_text", "action.choose", "fatal.text", "tray.update_required",
		"menu.update_required", "notify.update", "notify.update_text", "notify.update_required", "notify.update_required_text",
	} {
		if Text(key) == key {
			t.Errorf("there is no text %s", key)
		}
	}
}
