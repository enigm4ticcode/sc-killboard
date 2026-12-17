// Package secret keeps the token that connects this PC to the person's account: in the Windows Credential
// Manager, or in a file only the user can read on other systems, where the app is only developed.
package secret

// Store keeps one token. Load returns "" when there is none.
type Store interface {
	Load() (string, error)
	Save(token string) error
	Delete() error
}
