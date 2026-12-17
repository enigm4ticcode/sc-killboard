// Command fakegame plays an evening of Star Citizen with made-up pilots, so that the app can be tried without
// the game: it writes a Game.log in real time and serves telemetry.
//
//	go run ./cmd/fakegame -dir /tmp/fake/StarCitizen
//	go run ./cmd/killboard-cli -game-dir /tmp/fake/StarCitizen
package main

import (
	"bufio"
	"flag"
	"fmt"
	"log"
	"os"
	"os/signal"
	"time"

	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/fakegame"
	"github.com/enigm4ticcode/sc-killboard/windows-app/internal/telemetry"
)

func main() {
	dir := flag.String("dir", "", "StarCitizen folder to play in; it is created (required)")
	channel := flag.String("channel", "LIVE", "channel folder")
	mode := flag.Int("game", 4, "version of the game: 4 or 5")
	address := flag.String("telemetry", telemetry.DefaultAddress, `address for the telemetry, or "off"`)
	passphrase := flag.String("passphrase", "", "passphrase telemetry clients have to send (5.x)")
	pause := flag.Duration("pause", 2*time.Second, "time between two lines")
	install := flag.Bool("install", false, "only create the game's folder with the log of an earlier start, then stop")
	filler := flag.Int("filler-mb", 0, "only write a log of this size with useless lines and the story at its end, then stop")
	flag.Parse()

	stop := make(chan os.Signal, 1)
	signal.Notify(stop, os.Interrupt)

	if err := run(*dir, *channel, *mode, *address, *passphrase, *pause, *filler, *install, stop); err != nil {
		log.Fatal(err)
	}
}

func run(dir, channel string, game int, address, passphrase string, pause time.Duration, filler int, install bool, interrupt <-chan os.Signal) error {
	if dir == "" {
		return fmt.Errorf("-dir is missing")
	}
	path, err := fakegame.Install(dir, channel)
	if err != nil {
		return err
	}
	version := fakegame.Version4
	if game == 5 {
		version = fakegame.Version5
	}
	if install {
		return os.WriteFile(path, []byte(fakegame.Header(time.Now(), channel, version, "sc-alpha")), 0o644)
	}
	if filler > 0 {
		return writeFiller(path, channel, version, filler)
	}

	var server *fakegame.Telemetry
	if address != "off" {
		server = &fakegame.Telemetry{Passphrase: passphrase}
		where, err := server.Start(address, true)
		if err != nil {
			return err
		}
		defer server.Stop()
		log.Println("telemetry on", where)
	}

	stop := make(chan struct{})
	go func() { <-interrupt; close(stop) }()
	log.Println("writing", path)
	if err := fakegame.Play(path, version, server, pause, stop); err != nil {
		return err
	}
	select {
	case <-stop:
	default:
		log.Printf("the story is over: %d reports expected. Stop with Ctrl+C", fakegame.StoryReports)
		<-stop
	}

	return nil
}

func writeFiller(path, channel, version string, megabytes int) error {
	file, err := os.Create(path)
	if err != nil {
		return err
	}
	defer file.Close()

	out := bufio.NewWriterSize(file, 1<<20)
	written, err := out.WriteString(fakegame.Header(time.Now(), channel, version, "sc-alpha-4.10.0"))
	for n := 0; err == nil && written < megabytes<<20; n++ {
		var count int
		count, err = out.WriteString(fakegame.Line(time.Now(), fakegame.Noise(n)))
		written += count
	}
	for _, step := range fakegame.Story {
		if err == nil {
			_, err = out.WriteString(fakegame.Line(time.Now(), step.Text))
		}
	}
	if err == nil {
		err = out.Flush()
	}

	return err
}
