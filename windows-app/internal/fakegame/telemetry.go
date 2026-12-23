package fakegame

import (
	"net"
	"sync"
	"time"

	"google.golang.org/grpc"
	"google.golang.org/grpc/codes"
	"google.golang.org/grpc/metadata"
	"google.golang.org/grpc/status"
	"google.golang.org/protobuf/encoding/protowire"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/telemetry/wire"
)

// WalletBalance is in every frame, as in the real game, so that tests can prove that the app drops it.
const WalletBalance = 123456789

// Telemetry serves frames like the game does on 127.0.0.1.
type Telemetry struct {
	// Passphrase that clients have to send, if any.
	Passphrase string

	server *grpc.Server
	mu     sync.Mutex
	frame  *wire.Tick
}

// Show sets the frame that is sent from now on. nil is silence, as in the menu.
func (t *Telemetry) Show(frame *wire.Tick) {
	t.mu.Lock()
	defer t.mu.Unlock()
	t.frame = frame
}

// Start serves on an address such as 127.0.0.1:0 and returns the one in use. Without service it answers like a
// build of the game that has the server but no telemetry.
func (t *Telemetry) Start(address string, service bool) (string, error) {
	listener, err := net.Listen("tcp", address)
	if err != nil {
		return "", err
	}

	server := grpc.NewServer()
	t.server = server
	if service {
		server.RegisterService(&grpc.ServiceDesc{
			ServiceName: "sc.game.telemetry.v1.GameTelemetryService",
			HandlerType: (*any)(nil),
			Streams:     []grpc.StreamDesc{{StreamName: "TelemetryStream", ServerStreams: true, Handler: t.stream}},
		}, nil)
	}
	go func() { _ = server.Serve(listener) }()

	return listener.Addr().String(), nil
}

// Stop ends all streams at once, like a game that closes.
func (t *Telemetry) Stop() { t.server.Stop() }

func (t *Telemetry) stream(_ any, stream grpc.ServerStream) error {
	if t.Passphrase != "" {
		sent, _ := metadata.FromIncomingContext(stream.Context())
		if got := sent.Get("authorization"); len(got) != 1 || got[0] != "Bearer "+t.Passphrase {
			return status.Error(codes.Unauthenticated, "wrong passphrase")
		}
	}
	if err := stream.RecvMsg(&wire.Open{}); err != nil {
		return err
	}

	ticker := time.NewTicker(50 * time.Millisecond)
	defer ticker.Stop()
	for {
		t.mu.Lock()
		frame := t.frame
		t.mu.Unlock()
		if frame != nil {
			if err := stream.SendMsg(frame); err != nil {
				return err
			}
		}

		select {
		case <-stream.Context().Done():
			return nil
		case <-ticker.C:
		}
	}
}

// Frame40 is a frame as the 4.x game sends it: no name, no place, no mode.
func Frame40(ship Ship) *wire.Tick {
	frame := &wire.Tick{Player: &wire.Player{
		Body:    &wire.Body{Health: &wire.Level{Now: 100}},
		Details: &wire.PlayerDetails{},
	}}
	if ship.Class != "" {
		frame.Craft = &wire.Craft{Details: &wire.CraftDetails{FullName: ship.String(), Class: ship.Class}}
	}

	// Field 4 of the player's details is the wallet balance.
	balance := protowire.AppendVarint(protowire.AppendTag(nil, 4, protowire.VarintType), WalletBalance)
	frame.Player.Details.ProtoReflect().SetUnknown(balance)

	return frame
}

// Frame50 is a frame as the 5.x game describes it. places are display names from the widest to the closest.
func Frame50(pilot Pilot, ship Ship, mode, jurisdiction string, places ...string) *wire.Tick {
	frame := Frame40(ship)
	frame.Clock = &wire.Clock{GameTimeMs: time.Now().UnixMilli()}
	frame.Session = &wire.Session{Mode: mode}

	where := &wire.Whereabouts{Jurisdiction: &wire.Spot{Id: "example_jurisdiction", Label: jurisdiction}}
	for _, place := range places {
		where.Path = append(where.Path, &wire.Spot{Id: "example_" + place, Label: place})
	}
	frame.Player.Details.PilotName = pilot.Name
	frame.Player.Details.Whereabouts = where

	return frame
}
