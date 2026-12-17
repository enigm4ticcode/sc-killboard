// Package frontend is the page in the app's window, and every text of the app.
package frontend

import (
	"embed"
	"encoding/json"
	"io/fs"
	"strings"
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

//go:embed src/texts.json
var textsFile []byte

var texts = func() map[string]string {
	var texts map[string]string
	if err := json.Unmarshal(textsFile, &texts); err != nil {
		panic(err) // the file is part of the program, and a test reads it
	}

	return texts
}()

// Text returns a text from src/texts.json. Values replace placeholders: Text("notify.kill", "ship", "RSI Mantis").
func Text(key string, values ...string) string {
	text, found := texts[key]
	if !found {
		return key
	}
	for i := 0; i+1 < len(values); i += 2 {
		text = strings.ReplaceAll(text, "{"+values[i]+"}", values[i+1])
	}

	return text
}
