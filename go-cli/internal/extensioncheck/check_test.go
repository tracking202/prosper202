package extensioncheck

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"slices"
	"strconv"
	"strings"
	"testing"
	"time"
)

const (
	testInstall = "https://track.example.org"
	testNow     = 1798020000
)

var testKey = []byte("0123456789abcdef0123456789abcdef")

// service is an extension's service that does everything right, but for one fault.
type service struct {
	fault string
	seen  map[string]bool
	got   []map[string]any
	paths []string
}

func (s *service) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	s.paths = append(s.paths, r.Method+" "+r.URL.Path)
	switch r.URL.Path {
	case "/health":
		if s.fault == "health" {
			w.WriteHeader(http.StatusServiceUnavailable)
		}
	case "/ui":
		s.page(w)
	case "/events", "/migrate", "/uninstall":
		s.message(w, r)
	default:
		w.WriteHeader(http.StatusNotFound)
	}
}

func (s *service) page(w http.ResponseWriter) {
	kind, policy := "text/html; charset=utf-8", "default-src 'none'; frame-ancestors "+testInstall
	switch s.fault {
	case "page is json":
		kind = "application/json"
	case "page is missing":
		w.WriteHeader(http.StatusNotFound)
		return
	case "page has no policy":
		policy = "default-src 'none'"
	case "page is for anybody":
		policy = "frame-ancestors https:"
	case "page is for another install":
		policy = "frame-ancestors https://other.example.org"
	case "page is for nobody":
		policy = "frame-ancestors"
	case "one policy of two forbids":
		w.Header().Add("Content-Security-Policy", "frame-ancestors 'none'")
	case "x-frame-options":
		w.Header().Set("X-Frame-Options", "SAMEORIGIN")
	}
	w.Header().Add("Content-Security-Policy", policy)
	w.Header().Set("Content-Type", kind)
	_, _ = w.Write([]byte("<!DOCTYPE html>"))
}

func (s *service) message(w http.ResponseWriter, r *http.Request) {
	body, _ := io.ReadAll(r.Body)
	id, sent := r.Header.Get("webhook-id"), r.Header.Get("webhook-timestamp")
	mac := hmac.New(sha256.New, testKey)
	mac.Write([]byte(id + "." + sent + "."))
	if s.fault != "signs the id and time alone" {
		mac.Write(body)
	} else if len(body) == 0 {
		w.WriteHeader(http.StatusBadRequest)
		return
	}
	want := "v1," + base64.StdEncoding.EncodeToString(mac.Sum(nil))
	given := r.Header.Get("webhook-signature")
	at, _ := strconv.ParseInt(sent, 10, 64)
	signed := given == want
	switch s.fault {
	case "signs the id and time alone":
		// The checks sign the body too, so this service cannot tell a good one: take any that is present and recent.
		signed = given != ""
	case "takes the unsigned":
		signed = signed || given == ""
	case "takes any signature":
		signed = given != ""
	case "hooks are open":
		signed = signed || r.URL.Path != "/events"
	}
	if !signed || (at < testNow-300 && s.fault != "takes the old") {
		if s.fault == "refuses with a 500" {
			w.WriteHeader(http.StatusInternalServerError)
			return
		}
		w.WriteHeader(http.StatusUnauthorized)
		return
	}
	var m map[string]any
	if err := json.Unmarshal(body, &m); err != nil {
		w.WriteHeader(http.StatusBadRequest)
		return
	}
	s.got = append(s.got, m)
	data, _ := m["data"].(map[string]any)
	payload, _ := data["payload"].(map[string]any)
	_, extra := data["added_in_a_later_version"]
	repeated := s.seen[id]
	s.seen[id] = true
	uninstalled := s.seen["uninstalled"]
	s.seen["uninstalled"] = uninstalled || m["event"] == "extension.uninstall"
	switch {
	case s.fault == "wants no more fields" && extra,
		s.fault == "knows not a refused visitor" && payload["consent_withheld"] == true,
		s.fault == "a repeat is an error" && repeated,
		s.fault == "a second uninstall is an error" && uninstalled && m["event"] == "extension.uninstall",
		s.fault == "one event is unknown to it" && m["event"] == "customer.updated":
		w.WriteHeader(http.StatusUnprocessableEntity)
	case s.fault == "redirects":
		http.Redirect(w, r, "/elsewhere", http.StatusFound)
	default:
		w.WriteHeader(http.StatusNoContent)
	}
}

func manifest(t *testing.T) Manifest {
	t.Helper()
	var m Manifest
	if err := json.Unmarshal([]byte(`{"id":"com.example.counter","version":"1.2.0","events":["conversion.recorded","customer.updated.v1"],
		"runtime":{"base_url":"https://counter.example.org","events_path":"/events","health_path":"/health","migrate_path":"/migrate","uninstall_path":"/uninstall"},
		"ui":[{"slot":"campaign.sidebar","path":"/ui"},{"slot":"dashboard.widgets","path":"/ui"}],"data":{"on_uninstall":"keep"}}`), &m); err != nil {
		t.Fatal(err)
	}
	return m
}

func check(t *testing.T, fault string, change func(*Options)) ([]Check, *service) {
	t.Helper()
	s := &service{fault: fault, seen: map[string]bool{}}
	server := httptest.NewServer(s)
	defer server.Close()
	o := Options{
		Manifest: manifest(t), Service: server.URL, Key: testKey, Install: testInstall, Hooks: true,
		Client: &http.Client{CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }},
		Now:    func() time.Time { return time.Unix(testNow, 0) },
		Lookup: func(context.Context, string) ([]netip.Addr, error) {
			return nil, errors.New("no name is looked up here")
		},
	}
	if change != nil {
		change(&o)
	}
	checks, err := Run(context.Background(), o)
	if err != nil {
		t.Fatal(err)
	}
	return checks, s
}

func named(checks []Check, result string) []string {
	out := []string{}
	for _, c := range checks {
		if c.Result == result {
			out = append(out, c.Check)
		}
	}
	return out
}

func TestAServiceThatDoesEverythingPassesEveryCheckItCanBeAsked(t *testing.T) {
	checks, s := check(t, "", nil)
	if got := named(checks, Failed); len(got) != 0 {
		t.Errorf("failed: %v", checks)
	}
	if got := named(checks, Skipped); !slices.Equal(got, []string{"address"}) {
		t.Errorf("skipped %v; only the manifest's own address was not asked", got)
	}
	if Verdict(checks) != Incomplete {
		t.Errorf("a service tested somewhere else than its address is %s", Verdict(checks))
	}
	if n := len(checks); n != 25 {
		t.Errorf("%d checks: %+v", n, checks)
	}
	hooks := map[string]map[string]any{}
	for _, m := range s.got {
		data := m["data"].(map[string]any)
		name := m["event"].(string)
		if m["type"] != name+".v1" || m["occurred_at"] != float64(testNow) || m["timestamp"] != "2026-12-23T10:00:00Z" || !strings.HasPrefix(m["id"].(string), "msg_") {
			t.Errorf("envelope = %v", m)
		}
		hooks[name] = data
	}
	if up := hooks["extension.migrate"]; up["extension"] != "com.example.counter" || up["to_version"] != "1.2.0" {
		t.Errorf("migrate = %v", up)
	}
	if un := hooks["extension.uninstall"]; un["extension"] != "com.example.counter" || un["version"] != "1.2.0" || un["on_uninstall"] != "keep" {
		t.Errorf("uninstall = %v", un)
	}
}

func TestEachFaultFailsItsOwnCheckAndNoOther(t *testing.T) {
	for fault, want := range map[string][]string{
		"health":                         {"health"},
		"takes the unsigned":             {"events: not signed", "migrate: not signed", "uninstall: not signed"},
		"takes the old":                  {"events: signed an hour ago", "migrate: signed an hour ago", "uninstall: signed an hour ago"},
		"wants no more fields":           {"a field it does not know"},
		"knows not a refused visitor":    {"a sale whose visitor refused tracking"},
		"a repeat is an error":           {"the same event again"},
		"a second uninstall is an error": {"uninstall again"},
		"one event is unknown to it":     {"event customer.updated"},
		"hooks are open": {"migrate: not signed", "migrate: signed with another secret", "migrate: changed after it was signed",
			"uninstall: not signed", "uninstall: signed with another secret", "uninstall: changed after it was signed"},
		"page is json":                {"page /ui"},
		"page is missing":             {"page /ui"},
		"page has no policy":          {"page /ui: who may frame it"},
		"page is for anybody":         {"page /ui: who may frame it"},
		"page is for another install": {"page /ui: who may frame it"},
		"page is for nobody":          {"page /ui: who may frame it"},
		"one policy of two forbids":   {"page /ui: who may frame it"},
		"x-frame-options":             {"page /ui: who may frame it"},
	} {
		t.Run(fault, func(t *testing.T) {
			checks, _ := check(t, fault, nil)
			if got := named(checks, Failed); !slices.Equal(got, want) {
				t.Errorf("failed %v, want %v", got, want)
			}
			if Verdict(checks) != Failed {
				t.Errorf("verdict %s", Verdict(checks))
			}
		})
	}
}

func TestAServiceThatDoesNotCheckTheBodyIsFound(t *testing.T) {
	for _, fault := range []string{"signs the id and time alone", "takes any signature"} {
		checks, _ := check(t, fault, nil)
		for _, want := range []string{"events: signed with another secret", "events: changed after it was signed"} {
			if !slices.Contains(named(checks, Failed), want) {
				t.Errorf("%s: %q did not fail", fault, want)
			}
		}
	}
}

// An error page is not a refusal: the service may have acted before it broke.
func TestARefusalIsA400A401OrA403(t *testing.T) {
	checks, _ := check(t, "refuses with a 500", nil)
	if got := named(checks, Failed); len(got) != 12 {
		t.Errorf("failed %v", got)
	}
}

func TestARedirectIsNotFollowed(t *testing.T) {
	checks, s := check(t, "redirects", nil)
	if !slices.Contains(named(checks, Failed), "event conversion.recorded") || slices.Contains(s.paths, "GET /elsewhere") {
		t.Errorf("failed %v after %v", named(checks, Failed), s.paths)
	}
	if i := slices.IndexFunc(checks, func(c Check) bool { return c.Check == "event conversion.recorded" }); !strings.Contains(checks[i].Detail, "follows no redirect") {
		t.Errorf("it does not say why: %s", checks[i].Detail)
	}
}

func TestWhatCouldNotBeAskedIsSaidAndIsNotAPass(t *testing.T) {
	checks, s := check(t, "", func(o *Options) { o.Key, o.Install, o.Hooks = nil, "", false })
	if got := named(checks, Failed); len(got) != 0 {
		t.Errorf("failed %v", got)
	}
	for _, want := range []string{"event conversion.recorded", "the same event again", "events: signed an hour ago", "migrate", "uninstall", "page /ui: who may frame it"} {
		if !slices.Contains(named(checks, Skipped), want) {
			t.Errorf("%q was not said to be skipped", want)
		}
	}
	if Verdict(checks) != Incomplete || Verdict(nil) != Incomplete {
		t.Error("a report with unasked checks passed")
	}
	if slices.Contains(s.paths, "POST /migrate") || slices.Contains(s.paths, "POST /uninstall") {
		t.Errorf("the hooks were sent without --with-hooks: %v", s.paths)
	}
}

func TestAnEventTheAPIDoesNotHaveFails(t *testing.T) {
	checks, _ := check(t, "", func(o *Options) { o.Manifest.Events = []string{"click.recorded", "conversion.recorded.v2"} })
	if got := named(checks, Failed); !slices.Equal(got, []string{"event click.recorded", "event conversion.recorded.v2"}) {
		t.Errorf("failed %v", got)
	}
}

func TestTheAddressMustBePublicAndOnAPortProsper202SendsTo(t *testing.T) {
	for _, c := range []struct{ base, addrs, want string }{
		{"https://counter.example.org", "93.184.216.34 2606:2800:220:1::1", Passed},
		{"https://counter.example.org:8443", "93.184.216.34", Passed},
		{"https://counter.example.org:9000", "93.184.216.34", Failed},
		{"https://counter.example.org", "", Failed},
		{"https://counter.example.org", "93.184.216.34 10.0.0.4", Failed},
		{"https://counter.example.org", "::ffff:127.0.0.1", Failed},
		{"https://counter.example.org", "64:ff9b::a00:4", Failed},
		{"https://counter.example.org", "64:ff9b::5db8:d822", Passed},
		{"https://counter.example.org", "fd00:ec2::254", Failed},
		{"https://counter.example.org", "2002:a00:4::1", Failed},
		{"https://counter.example.org", "169.254.169.254", Failed},
		{"https://counter.example.org", "168.63.129.16", Failed},
		{"https://counter.example.org", "100::1", Failed},
	} {
		checks, _ := check(t, "", func(o *Options) {
			o.Service, o.Manifest.Runtime.BaseURL = "", c.base
			o.Client = &http.Client{Transport: noNetwork{}}
			o.Lookup = func(_ context.Context, host string) ([]netip.Addr, error) {
				if host != "counter.example.org" {
					t.Errorf("looked up %q", host)
				}
				var out []netip.Addr
				for _, a := range strings.Fields(c.addrs) {
					out = append(out, netip.MustParseAddr(a))
				}
				return out, nil
			}
		})
		if checks[0].Check != "address" || checks[0].Result != c.want {
			t.Errorf("%s at %q: %+v, want %s", c.base, c.addrs, checks[0], c.want)
		}
	}
}

type noNetwork struct{}

func (noNetwork) RoundTrip(*http.Request) (*http.Response, error) {
	return nil, errors.New("no network here")
}

func TestASourceAllowsAnInstallAsABrowserReadsIt(t *testing.T) {
	for _, c := range []struct {
		source, install string
		want            bool
	}{
		{"https://track.example.org", testInstall, true},
		{"https://TRACK.example.org/", testInstall, true},
		{"track.example.org", testInstall, true},
		{"https://track.example.org:443", testInstall, true},
		{"https://track.example.org:*", testInstall, true},
		{"https://*.example.org", testInstall, true},
		{"https://*.example.org", "https://example.org", false},
		{"https://*.example.org", "https://track.badexample.org", false},
		{"https://track.example.org:8443", testInstall, false},
		{"https://track.example.org", "https://track.example.org:8443", false},
		{"http://track.example.org", testInstall, false},
		{"'self'", testInstall, false},
		{"'none'", testInstall, false},
		{"https://track.example.org.evil.example", testInstall, false},
	} {
		if got := allows(c.source, c.install); got != c.want {
			t.Errorf("allows(%q, %q) = %t", c.source, c.install, got)
		}
	}
}

func TestAnOriginAndASecretAreReadStrictly(t *testing.T) {
	for text, want := range map[string]string{
		"https://A.example.org": "https://a.example.org", "https://a.example.org/": "https://a.example.org",
		"http://127.0.0.1:8808": "http://127.0.0.1:8808", "http://localhost:8808": "http://localhost:8808", "http://[::1]:8808": "http://[::1]:8808",
		"http://a.example.org": "", "https://a.example.org/x": "", "https://u@a.example.org": "", "https://a.example.org?x": "", "a.example.org": "", "": "",
	} {
		if got, err := Origin(text, true); got != want || (err == nil) != (want != "") {
			t.Errorf("Origin(%q) = %q, %v", text, got, err)
		}
	}
	if _, err := Origin("http://127.0.0.1:8808", false); err == nil {
		t.Error("a manifest's base_url may be plain http")
	}
	if key, err := SigningKey("whsec_" + base64.StdEncoding.EncodeToString(testKey)); err != nil || string(key) != string(testKey) {
		t.Errorf("SigningKey = %q, %v", key, err)
	}
	for _, bad := range []string{"", "whsec_", "whsec_!!!", "whsec_c2hvcnQ=", base64.StdEncoding.EncodeToString(testKey)} {
		if _, err := SigningKey(bad); err == nil {
			t.Errorf("%q is taken as a signing secret", bad)
		}
	}
}

// Joined to the origin as text, "@other.example/" would name another host.
func TestAPathThatIsNoneIsRefusedBeforeAnythingIsSent(t *testing.T) {
	for _, change := range []func(*Manifest){
		func(m *Manifest) { m.Runtime.EventsPath = "@other.example/" },
		func(m *Manifest) { m.Runtime.HealthPath = ".other.example/health" },
		func(m *Manifest) { m.UI[0].Path = "ui" },
		func(m *Manifest) { m.UI[0].Path = "" },
		func(m *Manifest) { m.Runtime.BaseURL = "http://counter.example.org" },
	} {
		m := manifest(t)
		change(&m)
		sent := 0
		_, err := Run(context.Background(), Options{
			Manifest: m, Key: testKey, Now: time.Now,
			Client: &http.Client{Transport: counting{&sent}},
			Lookup: func(context.Context, string) ([]netip.Addr, error) { return nil, nil },
		})
		if err == nil || sent != 0 {
			t.Errorf("%+v: %v after %d requests", m, err, sent)
		}
	}
}

type counting struct{ sent *int }

func (c counting) RoundTrip(*http.Request) (*http.Response, error) {
	*c.sent++
	return nil, errors.New("counted")
}

// Said without --install-url too, which is when nothing else would.
func TestAPolicyThatNamesNoHostIsFoundWithoutAnInstall(t *testing.T) {
	for source, open := range map[string]bool{
		"*": true, "https:": true, "HTTP:": true, "https://*": true, "https://*:*": true, "*:443": true,
		"https://*.example.org": false, "https://track.example.org": false, "'none'": false, "'self'": false,
	} {
		if got := anybody.MatchString(source); got != open {
			t.Errorf("%s: %t", source, got)
		}
	}
	checks, _ := check(t, "page is for anybody", func(o *Options) { o.Install = "" })
	if got := named(checks, Failed); !slices.Equal(got, []string{"page /ui: who may frame it"}) {
		t.Errorf("failed %v", got)
	}
}
