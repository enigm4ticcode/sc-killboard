// Package api talks to the killboard. It sends the finished kills and nothing else: no log lines, no file
// paths, no account ids. Errors never contain the token.
package api

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"runtime"
	"slices"
	"strconv"
	"strings"
	"time"
)

// DefaultBaseURL is the killboard's address. Release builds set it with
// -ldflags "-X github.com/enigm4ticcode/sc-killboard/windows-app/internal/api.DefaultBaseURL=https://...".
var DefaultBaseURL = "http://localhost:8000"

// BaseURLVariable is the environment variable that points a development build at another killboard.
const BaseURLVariable = "SC_KILLBOARD_URL"

// MaxKills is how many kills fit in one request.
const MaxKills = 50

// apiPath is where the app's part of the site begins. A signature names the path from here on.
const apiPath = "/api/app/v1"

const (
	requestTimeout  = 20 * time.Second
	maxResponseSize = 1 << 20
	// A mistake in Retry-After must not keep the app silent for days.
	longestWait = time.Hour
)

var (
	// ErrUnauthorized means that the site no longer accepts the token.
	ErrUnauthorized = errors.New("the site does not accept this connection any more")
	// ErrLinkExpired means that nobody approved the link in time.
	ErrLinkExpired = errors.New("the code expired before it was approved")
)

// UpdateRequiredError means that the site no longer talks to this version of the app.
type UpdateRequiredError struct {
	Message string
	Latest  *Release
}

func (e *UpdateRequiredError) Error() string { return "this version of the app is too old" }

// NameTakenError means that another account already uses the pilot's name. VerifyURL settles it.
type NameTakenError struct {
	Message   string
	VerifyURL string
}

func (e *NameTakenError) Error() string { return "another account uses this pilot name" }

// ErrTermsRequired means that the site takes no kills before the account has agreed to the terms of use.
var ErrTermsRequired = errors.New("the terms of use have to be agreed to first")

// RateLimitedError means that the site asks the app to wait.
type RateLimitedError struct{ RetryAfter time.Duration }

func (e *RateLimitedError) Error() string {
	return fmt.Sprintf("the site asks to wait %s", e.RetryAfter)
}

// RefusedError means that the site did not understand the request. Sending the same again cannot help.
type RefusedError struct{ Message string }

func (e *RefusedError) Error() string { return "the site refused the request: " + e.Message }

// StatusError is any other answer, such as 500 or 503.
type StatusError struct{ Status int }

func (e *StatusError) Error() string {
	return fmt.Sprintf("the site answered with status %d", e.Status)
}

// Client is the killboard's API as this app sees it.
type Client struct {
	// Language is the language the site's own words come in; nil stands for English. Set it before the first request.
	Language func() string

	base    *url.URL
	version string
	http    *http.Client
}

// New prepares a client. An empty baseURL means the built-in address.
func New(baseURL, appVersion string) (*Client, error) {
	if baseURL == "" {
		baseURL = DefaultBaseURL
	}

	base, err := url.Parse(strings.TrimRight(baseURL, "/"))
	if err != nil || !trustworthy(base) {
		return nil, fmt.Errorf("the killboard's address must start with https://, got %q", baseURL)
	}

	return &Client{
		base:    base,
		version: appVersion,
		http: &http.Client{
			Timeout: requestTimeout,
			// The API never redirects. Following one could carry kills to another site.
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
	}, nil
}

// Host names the killboard this client talks to. A token is only ever used with the host it came from.
func (c *Client) Host() string { return c.base.Host }

// trustworthy accepts encrypted addresses, and plain ones on this computer.
func trustworthy(u *url.URL) bool {
	if u.Host == "" || u.User != nil {
		return false
	}
	if u.Scheme == "https" {
		return true
	}
	ip := net.ParseIP(u.Hostname())

	return u.Scheme == "http" && (u.Hostname() == "localhost" || ip != nil && ip.IsLoopback())
}

// Page is the address of one of the site's own pages, such as "/terms".
func (c *Client) Page(path string) string { return webAddress(c.base.String() + path) }

// webAddress drops an address from the site that a browser should not be sent to.
func webAddress(address string) string {
	if u, err := url.Parse(address); err != nil || !trustworthy(u) {
		return ""
	}

	return address
}

// CreateLink asks for a code the person approves in the browser, and makes the key that will sign this PC's
// requests once it is connected.
func (c *Client) CreateLink(ctx context.Context, deviceName string) (Link, error) {
	publicKey, seed, err := newKey()
	if err != nil {
		return Link{}, err
	}

	var answer struct {
		DeviceCode string `json:"device_code"`
		UserCode   string `json:"user_code"`
		ConnectURL string `json:"connect_url"`
		Interval   int    `json:"interval"`
		ExpiresIn  int    `json:"expires_in"`
	}
	request := map[string]string{"device_name": deviceName, "app_version": c.version, "public_key": publicKey}
	if _, err := c.call(ctx, http.MethodPost, "/links", "", request, &answer); err != nil {
		return Link{}, err
	}

	link := Link{
		DeviceCode: answer.DeviceCode,
		UserCode:   answer.UserCode,
		ConnectURL: webAddress(answer.ConnectURL),
		Interval:   max(time.Duration(answer.Interval)*time.Second, time.Second),
		ExpiresAt:  time.Now().Add(time.Duration(answer.ExpiresIn) * time.Second),
		seed:       seed,
	}
	if link.DeviceCode == "" || link.ConnectURL == "" {
		return Link{}, errors.New("the site sent an incomplete answer")
	}

	return link, nil
}

// FetchToken returns the token once the person approved the link, and an empty one until then. The token comes
// together with the key of the link: every later request needs both.
func (c *Client) FetchToken(ctx context.Context, link Link) (token, accountName string, err error) {
	var answer struct {
		Token   string  `json:"token"`
		Account Account `json:"account"`
	}
	status, err := c.call(ctx, http.MethodPost, "/links/token", "", map[string]string{"device_code": link.DeviceCode}, &answer)
	if status == http.StatusGone {
		return "", "", ErrLinkExpired
	}
	if err != nil {
		return "", "", err
	}

	return withKey(answer.Token, link.seed), answer.Account.Name, nil
}

// Session tells who this token belongs to and whether there is a newer app.
func (c *Client) Session(ctx context.Context, token string) (Session, error) {
	var session Session
	if _, err := c.call(ctx, http.MethodGet, "/session", token, nil, &session); err != nil {
		return Session{}, err
	}
	session.KillsURL = webAddress(session.KillsURL)
	session.Latest = safeRelease(session.Latest)
	session.Ban = safeBan(session.Ban)

	return session, nil
}

// AgreeToTerms tells the site that the person has agreed to the terms of use with this date, for its records. It answers
// how this account stands now: the site may ask for later ones.
func (c *Client) AgreeToTerms(ctx context.Context, token, version string) (Terms, error) {
	var answer struct {
		Terms Terms `json:"terms"`
	}
	request := map[string]string{"version": version, "app_version": c.version}
	if _, err := c.call(ctx, http.MethodPost, "/terms", token, request, &answer); err != nil {
		return Terms{}, err
	}

	return answer.Terms, nil
}

// Newest asks which version of the app is the newest, and which is the oldest the site still takes kills from.
// It needs no token: an app that is not connected keeps itself up to date too.
func (c *Client) Newest(ctx context.Context) (Newest, error) {
	var newest Newest
	if _, err := c.call(ctx, http.MethodGet, "/release", "", nil, &newest); err != nil {
		return Newest{}, err
	}
	newest.URL, newest.PageURL = webAddress(newest.URL), webAddress(newest.PageURL)

	return newest, nil
}

// DeleteAccount deletes the account the token belongs to, and the token with it. ErrUnauthorized means that it is gone
// already, or that the token is.
func (c *Client) DeleteAccount(ctx context.Context, token string) error {
	_, err := c.call(ctx, http.MethodDelete, "/account", token, nil, nil)
	return err
}

// Revoke makes the token worthless.
func (c *Client) Revoke(ctx context.Context, token string) error {
	_, err := c.call(ctx, http.MethodDelete, "/session", token, nil, nil)

	return err
}

// SendKills reports up to MaxKills kills that satisfy SameRequest. The ban is what keeps the site from counting any of
// them, or nil.
func (c *Client) SendKills(ctx context.Context, token string, reports []Report) ([]Result, *Ban, error) {
	if len(reports) == 0 {
		return nil, nil, nil
	}

	request := struct {
		AppVersion  string `json:"app_version"`
		SentAt      string `json:"sent_at"` // tells the site how wrong the clock of this PC is
		Environment string `json:"environment"`
		GameVersion Text   `json:"game_version"`
		Pilot       Pilot  `json:"pilot"`
		Kills       []Kill `json:"kills"`
	}{
		AppVersion:  c.version,
		SentAt:      time.Now().UTC().Format("2006-01-02T15:04:05.000Z"),
		Environment: reports[0].Environment,
		GameVersion: reports[0].GameVersion,
		Pilot:       reports[0].Pilot,
	}
	for _, report := range reports {
		request.Kills = append(request.Kills, report.Kill)
	}

	var answer struct {
		Results []Result `json:"results"`
		Ban     *Ban     `json:"ban"`
	}
	if _, err := c.call(ctx, http.MethodPost, "/kills", token, request, &answer); err != nil {
		return nil, nil, err
	}
	for i := range answer.Results {
		answer.Results[i].KillURL = webAddress(answer.Results[i].KillURL)
	}

	return answer.Results, safeBan(answer.Ban), nil
}

func safeBan(ban *Ban) *Ban {
	if ban != nil {
		ban.URL = webAddress(ban.URL)
	}

	return ban
}

func safeRelease(release *Release) *Release {
	if release == nil || webAddress(release.URL) == "" {
		return nil
	}

	return release
}

// call sends one request and turns every answer but 2xx into one of the errors above. token is what the app keeps:
// the site's token and, when the PC was connected with one, the key that signs the request.
func (c *Client) call(ctx context.Context, method, path, token string, request, answer any) (int, error) {
	var body io.Reader
	var encoded []byte
	if request != nil {
		var err error
		if encoded, err = json.Marshal(request); err != nil {
			return 0, err
		}
		body = bytes.NewReader(encoded)
	}
	token, key := apart(token)

	httpRequest, err := http.NewRequestWithContext(ctx, method, c.base.String()+apiPath+path, body)
	if err != nil {
		return 0, err
	}
	httpRequest.Header.Set("Accept", "application/json")
	if c.Language != nil {
		httpRequest.Header.Set("Accept-Language", c.Language())
	}
	httpRequest.Header.Set("User-Agent", "SC-Killboard-App/"+c.version+" ("+runtime.GOOS+")")
	if body != nil {
		httpRequest.Header.Set("Content-Type", "application/json")
	}
	if token != "" {
		httpRequest.Header.Set("Authorization", "Bearer "+token)
	}
	if key != nil {
		httpRequest.Header.Set(signatureHeader, signature(key, method, apiPath+path, encoded))
	}

	response, err := c.http.Do(httpRequest)
	if err != nil {
		return 0, err
	}
	defer response.Body.Close()

	content, err := io.ReadAll(io.LimitReader(response.Body, maxResponseSize))
	if err != nil {
		return response.StatusCode, err
	}

	if response.StatusCode >= 200 && response.StatusCode <= 299 {
		if answer == nil || len(content) == 0 {
			return response.StatusCode, nil
		}
		if err := json.Unmarshal(content, answer); err != nil {
			return response.StatusCode, errors.New("the site's answer is not readable")
		}

		return response.StatusCode, nil
	}

	return response.StatusCode, problem(response, content)
}

// refusals are the answers that are about the request itself, so that the same one gets the same answer again.
var refusals = []int{http.StatusBadRequest, http.StatusForbidden, http.StatusNotFound, http.StatusRequestEntityTooLarge, http.StatusUnprocessableEntity}

func problem(response *http.Response, content []byte) error {
	var details struct {
		Error     string   `json:"error"`
		Message   string   `json:"message"`
		VerifyURL string   `json:"verify_url"`
		Latest    *Release `json:"latest"`
	}
	_ = json.Unmarshal(content, &details) // an answer that is not JSON has no details

	switch {
	case response.StatusCode == http.StatusUnauthorized:
		return ErrUnauthorized
	case response.StatusCode == http.StatusConflict && details.Error == "name_taken":
		return &NameTakenError{Message: details.Message, VerifyURL: webAddress(details.VerifyURL)}
	case response.StatusCode == http.StatusForbidden && details.Error == "terms_required":
		return ErrTermsRequired
	case response.StatusCode == http.StatusUpgradeRequired:
		return &UpdateRequiredError{Message: details.Message, Latest: safeRelease(details.Latest)}
	case slices.Contains(refusals, response.StatusCode):
		return &RefusedError{Message: details.Message}
	case response.StatusCode == http.StatusTooManyRequests,
		response.StatusCode == http.StatusServiceUnavailable && response.Header.Get("Retry-After") != "":
		return &RateLimitedError{RetryAfter: retryAfter(response.Header.Get("Retry-After"))}
	default:
		return &StatusError{Status: response.StatusCode}
	}
}

// retryAfter reads the header, which is a number of seconds or a date.
func retryAfter(value string) time.Duration {
	wait := time.Minute
	if seconds, err := strconv.Atoi(value); err == nil && seconds >= 0 {
		wait = time.Duration(min(seconds, int(longestWait/time.Second))) * time.Second
	} else if date, err := http.ParseTime(value); err == nil {
		wait = max(time.Until(date), 0)
	}

	return min(wait, longestWait)
}
