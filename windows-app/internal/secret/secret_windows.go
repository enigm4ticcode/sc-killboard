package secret

import (
	"errors"

	"github.com/danieljoos/wincred"
)

type credential struct{ target string }

// New returns the store for one killboard. A token never goes to another host than the one it came from.
func New(_, host string) Store {
	return credential{target: "SC Killboard (" + host + ")"}
}

func (c credential) Load() (string, error) {
	found, err := wincred.GetGenericCredential(c.target)
	if errors.Is(err, wincred.ErrElementNotFound) {
		return "", nil
	}
	if err != nil {
		return "", err
	}

	return string(found.CredentialBlob), nil
}

func (c credential) Save(token string) error {
	entry := wincred.NewGenericCredential(c.target)
	entry.CredentialBlob = []byte(token)
	entry.Persist = wincred.PersistLocalMachine

	return entry.Write()
}

func (c credential) Delete() error {
	err := wincred.NewGenericCredential(c.target).Delete()
	if errors.Is(err, wincred.ErrElementNotFound) {
		return nil
	}

	return err
}
