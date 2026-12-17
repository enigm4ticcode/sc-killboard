//go:build !windows && (!darwin || server)

package main

import "fmt"

func (s *shell) startNotifications() func(notice) error {
	return func(n notice) error {
		_, err := fmt.Println("notification:", n.title, "/", n.text)

		return err
	}
}
