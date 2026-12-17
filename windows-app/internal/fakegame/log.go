// Package fakegame plays the part of Star Citizen: it writes Game.log lines and serves telemetry, with made-up
// pilots. The end-to-end tests and cmd/fakegame use it, the app itself does not.
package fakegame

import (
	"fmt"
	"strings"
	"time"
)

// Pilot is a made-up player.
type Pilot struct{ Name, ID string }

// The cast of every test.
var (
	Vex    = Pilot{"Sample_Vex", "100000000001"}
	Maru   = Pilot{"Test-Maru", "100000000002"}
	Orrin  = Pilot{"Example_Orrin", "100000000003"}
	Nobody = Pilot{"none", "0"}
)

// Ship is a vehicle in the game world.
type Ship struct{ Class, ID string }

func (s Ship) String() string { return s.Class + "_" + s.ID }

// Line puts the game's time stamp and line ending around a text.
func Line(at time.Time, text string) string {
	return "<" + at.UTC().Format("2006-01-02T15:04:05.000Z") + "> " + text + "\r\n"
}

// Header is the start of a new log.
func Header(at time.Time, channel, version, branch string) string {
	lines := []string{
		`BackupNameAttachment=" Build(10000001) 01 Jan 26 (00 00 00)"  -- used by backup system`,
		"Log started on " + at.UTC().Format(time.ANSIC),
		`Executable: C:\Games\StarCitizen\` + channel + `\Bin64\StarCitizen.exe`,
		"FileVersion: " + version,
		"ProductVersion: " + version,
		"Branch: " + branch,
	}

	var log strings.Builder
	for _, line := range lines {
		log.WriteString(Line(at, line))
	}

	return log.String()
}

// Login is the line with the player's name and id. The account id in it must never leave the parser.
func Login(p Pilot) string {
	return fmt.Sprintf("[Notice] <AccountLoginCharacterStatus_Character> Character: createdAt 1700000000000 - updatedAt 1700000000001 - geid %s - accountId 7654321 - name %s - state STATE_CURRENT [Team_GameServices][Login]", p.ID, p.Name)
}

// Mode is written while the game loads a mode such as SC_Default.
func Mode(rules string) string {
	return fmt.Sprintf(`[Notice] <Context Establisher Done> establisher="CReplicationModel" runningTime=12.345678 map="megamap" gamerules="%s" sessionId="00000000-0000-0000-0000-000000000000" [Team_Network][Network][Replication][Loading][Persistence]`, rules)
}

// Destroyed is the line about a destroyed vehicle.
func Destroyed(ship Ship, ownerID, reason string, killer Pilot) string {
	return DestroyedLevel(ship, ownerID, reason, 0, 2, killer)
}

// DestroyedLevel is the same line with the damage levels spelled out: 1 is disabled, 2 is destroyed.
func DestroyedLevel(ship Ship, ownerID, reason string, from, to int, killer Pilot) string {
	return fmt.Sprintf("[Notice] <Vehicle Destroyed> Vehicle '%s' [%s] class '%s' (owner player [%s], driver [0]) destroyed: reason [%s] level [%d] -> [%d] flags [2022] killer '%s' [%s] authority [0] [Team_CGP4][Vehicle]",
		ship, ship.ID, ship.Class, ownerID, reason, from, to, killer.Name, killer.ID)
}

// Station is written when the player arrives at a place with an inventory.
func Station(p Pilot, code string) string {
	return fmt.Sprintf("[Notice] <RequestLocationInventory> Player[%s] requested inventory for Location[%s] [Team_CoreGameplayFeatures][Inventory]", p.Name, code)
}

// Landing is written when the player's landing place changes. To "0" means that the player left it.
func Landing(p Pilot, from, to string) string {
	return fmt.Sprintf("[Notice] <Update Inventory Location> Player [%s] is changing location. Landing [%s] -> [%s]. Location [1] -> [2]. Pending [0] [Team_CoreGameplayFeatures][Inventory]", p.Name, from, to)
}

// Grid is written when things load in the space around a body.
func Grid(body string) string {
	return "SURROGATE enabling grid surrogate tracking for cluster_example_069 (Example Reach) (1.000000 2.000000 3.000000) in grid of " + body
}

// ThrownOut is written for a person whose ship blew up around them.
func ThrownOut(p Pilot, ship Ship, zone string) string {
	return fmt.Sprintf("[Notice] <[ActorState] Dead> [ACTOR STATE][CSCActorControlStateDead::PrePhysicsUpdate] Actor '%s' [%s] ejected from zone '%s' [%s] to zone '%s' [1] due to previous zone being in a destroyed vehicle with detached interior. [Team_ActorFeatures][Actor]",
		p.Name, p.ID, ship, ship.ID, zone)
}

// RouteStart is written when a quantum route is worked out.
func RouteStart(ship Ship, name string) string {
	return fmt.Sprintf("[Notice] <Calculate Route> [ItemNavigation][CL][1] | NOT AUTH | %s[%s]|CSCItemNavigation::CalculateRoute|Projected Start Location is %s for route to destination OOC_Example [Team_CGP4][QuantumTravel]", ship, ship.ID, name)
}

// QuantumTarget is written when the player picks a destination.
func QuantumTarget(ship Ship, destination string) string {
	return fmt.Sprintf("[Notice] <Player Selected Quantum Target - Local> [ItemNavigation][CL][1] | NOT AUTH | %s[%s]|CSCItemNavigation::OnPlayerSelectedQuantumTarget|Player has selected point %s as their destination, routing locally [Team_CGP4][QuantumTravel]", ship, ship.ID, destination)
}

// QuantumArrival is written when a ship reaches its destination.
func QuantumArrival(ship Ship) string {
	return fmt.Sprintf("[Notice] <Quantum Drive Arrived - Arrived at Final Destination> [ItemNavigation][CL][1] | NOT AUTH | %s[%s]|CSCItemNavigation::OnQuantumDriveArrived|Quantum Drive has arrived at final destination [Team_CGP4][QuantumTravel]", ship, ship.ID)
}

// Jurisdiction is the message on the player's screen when crossing a border.
func Jurisdiction(name string) string {
	return fmt.Sprintf(`[Notice] <SHUDEvent_OnNotification> Added notification "Entered %s Jurisdiction: " [0] to queue. New queue size: 1, MissionId: [00000000-0000-0000-0000-000000000000], ObjectiveId: [] [Team_CoreGameplayFeatures][Missions][Comms]`, name)
}

// SeatLeft is written when the player leaves the pilot seat.
func SeatLeft(ship Ship) string {
	return fmt.Sprintf("[Notice] <Vehicle Control Flow> CVehicleMovementBase::ClearDriver: Local client node [1] releasing control token for '%s' [%s] [Team_CGP4][Vehicle]", ship, ship.ID)
}

// Noise is a line the app has no use for. Two thirds of a real log look like this.
func Noise(n int) string {
	switch n % 3 {
	case 0:
		return fmt.Sprintf("CPU Particle Limit reached for emitter example_emitter_%d: 4096 of 4096 in use", n)
	case 1:
		return fmt.Sprintf("[Notice] <StatObjLoad> Example object %d loaded with 3 LODs [Team_Graphics][Assets]", n)
	default:
		return fmt.Sprintf("[Error] <Example Asset Missing> Could not find 'objects/example/part_%d.cgf', using the default [Team_Assets][Streaming]", n)
	}
}
