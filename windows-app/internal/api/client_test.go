package api

import (
	"context"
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

	results, err := client.SendKills(context.Background(), "1|token", []Report{report, withPlace})
	if err != nil {
		t.Fatal(err)
	}

	want := `{"app_version":"1.2.3","environment":"LIVE","game_version":"4.10.201.48085","pilot":{"name":"Sample_Vex","game_id":"100000000001"},"kills":[` +
		`{"key":"` + strings.Repeat("a", 64) + `","destroyed_at":"2026-01-02T03:04:05.678Z","vehicle_id":"900000000103","vehicle_class":"RSI_Mantis","owner_id":"100000000002","killer":{"name":"Sample_Vex","game_id":"100000000001"},"reason":"SelfDestruct","pilot_ship_class":null,"place":null},` +
		`{"key":"` + strings.Repeat("a", 64) + `","destroyed_at":"2026-01-02T03:04:05.678Z","vehicle_id":"900000000103","vehicle_class":"RSI_Mantis","owner_id":"100000000002","killer":{"name":"Sample_Vex","game_id":"100000000001"},"reason":"SelfDestruct","pilot_ship_class":"AEGS_Gladius","place":{"source":"telemetry","body":"nyx1","station":null,"station_name":null,"at_station":false,"hierarchy":[{"id":"x","name":"Nyx"}],"jurisdiction":null}}]}`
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
	if want := []Result{{Key: "a", Status: "recorded", KillURL: "https://example.com/kills/1"}, {Key: "b", Status: "duplicate"}}; !reflect.DeepEqual(results, want) {
		t.Fatalf("got %+v", results)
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
			if _, err := client.SendKills(context.Background(), "t", []Report{report}); !reflect.DeepEqual(err, test.want) {
				t.Fatalf("got %#v, want %#v", err, test.want)
			}
		})
	}

	client, _, _ := answering(t, 200, nil, "<html>not JSON")
	if _, err := client.SendKills(context.Background(), "t", []Report{report}); err == nil {
		t.Fatal("an unreadable answer is an error")
	}
}

func TestLinking(t *testing.T) {
	client, _, sent := answering(t, 201, nil, `{"device_code":"dev","user_code":"KRT-4921","connect_url":"https://example.com/connect?code=KRT-4921","interval":3,"expires_in":900}`)
	link, err := client.CreateLink(context.Background(), "Test PC")
	if err != nil || link.DeviceCode != "dev" || link.UserCode != "KRT-4921" || link.Interval != 3*time.Second || time.Until(link.ExpiresAt) < 14*time.Minute {
		t.Fatalf("got %+v, %v", link, err)
	}
	if want := `{"app_version":"1.2.3","device_name":"Test PC"}`; *sent != want {
		t.Fatalf("sent %s", *sent)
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
		token, _, err := client.FetchToken(context.Background(), "dev")
		if token != test.token || !errors.Is(err, test.err) || *sent != `{"device_code":"dev"}` {
			t.Errorf("%s: got %q, %v after %s", name, token, err, *sent)
		}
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
	}{{"2", "1", RoleKiller}, {"1", "2", RoleVictim}, {"1", "1", RoleOwnLoss}, {"2", "3", RoleWitness}} {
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
