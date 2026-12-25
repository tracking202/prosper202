package protocol

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"net/http"
	"strconv"
	"strings"
	"time"
)

// SignRequest proves, on every request, that the sender holds the host's key.
// The signature covers the method, the path, the body and a nonce, so it is
// good for this one request.
func SignRequest(r *http.Request, body []byte, host string, key ed25519.PrivateKey, now time.Time) error {
	raw := make([]byte, 24)
	if _, err := rand.Read(raw); err != nil {
		return err
	}
	nonce, stamp := B64.EncodeToString(raw), strconv.FormatInt(now.Unix(), 10)
	signature := ed25519.Sign(key, signedText(host, stamp, nonce, r.Method, r.URL.RequestURI(), body))
	r.Header.Set("P202-Host-Id", host)
	r.Header.Set("P202-Timestamp", stamp)
	r.Header.Set("P202-Nonce", nonce)
	r.Header.Set("P202-Signature", B64.EncodeToString(signature))
	return nil
}

// VerifyRequest is the control plane's side of SignRequest, for a server in
// Go and for the tests. It answers the nonce, which is to be used once.
func VerifyRequest(r *http.Request, body []byte, key ed25519.PublicKey, now time.Time) (nonce string, ok bool) {
	stamp := r.Header.Get("P202-Timestamp")
	at, err := strconv.ParseInt(stamp, 10, 64)
	if err != nil || now.Unix()-at > 300 || at-now.Unix() > 300 {
		return "", false
	}
	nonce = r.Header.Get("P202-Nonce")
	signature, err := B64.DecodeString(r.Header.Get("P202-Signature"))
	if err != nil || !noncePattern.MatchString(nonce) || len(key) != ed25519.PublicKeySize {
		return "", false
	}
	text := signedText(r.Header.Get("P202-Host-Id"), stamp, nonce, r.Method, r.URL.RequestURI(), body)
	return nonce, ed25519.Verify(key, text, signature)
}

func signedText(host, stamp, nonce, method, target string, body []byte) []byte {
	sum := sha256.Sum256(body)
	return []byte(strings.Join([]string{
		"p202-agent-v1", host, stamp, nonce, method, target, hex.EncodeToString(sum[:]),
	}, "\n"))
}

// RotationText is what the new key signs, so that a host cannot be given a
// key nobody holds.
func RotationText(host, oldKey, newKey string) []byte {
	return []byte(strings.Join([]string{"p202-agent-rotate-v1", host, oldKey, newKey}, "\n"))
}
