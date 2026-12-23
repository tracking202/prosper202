package protocol

import (
	"errors"
	"fmt"
	"strings"
	"time"
)

const (
	// PairingPrefix lets a person, and a secret scanner, tell what the code is.
	PairingPrefix  = "p202pair."
	pairingLongest = 15 * time.Minute
	pairingFor     = "p202-agent"
)

// PairingIssuer is where an unverified code says it is from, for telling the
// operator that it is not the server they named. Nothing trusts it.
func PairingIssuer(code string) string {
	parts := strings.Split(strings.TrimPrefix(code, PairingPrefix), ".")
	if len(parts) != 3 {
		return ""
	}
	raw, err := B64.DecodeString(parts[1])
	if err != nil {
		return ""
	}
	claims, err := ParseObject(raw)
	if err != nil {
		return ""
	}
	issuer, err := claims.String("iss")
	if err != nil {
		return ""
	}
	return issuer
}

// CheckPairing says why a pairing code is not one this server's control plane
// made in the last few minutes. That it is used once is the control plane's to hold.
func CheckPairing(code, server string, keys []Key, now time.Time) error {
	token, ok := strings.CutPrefix(code, PairingPrefix)
	if !ok {
		return fmt.Errorf("it does not begin with %q", PairingPrefix)
	}
	claims, err := open(token, TypePairing, keys)
	if err != nil {
		return err
	}
	for name, want := range map[string]string{"iss": server, "aud": pairingFor} {
		if got, err := claims.String(name); err != nil || got != want {
			return fmt.Errorf("its %s is not %s", name, want)
		}
	}
	if jti, err := claims.String("jti"); err != nil || !idPattern.MatchString(jti) {
		return errors.New("its jti is not an id")
	}
	if _, err := window(claims, now, pairingLongest); err != nil {
		return err
	}
	return claims.Rest()
}
