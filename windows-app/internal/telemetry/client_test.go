package telemetry

import (
	"bytes"
	"context"
	"reflect"
	"slices"
	"sync"
	"testing"
	"time"

	"google.golang.org/grpc/mem"
	"google.golang.org/protobuf/encoding/protowire"
	"google.golang.org/protobuf/proto"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/telemetry/wire"
)

var gladius = fakegame.Ship{Class: "AEGS_Gladius", ID: "900000000201"}

func init() {
	firstRetry, lastRetry, silence = 20*time.Millisecond, 50*time.Millisecond, 300*time.Millisecond
}

// watcher runs a client and records what it says.
type watcher struct {
	mu     sync.Mutex
	states []State
	last   Snapshot
}

func watch(t *testing.T, address string, passphrase func() string) *watcher {
	t.Helper()
	w := &watcher{}
	client := &Client{
		Address: address,
		Passphrases: func() []string {
			if one := passphrase(); one != "" {
				return []string{one}
			}

			return nil
		},
		OnState: func(s State) {
			w.mu.Lock()
			defer w.mu.Unlock()
			if len(w.states) == 0 || w.states[len(w.states)-1] != s {
				w.states = append(w.states, s)
			}
		},
		OnSnapshot: func(s Snapshot) {
			w.mu.Lock()
			defer w.mu.Unlock()
			w.last = s
		},
	}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { defer close(done); _ = client.Run(ctx) }()
	t.Cleanup(func() { cancel(); <-done })

	return w
}

func (w *watcher) expect(t *testing.T, want ...State) {
	t.Helper()
	var got []State
	for deadline := time.Now().Add(5 * time.Second); time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
		w.mu.Lock()
		got = append([]State(nil), w.states...)
		w.mu.Unlock()
		if reflect.DeepEqual(got, want) {
			return
		}
	}
	t.Fatalf("states are %v, want %v", got, want)
}

func none() string { return "" }

func TestClientGoesThroughASession(t *testing.T) {
	game := &fakegame.Telemetry{}
	address, err := game.Start("127.0.0.1:0", true)
	if err != nil {
		t.Fatal(err)
	}
	w := watch(t, address, none)

	w.expect(t, Waiting)
	game.Show(fakegame.Frame40(gladius))
	w.expect(t, Waiting, Live)
	game.Show(nil)
	w.expect(t, Waiting, Live, Waiting)
	game.Stop()
	w.expect(t, Waiting, Live, Waiting, Off)

	again := &fakegame.Telemetry{}
	again.Show(fakegame.Frame40(gladius))
	if _, err := again.Start(address, true); err != nil {
		t.Fatal(err)
	}
	defer again.Stop()
	w.expect(t, Waiting, Live, Waiting, Off, Live)
}

func TestClientReadsEverythingA5xGameSends(t *testing.T) {
	game := &fakegame.Telemetry{Passphrase: "made up"}
	game.Show(fakegame.Frame50(fakegame.Vex, gladius, "SC_Default", "UEE", "Nyx", "Example Reach"))
	address, err := game.Start("127.0.0.1:0", true)
	if err != nil {
		t.Fatal(err)
	}
	defer game.Stop()

	w := watch(t, address, func() string { return "made up" })
	w.expect(t, Live)

	w.mu.Lock()
	defer w.mu.Unlock()
	got := w.last
	if time.Since(got.Time) > time.Minute {
		t.Fatalf("the time is %v", got.Time)
	}
	got.Time = time.Time{}
	want := Snapshot{
		PilotName: "Sample_Vex", ShipClass: "AEGS_Gladius",
		Path:         []Spot{{"example_Nyx", "Nyx"}, {"example_Example Reach", "Example Reach"}},
		Jurisdiction: "UEE", Mode: "SC_Default",
	}
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("got  %+v\nwant %+v", got, want)
	}
}

func TestClientAsksForThePassphraseAgainUntilItFits(t *testing.T) {
	game := &fakegame.Telemetry{Passphrase: "new"}
	game.Show(fakegame.Frame40(gladius))
	address, err := game.Start("127.0.0.1:0", true)
	if err != nil {
		t.Fatal(err)
	}
	defer game.Stop()

	var mu sync.Mutex
	passphrase := "old"
	w := watch(t, address, func() string { mu.Lock(); defer mu.Unlock(); return passphrase })
	w.expect(t, Locked)
	mu.Lock()
	passphrase = "new"
	mu.Unlock()
	w.expect(t, Locked, Live)
}

// The game refuses a wrong passphrase every time. Asking again and again would only cost it time.
func TestClientSendsARefusedPassphraseOnce(t *testing.T) {
	game := &fakegame.Telemetry{Passphrase: "new"}
	address, err := game.Start("127.0.0.1:0", true)
	if err != nil {
		t.Fatal(err)
	}

	var mu sync.Mutex
	var states []State
	looks := 0
	client := &Client{
		Address: address, OnSnapshot: func(Snapshot) {},
		OnState:     func(s State) { mu.Lock(); defer mu.Unlock(); states = append(states, s) },
		Passphrases: func() []string { mu.Lock(); defer mu.Unlock(); looks++; return []string{"old", "older"} },
	}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { defer close(done); _ = client.Run(ctx) }()
	defer func() { cancel(); <-done }()
	until := func(what string, reached func() bool) {
		t.Helper()
		for deadline := time.Now().Add(10 * time.Second); time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
			mu.Lock()
			ok := reached()
			mu.Unlock()
			if ok {
				return
			}
		}
		t.Fatalf("never: %s; %v after %d looks", what, states, looks)
	}

	until("ten looks", func() bool { return looks >= 10 })
	mu.Lock()
	if !slices.Equal(states, []State{Locked}) {
		t.Errorf("got %v, want one refusal for both together", states)
	}
	mu.Unlock()

	// The game goes away, and that is no refusal any more.
	game.Stop()
	until("off", func() bool { return states[len(states)-1] == Off })
}

// A player made a new passphrase in the game, and an older one is still in user.cfg.
func TestClientTriesTheOtherPassphraseWhenTheGameRefusesOne(t *testing.T) {
	game := &fakegame.Telemetry{Passphrase: "new"}
	game.Show(fakegame.Frame40(gladius))
	address, err := game.Start("127.0.0.1:0", true)
	if err != nil {
		t.Fatal(err)
	}
	defer game.Stop()

	states := make(chan State, 100)
	client := &Client{Address: address, OnSnapshot: func(Snapshot) {}, OnState: func(s State) { states <- s }, Passphrases: func() []string { return []string{"old", "new"} }}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { defer close(done); _ = client.Run(ctx) }()
	defer func() { cancel(); <-done }()
	select {
	case state := <-states:
		if state != Live && state != Waiting {
			t.Fatalf("got %v first", state)
		}
	case <-time.After(10 * time.Second):
		t.Fatal("no answer")
	}
}

func TestClientNoticesABuildWithoutTelemetry(t *testing.T) {
	game := &fakegame.Telemetry{}
	address, err := game.Start("127.0.0.1:0", false)
	if err != nil {
		t.Fatal(err)
	}
	defer game.Stop()
	watch(t, address, none).expect(t, NotOffered)
}

func TestClientReportsAClosedPort(t *testing.T) {
	game := &fakegame.Telemetry{}
	address, err := game.Start("127.0.0.1:0", true)
	if err != nil {
		t.Fatal(err)
	}
	game.Stop()
	watch(t, address, none).expect(t, Off)
}

func TestClientOnlyTalksToThisComputer(t *testing.T) {
	for _, address := range []string{"192.0.2.1:2942", "example.com:2942", "localhost:2942", "127.0.0.1", ""} {
		client := &Client{Address: address}
		ctx, cancel := context.WithTimeout(context.Background(), time.Second)
		if err := client.Run(ctx); err == nil || ctx.Err() != nil {
			t.Errorf("%q was accepted", address)
		}
		cancel()
	}
}

func TestTheWalletBalanceIsThrownAway(t *testing.T) {
	data, err := proto.Marshal(fakegame.Frame40(gladius))
	if err != nil {
		t.Fatal(err)
	}
	balance := protowire.AppendVarint(nil, fakegame.WalletBalance)
	if !bytes.Contains(data, balance) {
		t.Fatal("the test frame has no balance, so this test would prove nothing")
	}

	tick := &wire.Tick{}
	if err := (codec{}).Unmarshal(mem.BufferSlice{mem.SliceBuffer(data)}, tick); err != nil {
		t.Fatal(err)
	}
	if tick.GetCraft().GetDetails().GetClass() != "AEGS_Gladius" {
		t.Fatalf("got %v", tick)
	}
	kept, err := proto.Marshal(tick)
	if err != nil || bytes.Contains(kept, balance) {
		t.Fatalf("the balance is still there: %x, %v", kept, err)
	}
}

// The game sends far more frames than the app needs. Most of them must not even be decoded.
func TestOnlySomeFramesAreRead(t *testing.T) {
	read := 0
	for _, wanted := range []bool{true, false, false, true} {
		next := &frame{wanted: wanted}
		data, err := codec{}.Marshal(&wire.Tick{Session: &wire.Session{Mode: "SC_Default"}})
		if err != nil {
			t.Fatal(err)
		}
		if err := (codec{}).Unmarshal(data, next); err != nil {
			t.Fatal(err)
		}
		if got := next.tick.GetSession().GetMode() != ""; got != wanted {
			t.Errorf("a frame that is wanted=%v was decoded=%v", wanted, got)
		}
		if wanted {
			read++
		}
	}
	if read != 2 {
		t.Fatalf("%d frames read, want 2", read)
	}
}
