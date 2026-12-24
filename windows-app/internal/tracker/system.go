package tracker

import (
	"regexp"
	"strings"
)

var (
	// RR_JP_StantonPyro is the station in Stanton at the jump point to Pyro.
	gateway = regexp.MustCompile(`(?:^|_)RR_JP_([A-Z][a-z]{1,30})[A-Z]`)

	// RR_P3_LEO is a rest stop in Pyro. Those in Stanton have three letters of their planet.
	restStop = regexp.MustCompile(`(?i)(?:^|_)RR_(P\d|HUR|CRU|ARC|MIC)_`)

	// Stanton3_Area18, OOC_Stanton_1b_Aberdeen, pyro5a, Nyx_Levski.
	named = regexp.MustCompile(`(?i)(?:^|_)(stanton|pyro|nyx)(?:\d|_|$)`)
)

// isBody tells the code of a planet or a moon from that of a whole star system, such as "nyx".
func isBody(code string) bool {
	return strings.ContainsAny(code, "0123456789")
}

// systemOf is the star system that the code of a station, a planet or a moon belongs to, or "" when the code does not
// tell. The site has the names of all places; this is only for remembering the system after the pilot has left.
func systemOf(code string) string {
	if m := gateway.FindStringSubmatch(code); m != nil {
		return m[1]
	}
	if m := restStop.FindStringSubmatch(code); m != nil {
		if strings.EqualFold(m[1][:1], "P") {
			return "Pyro"
		}

		return "Stanton"
	}
	if m := named.FindStringSubmatch(code); m != nil {
		return strings.ToUpper(m[1][:1]) + strings.ToLower(m[1][1:])
	}

	return ""
}
