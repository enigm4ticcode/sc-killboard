package main

import "image/color"

// The mark: the K of the website's icon (public/icon.svg). This file is all there is to change when the mark changes;
// then run
//
//	go run ./build/icons
//
// from windows-app and commit the files it writes.

type point struct{ x, y float64 }

// The outline lies in a box of 100 x 100.
var mark = [][]point{{
	{1.9, 0}, {29.4, 0}, {29.4, 36.25}, {39.4, 36.25}, {64.4, 0}, {96.9, 0}, {63.1, 47.5},
	{98.1, 100}, {65.6, 100}, {39.4, 62.5}, {29.4, 62.5}, {29.4, 100}, {1.9, 100},
}}

// In small pictures the edges have to lie on whole pixels, or the mark gets blurred. This outline lies on a grid
// of 10 x 10 pixels, the space the mark has in a picture of 16.
var smallMark = [][]point{{
	{0, 0}, {30, 0}, {30, 40}, {40, 40}, {65, 0}, {100, 0}, {70, 50},
	{100, 100}, {65, 100}, {40, 60}, {30, 60}, {30, 100}, {0, 100},
}}

// The tile is a square with its lower right corner cut off, like every panel of the website.
const tileCut = 36.0 / 128

var (
	blue  = color.NRGBA{0x49, 0xb1, 0xff, 0xff}
	light = color.NRGBA{0xeb, 0xf6, 0xff, 0xff}
	dark  = color.NRGBA{0x02, 0x10, 0x1f, 0xff}
)
