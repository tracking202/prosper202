package protocol

import (
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"strings"
	"time"
)

const (
	// TypeJob and TypeLicence keep one kind of token from being used as the other.
	TypeJob     = "p202-job+jws"
	TypeLicence = "p202-entitlement+jws"

	maxToken = 16 * 1024
	// Skew is how far the two clocks may differ.
	Skew = time.Minute
)

// Key is a control plane's signing key, as it answers an enrolment with it.
type Key struct {
	Kid string `json:"kid"`
	Alg string `json:"alg"`
	Crv string `json:"crv"`
	X   string `json:"x"`
}

// Public is the key's bytes, once it is what an Ed25519 key has to be.
func (k Key) Public() (ed25519.PublicKey, error) {
	if k.Kid == "" || len(k.Kid) > 128 || k.Alg != "EdDSA" || k.Crv != "Ed25519" {
		return nil, errors.New("a signing key is not an EdDSA Ed25519 key with a kid")
	}
	x, err := B64.DecodeString(k.X)
	if err != nil || len(x) != ed25519.PublicKeySize {
		return nil, fmt.Errorf("signing key %q is not 32 bytes of base64url", k.Kid)
	}
	return ed25519.PublicKey(x), nil
}

// Fingerprint is what a person compares: SHA-256 of the key's 32 bytes.
func (k Key) Fingerprint() (string, error) {
	public, err := k.Public()
	if err != nil {
		return "", err
	}
	sum := sha256.Sum256(public)
	return hex.EncodeToString(sum[:]), nil
}

// NewKey describes a public key.
func NewKey(kid string, public ed25519.PublicKey) Key {
	return Key{Kid: kid, Alg: "EdDSA", Crv: "Ed25519", X: B64.EncodeToString(public)}
}

// Sign makes a compact JWS of claims.
func Sign(typ, kid string, private ed25519.PrivateKey, claims any) (string, error) {
	header, err := json.Marshal(map[string]string{"alg": "EdDSA", "kid": kid, "typ": typ})
	if err != nil {
		return "", err
	}
	payload, err := json.Marshal(claims)
	if err != nil {
		return "", err
	}
	signed := B64.EncodeToString(header) + "." + B64.EncodeToString(payload)
	return signed + "." + B64.EncodeToString(ed25519.Sign(private, []byte(signed))), nil
}

// open checks the header and the signature, and only then reads the claims.
func open(token, typ string, key Key) (*Object, error) {
	if len(token) > maxToken {
		return nil, errors.New("the token is too long")
	}
	parts := strings.Split(token, ".")
	if len(parts) != 3 {
		return nil, errors.New("the token is not three parts")
	}
	raw := make([][]byte, 3)
	for i, part := range parts {
		decoded, err := B64.DecodeString(part)
		if err != nil {
			return nil, errors.New("the token is not base64url")
		}
		raw[i] = decoded
	}
	header, err := ParseObject(raw[0])
	if err != nil {
		return nil, fmt.Errorf("header: %w", err)
	}
	want := map[string]string{"alg": "EdDSA", "typ": typ}
	for _, name := range []string{"alg", "typ"} {
		if got, err := header.String(name); err != nil || got != want[name] {
			return nil, fmt.Errorf("header: %s is not %s", name, want[name])
		}
	}
	kid, err := header.String("kid")
	if err != nil {
		return nil, fmt.Errorf("header: %w", err)
	}
	if err := header.Rest(); err != nil {
		return nil, fmt.Errorf("header: %w", err)
	}
	if kid != key.Kid {
		return nil, errors.New("signed by a key this host does not trust")
	}
	public, err := key.Public()
	if err != nil {
		return nil, err
	}
	if !ed25519.Verify(public, []byte(parts[0]+"."+parts[1]), raw[2]) {
		return nil, errors.New("the signature is wrong")
	}
	return ParseObject(raw[1])
}

// window holds a token to its own times and to a longest life, so that what
// has been seen can be forgotten once it could not be accepted again.
func window(claims *Object, now time.Time, longest time.Duration) (time.Time, error) {
	iat, err := claims.Int("iat")
	if err != nil {
		return time.Time{}, err
	}
	exp, err := claims.Int("exp")
	if err != nil {
		return time.Time{}, err
	}
	issued, expires := time.Unix(iat, 0), time.Unix(exp, 0)
	switch {
	case !expires.After(issued) || expires.Sub(issued) > longest:
		return time.Time{}, fmt.Errorf("it is valid for longer than %s, or for no time", longest)
	case issued.After(now.Add(Skew)):
		return time.Time{}, errors.New("it is dated in the future; check this server's clock")
	case !now.Before(expires):
		return time.Time{}, errors.New("it has expired")
	}
	return expires, nil
}
