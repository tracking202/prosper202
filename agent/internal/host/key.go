package host

import (
	"crypto/ed25519"
	"crypto/rand"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"

	"p202-agent/internal/protocol"
)

// The host's key never leaves the State directory. "next" is one a rotation
// has made and the control plane may or may not have taken yet.
const (
	CurrentKey = "host.key"
	NextKey    = "host.key.next"
)

// LoadKey reads a key only its owner may read.
func (p Paths) LoadKey(name string) (ed25519.PrivateKey, error) {
	path := filepath.Join(p.State, name)
	info, err := os.Lstat(path)
	if err != nil {
		return nil, err
	}
	if !info.Mode().IsRegular() || info.Mode().Perm()&0o077 != 0 {
		return nil, fmt.Errorf("%s may be read by more than its owner; revoke this host and pair it again", path)
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	seed, err := protocol.B64.DecodeString(strings.TrimSpace(string(data)))
	if err != nil || len(seed) != ed25519.SeedSize {
		return nil, fmt.Errorf("%s does not hold a key", path)
	}
	return ed25519.NewKeyFromSeed(seed), nil
}

// NewKey makes a key and keeps it before anyone is told of it.
func (p Paths) NewKey(name string) (ed25519.PrivateKey, error) {
	_, private, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return nil, err
	}
	return private, WriteFile(filepath.Join(p.State, name), []byte(protocol.B64.EncodeToString(private.Seed())+"\n"), 0o600)
}

// PromoteKey makes the next key the current one.
func (p Paths) PromoteKey() error {
	return os.Rename(filepath.Join(p.State, NextKey), filepath.Join(p.State, CurrentKey))
}

// ForgetKeys removes this host's identity.
func (p Paths) ForgetKeys() error {
	var all error
	for _, name := range []string{CurrentKey, NextKey} {
		if err := os.Remove(filepath.Join(p.State, name)); err != nil && !errors.Is(err, os.ErrNotExist) {
			all = errors.Join(all, err)
		}
	}
	return all
}

// PublicText is a public key as it is written on the wire.
func PublicText(key ed25519.PrivateKey) string {
	return protocol.B64.EncodeToString(key.Public().(ed25519.PublicKey))
}
