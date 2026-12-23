package config

import (
	"fmt"
	"net/url"
	"os"
	"strings"
)

// URLEnv and APIKeyEnv override the active profile's URL and key for one run.
// They rank below a profile named with --profile, a shell `use` or exec, and
// are never written to the config file.
const (
	URLEnv    = "P202_URL"
	APIKeyEnv = "P202_API_KEY"
)

// ErrKeyWithheld marks a run whose URL came from P202_URL and whose only key
// is the one saved for another address.
var ErrKeyWithheld error = withheld{}

type withheld struct{}

func (withheld) Error() string        { return "the saved API key is not sent to another address" }
func (withheld) CategoryName() string { return "validation" }

// EnvError is an override that cannot be read. It names the variable and
// never quotes the value: a key pasted into the wrong one would be printed.
type EnvError struct{ Name, Problem string }

func (e *EnvError) Error() string { return e.Name + " " + e.Problem }

// CategoryName is the category api.ErrorCategory prints.
func (e *EnvError) CategoryName() string { return "validation" }

func envValue(name string) string { return strings.TrimSpace(os.Getenv(name)) }

// EnvOverrides names the override variables that are set, whether or not a
// named profile outranks them. An empty one is not set.
func EnvOverrides() []string {
	if _, hosted, _ := hostedConfig(); hosted {
		return nil
	}
	var set []string
	for _, name := range []string{URLEnv, APIKeyEnv} {
		if envValue(name) != "" {
			set = append(set, name)
		}
	}
	return set
}

// withEnv is p as this run uses it: a copy with the overrides applied. The
// saved key goes only to the address it was saved for, so a P202_URL naming
// another one leaves the copy without a key unless P202_API_KEY gives it.
func (p *Profile) withEnv() (*Profile, error) {
	if len(EnvOverrides()) == 0 {
		return p, nil
	}
	out := *p
	if raw := envValue(URLEnv); raw != "" {
		u, err := url.Parse(raw)
		if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" {
			return nil, &EnvError{URLEnv, "must be an http(s) URL with a host, e.g. https://tracker.example.com"}
		}
		if u.RawQuery != "" || u.Fragment != "" {
			return nil, &EnvError{URLEnv, "must be the install's address alone, without ? or #"}
		}
		out.URL, out.urlFrom = strings.TrimRight(raw, "/"), URLEnv
		if !sameAddress(raw, p.URL) {
			out.APIKey, out.keyWithheld = "", p.APIKey != ""
		}
	}
	if key := envValue(APIKeyEnv); key != "" {
		if len(key) < 8 || strings.ContainsAny(key, " \t\r\n") {
			return nil, &EnvError{APIKeyEnv, "must be an API key: at least 8 characters, without spaces"}
		}
		out.APIKey, out.keyFrom, out.keyWithheld = key, APIKeyEnv, false
	}
	return &out, nil
}

// URLSource and KeySource say where the values came from: the variable's
// name, or "config".
func (p *Profile) URLSource() string {
	if p.urlFrom != "" {
		return p.urlFrom
	}
	return "config"
}

func (p *Profile) KeySource() string {
	switch {
	case p.keyFrom != "":
		return p.keyFrom
	case p.keyWithheld:
		return "none (the saved key is for another address)"
	}
	return "config"
}

func (p *Profile) withheldError() error {
	return fmt.Errorf("%w: %s names an address the active profile's key was not saved for", ErrKeyWithheld, URLEnv)
}

// sameAddress compares scheme, host, port and path. Anything it cannot read
// is another address.
func sameAddress(a, b string) bool {
	norm := func(raw string) string {
		u, err := url.Parse(strings.TrimSpace(raw))
		if err != nil || u.Host == "" {
			return ""
		}
		scheme, port := strings.ToLower(u.Scheme), u.Port()
		if port == "" {
			port = map[string]string{"http": "80", "https": "443"}[scheme]
		}
		return scheme + "://" + strings.ToLower(u.Hostname()) + ":" + port + strings.TrimRight(u.EscapedPath(), "/")
	}
	x := norm(a)
	return x != "" && x == norm(b)
}
