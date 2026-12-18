//go:build windows || (darwin && !server)

package main

import (
	"runtime"

	"github.com/wailsapp/wails/v3/pkg/application"
	"github.com/wailsapp/wails/v3/pkg/services/notifications"
)

// startNotifications registers the app as a sender of notifications and returns the function that sends one.
// The app works without them too, so this is not one of Wails' own services, whose failure would end the app.
func (s *shell) startNotifications() func(notice) error {
	notifier := notifications.New()
	if err := notifier.ServiceStartup(s.app.Context(), application.ServiceOptions{}); err != nil {
		s.log.Error("a click on a notification will do nothing", "error", err)
		if runtime.GOOS == "darwin" {
			return func(notice) error { return nil } // outside an app bundle macOS ends a program that sends one
		}
	}
	if _, err := notifier.RequestNotificationAuthorization(); err != nil { // Windows never asks
		s.log.Warn("notifications are not allowed", "error", err)
	}
	notifier.OnNotificationResponse(func(result notifications.NotificationResult) {
		if result.Error == nil {
			go s.noticeClicked(result.Response.ID) // Windows waits for this function
		}
	})

	return func(n notice) error {
		return notifier.SendNotification(notifications.NotificationOptions{
			ID:    n.id,
			Title: n.title,
			Body:  n.text,
			Sound: &notifications.NotificationSound{Silent: true}, // nobody needs a sound in the middle of a fight
		})
	}
}
