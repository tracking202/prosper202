package api

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestCheckAPIPathKeepsTheRequestWhereTheCommandPutIt(t *testing.T) {
	for _, ok := range []string{"campaigns", "campaigns/7", "/campaigns/7", "staged-changes/chg_1a2b/apply", "ltv/subscriptions/sub%2F1/events", "apps/12/installs/abc-def"} {
		if err := checkAPIPath(ok); err != nil {
			t.Errorf("%q refused: %v", ok, err)
		}
	}
	for _, bad := range []string{"", "/", "staged-changes/chg_1/apply?/discard", "campaigns/7#x", "campaigns/../users", "campaigns/./7", "campaigns//7", "campaigns/7/", "campaigns/a b", "campaigns/7\\x", "campaigns/7\n", "campaigns/\x7f",
		"campaigns/%2e%2e/users", "campaigns/%2E%2E/users", "campaigns/.%2e/users", "campaigns/%2e./users",
		"campaigns/%2e/7", "campaigns/%2E", "campaigns/%zz", "campaigns/7%"} {
		err := checkAPIPath(bad)
		if err == nil {
			t.Errorf("%q was not refused", bad)
			continue
		}
		if ErrorCategory(err) != "validation" {
			t.Errorf("%q: category %q, want validation", bad, ErrorCategory(err))
		}
	}
}

func TestReadOnlyModeSendsNothingThatChangesData(t *testing.T) {
	var got []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		got = append(got, r.Method+" "+r.URL.Path)
		_, _ = w.Write([]byte(`{"data":{}}`))
	}))
	defer srv.Close()
	c := newTestClient(srv.URL)
	SetReadOnlyMode(true)
	defer SetReadOnlyMode(false)
	for _, method := range []string{"POST", "PUT", "PATCH", "DELETE"} {
		_, err := c.doLimited(method, "campaigns/7", nil, map[string]string{"a": "b"}, nil, maxResponseSize, false)
		if err == nil || ErrorCategory(err) != "validation" {
			t.Errorf("%s under read-only: err %v, want a validation refusal", method, err)
		}
	}
	// Even a check without will_run records a decision.
	if _, err := c.Post("agent-guard/check", map[string]string{"tool": "ad_campaign_activate"}); err == nil || ErrorCategory(err) != "validation" {
		t.Errorf("agent-guard check under read-only: err %v, want a validation refusal", err)
	}
	if len(got) != 0 {
		t.Fatalf("read-only mode sent %q", got)
	}
	// Reads, and the reads that arrive as POST, still go.
	if _, err := c.doLimited("GET", "campaigns/7", nil, nil, nil, maxResponseSize, false); err != nil {
		t.Errorf("GET under read-only: %v", err)
	}
	for _, path := range []string{"goals/validate", "destinations/payload-check", "destinations/hash-match"} {
		if _, err := c.doLimited("POST", path, nil, map[string]string{}, nil, maxResponseSize, false); err != nil {
			t.Errorf("POST %s under read-only: %v", path, err)
		}
	}
	if want := []string{"GET /campaigns/7", "POST /goals/validate", "POST /destinations/payload-check", "POST /destinations/hash-match"}; strings.Join(got, ",") != strings.Join(want, ",") {
		t.Errorf("sent %q, want %q", got, want)
	}
}
