// Package extensioncheck asks an extension's service, from outside, whether it
// does what the extension API needs of it. It works from the manifest alone,
// sends what Prosper202 sends, and never sees the service's code.
package extensioncheck

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	_ "embed"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"maps"
	"mime"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"
)

// APIRecord is what extension API 1 offers, with an example of every message.
// tests/Extension/ExtensionApiRecordTest.php holds Prosper202 to it.
//
//go:embed extension-api.v1.json
var APIRecord []byte

const (
	Passed  = "passed"
	Failed  = "failed"
	Skipped = "skipped"
	// Incomplete is a report in which nothing failed and something was not asked.
	Incomplete = "incomplete"

	// answerWithin is how long Prosper202 waits for an answer.
	answerWithin = 10 * time.Second
	// staleBy is well past the five minutes a signature may be old.
	staleBy   = time.Hour
	pageBytes = 1 << 20
)

// Manifest is the part of a manifest the checks need.
type Manifest struct {
	ID      string `json:"id"`
	Version string `json:"version"`
	Runtime struct {
		BaseURL       string `json:"base_url"`
		EventsPath    string `json:"events_path"`
		HealthPath    string `json:"health_path"`
		MigratePath   string `json:"migrate_path"`
		UninstallPath string `json:"uninstall_path"`
	} `json:"runtime"`
	Events []string `json:"events"`
	UI     []struct {
		Path string `json:"path"`
	} `json:"ui"`
	Data struct {
		OnUninstall string `json:"on_uninstall"`
	} `json:"data"`
}

// Check is one question and its answer.
type Check struct {
	Check  string `json:"check"`
	Result string `json:"result"`
	Detail string `json:"detail"`
}

// Options is what to test and with what.
type Options struct {
	Manifest Manifest
	// Service is where to send instead of the manifest's base_url, "" for base_url.
	Service string
	// Key is the signing key, nil when the service's is not known.
	Key []byte
	// Install is the origin of the install whose pages would hold the extension's, "" for none.
	Install string
	// Hooks also sends the messages that make a service change or delete its records.
	Hooks  bool
	Client *http.Client
	Now    func() time.Time
	Lookup func(ctx context.Context, host string) ([]netip.Addr, error)
}

type record struct {
	Events map[string]struct {
		Data map[string]any `json:"data"`
	} `json:"events"`
	Hooks map[string]struct {
		Data map[string]any `json:"data"`
	} `json:"hooks"`
}

type run struct {
	Options
	ctx    context.Context
	base   string
	known  record
	checks []Check
}

// SigningKey reads a signing secret as Prosper202 shows it: whsec_ and base64.
func SigningKey(secret string) ([]byte, error) {
	encoded, ok := strings.CutPrefix(secret, "whsec_")
	if !ok {
		return nil, errors.New("a signing secret begins with whsec_")
	}
	key, err := base64.StdEncoding.DecodeString(encoded)
	if err != nil || len(key) < 24 {
		return nil, errors.New("after whsec_ comes base64 of at least 24 bytes")
	}
	return key, nil
}

// Origin is a URL's scheme and host, or an error when it is not one alone.
func Origin(text string, loopbackToo bool) (string, error) {
	u, err := url.Parse(text)
	if err != nil || u.Hostname() == "" || u.User != nil || strings.Trim(u.Path, "/") != "" || u.RawQuery != "" || u.Fragment != "" {
		return "", errors.New("is not an origin, such as https://extension.example.com")
	}
	if u.Scheme != "https" && (u.Scheme != "http" || !loopbackToo || !isLoopback(u.Hostname())) {
		return "", errors.New("must be https")
	}
	return u.Scheme + "://" + strings.ToLower(u.Host), nil
}

func isLoopback(host string) bool {
	ip, err := netip.ParseAddr(host)
	return host == "localhost" || (err == nil && ip.IsLoopback())
}

// Run asks everything the manifest and the options allow.
func Run(ctx context.Context, o Options) ([]Check, error) {
	r := &run{Options: o, ctx: ctx}
	if err := json.Unmarshal(APIRecord, &r.known); err != nil {
		return nil, fmt.Errorf("reading the extension API's record: %w", err)
	}
	// Joined to the origin as text, a path that is none names another host ("@other.example").
	at := o.Manifest.Runtime
	paths := []string{at.EventsPath, at.HealthPath, at.MigratePath, at.UninstallPath}
	for _, ui := range o.Manifest.UI {
		paths = append(paths, ui.Path)
		if ui.Path == "" {
			return nil, errors.New("an entry of ui has no path")
		}
	}
	for _, path := range paths {
		if path != "" && !strings.HasPrefix(path, "/") {
			return nil, fmt.Errorf("the path %q does not start with /", path)
		}
	}
	r.base = o.Service
	if r.base == "" {
		base, err := Origin(o.Manifest.Runtime.BaseURL, false)
		if err != nil {
			return nil, fmt.Errorf("runtime.base_url %w", err)
		}
		r.base = base
	}
	r.address()
	r.health()
	if err := r.events(); err != nil {
		return nil, err
	}
	if err := r.hooks(); err != nil {
		return nil, err
	}
	r.pages()
	return r.checks, ctx.Err()
}

// Verdict is Passed only when every check was asked and passed.
func Verdict(checks []Check) string {
	verdict := Passed
	for _, c := range checks {
		if c.Result == Failed {
			return Failed
		}
		if c.Result == Skipped {
			verdict = Incomplete
		}
	}
	if len(checks) == 0 {
		return Incomplete
	}
	return verdict
}

func (r *run) say(check, result, detail string) {
	r.checks = append(r.checks, Check{Check: check, Result: result, Detail: detail})
}

func (r *run) address() {
	const check = "address"
	if r.Service != "" {
		r.say(check, Skipped, "asked at "+r.base+", not at the manifest's base_url; run it again without --service-url once the service is there")
		return
	}
	u, err := url.Parse(r.base)
	if err != nil {
		r.say(check, Failed, err.Error())
		return
	}
	if port := u.Port(); port != "" && port != "443" && port != "8443" {
		r.say(check, Failed, "Prosper202 sends to port 443 or 8443, not "+port)
		return
	}
	addrs, err := r.Lookup(r.ctx, u.Hostname())
	if err != nil || len(addrs) == 0 {
		r.say(check, Failed, u.Hostname()+" does not resolve")
		return
	}
	for _, addr := range addrs {
		if !public(addr) {
			r.say(check, Failed, u.Hostname()+" resolves to "+addr.String()+", which is not a public address: Prosper202 sends nothing there")
			return
		}
	}
	r.say(check, Passed, u.Hostname()+" resolves to public addresses only")
}

// notPublic is what 202-config's WebhookGuard refuses beyond what netip calls
// private, loopback, link-local or multicast.
var notPublic = func() []netip.Prefix {
	var out []netip.Prefix
	for _, p := range []string{
		"0.0.0.0/8", "100.64.0.0/10", "192.0.0.0/24", "192.0.2.0/24", "192.88.99.0/24", "198.18.0.0/15",
		"198.51.100.0/24", "203.0.113.0/24", "240.0.0.0/4", "168.63.129.16/32",
		"2001::/23", "2001:db8::/32", "2002::/16", "3fff::/20",
	} {
		out = append(out, netip.MustParsePrefix(p))
	}
	return out
}()

var (
	globalV6 = netip.MustParsePrefix("2000::/3")
	nat64    = netip.MustParsePrefix("64:ff9b::/96")
)

func public(addr netip.Addr) bool {
	addr = addr.Unmap()
	if nat64.Contains(addr) {
		b := addr.As16()
		addr = netip.AddrFrom4([4]byte(b[12:]))
	}
	if addr.Is6() && !globalV6.Contains(addr) {
		return false
	}
	return addr.IsGlobalUnicast() && !addr.IsPrivate() && !slices.ContainsFunc(notPublic, func(p netip.Prefix) bool { return p.Contains(addr) })
}

func (r *run) health() {
	path := r.Manifest.Runtime.HealthPath
	if path == "" {
		return
	}
	status, _, err := r.send(http.MethodGet, path, nil, nil)
	r.wants2xx("health", "GET "+path, status, err)
}

// message is one body and its headers, as Prosper202 sends them.
type message struct {
	id, sent string
	body     []byte
	headers  map[string]string
}

func (r *run) message(name string, data map[string]any, key []byte, at time.Time) (message, error) {
	raw := make([]byte, 16)
	if _, err := rand.Read(raw); err != nil {
		return message{}, fmt.Errorf("making a message id: %w", err)
	}
	m := message{id: "msg_" + hex.EncodeToString(raw), sent: strconv.FormatInt(at.Unix(), 10)}
	body, err := json.Marshal(map[string]any{
		"type": name + ".v1", "timestamp": at.UTC().Format("2006-01-02T15:04:05Z"), "data": data,
		"id": m.id, "event": name, "occurred_at": at.Unix(),
	})
	if err != nil {
		return message{}, fmt.Errorf("encoding %s: %w", name, err)
	}
	m.body = body
	m.headers = map[string]string{"webhook-id": m.id, "webhook-timestamp": m.sent}
	if key != nil {
		mac := hmac.New(sha256.New, key)
		mac.Write([]byte(m.id + "." + m.sent + "."))
		mac.Write(body)
		m.headers["webhook-signature"] = "v1," + base64.StdEncoding.EncodeToString(mac.Sum(nil))
	}
	return m, nil
}

const noSecret = "needs the service's signing secret (--signing-secret-file)"

func (r *run) events() error {
	path := r.Manifest.Runtime.EventsPath
	if len(r.Manifest.Events) == 0 || path == "" {
		return nil
	}
	var names []string
	for _, named := range r.Manifest.Events {
		name := strings.TrimSuffix(named, ".v1")
		if _, ok := r.known.Events[name]; !ok {
			r.say("event "+named, Failed, "is not an event of extension API 1")
			continue
		}
		names = append(names, name)
	}
	if len(names) == 0 {
		return nil
	}
	for _, name := range names {
		if err := r.accepts("event "+name, path, name, r.known.Events[name].Data); err != nil {
			return err
		}
	}
	first := names[0]
	data := r.known.Events[first].Data

	more := maps.Clone(data)
	more["added_in_a_later_version"] = map[string]any{"any": "value"}
	if inner, ok := data["payload"].(map[string]any); ok {
		inner = maps.Clone(inner)
		inner["added_in_a_later_version"] = true
		more["payload"] = inner
	}
	if err := r.accepts("a field it does not know", path, first, more); err != nil {
		return err
	}
	if inner, ok := r.known.Events["conversion.recorded"].Data["payload"].(map[string]any); ok && slices.Contains(names, "conversion.recorded") {
		refused := maps.Clone(r.known.Events["conversion.recorded"].Data)
		inner = maps.Clone(inner)
		inner["consent_withheld"] = true
		refused["payload"] = inner
		if err := r.accepts("a sale whose visitor refused tracking", path, "conversion.recorded", refused); err != nil {
			return err
		}
	}
	if r.Key == nil {
		r.say("the same event again", Skipped, noSecret)
	} else {
		m, err := r.message(first, data, r.Key, r.Now())
		if err != nil {
			return err
		}
		status, _, err := r.send(http.MethodPost, path, m.body, m.headers)
		if err == nil && status/100 == 2 {
			status, _, err = r.send(http.MethodPost, path, m.body, m.headers)
		}
		r.wants2xx("the same event again", "with the webhook-id it had", status, err)
	}
	return r.refuses("events", path, first, data)
}

func (r *run) accepts(check, path, name string, data map[string]any) error {
	if r.Key == nil {
		r.say(check, Skipped, noSecret)
		return nil
	}
	m, err := r.message(name, data, r.Key, r.Now())
	if err != nil {
		return err
	}
	status, _, err := r.send(http.MethodPost, path, m.body, m.headers)
	r.wants2xx(check, "POST "+path, status, err)
	return nil
}

// refuses asks path to turn away what Prosper202 did not send.
func (r *run) refuses(what, path, name string, data map[string]any) error {
	other := make([]byte, 32)
	if _, err := rand.Read(other); err != nil {
		return fmt.Errorf("making another secret: %w", err)
	}
	unsigned, err := r.message(name, data, nil, r.Now())
	if err != nil {
		return err
	}
	r.wantsRefusal(what+": not signed", path, unsigned)
	foreign, err := r.message(name, data, other, r.Now())
	if err != nil {
		return err
	}
	r.wantsRefusal(what+": signed with another secret", path, foreign)
	if r.Key == nil {
		r.say(what+": changed after it was signed", Skipped, noSecret)
		r.say(what+": signed an hour ago", Skipped, noSecret)
		return nil
	}
	changed, err := r.message(name, data, r.Key, r.Now())
	if err != nil {
		return err
	}
	changed.body = append(bytes.TrimSuffix(changed.body, []byte("}")), []byte(`,"changed":true}`)...)
	r.wantsRefusal(what+": changed after it was signed", path, changed)
	old, err := r.message(name, data, r.Key, r.Now().Add(-staleBy))
	if err != nil {
		return err
	}
	r.wantsRefusal(what+": signed an hour ago", path, old)
	return nil
}

func (r *run) hooks() error {
	for _, h := range []struct{ what, name, path string }{
		{"migrate", "extension.migrate", r.Manifest.Runtime.MigratePath},
		{"uninstall", "extension.uninstall", r.Manifest.Runtime.UninstallPath},
	} {
		if h.path == "" {
			continue
		}
		if !r.Hooks {
			r.say(h.what, Skipped, "it can change or delete the service's records: pass --with-hooks for a copy that may lose them")
			continue
		}
		data := maps.Clone(r.known.Hooks[h.name].Data)
		data["extension"] = r.Manifest.ID
		if h.name == "extension.uninstall" {
			data["version"] = r.Manifest.Version
			if r.Manifest.Data.OnUninstall != "" {
				data["on_uninstall"] = r.Manifest.Data.OnUninstall
			}
		} else {
			data["to_version"] = r.Manifest.Version
		}
		if err := r.refuses(h.what, h.path, h.name, data); err != nil {
			return err
		}
		// Twice: Prosper202 asks again when it missed the answer.
		if err := r.accepts(h.what, h.path, h.name, data); err != nil {
			return err
		}
		if err := r.accepts(h.what+" again", h.path, h.name, data); err != nil {
			return err
		}
	}
	return nil
}

func (r *run) pages() {
	seen := map[string]bool{}
	for _, ui := range r.Manifest.UI {
		if seen[ui.Path] {
			continue
		}
		seen[ui.Path] = true
		check := "page " + ui.Path
		status, headers, err := r.send(http.MethodGet, ui.Path, nil, nil)
		if err != nil || status != http.StatusOK {
			r.wants2xx(check, "GET "+ui.Path, status, err)
			continue
		}
		if kind, _, err := mime.ParseMediaType(headers.Get("Content-Type")); err != nil || kind != "text/html" {
			r.say(check, Failed, "is "+strconv.Quote(headers.Get("Content-Type"))+", not text/html")
			continue
		}
		r.say(check, Passed, "answers a page")
		r.framing(check+": who may frame it", headers)
	}
}

// framing: a page that lets anybody frame it can be laid under somebody
// else's buttons, and one that lets nobody is blank in Prosper202.
func (r *run) framing(check string, headers http.Header) {
	if headers.Get("X-Frame-Options") != "" {
		r.say(check, Failed, "X-Frame-Options "+headers.Get("X-Frame-Options")+" keeps it from being shown; name the install in Content-Security-Policy's frame-ancestors instead")
		return
	}
	policies := frameAncestors(headers.Values("Content-Security-Policy"))
	if len(policies) == 0 {
		r.say(check, Failed, "no Content-Security-Policy frame-ancestors: any site could frame it")
		return
	}
	for _, sources := range policies {
		for _, s := range sources {
			if anybody.MatchString(s) {
				r.say(check, Failed, "frame-ancestors "+s+" lets any site frame it; name the installs that use it")
				return
			}
		}
	}
	if r.Install == "" {
		r.say(check, Skipped, "names "+strings.Join(policies[0], " ")+"; pass --install-url to ask whether your install is among them")
		return
	}
	for _, sources := range policies {
		if !slices.ContainsFunc(sources, func(s string) bool { return allows(s, r.Install) }) {
			r.say(check, Failed, "frame-ancestors "+strings.Join(sources, " ")+" does not name "+r.Install)
			return
		}
	}
	r.say(check, Passed, "names "+r.Install)
}

// anybody: a source that names no host.
var anybody = regexp.MustCompile(`(?i)^(https?:|(https?://)?\*(:(\d+|\*))?/?)$`)

// frameAncestors is the sources of each policy that has the directive; all of them hold at once.
func frameAncestors(headers []string) [][]string {
	var out [][]string
	for _, header := range headers {
		for policy := range strings.SplitSeq(header, ",") {
			for directive := range strings.SplitSeq(policy, ";") {
				words := strings.Fields(directive)
				if len(words) > 0 && strings.EqualFold(words[0], "frame-ancestors") {
					sources := words[1:]
					if len(sources) == 0 {
						sources = []string{"'none'"}
					}
					out = append(out, sources)
					break
				}
			}
		}
	}
	return out
}

// allows: a source that names a scheme and a host, whose host may begin with "*.".
func allows(source, origin string) bool {
	want, err := url.Parse(origin)
	if err != nil {
		return false
	}
	scheme, host, ok := strings.Cut(strings.ToLower(strings.TrimSuffix(source, "/")), "://")
	if !ok {
		scheme, host = want.Scheme, scheme
	}
	if scheme != want.Scheme {
		return false
	}
	name, port := host, ""
	if h, p, err := net.SplitHostPort(host); err == nil {
		name, port = h, p
	}
	standard := map[string]string{"https": "443", "http": "80"}[scheme]
	wantPort := want.Port()
	if wantPort == "" {
		wantPort = standard
	}
	if port == "" {
		port = standard
	}
	if port != "*" && port != wantPort {
		return false
	}
	if rest, wild := strings.CutPrefix(name, "*."); wild {
		return strings.HasSuffix(want.Hostname(), "."+rest)
	}
	return strings.Trim(name, "[]") == want.Hostname()
}

// send is one request, with no redirect followed.
func (r *run) send(method, path string, body []byte, headers map[string]string) (int, http.Header, error) {
	ctx, cancel := context.WithTimeout(r.ctx, answerWithin)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, method, r.base+path, bytes.NewReader(body))
	if err != nil {
		return 0, nil, err
	}
	req.Header.Set("User-Agent", "Prosper202-Extension/1")
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	for name, value := range headers {
		req.Header.Set(name, value)
	}
	res, err := r.Client.Do(req)
	if err != nil {
		return 0, nil, err
	}
	defer res.Body.Close()
	if _, err := io.Copy(io.Discard, io.LimitReader(res.Body, pageBytes)); err != nil {
		return 0, nil, err
	}
	return res.StatusCode, res.Header, nil
}

func (r *run) wants2xx(check, asked string, status int, err error) {
	switch {
	case errors.Is(err, context.DeadlineExceeded):
		r.say(check, Failed, asked+": no answer within 10 seconds")
	case err != nil:
		r.say(check, Failed, asked+": "+err.Error())
	case status/100 == 3:
		r.say(check, Failed, fmt.Sprintf("%s: HTTP %d; Prosper202 follows no redirect", asked, status))
	case status/100 != 2:
		r.say(check, Failed, fmt.Sprintf("%s: HTTP %d, not 2xx", asked, status))
	default:
		r.say(check, Passed, fmt.Sprintf("%s: HTTP %d", asked, status))
	}
}

func (r *run) wantsRefusal(check, path string, m message) {
	status, _, err := r.send(http.MethodPost, path, m.body, m.headers)
	switch {
	case err != nil:
		r.say(check, Failed, "POST "+path+": "+err.Error())
	case status/100 == 2:
		r.say(check, Failed, fmt.Sprintf("was accepted with HTTP %d, and Prosper202 did not send it", status))
	// A 404 or a 429 refuses the address or the sender, not the signature.
	case status != 400 && status != 401 && status != 403:
		r.say(check, Failed, fmt.Sprintf("HTTP %d; answer 401 to a signature that does not verify", status))
	default:
		r.say(check, Passed, fmt.Sprintf("refused with HTTP %d", status))
	}
}
