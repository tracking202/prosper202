package api

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"p202/internal/config"
)

const maxResponseSize = 10 << 20 // 10 MB

// maxDownloadSize bounds a file download (an attribution export's CSV).
// Download refuses a larger body rather than returning a short file.
const maxDownloadSize = 64 << 20 // 64 MB

// OpDownloadTooLarge marks a download refused because the body exceeded
// maxDownloadSize.
const OpDownloadTooLarge = "download_too_large"

// stagedMode, when set (the root --staged flag), stamps staged=1 onto every
// mutating request so the server records the write as a proposal (a staged
// change with a server-issued id) instead of executing it. The
// /staged-changes endpoints themselves are exempt — applying or discarding a
// proposal must never itself be staged. Servers advertise support via
// features.staged_writes; on writes that cannot be staged the server fails
// closed with a 422 rather than executing.
var stagedMode = false

// readOnlyMode, when set (`p202 mcp call --read-only`, which the hosted MCP
// server and `p202 mcp --read-only` run each call with), refuses every
// request that would change data before it is sent, whichever command made
// it: the read-only tool list is the first check, this one is beneath it.
var readOnlyMode = false

// SetReadOnlyMode turns read-only mode on or off for every subsequent request.
func SetReadOnlyMode(on bool) {
	readOnlyMode = on
}

// ReadOnlyMode reports whether read-only mode is on.
func ReadOnlyMode() bool {
	return readOnlyMode
}

// lookupOnlyMode, when set (an MCP lookup), has every read ask the server to
// leave missing public IDs and settings alone, as the two modes above do.
var lookupOnlyMode = false

// SetLookupOnlyMode turns it on or off for every subsequent request.
func SetLookupOnlyMode(on bool) {
	lookupOnlyMode = on
}

// SetStagedMode turns proposal mode on or off for every subsequent request.
func SetStagedMode(on bool) {
	stagedMode = on
}

// StagedMode reports whether proposal mode is on.
func StagedMode() bool {
	return stagedMode
}

type Client struct {
	rootURL      string
	profileName  string
	urlSource    string
	keySource    string
	readIdentity string
	apiKey       string
	http         *http.Client

	// mu guards every field below it. A Client is shared across goroutines
	// (cmd/crud.go fans bulk tracker-URL fetches over a worker pool with one
	// client; cmd/shell.go keeps a long-lived one), and ensureCapabilities()
	// lazily rewrites baseURL after version negotiation while in-flight
	// requests are reading it — an unsynchronized read/write pair.
	mu                 sync.Mutex
	baseURL            string
	capabilities       map[string]interface{}
	capabilitiesLoaded bool
	capabilitiesErr    error
}

// currentBaseURL returns the negotiated base URL under the lock.
func (c *Client) currentBaseURL() string {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.baseURL
}

type APIError struct {
	Status   int
	Message  string
	Category string
	// Code is the server's stable error code (docs/openapi.yaml, Errors),
	// "" from a server older than the codes or from something in front of it.
	Code        string
	FieldErrors map[string]string
	Raw         map[string]interface{}
	// RetryAfter is the seconds a 429 asks the caller to wait: the body's
	// retry_after_seconds, else the Retry-After header; 0 when neither says.
	RetryAfter int
}

type RequestError struct {
	Kind string
	Op   string
	Err  error
}

func (e *APIError) Error() string {
	msg := fmt.Sprintf("API error (%d): %s", e.Status, e.Message)
	if e.Status == http.StatusTooManyRequests && e.RetryAfter > 0 && !strings.Contains(e.Message, fmt.Sprintf("%d second", e.RetryAfter)) {
		// The wait is in the text too, not only the --json envelope: a batch prints each command's error.
		msg += fmt.Sprintf(" (retry after %d seconds)", e.RetryAfter)
	}
	if len(e.FieldErrors) > 0 {
		for k, v := range e.FieldErrors {
			msg += fmt.Sprintf("\n  %s: %s", k, v)
		}
	}
	return msg
}

func (e *APIError) CategoryName() string {
	if e.Category != "" {
		return e.Category
	}
	return categoryForHTTPStatus(e.Status)
}

func (e *RequestError) Error() string {
	if e.Op == "" {
		return redactAddresses(fmt.Sprintf("%s error: %v", e.Kind, e.Err))
	}
	return redactAddresses(fmt.Sprintf("%s error (%s): %v", e.Kind, e.Op, e.Err))
}

// checkAPIPath refuses a request path that would address something other
// than what its command built. Commands join literal segments with ids the
// caller typed (or an AI tool call passed on), so an id holding "?", "#",
// a backslash, an empty, "." or ".." segment, or a space or control
// character would move the request to another endpoint or add a query
// (`change discard chg_1/apply?` applied the change). Ids are numbers, or
// tokens such as chg_...; none needs any of these. A segment a command
// percent-escaped itself (url.PathEscape) passes as it is, unless it
// decodes to "." or ".." (%2e%2e, which a server may resolve as ..) or
// does not decode at all.
func checkAPIPath(path string) error {
	trimmed := strings.TrimLeft(path, "/")
	bad := trimmed == "" || strings.ContainsAny(trimmed, "?#\\")
	for _, r := range trimmed {
		if r <= ' ' || r == 0x7f {
			bad = true
		}
	}
	for _, seg := range strings.Split(trimmed, "/") {
		decoded, err := url.PathUnescape(seg)
		if seg == "" || err != nil || decoded == "." || decoded == ".." {
			bad = true
		}
	}
	if bad {
		return &RequestError{Kind: "validation", Op: "build_path", Err: fmt.Errorf("%q is not an address this command makes: an id cannot contain /, ?, #, a backslash, a space, or be . or ..; ids are the numbers (or chg_... tokens) the list commands show", path)}
	}
	return nil
}

func (e *RequestError) Unwrap() error {
	return e.Err
}

func (e *RequestError) CategoryName() string {
	return e.Kind
}

type categorizedError interface {
	CategoryName() string
}

func ErrorCategory(err error) string {
	if err == nil {
		return ""
	}
	var tagged categorizedError
	if errors.As(err, &tagged) {
		return strings.TrimSpace(strings.ToLower(tagged.CategoryName()))
	}
	return ""
}

// DeletedConversionID returns the conversion a POST /conversions 409 names when the request
// repeats a deleted conversion (details.deleted, details.conv_id), or 0 for any other error.
func DeletedConversionID(err error) int64 {
	var apiErr *APIError
	if !errors.As(err, &apiErr) || apiErr.Status != 409 {
		return 0
	}
	details, _ := apiErr.Raw["details"].(map[string]interface{})
	if deleted, _ := details["deleted"].(bool); !deleted {
		return 0
	}
	id, _ := details["conv_id"].(float64)
	if id <= 0 || id != float64(int64(id)) {
		return 0
	}
	return int64(id)
}

// detailsHave reports whether the answer's details carry key.
func detailsHave(apiErr *APIError, key string) bool {
	details, _ := apiErr.Raw["details"].(map[string]interface{})
	_, ok := details[key]
	return ok
}

// upstreamOf names the outside service an answer's details say could not be
// asked (details.upstream), or "" when the answer names none.
func upstreamOf(apiErr *APIError) string {
	details, _ := apiErr.Raw["details"].(map[string]interface{})
	name, _ := details["upstream"].(string)
	switch name {
	case "":
		return ""
	case "openai_ads":
		return "OpenAI's Advertiser API"
	case "google_ads":
		return "Google Ads"
	}
	return name
}

// upstreamReason is the details.reason of an upstream failure ("" if none).
func upstreamReason(apiErr *APIError) string {
	details, _ := apiErr.Raw["details"].(map[string]interface{})
	reason, _ := details["reason"].(string)
	return reason
}

// AgentLimitsBusy reports whether the server put the write off, sending
// nothing, because the AI agent limits' lock was held (details.reason,
// AgentGuardGate::BUSY). Any write with a key the limits hold can get it,
// and so can turning something on with the kill switch on, whoever does.
func AgentLimitsBusy(err error) bool {
	var apiErr *APIError
	return errors.As(err, &apiErr) && apiErr.Status == 409 && upstreamReason(apiErr) == "agent_limits_busy"
}

// Hinted is implemented by errors that carry their own recovery hint.
type Hinted interface {
	HintText() string
}

// fieldErrorsSay reports whether any of the error's field messages contains
// one of the phrases.
func fieldErrorsSay(apiErr *APIError, phrases ...string) bool {
	for _, msg := range apiErr.FieldErrors {
		for _, phrase := range phrases {
			if strings.Contains(msg, phrase) {
				return true
			}
		}
	}
	return false
}

// LicenceSupportURL is where a customer gets or reactivates the free
// ClickServer licence (CapabilitiesController::LICENCE_SUPPORT_URL).
const LicenceSupportURL = "https://my.prosper202.com/api/customers/subscriptions/support"

// askedForAPaidLicence reports whether a licence refusal is the one installs
// before 1.9.80 gave, which named a paid licence ("requires a Prosper202
// ClickServer Pro licence"); 1.9.80's says no paid subscription is needed.
func askedForAPaidLicence(message string) bool {
	return paidLicenceRefusal.MatchString(message) && !strings.Contains(message, "No paid subscription is needed")
}

var paidLicenceRefusal = regexp.MustCompile(`\bPro licence\b`)

// RefusedAsUnstageable reports whether the server refused a proposal because
// it records none for that write.
func RefusedAsUnstageable(err error) bool {
	var apiErr *APIError
	return errors.As(err, &apiErr) && (apiErr.Status == 400 || apiErr.Status == 422) &&
		strings.Contains(strings.ToLower(apiErr.Message), "staged is not supported")
}

// HintFor returns an actionable recovery hint for an error, or "" when there is
// nothing useful to add. It augments — never replaces — the error message.
// An explicit hint attached to the error wins; otherwise the HTTP status or
// request failure kind selects a generic one.
func HintFor(err error) string {
	if err == nil {
		return ""
	}
	if IsTargetRefusal(err) {
		hint := "Restore the approved profile or reconnect to the original installation and account. Check whoami before retrying."
		var reqErr *RequestError
		if errors.As(err, &reqErr) {
			hint = reqErr.Err.Error()
		}
		// Keep the identity check ahead of any batch recovery steps.
		// Ordinary command retry hints can contradict a target refusal.
		var resume interface{ TargetResumeHint() string }
		if errors.As(err, &resume) {
			hint += " " + resume.TargetResumeHint()
		}
		return hint
	}
	var hinted Hinted
	if errors.As(err, &hinted) {
		if h := strings.TrimSpace(hinted.HintText()); h != "" {
			return h
		}
	}
	if AnswerTooManyValues(err) {
		return "Ask for less in one call: a smaller limit (with offset for the next page), a shorter period, or a narrower filter. `p202 mcp` on your own computer has no such bound."
	}
	if refusal, ok := ScopeRefusalOf(err); ok {
		return refusal.Hint()
	}
	var apiErr *APIError
	if errors.As(err, &apiErr) {
		switch {
		case apiErr.Code == "person_approval_required":
			// An AI agent's delete, merge or undo: the key is fine.
			details, _ := apiErr.Raw["details"].(map[string]interface{})
			if stageable, _ := details["stageable"].(bool); !stageable {
				return "Nothing was removed, and the key is fine. Ask the user to do this one themselves, on the install's pages or with p202 in their own terminal."
			}
			if id, _ := details["change_id"].(string); id != "" {
				return "It is still staged. Ask the user to approve it on Account › Proposed changes, or to run `p202 change apply " + id + "` themselves (or `p202 change discard " + id + "`)."
			}
			return "Nothing was removed, and the key is fine. Run it again with --staged to propose it; the user then approves it on Account › Proposed changes or with `p202 change apply <change_id>`."
		case apiErr.Status == 403 && strings.Contains(strings.ToLower(apiErr.Message), "scope"):
			return "This key's scope does not cover the operation. Use a key with the needed scope, or mint one: `p202 user apikey create <user_id> --scope write` (scopes: *, read, write, <area>:read, <area>:write)."
		case apiErr.Status == 403 && strings.Contains(apiErr.Message, "' permission"):
			// Auth::requirePermission(): the key is fine; its user's role
			// lacks a permission the pages ask for too.
			return "The key is valid, but its user's role lacks the permission named above (the UI's pages ask for the same one). An admin can grant a role that has it: `p202 user role list` shows the roles, `p202 user role assign <user_id> <role_id>` grants one; or use the key of a user whose role has it."
		case apiErr.Status == 403 && strings.Contains(apiErr.Message, "Admin access required"):
			// Auth::requireAdmin(): the key is fine; its user is not an
			// Admin or the Super user, which the route asks for.
			return "The key is valid, but its user holds neither the Admin nor the Super user role, which this needs. `p202 whoami` shows the key's user and roles; use an admin's key, or have an admin grant the Admin role: `p202 user role assign <user_id> 2`."
		case apiErr.Status == 401 && strings.Contains(strings.ToLower(apiErr.Message), "deactivated"):
			// Auth::fromRequest(): the key is right, but its user is
			// switched off (not Active in Account › Users); another key
			// of the same user would be refused the same way.
			return "The key is valid, but its user is switched off. An admin can switch the user back on: `p202 user update <user_id> --user-active 1`; or use the key of an active user."
		case apiErr.Status == 401 || apiErr.Status == 403:
			return "Verify your API key: run `p202 config show`, then `p202 config set-key <key>` if it's wrong."
		case apiErr.Status == 402 && apiErr.Category == "licence" && strings.Contains(apiErr.Message, "could not be checked"):
			// The install could not reach the licence service, and no recent answer covers it.
			return "The install could not reach Tracking202 to check its licence. Make sure the server running Prosper202 can reach my.prosper202.com over HTTPS, then run the command again; for help, contact support@tracking202.com or the support chat."
		case apiErr.Status == 402 && apiErr.Category == "licence" && askedForAPaidLicence(apiErr.Message):
			// An install older than 1.9.80 refuses the CLI without a paid
			// subscription; from 1.9.80 a free licence is enough.
			return "This install is older than Prosper202 1.9.80 and asks for a paid ClickServer subscription before it serves the CLI. Upgrade it to 1.9.80 or later, where an active free ClickServer licence is enough (get or reactivate it at " + LicenceSupportURL + "), then run the command again."
		case apiErr.Status == 402 && apiErr.Category == "licence":
			return "The CLI is free, but it needs an active free ClickServer licence on the install: Tracking202 did not accept the install's ClickServer API key. No paid subscription is needed. Get or reactivate the free licence at " + LicenceSupportURL + " (for accounts made since October 2026 it stays active with a CPM* newsletter subscription); an install with no key enters one on its api-key-required.php page. Then run the command again (the install checks a refusal again within five minutes)."
		case apiErr.Status == 402:
			// categoryForHTTPStatus files it under server (exit 4); it needs
			// that category's next step, not silence.
			return "This 402 is not Prosper202's licence refusal: a proxy, WAF, CDN or hosting account in front of the install answered it. Retry after a short wait; if it persists, check what serves the URL in `p202 config show`."
		case apiErr.Status == 404:
			return "Not found. Run the matching `... list` to find valid ids (ids are internal — not the public ones in tracking links; some commands accept --public)."
		// A 409 has several unrelated causes -- a repeat of a deleted
		// conversion, a still-running idempotent retry, a spent
		// Idempotency-Key, an interrupted apply, a staged change in the
		// wrong state, an actual duplicate -- and "update it
		// instead of creating" is wrong advice for all but the last. Match
		// the specific causes first; the duplicate stays the fallback.
		case AgentLimitsBusy(err):
			return "Nothing was sent. The AI agent limits were pausing something, or checking another change, for longer than this waited: run the same command again in a minute. `p202 agent-guard show` says whether the kill switch is on."
		case apiErr.Status == 409 && upstreamReason(apiErr) == "kill_switch_on":
			// Going on just then, the switch is a reason to look again first.
			return "Nothing was changed, and the change is still staged. `p202 agent-guard show` says what the kill switch paused; then apply the change again if you still want it, or withdraw it with `p202 change discard <change_id>`."
		case apiErr.Status == 409 && DeletedConversionID(err) > 0:
			return "The click's ledger keeps a deleted conversion's key, so the same conversion is never recorded again; nothing was written. `p202 click conversions <click_id>` shows the deleted row. A different sale needs its own --transaction-id."
		case apiErr.Status == 409 && strings.Contains(strings.ToLower(apiErr.Message), "still in flight"):
			return "The first request carrying this Idempotency-Key is still running. Wait, then retry the same command to receive its recorded response."
		case apiErr.Status == 409 && strings.Contains(strings.ToLower(apiErr.Message), "idempotency-key"):
			return "That Idempotency-Key is spent and its outcome is unknown. Run the matching `... list` to see whether the record exists, then retry with a new --idempotency-key only if it does not."
		case apiErr.Status == 409 && strings.Contains(apiErr.Message, "apply_interrupted"):
			return "The write may or may not have landed. Run the matching `... list` to check, then stage it again if it did not; this change id can no longer be applied or discarded."
		case apiErr.Status == 409 && strings.Contains(apiErr.Message, "chg_"):
			return "Only a staged change can be applied or discarded. Run `p202 change show <change_id>` for its current status."
		// A campaign clone pinned to the version it was previewed at.
		case apiErr.Status == 409 && detailsHave(apiErr, "source_version"):
			return "Nothing was created. Preview the copy again with `p202 campaign clone <id> --dry-run`, then clone it or stage it again. " +
				"A staged change made from the old preview can no longer be applied; withdraw it with `p202 change discard <change_id>`."
		// An If-Match header, or a body carrying the version/etag of an
		// older read, names a version the record no longer has: it changed
		// since it was read, so a whole-record write would undo that.
		case apiErr.Status == 409 && strings.Contains(apiErr.Message, "Version mismatch"):
			return "The record changed since it was read. Read it again (`... get <id>`) and make the change on that, or send only the fields to change, without version or etag."
		// DELETE /landing-pages/{id} refuses an advanced page while text ads
		// or trackers name it; the details list both.
		case apiErr.Status == 409 && detailsHave(apiErr, "tracker_ids"):
			return "Nothing was deleted. Point each text ad named above at another advanced page (`p202 text-ad update <id> --landing-page-id <page_id>`) " +
				"or make it a campaign's (`--text-ad-type 0 --aff-campaign-id <id>`), and move each tracker named above (`p202 tracker update <id> --landing-page-id <page_id>`) " +
				"or delete it (`p202 tracker delete <id>`, which stops its link); then delete the page again. `p202 tracker list --landing-page-id <id>` lists the page's trackers."
		case apiErr.Status == 409:
			return "A matching record already exists. Run the matching `... list` to find it, then `... update` it instead of creating."
		case RefusedAsUnstageable(apiErr):
			return "This endpoint cannot be staged; drop --staged to run the command directly (capabilities lists features.staged_writes)."
		// The server refuses a field it does not write, and a read-only one
		// (an id, a public id, version) that differs from the record's,
		// rather than dropping it: nothing was written.
		case apiErr.Status == 422 && fieldErrorsSay(apiErr, "is not a field of", "is set by the server", "is read-only"):
			return "Nothing was written. Remove the field(s) named above: the message lists the fields this endpoint accepts, " +
				"and a read-only one may only be sent with the value the record already has (for `p202 import`, remove them " +
				"from the file's records). If a p202 command sent them by itself, the CLI and the server differ in version: " +
				"compare `p202 --version` with `p202 system version`."
		// A key that already recorded a request answers a retry of that request; a
		// different body under it is refused (an Idempotency-Key, an LTV event's
		// idempotency_key, a subscription event's transaction id). Retrying the
		// same command repeats the refusal.
		case apiErr.Status == 422 && fieldErrorsSay(apiErr, "Already used for"):
			return "Nothing was written: that key already recorded a different request (the message says what differs). " +
				"A retry must send exactly what the first request sent; a different event needs its own --idempotency-key " +
				"(a subscription renewal or refund without one, its own --transaction-id)."
		case apiErr.Status == 422 && fieldErrorsSay(apiErr, "Already recorded as conversion"):
			return "Nothing was written: the click already has a conversion under that transaction id, and this request states a different sale. " +
				"A re-send must state what was recorded (`p202 click conversions <click_id>` shows it); a different sale needs its own " +
				"--transaction-id; `p202 conversion create --click-id <id> --status reversed --transaction-id <id>` takes the recorded one back."
		case apiErr.Status == 422 && len(apiErr.FieldErrors) > 0:
			return "Fix the field(s) listed above and retry."
		case apiErr.Status == 400 || apiErr.Status == 422:
			return "The server rejected the request values; fix what the message names and retry (`--help` lists the flags)."
		case apiErr.Status == 429:
			if apiErr.RetryAfter > 0 {
				return fmt.Sprintf("Rate limited: nothing was done, and nothing in the request is wrong. Wait %d seconds (the server's Retry-After), then run the same command again; reduce --concurrency for bulk operations.", apiErr.RetryAfter)
			}
			return "Rate limited: nothing was done, and nothing in the request is wrong. Wait a minute and run the same command again, backing off if it repeats; reduce --concurrency for bulk operations."
		// The files were deployed and the upgrade has not run (the message
		// names both versions); `system health` answers healthy meanwhile.
		case apiErr.Status == 503 && (apiErr.Code == "upgrade_pending" || strings.Contains(apiErr.Message, "the database needs an upgrade")):
			return "Nothing on this request is wrong: the install's files are newer than its database. An admin opens 202-config/upgrade.php on the site (signed in) to run the upgrade; then retry."
		// A service the install had to ask (an ad platform) was not reached,
		// or answered what cannot be used: the install itself is fine.
		// A write the service may have made: running it again could make it twice.
		case apiErr.Status == 502 && upstreamOf(apiErr) != "" && upstreamReason(apiErr) == "unconfirmed":
			return "The write may have been made: " + upstreamOf(apiErr) + " did not confirm it either way. Read where things stand before running the same command again."
		case (apiErr.Status == 502 || apiErr.Status == 503) && upstreamOf(apiErr) != "":
			return "Nothing in the request was refused, and no key was judged: the install could not get a usable answer from " + upstreamOf(apiErr) + ". Wait a minute and run the same command again; if it persists, check that service's status."
		case apiErr.Status >= 500:
			return "Server-side failure. Retry after a short wait; if it persists, run `p202 system health` and check the server logs."
		}
		return ""
	}
	var reqErr *RequestError
	if errors.As(err, &reqErr) {
		if reqErr.Op == OpDownloadTooLarge {
			return "Nothing was written. Create a smaller export (a shorter --time-from/--time-to range, or a coarser --group-by such as campaign) and download that one."
		}
		switch reqErr.Kind {
		case "network":
			return "Check the server URL (`p202 config show`) and that the instance is reachable; run `p202 config test` to verify the connection."
		case "validation":
			return "The request could not be built from the given values; check them and retry."
		}
	}
	return ""
}

func NewFromConfig() (*Client, error) {
	client, _, err := NewFromConfigWithProfileName()
	return client, err
}

// NewFromConfigWithProfileName opens the configured connection and returns the name
// resolved from the same profile snapshot.
func NewFromConfigWithProfileName() (*Client, string, error) {
	profile, name, err := config.LoadProfileWithName("")
	if err != nil {
		return nil, "", WrapExecProfile(err)
	}
	if err := profile.Validate(); err != nil {
		return nil, "", err
	}
	c := newClient(profile.URL, profile.APIKey)
	c.profileName = name
	c.urlSource, c.keySource = profile.URLSource(), profile.KeySource()
	return c, name, nil
}

func NewFromProfile(name string) (*Client, error) {
	profile, _, err := config.LoadProfileWithName(name)
	if err != nil {
		return nil, WrapExecProfile(err)
	}
	if err := profile.Validate(); err != nil {
		return nil, err
	}
	return newClient(profile.URL, profile.APIKey), nil
}

// NewURLOnly creates a client that only requires a configured URL (no API key).
// Use this for unauthenticated endpoints like system/health.
func NewURLOnly() (*Client, error) {
	profile, _, err := config.LoadProfileWithName("")
	if err != nil {
		return nil, WrapExecProfile(err)
	}
	if profile.URL == "" {
		return nil, fmt.Errorf("%w. Run: p202 config set-url <url>", config.ErrNoURL)
	}
	return newClient(profile.URL, profile.APIKey), nil // API key may be empty for URL-only endpoints.
}

func newClient(baseURL, apiKey string) *Client {
	rootURL := strings.TrimRight(baseURL, "/")
	return &Client{
		rootURL: rootURL,
		baseURL: rootURL + "/api/v3",
		apiKey:  apiKey,
		http:    &http.Client{Timeout: requestTimeout, Transport: platformTransport(nil), CheckRedirect: platformCheckRedirect},
	}
}

func (c *Client) SupportsCapability(path ...string) bool {
	v, ok := c.Capability(path...)
	if !ok {
		return false
	}
	switch val := v.(type) {
	case bool:
		return val
	case string:
		return strings.EqualFold(val, "true") || val == "1"
	default:
		return false
	}
}

func (c *Client) Capability(path ...string) (interface{}, bool) {
	c.ensureCapabilities()
	c.mu.Lock()
	caps := c.capabilities
	c.mu.Unlock()
	if len(path) == 0 {
		return caps, len(caps) > 0
	}
	var current interface{} = caps
	for _, key := range path {
		obj, ok := current.(map[string]interface{})
		if !ok {
			return nil, false
		}
		next, ok := obj[key]
		if !ok {
			return nil, false
		}
		current = next
	}
	return current, true
}

// CapabilitiesError reports why the server capabilities could not be loaded,
// or nil if they loaded successfully. It lets callers distinguish "the server
// does not grant this capability" from "the capabilities could not be fetched".
func (c *Client) CapabilitiesError() error {
	c.ensureCapabilities()
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.capabilitiesErr
}

// ensureCapabilities loads capabilities at most once. It holds mu for the whole
// negotiate-and-load sequence so concurrent callers see either the pre- or the
// post-negotiation baseURL, never a torn read, and only one of them performs
// the network round-trips.
func (c *Client) ensureCapabilities() {
	c.mu.Lock()
	defer c.mu.Unlock()

	if c.capabilitiesLoaded {
		return
	}
	c.capabilitiesLoaded = true

	c.negotiateVersionLocked()

	if refused := sendRefusal("GET", "capabilities"); refused != nil {
		c.capabilitiesErr = refused
		return
	}
	req, err := http.NewRequest("GET", c.baseURL+"/capabilities", nil)
	if err != nil {
		c.capabilitiesErr = RedactURLs(err)
		return
	}
	if c.apiKey != "" {
		req.Header.Set("Authorization", "Bearer "+c.apiKey)
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "p202-cli/2.0 (Go)")
	nameRequest(req)

	// Capabilities vouch for the server a preview or proposal is sent to, so
	// another server's answer, reached by a redirect, vouches for nothing.
	resp, err := c.unredirected().Do(req)
	if err != nil {
		c.capabilitiesErr = RedactURLs(err)
		return
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 300 && resp.StatusCode < 400 {
		if targetRequired {
			c.capabilitiesErr = targetError("task_target_redirect", "capabilities redirected. Check the installation URL and compare whoami before retrying")
			return
		}
		c.capabilitiesErr = &APIError{Status: resp.StatusCode, Message: fmt.Sprintf(
			"capabilities request returned HTTP %d (a redirect, not followed); set the profile URL to the installation's final address", resp.StatusCode)}
		return
	}
	if resp.StatusCode >= 400 {
		c.capabilitiesErr = &APIError{Status: resp.StatusCode, Message: fmt.Sprintf("capabilities request returned HTTP %d", resp.StatusCode)}
		return
	}

	body, tooMany, err := readAnswer(resp.Body, maxResponseSize)
	if err != nil {
		c.capabilitiesErr = fmt.Errorf("reading capabilities response: %w", err)
		return
	}
	if tooMany != nil {
		c.capabilitiesErr = tooMany
		return
	}
	var decoded map[string]interface{}
	if err := json.Unmarshal(body, &decoded); err != nil {
		c.capabilitiesErr = fmt.Errorf("parsing capabilities response: %w", err)
		return
	}
	if data, ok := decoded["data"].(map[string]interface{}); ok {
		c.capabilities = data
		return
	}
	c.capabilities = decoded
}

// apiVersionPattern constrains the version segment the SERVER hands back. It is
// interpolated straight into every subsequent request path, so anything other
// than digits (a traversal like "3/../../admin", a query string, a stray space)
// must not be accepted from a remote response.
var apiVersionPattern = regexp.MustCompile(`^[0-9]{1,4}$`)

// unredirected answers a redirect with its own status, unfollowed.
func (c *Client) unredirected() *http.Client {
	bounded := *c.http
	bounded.Transport = taskTransport{base: c.http.Transport}
	return &bounded
}

// negotiateVersionLocked must be called with c.mu held.
func (c *Client) negotiateVersionLocked() {
	if sendRefusal("GET", "versions") != nil {
		return
	}
	req, err := http.NewRequest("GET", c.rootURL+"/api/versions", nil)
	if err != nil {
		return
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "p202-cli/2.0 (Go)")
	nameRequest(req)

	resp, err := c.unredirected().Do(req)
	if err != nil {
		return
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 300 {
		return
	}

	// An answer past the value bound keeps the compiled-in version, as an
	// unreadable one does; the bound, once passed, refuses the call's next
	// answer.
	body, tooMany, err := readAnswer(resp.Body, maxResponseSize)
	if err != nil || tooMany != nil {
		return
	}
	var decoded map[string]interface{}
	if err := json.Unmarshal(body, &decoded); err != nil {
		return
	}

	var preferred string
	if data, ok := decoded["data"].(map[string]interface{}); ok {
		preferred, _ = data["preferred"].(string)
	} else {
		preferred, _ = decoded["preferred"].(string)
	}
	preferred = strings.TrimSpace(preferred)
	if preferred == "" {
		return
	}

	preferred = strings.TrimPrefix(strings.ToLower(preferred), "v")
	if !apiVersionPattern.MatchString(preferred) {
		// Keep the compiled-in default rather than trusting a malformed or
		// hostile version string from the server.
		return
	}
	c.baseURL = c.rootURL + "/api/v" + preferred
}

func (c *Client) Get(path string, params map[string]string) ([]byte, error) {
	return c.do("GET", path, params, nil)
}

// GetWithHeaders is Get with extra request headers — for endpoints whose
// credential travels as a header rather than as the API key or a query
// parameter (the public app schema endpoint's X-P202-App-Token; query
// strings land in access logs, headers do not).
func (c *Client) GetWithHeaders(path string, params map[string]string, headers map[string]string) ([]byte, error) {
	return c.doWithHeaders("GET", path, params, nil, headers)
}

func (c *Client) Post(path string, body interface{}) ([]byte, error) {
	return c.do("POST", path, nil, body)
}

// AppTokenHeader carries an app registration's token to the public app
// routes; a request that sends it sends no API key.
const AppTokenHeader = "X-P202-App-Token"

// PostWithHeaders is Post with extra request headers — for the public app
// intake, which is selected by X-P202-App-Token rather than the API key.
func (c *Client) PostWithHeaders(path string, body interface{}, headers map[string]string) ([]byte, error) {
	return c.doWithHeaders("POST", path, nil, body, headers)
}

// PostIdempotent sends a create with an Idempotency-Key header. Retrying the
// same key and payload replays the recorded response (idempotent_replay: true
// in the body) instead of creating a duplicate. Requires a server whose
// capabilities report features.create_idempotency; older servers ignore the
// header and create normally.
func (c *Client) PostIdempotent(path string, body interface{}, idempotencyKey string) ([]byte, error) {
	key := strings.TrimSpace(idempotencyKey)
	if key == "" {
		return c.Post(path, body)
	}
	return c.doWithHeaders("POST", path, nil, body, map[string]string{"Idempotency-Key": key})
}

// PostDryRun asks a POST whose route previews (`?dry_run=1` on POST
// /campaigns/{id}/clone) what it would write, and writes nothing. Like
// PutDryRun, a server without the route answers 404, so no capability is
// asked first; a dry run is a read, so --staged never stamps it.
func (c *Client) PostDryRun(path string, body interface{}) ([]byte, error) {
	return c.do("POST", path, map[string]string{"dry_run": "1"}, body)
}

// UpdateWriteTimeout is how long PostUpdate waits for an answer. The Update
// endpoints write one transaction per subid or report line, so a long list
// or a large report takes longer than the 30 seconds every other request
// gets — and a client that gives up while the server is still writing tells
// the caller "failed" about a write that is landing.
const UpdateWriteTimeout = 15 * time.Minute

// PostUpdate sends one of the Update endpoints' requests (POST /clicks/cpc,
// /conversions/subids, …/delete, …/reset, /conversions/uploads): a POST
// whose preview is `?dry_run=1` on the write's own route, so it takes query
// parameters. It waits up to UpdateWriteTimeout, and reads an answer of up to
// maxDownloadSize, refusing a larger one rather than truncating it (a revenue
// report's answer lists every line it did not record). A dry run is a read,
// so --staged never stamps it; the commands refuse --staged for the writes.
// Every other POST the server may answer later than requestTimeout (a spend
// sync run, an ad connection's setup, a real test event) goes through it too.
func (c *Client) PostUpdate(path string, params map[string]string, body interface{}) ([]byte, error) {
	return c.doWith(c.slowClient(), "POST", path, params, body, nil, maxDownloadSize, true)
}

// slowClient is the client's own transport and redirect rule with
// UpdateWriteTimeout.
func (c *Client) slowClient() *http.Client {
	return &http.Client{Timeout: UpdateWriteTimeout, Transport: c.http.Transport, CheckRedirect: c.http.CheckRedirect}
}

func (c *Client) Put(path string, body interface{}) ([]byte, error) {
	return c.do("PUT", path, nil, body)
}

// PutIfMatch checks the destination version alongside the task's account precondition.
func (c *Client) PutIfMatch(path string, body interface{}, etag string) ([]byte, error) {
	if etag == "" {
		return c.Put(path, body)
	}
	return c.doWithHeaders("PUT", path, nil, body, map[string]string{"If-Match": etag})
}

// PutDryRun asks a PUT whose route previews (`?dry_run=1` on PUT
// /rotators/{id}/rules) what it would write, and writes nothing. Every
// server with that route reads the parameter, and one without it answers
// 404, so unlike DeletePreview no capability is asked first. A dry run is a
// read, so --staged never stamps it.
func (c *Client) PutDryRun(path string, body interface{}) ([]byte, error) {
	return c.do("PUT", path, map[string]string{"dry_run": "1"}, body)
}

// Patch sends a partial update: the server changes only the fields the body
// names (the /ltv customer, company and field updates). It goes through the
// same request path as Put, so --staged stamps it the same way and a server
// that cannot stage it refuses rather than performing it.
func (c *Client) Patch(path string, body interface{}) ([]byte, error) {
	return c.do("PATCH", path, nil, body)
}

// PatchDryRun asks a PATCH whose route previews (`?dry_run=1` on PATCH
// /maxx/experiments/{key}) what it would change, and changes nothing. Like
// PutDryRun, a server without the route answers 404, so no capability is
// asked first; a dry run is a read, so --staged never stamps it.
func (c *Client) PatchDryRun(path string, body interface{}) ([]byte, error) {
	return c.do("PATCH", path, map[string]string{"dry_run": "1"}, body)
}

func (c *Client) Delete(path string) error {
	_, err := c.do("DELETE", path, nil, nil)
	return err
}

// DeleteReturning is Delete keeping the response body — used when the
// response carries content, e.g. the 202 staged-change envelope under
// --staged.
func (c *Client) DeleteReturning(path string) ([]byte, error) {
	return c.do("DELETE", path, nil, nil)
}

// DeleteWithBody is DeleteReturning for a route whose delete takes options.
func (c *Client) DeleteWithBody(path string, body interface{}) ([]byte, error) {
	return c.do("DELETE", path, nil, body)
}

// DeletePreview asks the server what a delete would remove without removing
// it (DELETE with dry_run=1) and returns the preview body. A server that
// supports previews fails closed per endpoint: paths without preview support
// reject rather than deleting. A server too old to know the parameter at all
// would ignore it and perform the delete, so support is confirmed first.
func (c *Client) DeletePreview(path string) ([]byte, error) {
	if err := c.requireFeature("delete_dry_run", "--dry-run",
		"Upgrade the server to 1.9.75 or later, or omit --dry-run and confirm the delete deliberately."); err != nil {
		return nil, err
	}
	return c.do("DELETE", path, map[string]string{"dry_run": "1"}, nil)
}

// requireFeature refuses to send a request whose safety depends on server
// support that is not advertised. These parameters are query parameters: a
// server that predates the feature ignores the unknown parameter and performs
// the real write, turning a preview or a proposal into an executed delete.
// Refusing to send is the only fail-closed option available to the client.
func (c *Client) requireFeature(flag, flagName, remedy string) error {
	if c.SupportsCapability("features", flag) {
		return nil
	}
	if err := c.CapabilitiesError(); err != nil {
		if targetRequired {
			return targetVerificationError(err)
		}
		return &RequestError{
			Kind: "network",
			Op:   "verify_" + flag + "_support",
			Err: fmt.Errorf("could not confirm the server supports %s (%w); refusing to send it, "+
				"because a server without support would perform the write instead", flagName, err),
		}
	}
	return &APIError{
		Status:   422,
		Category: "validation",
		Message: fmt.Sprintf("this server does not support %s (capabilities.features.%s is not set); "+
			"refusing to send it, because a server without support would perform the write instead",
			flagName, flag),
		FieldErrors: map[string]string{flag: remedy},
	}
}

// Bind reads used to approve a change or recover the result of a write.
// Ordinary discovery and unpinned previews remain available.
func planningRead(method, path string) bool {
	if method == http.MethodPost {
		return path == "ltv/offer-pools/preview"
	}
	return method == http.MethodGet && (path == "ltv/offer-pools" ||
		path == "staged-changes" || strings.HasPrefix(path, "staged-changes/") ||
		(strings.HasPrefix(path, "trackers/") && strings.HasSuffix(path, "/url")))
}

// readOnlyPost lists the POST endpoints that compute over their body and
// store nothing — reads that arrive as POST because the payload is their
// input. There is no proposal to record for them, so --staged never stamps
// them (the server would answer "staged is not supported").
var readOnlyPost = map[string]bool{
	"ltv/offer-pools/preview":       true,
	"ltv/offer-pools/compare":       true,
	"apps/verify":                   true, // a postback's signature
	"goals/validate":                true, // a goal definition
	"ltv/revenue/reconcile/preview": true,
	"goals/evaluate":                true, // definitions against events
	"goals/plan/preview":            true,
	"ltv/offer-tests/preview":       true,
	"reports/account-health":        true, // a Google Ads account export
	// A conversions API payload, and which clean-up made a hash.
	"destinations/payload-check": true,
	"destinations/hash-match":    true,
	"trackers/check-links":       true, // links, checked against the account's trackers
	// a SKILL.md's format
	"reports/skills/check": true,
	"text-ads/check-copy":  true, // ad copy against the platforms' limits
}

// A landing page's code check fetches the page's saved URL and keeps what
// it found: it changes no setup, and the server asks only a read scope.
var landingPageCheckPath = regexp.MustCompile(`^landing-pages/[0-9]+/check$`)

// isReadOnlyPost reports whether a POST to path is a read (readOnlyPost).
func isReadOnlyPost(path string) bool {
	path = strings.TrimLeft(path, "/")
	return readOnlyPost[path] || landingPageCheckPath.MatchString(path)
}

func (c *Client) do(method, path string, params map[string]string, body interface{}) ([]byte, error) {
	return c.doWithHeaders(method, path, params, body, nil)
}

// Download GETs a file endpoint and returns its bytes. A JSON read above
// is capped by truncation; a file cannot be, because a short CSV reads as a
// complete one — so a body over maxDownloadSize is an error here.
func (c *Client) Download(path string) ([]byte, error) {
	return c.doLimited("GET", path, nil, nil, nil, maxDownloadSize, true)
}

// DownloadWith is Download with query parameters.
func (c *Client) DownloadWith(path string, params map[string]string) ([]byte, error) {
	return c.doLimited("GET", path, params, nil, nil, maxDownloadSize, true)
}

func (c *Client) doWithHeaders(method, path string, params map[string]string, body interface{}, headers map[string]string) ([]byte, error) {
	return c.doLimited(method, path, params, body, headers, maxResponseSize, false)
}

func (c *Client) doLimited(method, path string, params map[string]string, body interface{}, headers map[string]string, limit int64, strict bool) ([]byte, error) {
	return c.doWith(c.http, method, path, params, body, headers, limit, strict)
}

// doWith is doLimited through a given HTTP client (PostUpdate's waits longer).
func (c *Client) doWith(httpClient *http.Client, method, path string, params map[string]string, body interface{}, headers map[string]string, limit int64, strict bool) ([]byte, error) {
	if err := checkAPIPath(path); err != nil {
		return nil, err
	}
	readsAsPost := method == http.MethodPost && isReadOnlyPost(path)
	// A preview is dry_run=1, the only value this client sends; anything
	// else is taken to change data.
	writeMethod := method != http.MethodGet && method != http.MethodHead && !readsAsPost
	preview := writeMethod && params["dry_run"] == "1"
	changes := writeMethod && !preview
	verify := (changes && targetRequired) || (taskTarget != "" && (preview || (c.readIdentity == "" && planningRead(method, path))))
	if readOnlyMode && method != http.MethodGet && method != http.MethodHead && !readsAsPost {
		return nil, &RequestError{Kind: "validation", Op: "read_only", Err: fmt.Errorf(
			"%s %s would change data, and this connection is read-only; nothing was sent", method, path)}
	}
	if refused := sendRefusal(method, path); refused != nil {
		return nil, refused
	}
	// Read once under the lock: version negotiation can rewrite baseURL from
	// another goroutine, and the URL and the version header below must agree.
	baseURL := c.currentBaseURL()
	u := baseURL + "/" + strings.TrimLeft(path, "/")

	if stagedMode &&
		(method == "POST" || method == "PUT" || method == "PATCH" || method == "DELETE") &&
		!strings.HasPrefix(strings.TrimLeft(path, "/"), "staged-changes") &&
		// Reads that arrive as POST (readOnlyPost) record no proposal;
		// stamping staged=1 would only earn the server's "staged is not
		// supported" rejection.
		!isReadOnlyPost(path) &&
		params["dry_run"] == "" {
		// A dry-run preview is a read; staging it would be rejected by the
		// server's mutual-exclusion check, so an explicit --dry-run wins
		// over the global --staged mode.
		remedy := "Upgrade the server to 1.9.75 or later, or drop --staged to perform the write directly."
		if agentMode {
			remedy = "The server has to be upgraded before an AI agent can propose this; the user can do it themselves."
		}
		if err := c.requireFeature("staged_writes", "--staged", remedy); err != nil {
			return nil, err
		}
		if params == nil {
			params = map[string]string{}
		}
		params["staged"] = "1"
	}
	if changes {
		if err := refuseAgentRemoval(method, path, params, body); err != nil {
			return nil, err
		}
	}

	if len(params) > 0 {
		v := url.Values{}
		for k, val := range params {
			v.Set(k, val)
		}
		u += "?" + v.Encode()
	}

	var bodyReader io.Reader
	if body != nil {
		data, err := json.Marshal(body)
		if err != nil {
			return nil, &RequestError{Kind: "validation", Op: "encode_request_body", Err: err}
		}
		bodyReader = bytes.NewReader(data)
	}

	req, err := http.NewRequest(method, u, bodyReader)
	if err != nil {
		return nil, &RequestError{Kind: "validation", Op: "create_request", Err: err}
	}

	// The public app routes (the install intake, the schema) are selected
	// by the app's own token and never read the API key: sending it there
	// hands the account's credential to a route that does not need it.
	appRoute := false
	for name := range headers {
		if http.CanonicalHeaderKey(name) == http.CanonicalHeaderKey(AppTokenHeader) {
			appRoute = true
		}
	}
	if !appRoute {
		req.Header.Set("Authorization", "Bearer "+c.apiKey)
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "p202-cli/2.0 (Go)")
	nameRequest(req)
	if idx := strings.LastIndex(baseURL, "/api/v"); idx != -1 {
		req.Header.Set("X-P202-API-Version", baseURL[idx+5:])
	}
	for name, value := range headers {
		req.Header.Set(name, value)
	}
	// A lookup can otherwise initialize settings even though it is a GET.
	if (readOnlyMode || stagedMode || lookupOnlyMode) && (method == http.MethodGet || readsAsPost) {
		req.Header.Set("X-P202-Skip-Initialization", "1")
	}

	if agentMode && writeMethod {
		req.Header.Set(AgentHeader, "mcp")
	}
	if !changes && c.readIdentity != "" {
		req.Header.Set("X-P202-Task-Target", c.readIdentity)
	}
	if verify {
		if appRoute {
			return nil, targetError("task_target_unavailable", "public app tokens cannot verify the selected account. Use the authenticated API for agent writes")
		}
		id, verifyErr := c.verifyTarget(httpClient)
		if verifyErr != nil {
			return nil, verifyErr
		}
		if c.readIdentity != "" && id != c.readIdentity {
			return nil, targetError("task_target_mismatch", "the approved account differs from the account used to prepare this write. Restore the approved profile and compare whoami before retrying")
		}
		req.Header.Set("X-P202-Task-Target", id)
	}
	// Even an interactive preview must never follow a redirect that
	// drops dry_run=1. Only an actual change can have an unknown outcome.
	checkingIdentity := targetRequired && path == "capabilities" && headers["Cache-Control"] == "no-cache"
	direct := preview || verify || checkingIdentity || c.readIdentity != ""
	if direct {
		bounded := *httpClient
		bounded.Transport = taskTransport{base: httpClient.Transport}
		httpClient = &bounded
	}
	if changes {
		// Before it goes: once sent, it may land whatever comes back.
		noteChangeSent()
	}
	resp, err := httpClient.Do(req)
	if err != nil {
		if IsTargetRefusal(err) {
			return nil, err
		}
		return nil, &RequestError{Kind: "network", Op: "send_request", Err: err}
	}
	defer resp.Body.Close()
	if direct && resp.StatusCode >= 300 && resp.StatusCode < 400 {
		if changes {
			return nil, targetError("task_target_write_redirect", "the approved installation redirected a write after it was sent. Its outcome is unknown. Restore the approved profile, compare whoami and check the record or proposal before retrying")
		}
		return nil, targetError("task_target_redirect", "the approved installation did not serve this request directly. Check the configured installation URL, restore the approved profile and compare whoami before retrying")
	}

	readLimit := limit
	if strict {
		readLimit = limit + 1
	}
	respBody, tooMany, err := readAnswer(resp.Body, readLimit)
	if err != nil {
		return nil, &RequestError{Kind: "network", Op: "read_response", Err: err}
	}

	if resp.StatusCode >= 400 {
		// The status still says what failed; only the message is not read.
		apiErr := parseAPIError(resp.StatusCode, respBody)
		if apiErr.Status == http.StatusTooManyRequests && apiErr.RetryAfter == 0 {
			apiErr.RetryAfter = retryAfterHeader(resp.Header.Get("Retry-After"))
		}
		if tooMany != nil {
			apiErr.Message = fmt.Sprintf("HTTP %d, with a message that was not read: %v", resp.StatusCode, tooMany.Err)
		}
		return nil, apiErr
	}
	if tooMany != nil {
		if changes {
			// It was sent and accepted: whatever it changed stands (CLAUDE.md #13).
			return nil, &RequestError{Kind: tooMany.Kind, Op: tooMany.Op, Err: fmt.Errorf(
				"%w; the install accepted the %s (HTTP %d) before its answer was refused, so it may have changed data", tooMany.Err, method, resp.StatusCode)}
		}
		return nil, tooMany
	}
	if strict && int64(len(respBody)) > limit {
		// Not a network failure: the server answered in full and the file
		// is simply bigger than this client takes. The fix is a smaller
		// file, which HintFor names.
		return nil, &RequestError{Kind: "validation", Op: OpDownloadTooLarge, Err: fmt.Errorf("the file is larger than %d MB, the most this client downloads", limit>>20)}
	}

	noteAnswer(Answer{Method: method, Path: "/" + strings.TrimLeft(path, "/"), Status: resp.StatusCode, Bytes: len(respBody)})
	return respBody, nil
}

func parseAPIError(status int, body []byte) *APIError {
	ae := &APIError{
		Status:   status,
		Message:  fmt.Sprintf("HTTP %d", status),
		Category: categoryForHTTPStatus(status),
	}

	var data map[string]interface{}
	if json.Unmarshal(body, &data) == nil {
		ae.Raw = data
		if msg, ok := data["message"].(string); ok {
			ae.Message = msg
		}
		if code, ok := data["code"].(string); ok {
			ae.Code = code
		}
		// A 402 is the install's licence refusal only when its envelope says
		// so; a 402 from a proxy or WAF in front of it is a server problem,
		// not a reason to send the user to the licence page or to stop an import.
		if cat, ok := data["category"].(string); ok && status == http.StatusPaymentRequired && cat == "licence" {
			ae.Category = "licence"
		}
		if seconds, ok := data["retry_after_seconds"].(float64); ok && status == http.StatusTooManyRequests &&
			seconds >= 1 && seconds == float64(int(seconds)) {
			ae.RetryAfter = int(seconds)
		}
		if fe, ok := data["field_errors"].(map[string]interface{}); ok {
			ae.FieldErrors = make(map[string]string, len(fe))
			for k, v := range fe {
				ae.FieldErrors[k] = fmt.Sprintf("%v", v)
			}
		}
	}

	return ae
}

// retryAfterHeader reads a Retry-After header given in seconds; 0 for an
// absent or unreadable one (an HTTP date is left to the hint's generic wait).
func retryAfterHeader(value string) int {
	seconds, err := strconv.Atoi(strings.TrimSpace(value))
	if err != nil || seconds < 1 {
		return 0
	}
	return seconds
}

func categoryForHTTPStatus(status int) string {
	switch {
	case status == http.StatusUnauthorized || status == http.StatusForbidden:
		return "auth"
	case status == http.StatusTooManyRequests:
		// Nothing in the request is wrong: the same call succeeds once the
		// limit's window has passed (RetryAfter).
		return "rate_limited"
	case status == http.StatusPaymentRequired:
		// The install refuses p202-cli without an active licence with a 402 whose
		// envelope carries category "licence" (parseAPIError reads it); a bare
		// 402 is something in front of the install, retried like a 5xx.
		return "server"
	case status >= 500:
		return "server"
	case status >= 400:
		return "validation"
	default:
		return "network"
	}
}
