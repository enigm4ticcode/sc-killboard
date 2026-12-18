package api

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"strings"
)

// When this PC is connected, the app makes a key pair. The site gets the public half with the request to connect
// and from then on accepts the token only on requests that the secret half has signed. A token that gets out, from
// a log or on the way, is worth nothing without this PC, and nobody on the way can change a request.
//
// The secret half stays here, in the same place as the token: what the app keeps is the token, a line break and
// the key. To the rest of the app that is still "the token". One from before requests were signed has no key.

const signatureHeader = "X-Killboard-Signature"

// newKey makes the key of this PC: the public half as the site takes it, and the seed of the secret half.
func newKey() (public string, seed []byte, err error) {
	publicKey, secretKey, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return "", nil, err
	}

	return base64.StdEncoding.EncodeToString(publicKey), secretKey.Seed(), nil
}

// withKey makes what the app keeps from the site's token and the key of this PC.
func withKey(token string, seed []byte) string {
	if token == "" || len(seed) != ed25519.SeedSize {
		return token
	}

	return token + "\n" + base64.StdEncoding.EncodeToString(seed)
}

// apart takes what the app keeps apart again. key is nil when there is none.
func apart(kept string) (token string, key ed25519.PrivateKey) {
	token, encoded, found := strings.Cut(kept, "\n")
	if !found {
		return kept, nil
	}
	seed, err := base64.StdEncoding.DecodeString(encoded)
	if err != nil || len(seed) != ed25519.SeedSize {
		return token, nil
	}

	return token, ed25519.NewKeyFromSeed(seed)
}

// signature signs one request: which request it is and, through the hash, every byte of its body.
func signature(key ed25519.PrivateKey, method, path string, body []byte) string {
	sum := sha256.Sum256(body)
	text := "sc-killboard-app-v1\n" + method + "\n" + path + "\n" + hex.EncodeToString(sum[:])

	return base64.StdEncoding.EncodeToString(ed25519.Sign(key, []byte(text)))
}
