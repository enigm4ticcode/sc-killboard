// Command icons draws the app's icons from the mark in mark.go: .ico files with a picture for every size Windows
// asks for, and the mark itself for the window. Run it from windows-app.
package main

import (
	"bytes"
	"encoding/binary"
	"fmt"
	"image"
	"image/color"
	"image/png"
	"log"
	"os"
	"path/filepath"
	"strings"
)

const (
	iconFolder = "cmd/sc-killboard/icons"
	markFile   = "frontend/src/assets/mark.svg"
)

var (
	appSizes  = []int{16, 20, 24, 32, 40, 48, 64, 128, 256}
	traySizes = []int{16, 20, 24, 28, 32, 40, 48, 64}
)

func main() {
	for path, content := range map[string][]byte{
		filepath.Join(iconFolder, "app.ico"):            ico(appSizes, tile),
		filepath.Join(iconFolder, "tray-recording.ico"): ico(traySizes, tile),
		filepath.Join(iconFolder, "tray-attention.ico"): ico(traySizes, attention),
		// Without its tile the mark needs the color that stands out from the taskbar.
		filepath.Join(iconFolder, "tray-waiting-light.ico"): ico(traySizes, plain(dark)),
		filepath.Join(iconFolder, "tray-waiting-dark.ico"):  ico(traySizes, plain(light)),
		markFile: svg(),
	} {
		if err := os.WriteFile(path, content, 0o644); err != nil {
			log.Fatal(err)
		}
	}
}

// paint returns the color at a point of a picture of the given size in pixels. Coordinates run from 0 to 1.
type paint func(size int, at point) color.NRGBA

// tile is the app's icon: the mark on blue.
func tile(size int, at point) color.NRGBA {
	// The mark has 10 of 16 pixels; its edges meet whole pixels where the size allows it.
	const margin = 3.0 / 16
	switch {
	case !inTile(at):
		return color.NRGBA{}
	case inMark(size, point{(at.x - margin) / (1 - 2*margin), (at.y - margin) / (1 - 2*margin)}):
		return dark
	default:
		return blue
	}
}

// plain is the mark alone in one color.
func plain(fill color.NRGBA) paint {
	return func(size int, at point) color.NRGBA {
		const margin = 1.0 / 16
		if inMark(size, point{(at.x - margin) / (1 - 2*margin), (at.y - margin) / (1 - 2*margin)}) {
			return fill
		}

		return color.NRGBA{}
	}
}

// attention is the app's icon with an exclamation mark in a corner.
func attention(size int, at point) color.NRGBA {
	const radius, gap = 5.0 / 16, 1.0 / 16
	x, y := at.x-(1-radius), at.y-(1-radius)
	switch distance := x*x + y*y; {
	case distance > (radius+gap)*(radius+gap):
		return tile(size, at)
	case distance > radius*radius:
		return dark // the edge of the badge on a light taskbar
	case abs(x) < 1.0/16 && (y > -4.0/16 && y < 0.6/16 || y > 1.6/16 && y < 3.6/16):
		return dark
	default:
		return light
	}
}

func abs(x float64) float64 { return max(x, -x) }

func inTile(at point) bool { return at.x+at.y <= 2-tileCut }

func inMark(size int, at point) bool {
	at = point{at.x * 100, at.y * 100}
	outlines := mark
	if size <= 24 {
		outlines = smallMark
	}
	for _, outline := range outlines {
		if inside(outline, at) {
			return true
		}
	}

	return false
}

func inside(outline []point, at point) bool {
	in := false
	for i, a := range outline {
		b := outline[(i+1)%len(outline)]
		if (a.y > at.y) != (b.y > at.y) && at.x < (b.x-a.x)*(at.y-a.y)/(b.y-a.y)+a.x {
			in = !in
		}
	}

	return in
}

// draw paints a picture. Every pixel is the average of many points, so that slanted edges are smooth.
func draw(size int, paint paint) image.Image {
	const steps = 16
	picture := image.NewNRGBA(image.Rect(0, 0, size, size))
	for y := range size {
		for x := range size {
			var r, g, b, a int
			for i := range steps * steps {
				at := point{
					(float64(x) + (float64(i%steps)+0.5)/steps) / float64(size),
					(float64(y) + (float64(i/steps)+0.5)/steps) / float64(size),
				}
				c := paint(size, at)
				r, g, b, a = r+int(c.R)*int(c.A), g+int(c.G)*int(c.A), b+int(c.B)*int(c.A), a+int(c.A)
			}
			if a > 0 {
				picture.SetNRGBA(x, y, color.NRGBA{uint8(r / a), uint8(g / a), uint8(b / a), uint8(a / (steps * steps))})
			}
		}
	}

	return picture
}

// ico packs one picture per size into an icon file. Windows reads PNG pictures inside it since Vista.
func ico(sizes []int, paint paint) []byte {
	var directory, pictures bytes.Buffer
	write := func(values ...any) {
		for _, value := range values {
			_ = binary.Write(&directory, binary.LittleEndian, value) // a buffer does not fail
		}
	}

	write(uint16(0), uint16(1), uint16(len(sizes)))
	for _, size := range sizes {
		var picture bytes.Buffer
		if err := png.Encode(&picture, draw(size, paint)); err != nil {
			log.Fatal(err)
		}
		// 256 is written as 0.
		write(uint8(size), uint8(size), uint8(0), uint8(0), uint16(1), uint16(32))
		write(uint32(picture.Len()), uint32(6+16*len(sizes)+pictures.Len()))
		pictures.Write(picture.Bytes())
	}

	return append(directory.Bytes(), pictures.Bytes()...)
}

// svg writes the mark for the window, which gives it its color.
func svg() []byte {
	var path strings.Builder
	for _, outline := range mark {
		for i, p := range outline {
			command := 'L'
			if i == 0 {
				command = 'M'
			}
			fmt.Fprintf(&path, "%c%g %g", command, p.x, p.y)
		}
		path.WriteString("z")
	}

	return fmt.Appendf(nil, `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><path d="%s"/></svg>`+"\n", path.String())
}
