// Package update brings a newer version of the app onto the PC. The site names the newest version, its installer
// and the installer's SHA-256 (api.Client.Newest). Download fetches the installer and keeps it only when it matches
// that checksum, and Start runs it without questions: the installer closes this app, puts the new version in place
// and starts it.
package update

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"
)

// Origin is where every installer comes from: the releases of the app's own repository on GitHub. An address
// anywhere else is not downloaded, so that even a site that was taken over could not hand out another program.
const Origin = "https://github.com/enigm4ticcode/sc-killboard/releases/download/windows-v"

const (
	// The installer has about 7 MB.
	maxSize         = 256 << 20
	downloadTimeout = 15 * time.Minute
	maxRedirects    = 5
	// Names of the files Download writes; Clean removes them again.
	filePrefix = "SC-Killboard-Setup-"
)

// A download that has brought nothing for this long has stopped, and the person can try again.
var stalledAfter = 30 * time.Second

var (
	// ErrDamaged means that the download did not match its checksum. It was not kept.
	ErrDamaged = errors.New("the download does not match its checksum")
	// ErrNotOffered means that the site named no installer this app may download.
	ErrNotOffered = errors.New("there is no installer this app may download")

	errTooLarge = errors.New("the download is far larger than an installer")
	plainNumber = regexp.MustCompile(`^\d+(\.\d+){1,3}$`)
	checksum    = regexp.MustCompile(`^[0-9a-f]{64}$`)
)

// StatusError is an answer other than 200 to the download.
type StatusError struct{ Status int }

func (e *StatusError) Error() string {
	return fmt.Sprintf("the download was answered with status %d", e.Status)
}

// Newer compares versions such as "1.10.0" and "1.9.2". A "v" in front is allowed; what follows "-" or "+" does not
// count, and neither does what is not a number. So a development build ("dev") is older than every release.
func Newer(version, than string) bool {
	numbers := func(version string) (result [4]int) {
		version, _, _ = strings.Cut(strings.TrimPrefix(version, "v"), "+")
		version, _, _ = strings.Cut(version, "-")
		for i, part := range strings.SplitN(version, ".", len(result)) {
			result[i], _ = strconv.Atoi(part)
		}

		return result
	}
	a, b := numbers(version), numbers(than)

	return slices.Compare(a[:], b[:]) > 0
}

// Installer is the installer of one version, as the site names it.
type Installer struct {
	Version string
	URL     string
	SHA256  string // in hexadecimal
}

// Downloader fetches installers into Folder. Its zero value but Folder is ready to use.
type Downloader struct {
	Folder string
	// Origin replaces update.Origin, for tests.
	Origin string
	// Client replaces the usual client, for tests. Redirects are followed to encrypted addresses only.
	Client *http.Client
}

// Offers tells whether installer is one that Download takes: from the origin, with its checksum.
func (d Downloader) Offers(installer Installer) bool {
	origin := d.Origin
	if origin == "" {
		origin = Origin
	}
	want := origin + installer.Version + "/" + filePrefix + installer.Version + ".exe"

	return plainNumber.MatchString(installer.Version) && installer.URL == want && checksum.MatchString(installer.SHA256)
}

// Download fetches the installer into the folder and returns its path. The file is checked against its SHA-256 as
// it arrives; one that does not match is deleted and the answer is ErrDamaged. progress hears the percentage each
// time it grows, when the size is known. A download that stops leaves nothing that Clean does not remove; one that
// stands still is given up.
func (d Downloader) Download(ctx context.Context, installer Installer, progress func(percent int)) (string, error) {
	if !d.Offers(installer) {
		return "", ErrNotOffered
	}
	want, _ := hex.DecodeString(installer.SHA256) // Offers checked it
	if err := os.MkdirAll(d.Folder, 0o700); err != nil {
		return "", err
	}

	ctx, cancel := context.WithTimeout(ctx, downloadTimeout)
	defer cancel()
	stalled := time.AfterFunc(stalledAfter, cancel)
	defer stalled.Stop()
	request, err := http.NewRequestWithContext(ctx, http.MethodGet, installer.URL, nil)
	if err != nil {
		return "", err
	}
	request.Header.Set("User-Agent", "SC-Killboard-App/update")
	response, err := d.client().Do(request)
	if err != nil {
		return "", err
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return "", &StatusError{Status: response.StatusCode}
	}
	if response.ContentLength > maxSize {
		return "", errTooLarge
	}

	name := filePrefix + installer.Version + ".exe"
	part := filepath.Join(d.Folder, name+".part")
	file, err := os.OpenFile(part, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return "", err
	}
	hash := sha256.New()
	counted := &counter{total: response.ContentLength, progress: progress, stalled: stalled}
	// One small buffer: the app's memory does not grow with the size of the file.
	_, err = io.CopyBuffer(io.MultiWriter(file, hash, counted), io.LimitReader(response.Body, maxSize+1), make([]byte, 64<<10))
	err = errors.Join(err, file.Close())
	switch {
	case err != nil:
	case counted.done > maxSize:
		err = errTooLarge
	case !bytes.Equal(hash.Sum(nil), want):
		err = ErrDamaged
	}
	if err != nil {
		_ = os.Remove(part)
		return "", err
	}

	path := filepath.Join(d.Folder, name)
	if err := os.Rename(part, path); err != nil {
		_ = os.Remove(part)
		return "", err
	}

	return path, nil
}

// Clean removes what earlier downloads left behind. A file that is still in use stays until the next time.
func (d Downloader) Clean() {
	entries, err := os.ReadDir(d.Folder)
	if err != nil {
		return
	}
	for _, entry := range entries {
		if strings.HasPrefix(entry.Name(), filePrefix) {
			_ = os.Remove(filepath.Join(d.Folder, entry.Name()))
		}
	}
}

func (d Downloader) client() *http.Client {
	client := http.Client{Timeout: downloadTimeout}
	if d.Client != nil {
		client = *d.Client
	}
	// GitHub sends the file from another address of its own.
	client.CheckRedirect = func(request *http.Request, via []*http.Request) error {
		if len(via) >= maxRedirects {
			return errors.New("too many redirects")
		}
		if request.URL.Scheme != "https" {
			return errors.New("a redirect to an address without encryption")
		}

		return nil
	}

	return &client
}

// counter tells progress how much of the file has arrived, and puts off stalled each time.
type counter struct {
	total, done int64
	shown       int
	progress    func(percent int)
	stalled     *time.Timer
}

func (c *counter) Write(p []byte) (int, error) {
	c.stalled.Reset(stalledAfter)
	c.done += int64(len(p))
	if c.progress != nil && c.total > 0 {
		if percent := int(min(c.done*100/c.total, 100)); percent > c.shown {
			c.shown = percent
			c.progress(percent)
		}
	}

	return len(p), nil
}
