// Package frontend is the page in the app's window, and every text of the app.
package frontend

import (
	"embed"
	"io/fs"
)

// "npm run build" fills dist. Without it the app still compiles, with an empty window.
//
//go:embed all:dist
var dist embed.FS

// Page returns the built page.
func Page() fs.FS {
	page, err := fs.Sub(dist, "dist")
	if err != nil {
		panic(err) // the folder is part of the program
	}

	return page
}
