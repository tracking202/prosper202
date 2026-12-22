package api

import "regexp"

var (
	addressSignIn = regexp.MustCompile(`(?i)(\bhttps?://)[^/\s"?#@]*@`)
	addressQuery  = regexp.MustCompile(`(?i)(\bhttps?://[^\s"?#]*\?)(?:\\.|[^\s"\\])+`)
	addressAPIKey = regexp.MustCompile(`(/api-keys/)([^/\s"?#]+)`)
)

// redactAddresses returns text with what its addresses carry left out: the
// sign-in, every query value, and the API key in a path that names one.
func redactAddresses(text string) string {
	text = addressSignIn.ReplaceAllString(text, "$1")
	text = addressQuery.ReplaceAllString(text, "$1…")
	return addressAPIKey.ReplaceAllStringFunc(text, func(m string) string {
		if m == "/api-keys/replace" {
			return m
		}
		return "/api-keys/…"
	})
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
