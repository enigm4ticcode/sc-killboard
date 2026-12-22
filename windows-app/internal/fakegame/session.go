package fakegame

import (
	"os"
	"path/filepath"
	"time"
)

// Versions the fake game can play.
const (
	Version4 = "4.10.201.48085"
	Version5 = "5.0.204.12554"
)

// Install makes a folder like an installed channel of the game and returns the path of its Game.log.
func Install(root, channel string) (string, error) {
	folder := filepath.Join(root, channel)
	if err := os.MkdirAll(filepath.Join(folder, "Bin64"), 0o755); err != nil {
		return "", err
	}
	if err := os.WriteFile(filepath.Join(folder, "Bin64", "StarCitizen.exe"), nil, 0o644); err != nil {
		return "", err
	}

	return filepath.Join(folder, "Game.log"), nil
}

// Append writes text to the log and closes the file again.
func Append(path, text string) error {
	file, err := os.OpenFile(path, os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0o644)
	if err != nil {
		return err
	}
	if _, err := file.WriteString(text); err != nil {
		file.Close()
		return err
	}

	return file.Close()
}

// Step is one moment of the story: the line it writes and the telemetry from then on.
type Step struct {
	Text   string
	InShip bool
	Place  string
}

// The ships of the story.
var (
	VexGladius = Ship{"AEGS_Gladius", "900000000201"}
	MaruMantis = Ship{"RSI_Mantis", "900000000103"}
	MaruArrow  = Ship{"ANVL_Arrow", "900000000104"}
	OrrinCutty = Ship{"DRAK_Cutlass_Black", "900000000105"}
	Pirate     = Ship{"DRAK_Cutter_PU_AI_CRIM", "900000000901"}
)

// Story is one evening of Sample_Vex: two kills, one kill by somebody else and one loss to a player.
// The other destroyed ships must not be reported, the two crashes among them.
var Story = []Step{
	{Mode("SC_Frontend"), false, ""},
	{Login(Vex), false, ""},
	{Mode("SC_Default"), false, ""},
	{Landing(Vex, "0", "55"), false, "Area18"},
	{Station(Vex, "Stanton3_Area18"), false, "Area18"},
	{Jurisdiction("ArcCorp"), false, "Area18"},
	{Landing(Vex, "55", "0"), true, "ArcCorp"},
	{QuantumTarget(VexGladius, "OOC_Stanton_3a_Lyria"), true, "ArcCorp"},
	{RouteStart(VexGladius, "ArcCorp"), true, "ArcCorp"},
	{QuantumArrival(VexGladius), true, "Lyria"},
	{Destroyed(Pirate, "0", "Combat", Vex), true, "Lyria"},                                     // a computer's ship
	{DestroyedLevel(MaruMantis, Maru.ID, "Combat", 0, 1, Vex), true, "Lyria"},                  // only disabled
	{DestroyedLevel(MaruMantis, Maru.ID, "SelfDestruct", 1, 2, Vex), true, "Lyria"},            // kill 1
	{ThrownOut(Maru, MaruMantis, "OOC_Stanton_3a_Lyria"), true, "Lyria"},                       //
	{Destroyed(OrrinCutty, Orrin.ID, "Combat", Maru), true, "Lyria"},                           // a kill Vex saw
	{Destroyed(MaruArrow, Maru.ID, "Combat", Vex), true, "Lyria"},                              // kill 2
	{Destroyed(Ship{"RSI_Aurora", "900000000106"}, Maru.ID, "Collision", Maru), true, "Lyria"}, // Maru's crash
	{SeatLeft(VexGladius), false, "Lyria"},
	{Destroyed(VexGladius, Vex.ID, "Combat", Maru), false, "Lyria"}, // a loss
	{Station(Vex, "Stanton3_Area18"), false, "Area18"},
	{QuantumTarget(Ship{"AEGS_Gladius", "900000000202"}, "OOC_Stanton_3b_Wala"), true, "ArcCorp"},
	{Destroyed(Ship{"AEGS_Gladius", "900000000202"}, Vex.ID, "Collision", Vex), false, "ArcCorp"}, // Vex's crash
	{Mode("EA_FreeFlight"), true, ""},
	{Destroyed(Ship{"RSI_Mantis", "900000000107"}, Maru.ID, "Combat", Vex), true, ""}, // Arena Commander
	{Mode("SC_Frontend"), false, ""},
}

// StoryReports is the number of kills and losses of the Story the app has to report.
const StoryReports = 4

// Play writes the story into the log at path, one step after each pause, and keeps the telemetry in line with
// it. It starts a new log, as the game does. stop ends it early.
func Play(path, version string, telemetry *Telemetry, pause time.Duration, stop <-chan struct{}) error {
	is5 := version == Version5
	branch := "sc-alpha-4.10.0"
	if is5 {
		branch = "sc-alpha-5.0.0"
	}
	channel := filepath.Base(filepath.Dir(path))
	if err := os.WriteFile(path, []byte(Header(time.Now(), channel, version, branch)), 0o644); err != nil {
		return err
	}

	for n, step := range Story {
		// Nobody arrives somewhere and shoots a ship in the same moment, and the app reads only some of the frames.
		wait := pause
		if n > 0 && telemetry != nil && Story[n-1].Text == QuantumArrival(VexGladius) {
			wait = max(pause, time.Second)
		}
		select {
		case <-stop:
			return nil
		case <-time.After(wait):
		}

		ship := Ship{}
		if step.InShip {
			ship = VexGladius
		}
		if telemetry != nil {
			switch {
			case step.Place == "":
				telemetry.Show(nil)
			case is5:
				telemetry.Show(Frame50(Vex, ship, "SC_Default", "ArcCorp", "Stanton", step.Place))
			default:
				telemetry.Show(Frame40(ship))
			}
		}
		if err := Append(path, Line(time.Now(), Noise(n))+Line(time.Now(), step.Text)); err != nil {
			return err
		}
	}

	return nil
}
