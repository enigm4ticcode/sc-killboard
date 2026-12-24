package api

import (
	"context"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"regexp"
	"strings"
	"testing"
	"time"
)

// answering serves one fixed answer and records the request.
func answering(t *testing.T, status int, header map[string]string, body string) (*Client, *http.Request, *string) {
	t.Helper()
	var request http.Request
	var sent string
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		content, _ := io.ReadAll(r.Body)
		request, sent = *r, string(content)
		for name, value := range header {
			w.Header().Set(name, value)
		}
		w.WriteHeader(status)
		_, _ = io.WriteString(w, body)
	}))
	t.Cleanup(server.Close)
	client, err := New(server.URL, "1.2.3")
	if err != nil {
		t.Fatal(err)
	}

	return client, &request, &sent
}

var report = Report{
	Environment: "LIVE",
	GameVersion: "4.10.201.48085",
	Pilot:       Pilot{Name: "Sample_Vex", GameID: "100000000001"},
	Kill: Kill{
		Key: strings.Repeat("a", 64), DestroyedAt: "2026-01-02T03:04:05.678Z", VehicleID: "900000000103", VehicleClass: "RSI_Mantis",
		OwnerID: "100000000002", Killer: Pilot{Name: "Sample_Vex", GameID: "100000000001"}, Reason: "SelfDestruct",
	},
}

func TestSendKillsSendsExactlyTheContract(t *testing.T) {
	client, request, sent := answering(t, 200, nil, `{"results":[{"key":"a","status":"recorded","kill_url":"https://example.com/kills/1","message":null},{"key":"b","status":"duplicate","kill_url":"javascript:alert(1)"}]}`)
	withPlace := report
	withPlace.Kill.PilotShipClass = "AEGS_Gladius"
	withPlace.Kill.Place = &Place{Source: "telemetry", Body: "nyx1", Hierarchy: []PlaceLevel{{ID: "x", Name: "Nyx"}}}

	atControls := report
	atControls.Kill.AtControls = true

	results, ban, err := client.SendKills(context.Background(), "1|token", []Report{report, withPlace, atControls})
	if err != nil {
		t.Fatal(err)
	}

	want := `{"app_version":"1.2.3","environment":"LIVE","game_version":"4.10.201.48085","pilot":{"name":"Sample_Vex","game_id":"100000000001"},"kills":[` +
		`{"key":"` + strings.Repeat("a", 64) + `","destroyed_at":"2026-01-02T03:04:05.678Z","vehicle_id":"900000000103","vehicle_class":"RSI_Mantis","owner_id":"100000000002","killer":{"name":"Sample_Vex","game_id":"100000000001"},"reason":"SelfDestruct","pilot_ship_class":null,"place":null},` +
		`{"key":"` + strings.Repeat("a", 64) + `","destroyed_at":"2026-01-02T03:04:05.678Z","vehicle_id":"900000000103","vehicle_class":"RSI_Mantis","owner_id":"100000000002","killer":{"name":"Sample_Vex","game_id":"100000000001"},"reason":"SelfDestruct","pilot_ship_class":"AEGS_Gladius","place":{"source":"telemetry","system":null,"body":"nyx1","station":null,"station_name":null,"at_station":false,"hierarchy":[{"id":"x","name":"Nyx"}],"jurisdiction":null}},` +
		`{"key":"` + strings.Repeat("a", 64) + `","destroyed_at":"2026-01-02T03:04:05.678Z","vehicle_id":"900000000103","vehicle_class":"RSI_Mantis","owner_id":"100000000002","killer":{"name":"Sample_Vex","game_id":"100000000001"},"reason":"SelfDestruct","pilot_ship_class":null,"place":null,"at_controls":true}]}`
	var clock struct {
		SentAt time.Time `json:"sent_at"`
	}
	if err := json.Unmarshal([]byte(*sent), &clock); err != nil || time.Since(clock.SentAt).Abs() > time.Minute {
		t.Fatalf("sent at %v, %v", clock.SentAt, err)
	}
	if got := regexp.MustCompile(`"sent_at":"\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z",`).ReplaceAllString(*sent, ""); got != want {
		t.Fatalf("got  %s\nwant %s", got, want)
	}
	if request.Method != http.MethodPost || request.URL.Path != "/api/app/v1/kills" || request.Header.Get("Authorization") != "Bearer 1|token" || request.Header.Get("Content-Type") != "application/json" {
		t.Fatalf("got %s %s %v", request.Method, request.URL, request.Header)
	}
	if want := []Result{{Key: "a", Status: "recorded", KillURL: "https://example.com/kills/1"}, {Key: "b", Status: "duplicate"}}; !reflect.DeepEqual(results, want) || ban != nil {
		t.Fatalf("got %+v and %+v", results, ban)
	}
}

func TestAnswersBecomeTypedErrors(t *testing.T) {
	tests := map[string]struct {
		status int
		header map[string]string
		body   string
		want   error
	}{
		"revoked":                   {401, nil, `{"message":"Unauthenticated."}`, ErrUnauthorized},
		"name taken":                {409, nil, `{"error":"name_taken","message":"Taken","verify_url":"https://example.com/verify"}`, &NameTakenError{"Taken", "https://example.com/verify"}},
		"other conflict":            {409, nil, `{"error":"other"}`, &StatusError{409}},
		"too old":                   {426, nil, `{"error":"update_required","message":"Update","latest":{"version":"2.0.0","url":"https://example.com/app"}}`, &UpdateRequiredError{"Update", &Release{"2.0.0", "https://example.com/app"}}},
		"too old, unsafe link":      {426, nil, `{"latest":{"version":"2.0.0","url":"file:///C:/x.exe"}}`, &UpdateRequiredError{}},
		"refused":                   {422, nil, `{"message":"The kills.0.key field is required."}`, &RefusedError{"The kills.0.key field is required."}},
		"bad request":               {400, nil, `<html>`, &RefusedError{}},
		"forbidden":                 {403, nil, `{"message":"No."}`, &RefusedError{"No."}},
		"terms not agreed to":       {403, nil, `{"error":"terms_required","message":"Agree first."}`, ErrTermsRequired},
		"too large":                 {413, nil, `<html>`, &RefusedError{}},
		"slow down":                 {429, map[string]string{"Retry-After": "17"}, ``, &RateLimitedError{17 * time.Second}},
		"slow down, without a time": {429, nil, ``, &RateLimitedError{time.Minute}},
		"slow down, for a year":     {429, map[string]string{"Retry-After": "99999999999"}, ``, &RateLimitedError{time.Hour}},
		"maintenance":               {503, map[string]string{"Retry-After": "60"}, `<html>`, &RateLimitedError{time.Minute}},
		"broken":                    {500, nil, `<html>`, &StatusError{500}},
		"moved":                     {308, map[string]string{"Location": "https://elsewhere.example.com/"}, ``, &StatusError{308}},
	}
	for name, test := range tests {
		t.Run(name, func(t *testing.T) {
			client, _, _ := answering(t, test.status, test.header, test.body)
			if _, _, err := client.SendKills(context.Background(), "t", []Report{report}); !reflect.DeepEqual(err, test.want) {
				t.Fatalf("got %#v, want %#v", err, test.want)
			}
		})
	}

	client, _, _ := answering(t, 200, nil, "<html>not JSON")
	if _, _, err := client.SendKills(context.Background(), "t", []Report{report}); err == nil {
		t.Fatal("an unreadable answer is an error")
	}
}

func TestLinking(t *testing.T) {
	client, _, sent := answering(t, 201, nil, `{"device_code":"dev","user_code":"KRT-4921","connect_url":"https://example.com/connect?code=KRT-4921","interval":3,"expires_in":900}`)
	link, err := client.CreateLink(context.Background(), "Test PC")
	if err != nil || link.DeviceCode != "dev" || link.UserCode != "KRT-4921" || link.Interval != 3*time.Second || time.Until(link.ExpiresAt) < 14*time.Minute {
		t.Fatalf("got %+v, %v", link, err)
	}
	var asked map[string]string
	if err := json.Unmarshal([]byte(*sent), &asked); err != nil || len(asked) != 3 || asked["app_version"] != "1.2.3" || asked["device_name"] != "Test PC" {
		t.Fatalf("sent %s", *sent)
	}
	if key, err := base64.StdEncoding.DecodeString(asked["public_key"]); err != nil || len(key) != ed25519.PublicKeySize {
		t.Fatalf("sent no usable key: %s", *sent)
	}

	client, _, _ = answering(t, 201, nil, `{"device_code":"dev","connect_url":"http://example.com/connect"}`)
	if _, err := client.CreateLink(context.Background(), "x"); err == nil {
		t.Fatal("a page without encryption was accepted")
	}

	for name, test := range map[string]struct {
		status int
		body   string
		token  string
		err    error
	}{
		"waiting":   {202, `{"status":"waiting"}`, "", nil},
		"connected": {200, `{"status":"connected","token":"1|abc","account":{"name":"Sample"}}`, "1|abc", nil},
		"expired":   {410, `{"status":"expired"}`, "", ErrLinkExpired},
	} {
		client, _, sent := answering(t, test.status, nil, test.body)
		token, _, err := client.FetchToken(context.Background(), Link{DeviceCode: "dev"})
		if token != test.token || !errors.Is(err, test.err) || *sent != `{"device_code":"dev"}` {
			t.Errorf("%s: got %q, %v after %s", name, token, err, *sent)
		}
	}
}

// The site as far as signing goes: it answers every request and keeps the last one of each path.
func signingSite(t *testing.T) (*Client, map[string]*http.Request, map[string]string) {
	t.Helper()
	requests, bodies := map[string]*http.Request{}, map[string]string{}
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		content, _ := io.ReadAll(r.Body)
		requests[r.URL.Path], bodies[r.URL.Path] = r, string(content)
		switch r.URL.Path {
		case "/api/app/v1/links":
			w.WriteHeader(http.StatusCreated)
			_, _ = io.WriteString(w, `{"device_code":"dev","user_code":"KRT-4921","connect_url":"https://example.com/connect","interval":3,"expires_in":900}`)
		case "/api/app/v1/links/token":
			_, _ = io.WriteString(w, `{"status":"connected","token":"1|abc","account":{"name":"Sample"}}`)
		case "/api/app/v1/kills":
			_, _ = io.WriteString(w, `{"results":[]}`)
		default:
			_, _ = io.WriteString(w, `{}`)
		}
	}))
	t.Cleanup(server.Close)
	client, err := New(server.URL, "1.2.3")
	if err != nil {
		t.Fatal(err)
	}

	return client, requests, bodies
}

func TestRequestsAreSignedByTheConnectedPC(t *testing.T) {
	client, requests, bodies := signingSite(t)
	link, err := client.CreateLink(context.Background(), "Test PC")
	if err != nil {
		t.Fatal(err)
	}
	var asked struct {
		PublicKey string `json:"public_key"`
	}
	_ = json.Unmarshal([]byte(bodies["/api/app/v1/links"]), &asked)
	publicKey, _ := base64.StdEncoding.DecodeString(asked.PublicKey)

	for _, path := range []string{"/api/app/v1/links", "/api/app/v1/links/token"} {
		if path == "/api/app/v1/links/token" {
			if _, _, err := client.FetchToken(context.Background(), link); err != nil {
				t.Fatal(err)
			}
		}
		if requests[path].Header.Get(signatureHeader) != "" {
			t.Errorf("%s is signed, but the site does not know the key yet", path)
		}
	}

	token, _, _ := client.FetchToken(context.Background(), link)
	if _, err := client.Session(context.Background(), token); err != nil {
		t.Fatal(err)
	}
	if _, _, err := client.SendKills(context.Background(), token, []Report{report}); err != nil {
		t.Fatal(err)
	}
	if err := client.Revoke(context.Background(), token); err != nil {
		t.Fatal(err)
	}

	for path, method := range map[string]string{"/api/app/v1/session": http.MethodDelete, "/api/app/v1/kills": http.MethodPost} {
		request := requests[path]
		sum := sha256.Sum256([]byte(bodies[path]))
		signed := "sc-killboard-app-v1\n" + method + "\n" + path + "\n" + hex.EncodeToString(sum[:])
		given, err := base64.StdEncoding.DecodeString(request.Header.Get(signatureHeader))
		if err != nil || request.Method != method || !ed25519.Verify(publicKey, []byte(signed), given) {
			t.Errorf("%s %s is not signed with the key of the link: %q", request.Method, path, request.Header.Get(signatureHeader))
		}
		// The key never travels: the site gets the token alone.
		if got := request.Header.Get("Authorization"); got != "Bearer 1|abc" {
			t.Errorf("%s: got Authorization %q", path, got)
		}
	}
}

func TestATokenFromBeforeSigningStillWorks(t *testing.T) {
	client, requests, _ := signingSite(t)
	if _, err := client.Session(context.Background(), "1|abc"); err != nil {
		t.Fatal(err)
	}
	request := requests["/api/app/v1/session"]
	if request.Header.Get("Authorization") != "Bearer 1|abc" || request.Header.Get(signatureHeader) != "" {
		t.Fatalf("got Authorization %q and signature %q", request.Header.Get("Authorization"), request.Header.Get(signatureHeader))
	}
}

func TestSession(t *testing.T) {
	client, request, _ := answering(t, 200, nil, `{"account":{"name":"Sample"},"pilots":[{"name":"Sample_Vex","verified":true}],"minimum_version":"0.1.0","latest":null,"kills_url":"https://example.com/players/Sample_Vex"}`)
	session, err := client.Session(context.Background(), "t")
	if want := (Session{Account: Account{"Sample"}, Pilots: []ClaimedPilot{{"Sample_Vex", true}}, MinimumVersion: "0.1.0", KillsURL: "https://example.com/players/Sample_Vex"}); err != nil || !reflect.DeepEqual(session, want) {
		t.Fatalf("got %+v, %v", session, err)
	}
	if request.Method != http.MethodGet || request.URL.Path != "/api/app/v1/session" {
		t.Fatalf("got %s %s", request.Method, request.URL)
	}

	client, request, _ = answering(t, 204, nil, "")
	if err := client.Revoke(context.Background(), "t"); err != nil || request.Method != http.MethodDelete {
		t.Fatalf("got %v after %s", err, request.Method)
	}
}

func TestABanIsKnownFromEveryAnswer(t *testing.T) {
	until := time.Date(2027, 1, 5, 14, 0, 0, 0, time.UTC)

	client, _, _ := answering(t, 200, nil, `{"account":{"name":"Sample"},"pilots":[],"ban":{"until":"2027-01-05T14:00:00.000000Z","url":"https://example.com/account"}}`)
	session, err := client.Session(context.Background(), "t")
	if want := (&Ban{Until: &until, URL: "https://example.com/account"}); err != nil || !reflect.DeepEqual(session.Ban, want) {
		t.Fatalf("got %+v, %v", session.Ban, err)
	}

	client, _, _ = answering(t, 200, nil, `{"results":[{"key":"a","status":"ignored","kill_url":null,"message":"This pilot is banned."}],"ban":{"until":null,"pilot":"Sample_Vex","url":"javascript:alert(1)"}}`)
	results, ban, err := client.SendKills(context.Background(), "t", []Report{report})
	if want := (&Ban{Pilot: "Sample_Vex"}); err != nil || !reflect.DeepEqual(ban, want) || !results[0].Final() {
		t.Fatalf("got %+v and %+v, %v", results, ban, err)
	}
}

func TestABanEnds(t *testing.T) {
	before, after := time.Now().Add(-time.Second), time.Now().Add(time.Minute)
	for name, test := range map[string]struct {
		ban  *Ban
		want bool
	}{
		"none":             {nil, false},
		"without an end":   {&Ban{}, true},
		"not over":         {&Ban{Until: &after}, true},
		"over by a second": {&Ban{Until: &before}, false},
	} {
		if got := test.ban.Active(); got != test.want {
			t.Errorf("%s: got %v", name, got)
		}
	}
}

func TestNewestNeedsNoTokenAndDropsAddressesWithoutEncryption(t *testing.T) {
	client, request, _ := answering(t, 200, nil, `{"version":"1.3.0","url":"http://example.com/setup.exe","sha256":"`+strings.Repeat("a", 64)+`","minimum_version":"1.2.0","page_url":"https://example.com/app"}`)

	newest, err := client.Newest(context.Background())
	if want := (Newest{Version: "1.3.0", SHA256: strings.Repeat("a", 64), MinimumVersion: "1.2.0", PageURL: "https://example.com/app"}); err != nil || newest != want {
		t.Fatalf("got %+v, %v", newest, err)
	}
	if request.Method != http.MethodGet || request.URL.Path != "/api/app/v1/release" || request.Header.Get("Authorization") != "" {
		t.Fatalf("got %s %s with %q", request.Method, request.URL, request.Header.Get("Authorization"))
	}

	client, _, _ = answering(t, 200, nil, `{"version":null,"url":null,"sha256":null,"minimum_version":"0.1.0","page_url":"https://example.com/app"}`)
	if newest, err := client.Newest(context.Background()); err != nil || newest.Version != "" || newest.MinimumVersion != "0.1.0" {
		t.Fatalf("before the first release: %+v, %v", newest, err)
	}
}

func TestTheSiteAnswersInTheLanguageOfTheApp(t *testing.T) {
	client, request, _ := answering(t, 200, nil, `{}`)
	client.Language = func() string { return "zh-TW" }

	if _, err := client.Session(context.Background(), "t"); err != nil || request.Header.Get("Accept-Language") != "zh-TW" {
		t.Fatalf("got %q, %v", request.Header.Get("Accept-Language"), err)
	}
}

func TestOnlyEncryptedOrLocalAddresses(t *testing.T) {
	for address, want := range map[string]bool{
		"https://example.com": true, "https://example.com/": true, "http://localhost:8000": true, "http://127.0.0.1:1": true, "http://[::1]:1": true,
		"http://example.com": false, "http://localhost.example.com": false, "ftp://localhost": false, "https://": false, "example.com": false, "https://user:pass@example.com": false,
	} {
		if _, err := New(address, "1"); (err == nil) != want {
			t.Errorf("%s: %v", address, err)
		}
	}

	t.Setenv(BaseURLVariable, "https://dev.example.com")
	if client, err := New("", "1"); err != nil || client.Host() == "dev.example.com" {
		t.Errorf("another program could send the released app to another site: %v", err)
	}
}

func TestTheSitesOwnPages(t *testing.T) {
	for base, want := range map[string]string{
		"":                       DefaultBaseURL + "/terms",
		"http://localhost:8000/": "http://localhost:8000/terms",
	} {
		client, err := New(base, "1.0.0")
		if err != nil {
			t.Fatal(err)
		}
		if got := client.Page("/terms"); got != want {
			t.Errorf("%q: got %q, want %q", base, got, want)
		}
	}
}

func TestErrorsNeverContainTheToken(t *testing.T) {
	client, _, _ := answering(t, 500, nil, "")
	client.http.Transport = http.DefaultTransport
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	for _, ctx := range []context.Context{ctx, context.Background()} {
		if _, err := client.Session(ctx, "1|secret-token"); err == nil || strings.Contains(err.Error(), "secret-token") {
			t.Errorf("got %v", err)
		}
	}
}

func TestRole(t *testing.T) {
	for _, test := range []struct {
		owner, killer string
		want          Role
	}{{"2", "1", RoleKiller}, {"1", "2", RoleVictim}, {"2", "3", RoleWitness}} {
		r := Report{Pilot: Pilot{GameID: "1"}, Kill: Kill{OwnerID: test.owner, Killer: Pilot{GameID: test.killer}}}
		if got := r.Role(); got != test.want {
			t.Errorf("owner %s, killer %s: got %s", test.owner, test.killer, got)
		}
	}
}

func TestReportsSurviveTheDisk(t *testing.T) {
	content, err := json.Marshal(report)
	if err != nil {
		t.Fatal(err)
	}
	var back Report
	if err := json.Unmarshal(content, &back); err != nil || !reflect.DeepEqual(back, report) {
		t.Fatalf("got %+v, %v", back, err)
	}
}
