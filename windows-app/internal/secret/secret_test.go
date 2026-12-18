package secret

import "testing"

func TestStore(t *testing.T) {
	folder := t.TempDir()
	store, other := New(folder, "test.sc-killboard.invalid"), New(folder, "localhost:8000")
	t.Cleanup(func() { _ = store.Delete() })

	check := func(s Store, want string) {
		t.Helper()
		if got, err := s.Load(); got != want || err != nil {
			t.Fatalf("got %q, %v; want %q", got, err, want)
		}
	}

	check(store, "")
	if err := store.Delete(); err != nil {
		t.Fatalf("deleting nothing: %v", err)
	}
	for _, token := range []string{"1|made-up", "2|made-up"} {
		if err := store.Save(token); err != nil {
			t.Fatal(err)
		}
		check(store, token)
		check(other, "")
	}
	if err := store.Delete(); err != nil {
		t.Fatal(err)
	}
	check(store, "")
}
