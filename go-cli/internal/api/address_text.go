package api

import (
	"regexp"
	"strings"
)

var (
	// net/http and net/url quote the address, spaces and all, so a quoted one
	// ends at its closing quote; one that is not quoted ends at a space.
	anAddress = regexp.MustCompile(`(?i)"https?://(?:\\.|[^"\\])*"|\bhttps?://[^\s"]+`)
	// The same for a path of the API, which an address of its own or a
	// refused path (checkAPIPath) holds.
	quotedAPIKey = regexp.MustCompile(`("[^"\s]*/api-keys/)((?:\\.|[^"\\])*)"`)
	bareAPIKey   = regexp.MustCompile(`(/api-keys/)([^/\s"?#]+)`)
	// url.Parse repeats the part it could not read, which can be a sign-in's.
	unreadPart = regexp.MustCompile(`(invalid (?:port|URL escape) )"(?:\\.|[^"\\])*"`)
	portOnly   = regexp.MustCompile(`^(?:\[[^\]]*\]|[^:]*)(?::[0-9]*)?$`)
)

// redactAddresses returns text with what its addresses carry left out: the
// sign-in, the query, the fragment, and the API key in a path that names one.
func redactAddresses(text string) string {
	text = anAddress.ReplaceAllStringFunc(text, func(m string) string {
		if m[0] == '"' {
			return `"` + redactAddress(m[1:len(m)-1]) + `"`
		}
		return redactAddress(m)
	})
	text = unreadPart.ReplaceAllString(text, `$1"…"`)
	text = quotedAPIKey.ReplaceAllStringFunc(text, func(m string) string {
		parts := quotedAPIKey.FindStringSubmatch(m)
		key, query, carried := strings.Cut(parts[2], "?…")
		if key != "replace" {
			key = "…"
		}
		if carried {
			key += "?…" + query
		}
		return parts[1] + key + `"`
	})
	return bareAPIKey.ReplaceAllStringFunc(text, func(m string) string {
		if m == "/api-keys/replace" {
			return m
		}
		return "/api-keys/…"
	})
}

// redactAddress redacts one http(s) address. A sign-in may hold a raw "/",
// "?" or "#", which ends the host early: the @ after it then says where the
// sign-in ended, so an address that is not host[:port] up to its first
// delimiter is read from that @, or not shown when it has none.
func redactAddress(address string) string {
	scheme, rest, _ := strings.Cut(address, "://")
	scheme += "://"
	end := func(s string) int {
		if i := strings.IndexAny(s, "/?#"); i >= 0 {
			return i
		}
		return len(s)
	}
	host := rest[:end(rest)]
	if at := strings.LastIndex(host, "@"); at >= 0 {
		rest = rest[at+1:]
		host = rest[:end(rest)]
	}
	if !portOnly.MatchString(host) {
		// The last @ before the query; a sign-in that holds the "?" itself
		// ends at the first @ after it.
		cut := len(rest)
		if i := strings.IndexAny(rest, "?#"); i >= 0 {
			cut = i
		}
		at := strings.LastIndex(rest[:cut], "@")
		if at < 0 {
			at = strings.Index(rest, "@")
		}
		if at < 0 {
			return scheme + "…"
		}
		scheme, rest = scheme+"…@", rest[at+1:]
	}
	shown, carried := rest, ""
	if i := strings.IndexAny(rest, "?#"); i >= 0 {
		shown, carried = rest[:i], rest[i:i+1]+"…"
	}
	// An @ in the path may end a sign-in too; what is before it is not shown.
	if at := strings.LastIndex(shown, "@"); at >= 0 {
		if strings.Contains(host, ":") {
			scheme, shown = scheme+"…@", shown[at+1:]
		} else {
			shown = host + "/…" + shown[at:]
		}
	}
	return scheme + shown + carried
}

type redactedError struct {
	text string
	err  error
}

func (e *redactedError) Error() string { return e.text }
func (e *redactedError) Unwrap() error { return e.err }

// RedactURLs returns err with the addresses in its text redacted. net/http
// names the whole address in its errors, and a postback's carries the token,
// a signature or a sign-in. The cause stays reachable through Unwrap.
func RedactURLs(err error) error {
	if err == nil {
		return nil
	}
	return &redactedError{text: redactAddresses(err.Error()), err: err}
}
