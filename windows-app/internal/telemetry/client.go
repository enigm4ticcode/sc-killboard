// Package telemetry reads the game's local telemetry stream. It only ever reads: the game also offers calls
// that press buttons in the cockpit, and this package does not know them.
package telemetry

import (
	"context"
	"fmt"
	"net"
	"slices"
	"time"

	"google.golang.org/grpc"
	"google.golang.org/grpc/codes"
	"google.golang.org/grpc/credentials/insecure"
	"google.golang.org/grpc/encoding"
	"google.golang.org/grpc/mem"
	"google.golang.org/grpc/metadata"
	"google.golang.org/grpc/status"
	"google.golang.org/protobuf/proto"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/telemetry/wire"
)

// DefaultAddress is where the game serves telemetry on the player's own PC.
const DefaultAddress = "127.0.0.1:2942"

// Method is the full name of the one call this app makes.
const Method = "/sc.game.telemetry.v1.GameTelemetryService/TelemetryStream"

// State of the connection to the game.
type State string

const (
	// Off means that nothing answers: the game is not running or its telemetry is switched off.
	Off State = "off"
	// Waiting means connected without data. This is normal until the player has spawned.
	Waiting State = "waiting"
	// Live means that data is arriving.
	Live State = "live"
	// Locked means that the game wants another passphrase.
	Locked State = "locked"
	// NotOffered means that something answers, but this build of the game has no telemetry.
	NotOffered State = "not_offered"
)

// Snapshot is one moment of the game. On 4.x only ShipClass is ever filled in, besides the time.
type Snapshot struct {
	Time         time.Time // when it arrived, by this PC's clock, like the times in Game.log
	PilotName    string
	ShipClass    string // empty while the player is not in a ship
	Path         []Spot
	Jurisdiction string
	Mode         string
}

// Spot is one level of the place the player is at.
type Spot struct{ ID, Name string }

var (
	firstRetry = time.Second
	lastRetry  = 10 * time.Second
	// Frames stop in menus and loading screens.
	silence = 5 * time.Second
)

// SampleEvery is how often a frame is read unless Client.Every says otherwise. The game sends frames many times a
// second, but what the app wants to know changes with a new ship, place or mode.
const SampleEvery = 500 * time.Millisecond

// frame is one message of the stream. Only a wanted one is decoded, see codec.
type frame struct {
	wanted bool
	tick   wire.Tick
}

// Client keeps one stream open and comes back when the game does.
type Client struct {
	// Address of the game's server. Only addresses on this computer are accepted.
	Address string

	// Passphrases is asked before every attempt, because the game can make a new one at any time. It returns those that
	// may be right, the likeliest first, or none. They are only ever sent to Address, and one the game refused is not
	// sent again while the game answers.
	Passphrases func() []string

	// Every is the shortest time between two frames that are read; the frames in between are dropped before they
	// are decoded. Zero means SampleEvery.
	Every time.Duration

	// OnState and OnSnapshot are called from one goroutine, never at the same time.
	OnState    func(State)
	OnSnapshot func(Snapshot)
}

// Run reads telemetry until ctx ends.
func (c *Client) Run(ctx context.Context) error {
	host, _, err := net.SplitHostPort(c.Address)
	if ip := net.ParseIP(host); err != nil || ip == nil || !ip.IsLoopback() {
		return fmt.Errorf("telemetry is only read from this computer, not from %q", c.Address)
	}

	retry, refused := firstRetry, map[string]bool{}
	for ctx.Err() == nil {
		passphrase, isLast := "", true
		if known := c.Passphrases(); len(known) > 0 {
			left := slices.DeleteFunc(slices.Clone(known), func(one string) bool { return refused[one] })
			if len(left) == 0 {
				// The game refuses them again until there is another one, so it is only asked whether it is still there.
				if !c.isThere(ctx) && ctx.Err() == nil {
					clear(refused)
					c.OnState(Off)
				}
				select {
				case <-ctx.Done():
				case <-time.After(lastRetry):
				}
				continue
			}
			passphrase, isLast = left[0], len(left) == 1
		}
		received, err := c.stream(ctx, passphrase)
		if ctx.Err() != nil {
			break
		}

		state := stateAfter(err)
		if state == Locked && passphrase != "" {
			refused[passphrase] = true
			if !isLast {
				continue
			}
		}
		c.OnState(state)
		if received {
			retry = firstRetry
		}

		select {
		case <-ctx.Done():
		case <-time.After(retry):
		}
		retry = min(retry*3/2, lastRetry)
	}

	return ctx.Err()
}

// isThere tells whether the game still listens. It is told nothing.
func (c *Client) isThere(ctx context.Context) bool {
	connection, err := (&net.Dialer{Timeout: time.Second}).DialContext(ctx, "tcp", c.Address)
	if err != nil {
		return false
	}
	_ = connection.Close()

	return true
}

func stateAfter(err error) State {
	switch status.Code(err) {
	case codes.Unauthenticated, codes.PermissionDenied:
		return Locked
	case codes.Unimplemented:
		return NotOffered
	default:
		return Off
	}
}

// stream opens the stream once and reads it to its end.
func (c *Client) stream(ctx context.Context, passphrase string) (received bool, err error) {
	connection, err := grpc.NewClient(
		"passthrough:///"+c.Address,
		grpc.WithTransportCredentials(insecure.NewCredentials()), // the game speaks plain HTTP/2, on this computer
		grpc.WithNoProxy(),
		grpc.WithDefaultCallOptions(grpc.ForceCodecV2(codec{})),
	)
	if err != nil {
		return false, err
	}
	defer connection.Close()

	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	if passphrase != "" {
		ctx = metadata.AppendToOutgoingContext(ctx, "authorization", "Bearer "+passphrase)
	}

	stream, err := connection.NewStream(ctx, &grpc.StreamDesc{ServerStreams: true}, Method)
	if err != nil {
		return false, err
	}
	if err := stream.SendMsg(&wire.Open{}); err != nil {
		// The real reason is in the answer.
		return false, stream.RecvMsg(&wire.Tick{})
	}
	if err := stream.CloseSend(); err != nil {
		return false, err
	}

	return c.read(stream)
}

func (c *Client) read(stream grpc.ClientStream) (received bool, err error) {
	every := c.Every
	if every <= 0 {
		every = SampleEvery
	}
	ticks := make(chan *wire.Tick)
	end := make(chan error, 1)
	stop := make(chan struct{})
	defer close(stop)
	go func() {
		var last time.Time
		for {
			next := &frame{wanted: time.Since(last) >= every}
			if err := stream.RecvMsg(next); err != nil {
				end <- err
				return
			}
			if !next.wanted {
				continue
			}
			last = time.Now()
			select {
			case ticks <- &next.tick:
			case <-stop:
				return
			}
		}
	}()

	// A refusal comes at once. Only a stream that stays open is a connection.
	state := Off
	quiet := time.NewTimer(200 * time.Millisecond)
	defer quiet.Stop()

	for {
		select {
		case err := <-end: // also when ctx ends
			return received, err
		case <-quiet.C:
			state = Waiting
			c.OnState(state)
		case tick := <-ticks:
			received = true
			quiet.Reset(silence)
			if state != Live {
				state = Live
				c.OnState(state)
			}
			c.OnSnapshot(snapshot(tick, time.Now()))
		}
	}
}

func snapshot(tick *wire.Tick, now time.Time) Snapshot {
	ship := tick.GetCraft().GetDetails()
	player := tick.GetPlayer().GetDetails()
	result := Snapshot{
		Time:         now,
		PilotName:    player.GetPilotName(),
		ShipClass:    ship.GetClass(),
		Jurisdiction: player.GetWhereabouts().GetJurisdiction().GetLabel(),
		Mode:         tick.GetSession().GetMode(),
	}
	for _, spot := range player.GetWhereabouts().GetPath() {
		result.Path = append(result.Path, Spot{ID: spot.GetId(), Name: spot.GetLabel()})
	}

	return result
}

// codec is the usual protobuf codec, except that it throws away every field telemetry.proto does not name.
// The standard one would keep their raw bytes, and with them the wallet balance.
type codec struct{}

var _ encoding.CodecV2 = codec{}

func (codec) Name() string { return "proto" }

func (codec) Marshal(v any) (mem.BufferSlice, error) {
	data, err := proto.Marshal(v.(proto.Message))

	return mem.BufferSlice{mem.SliceBuffer(data)}, err
}

func (codec) Unmarshal(data mem.BufferSlice, v any) error {
	var message proto.Message
	switch target := v.(type) {
	case *frame:
		if !target.wanted {
			return nil
		}
		message = &target.tick
	case proto.Message:
		message = target
	}

	buffer := data.MaterializeToBuffer(mem.DefaultBufferPool())
	defer buffer.Free()

	return proto.UnmarshalOptions{DiscardUnknown: true}.Unmarshal(buffer.ReadOnlyData(), message)
}
