package api

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"testing"
)

// newTestClient creates a Client that points to the given test server URL.
func newTestClient(baseURL string) *Client {
	return &Client{
		baseURL: baseURL,
		apiKey:  "test-api-key-1234",
		http:    http.DefaultClient,
	}
}

func TestGetSendsCorrectRequest(t *testing.T) {
	var (
		gotMethod string
		gotPath   string
		gotAuth   string
		gotParams map[string]string
	)

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotMethod = r.Method
		gotPath = r.URL.Path
		gotAuth = r.Header.Get("Authorization")
		gotParams = map[string]string{}
		for k, v := range r.URL.Query() {
			gotParams[k] = v[0]
		}
		w.WriteHeader(200)
		w.Write([]byte(`{"status":"ok"}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	params := map[string]string{"page": "2", "limit": "10"}
	data, err := c.Get("/campaigns", params)
	if err != nil {
		t.Fatalf("Get() error: %v", err)
	}

	if gotMethod != "GET" {
		t.Errorf("method = %q, want GET", gotMethod)
	}
	if !strings.HasSuffix(gotPath, "/campaigns") {
		t.Errorf("path = %q, want suffix /campaigns", gotPath)
	}
	if gotAuth != "Bearer test-api-key-1234" {
		t.Errorf("Authorization = %q, want %q", gotAuth, "Bearer test-api-key-1234")
	}
	if gotParams["page"] != "2" {
		t.Errorf("param page = %q, want %q", gotParams["page"], "2")
	}
	if gotParams["limit"] != "10" {
		t.Errorf("param limit = %q, want %q", gotParams["limit"], "10")
	}
	if string(data) != `{"status":"ok"}` {
		t.Errorf("response body = %q, want %q", string(data), `{"status":"ok"}`)
	}
}

func TestGetWithNilParams(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.RawQuery != "" {
			t.Errorf("expected no query params, got %q", r.URL.RawQuery)
		}
		w.WriteHeader(200)
		w.Write([]byte(`{}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	_, err := c.Get("/test", nil)
	if err != nil {
		t.Fatalf("Get() error: %v", err)
	}
}

func TestPostSendsJSONBody(t *testing.T) {
	var (
		gotMethod      string
		gotContentType string
		gotBody        map[string]interface{}
	)

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotMethod = r.Method
		gotContentType = r.Header.Get("Content-Type")
		body, _ := io.ReadAll(r.Body)
		json.Unmarshal(body, &gotBody)
		w.WriteHeader(201)
		w.Write([]byte(`{"id":1}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	payload := map[string]string{"name": "test-campaign", "url": "https://example.com"}
	data, err := c.Post("/campaigns", payload)
	if err != nil {
		t.Fatalf("Post() error: %v", err)
	}

	if gotMethod != "POST" {
		t.Errorf("method = %q, want POST", gotMethod)
	}
	if gotContentType != "application/json" {
		t.Errorf("Content-Type = %q, want application/json", gotContentType)
	}
	if gotBody["name"] != "test-campaign" {
		t.Errorf("body.name = %v, want %q", gotBody["name"], "test-campaign")
	}
	if gotBody["url"] != "https://example.com" {
		t.Errorf("body.url = %v, want %q", gotBody["url"], "https://example.com")
	}
	if string(data) != `{"id":1}` {
		t.Errorf("response = %q, want %q", string(data), `{"id":1}`)
	}
}

func TestPutSendsJSONBody(t *testing.T) {
	var (
		gotMethod string
		gotBody   map[string]interface{}
		gotPath   string
	)

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotMethod = r.Method
		gotPath = r.URL.Path
		body, _ := io.ReadAll(r.Body)
		json.Unmarshal(body, &gotBody)
		w.WriteHeader(200)
		w.Write([]byte(`{"id":5,"name":"updated"}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	payload := map[string]string{"name": "updated"}
	data, err := c.Put("/campaigns/5", payload)
	if err != nil {
		t.Fatalf("Put() error: %v", err)
	}

	if gotMethod != "PUT" {
		t.Errorf("method = %q, want PUT", gotMethod)
	}
	if !strings.HasSuffix(gotPath, "/campaigns/5") {
		t.Errorf("path = %q, want suffix /campaigns/5", gotPath)
	}
	if gotBody["name"] != "updated" {
		t.Errorf("body.name = %v, want %q", gotBody["name"], "updated")
	}
	if data == nil {
		t.Error("response should not be nil")
	}
}

// PATCH is a write like PUT: it carries the JSON body, and --staged stamps it
// (after confirming the server stages writes) rather than letting it run.
func TestPatchSendsJSONBodyAndIsStampedLikeAnyWrite(t *testing.T) {
	var gotMethod, gotPath, gotQuery string
	var gotBody map[string]interface{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if strings.HasSuffix(r.URL.Path, "/capabilities") {
			w.Write([]byte(`{"data":{"features":{"staged_writes":true}}}`))
			return
		}
		gotMethod, gotPath, gotQuery = r.Method, r.URL.Path, r.URL.RawQuery
		body, _ := io.ReadAll(r.Body)
		gotBody = nil
		json.Unmarshal(body, &gotBody)
		w.Write([]byte(`{"data":{"customer_id":42}}`))
	}))
	defer srv.Close()
	defer SetStagedMode(false)

	c := newTestClient(srv.URL)
	if _, err := c.Patch("ltv/customers/42", map[string]string{"phone": ""}); err != nil {
		t.Fatalf("Patch() error: %v", err)
	}
	if gotMethod != "PATCH" || !strings.HasSuffix(gotPath, "/ltv/customers/42") || gotQuery != "" {
		t.Errorf("request = %s %s?%s", gotMethod, gotPath, gotQuery)
	}
	if v, ok := gotBody["phone"]; !ok || v != "" {
		t.Errorf("body = %v, want the empty phone sent as a clear", gotBody)
	}

	SetStagedMode(true)
	if _, err := c.Patch("ltv/customers/42", map[string]string{"phone": "1"}); err != nil {
		t.Fatalf("staged Patch() error: %v", err)
	}
	if gotMethod != "PATCH" || gotQuery != "staged=1" {
		t.Errorf("staged request = %s ?%s, want staged=1", gotMethod, gotQuery)
	}
}

func TestDeleteSendsDeleteMethod(t *testing.T) {
	var gotMethod, gotPath string

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotMethod = r.Method
		gotPath = r.URL.Path
		w.WriteHeader(204)
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	err := c.Delete("/campaigns/3")
	if err != nil {
		t.Fatalf("Delete() error: %v", err)
	}

	if gotMethod != "DELETE" {
		t.Errorf("method = %q, want DELETE", gotMethod)
	}
	if !strings.HasSuffix(gotPath, "/campaigns/3") {
		t.Errorf("path = %q, want suffix /campaigns/3", gotPath)
	}
}

func TestSuccessfulResponseReturnsBody(t *testing.T) {
	want := `{"data":[{"id":1},{"id":2}]}`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(200)
		w.Write([]byte(want))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	data, err := c.Get("/items", nil)
	if err != nil {
		t.Fatalf("Get() error: %v", err)
	}
	if string(data) != want {
		t.Errorf("body = %q, want %q", string(data), want)
	}
}

func TestRequestHeaders(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		// Verify all expected headers
		if got := r.Header.Get("Accept"); got != "application/json" {
			t.Errorf("Accept = %q, want application/json", got)
		}
		if got := r.Header.Get("User-Agent"); got != "p202-cli/2.0 (Go)" {
			t.Errorf("User-Agent = %q, want p202-cli/2.0 (Go)", got)
		}
		if got := r.Header.Get("Content-Type"); got != "application/json" {
			t.Errorf("Content-Type = %q, want application/json", got)
		}
		w.WriteHeader(200)
		w.Write([]byte(`{}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	_, err := c.Get("/test", nil)
	if err != nil {
		t.Fatalf("Get() error: %v", err)
	}
}

func TestError400ParsesMessage(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(400)
		w.Write([]byte(`{"message":"Invalid request parameters"}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	_, err := c.Get("/bad", nil)
	if err == nil {
		t.Fatal("expected error for 400 response")
	}

	var apiErr *APIError
	if ok := errors.As(err, &apiErr); !ok {
		t.Fatalf("error type = %T, want *APIError", err)
	}
	if apiErr.Status != 400 {
		t.Errorf("Status = %d, want 400", apiErr.Status)
	}
	if apiErr.Message != "Invalid request parameters" {
		t.Errorf("Message = %q, want %q", apiErr.Message, "Invalid request parameters")
	}
}

func TestError422ParsesFieldErrors(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(422)
		w.Write([]byte(`{
			"message": "Validation failed",
			"field_errors": {
				"name": "is required",
				"url": "must be a valid URL"
			}
		}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	_, err := c.Post("/campaigns", map[string]string{})
	if err == nil {
		t.Fatal("expected error for 422 response")
	}

	var apiErr *APIError
	if ok := errors.As(err, &apiErr); !ok {
		t.Fatalf("error type = %T, want *APIError", err)
	}
	if apiErr.Status != 422 {
		t.Errorf("Status = %d, want 422", apiErr.Status)
	}
	if apiErr.Message != "Validation failed" {
		t.Errorf("Message = %q, want %q", apiErr.Message, "Validation failed")
	}
	if len(apiErr.FieldErrors) != 2 {
		t.Fatalf("FieldErrors has %d entries, want 2", len(apiErr.FieldErrors))
	}
	if apiErr.FieldErrors["name"] != "is required" {
		t.Errorf("FieldErrors[name] = %q, want %q", apiErr.FieldErrors["name"], "is required")
	}
	if apiErr.FieldErrors["url"] != "must be a valid URL" {
		t.Errorf("FieldErrors[url] = %q, want %q", apiErr.FieldErrors["url"], "must be a valid URL")
	}
}

func TestError500ReturnsGenericError(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(500)
		w.Write([]byte(`Internal Server Error`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	_, err := c.Get("/broken", nil)
	if err == nil {
		t.Fatal("expected error for 500 response")
	}

	var apiErr *APIError
	if ok := errors.As(err, &apiErr); !ok {
		t.Fatalf("error type = %T, want *APIError", err)
	}
	if apiErr.Status != 500 {
		t.Errorf("Status = %d, want 500", apiErr.Status)
	}
	// When the body is not valid JSON, message falls back to "HTTP 500"
	if apiErr.Message != "HTTP 500" {
		t.Errorf("Message = %q, want %q", apiErr.Message, "HTTP 500")
	}
}

func TestError500WithJSONBody(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(500)
		w.Write([]byte(`{"message":"Database connection lost"}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	_, err := c.Get("/broken", nil)
	if err == nil {
		t.Fatal("expected error for 500 response")
	}

	var apiErr *APIError
	if ok := errors.As(err, &apiErr); !ok {
		t.Fatalf("error type = %T, want *APIError", err)
	}
	if apiErr.Message != "Database connection lost" {
		t.Errorf("Message = %q, want %q", apiErr.Message, "Database connection lost")
	}
}

func TestAPIErrorErrorFormat(t *testing.T) {
	tests := []struct {
		name   string
		err    APIError
		expect string
	}{
		{
			name:   "400 with message",
			err:    APIError{Status: 400, Message: "Bad Request"},
			expect: "API error (400): Bad Request",
		},
		{
			name:   "404 with message",
			err:    APIError{Status: 404, Message: "Not found"},
			expect: "API error (404): Not found",
		},
		{
			name:   "500 generic",
			err:    APIError{Status: 500, Message: "HTTP 500"},
			expect: "API error (500): HTTP 500",
		},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			got := tt.err.Error()
			if got != tt.expect {
				t.Errorf("Error() = %q, want %q", got, tt.expect)
			}
		})
	}
}

func TestPostWithNilBody(t *testing.T) {
	var gotBody []byte

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotBody, _ = io.ReadAll(r.Body)
		w.WriteHeader(201)
		w.Write([]byte(`{"created":true}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	_, err := c.Post("/items", nil)
	if err != nil {
		t.Fatalf("Post() error: %v", err)
	}
	if len(gotBody) != 0 {
		t.Errorf("body should be empty for nil input, got %q", string(gotBody))
	}
}

func TestURLPathConcatenation(t *testing.T) {
	// Verify that leading slashes don't cause double-slashing
	var gotPath string

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotPath = r.URL.Path
		w.WriteHeader(200)
		w.Write([]byte(`{}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL + "/api/v3")

	// Path with leading slash
	_, err := c.Get("/campaigns", nil)
	if err != nil {
		t.Fatalf("Get() error: %v", err)
	}
	if gotPath != "/api/v3/campaigns" {
		t.Errorf("path = %q, want /api/v3/campaigns", gotPath)
	}

	// Path without leading slash
	_, err = c.Get("campaigns", nil)
	if err != nil {
		t.Fatalf("Get() error: %v", err)
	}
	if gotPath != "/api/v3/campaigns" {
		t.Errorf("path = %q, want /api/v3/campaigns", gotPath)
	}
}

func TestAPIErrorCategoryByStatus(t *testing.T) {
	tests := []struct {
		status  int
		wantCat string
	}{
		{status: 400, wantCat: "validation"},
		{status: 401, wantCat: "auth"},
		{status: 403, wantCat: "auth"},
		{status: 500, wantCat: "server"},
	}

	for _, tt := range tests {
		t.Run(strings.TrimSpace(http.StatusText(tt.status)), func(t *testing.T) {
			err := parseAPIError(tt.status, []byte(`{"message":"boom"}`))
			if got := err.CategoryName(); got != tt.wantCat {
				t.Fatalf("CategoryName() = %q, want %q", got, tt.wantCat)
			}
			if got := ErrorCategory(err); got != tt.wantCat {
				t.Fatalf("ErrorCategory() = %q, want %q", got, tt.wantCat)
			}
		})
	}
}

func TestRequestErrorCarriesCategory(t *testing.T) {
	reqErr := &RequestError{
		Kind: "network",
		Op:   "send_request",
		Err:  io.EOF,
	}
	if got := ErrorCategory(reqErr); got != "network" {
		t.Fatalf("ErrorCategory() = %q, want network", got)
	}
	if !strings.Contains(reqErr.Error(), "network error") {
		t.Fatalf("unexpected error format: %q", reqErr.Error())
	}
}

func TestHintFor(t *testing.T) {
	if h := HintFor(&APIError{Status: 404}); h == "" {
		t.Error("404 should produce a hint")
	}
	if h := HintFor(&APIError{Status: 401}); h == "" {
		t.Error("401 should produce a hint")
	}
	if h := HintFor(&APIError{Status: 200}); h != "" {
		t.Error("200 should produce no hint")
	}
	// A deactivated user's key is the right key: the generic "verify your
	// key" would send an agent to replace a key that is not the problem.
	deactivated := HintFor(&APIError{Status: 401, Message: "The account this API key belongs to is deactivated; an Admin can turn it back on in Account › Users."})
	if !strings.Contains(deactivated, "switched off") || !strings.Contains(deactivated, "`p202 user update <user_id> --user-active 1`") || strings.Contains(deactivated, "set-key") {
		t.Errorf("a deactivated account's 401 hint = %q", deactivated)
	}
	// Between deploy and upgrade the server says so in a 503 (SchemaVersion::
	// pendingUpgrade()); `system health` answers healthy then, so the generic
	// 5xx hint is a dead end.
	pending := HintFor(&APIError{Status: 503, Message: "the database needs an upgrade: its schema is version 1.9.78 and this code is version 1.9.79. Open 202-config/upgrade.php on the site (signed in) to upgrade it."})
	if !strings.Contains(pending, "202-config/upgrade.php") || strings.Contains(pending, "system health") {
		t.Errorf("a pending upgrade's 503 hint = %q", pending)
	}
	// The code decides, whatever the message's wording.
	if h := HintFor(parseAPIError(503, []byte(`{"error":true,"message":"Upgrade first","status":503,"code":"upgrade_pending"}`))); !strings.Contains(h, "202-config/upgrade.php") {
		t.Errorf("a 503 coded upgrade_pending: hint = %q", h)
	}
	if h := HintFor(&APIError{Status: 503, Message: "Service unavailable"}); !strings.Contains(h, "system health") {
		t.Errorf("another 503's hint = %q", h)
	}
	// A write an ad platform may have made: running it again could make it twice.
	unconfirmed := HintFor(parseAPIError(502, []byte(`{"error":true,"status":502,"message":"Google Ads took the changes, but the campaign does not show 1 of the 2 as made.","details":{"upstream":"google_ads","reason":"unconfirmed"}}`)))
	if !strings.Contains(unconfirmed, "may have been made") || !strings.Contains(unconfirmed, "Google Ads") || strings.Contains(unconfirmed, "Wait a minute and run the same command again") {
		t.Errorf("an unconfirmed write's hint = %q", unconfirmed)
	}
	if h := HintFor(parseAPIError(502, []byte(`{"error":true,"status":502,"message":"no answer","details":{"upstream":"google_ads","reason":"unreadable_answer"}}`))); !strings.Contains(h, "run the same command again") {
		t.Errorf("an unusable answer's hint = %q", h)
	}
	if h := HintFor(nil); h != "" {
		t.Error("nil should produce no hint")
	}
}

// AgentGuardGate::BUSY: nothing was sent, whichever command it was.
func TestHintForAWriteTheAgentLimitsPutOff(t *testing.T) {
	busy := parseAPIError(409, []byte(`{"error":true,"message":"… is busy with this account just now, so this was not turned on. Try it again in a minute.","status":409,"code":"conflict","details":{"reason":"agent_limits_busy"}}`))
	if h := HintFor(busy); !AgentLimitsBusy(busy) || !strings.Contains(h, "Nothing was sent.") || !strings.Contains(h, "run the same command again in a minute") {
		t.Errorf("hint = %q", h)
	}
	for _, other := range []string{
		`{"message":"refused","status":409,"details":{"reason":"refused"}}`,
		`{"message":"Already exists","status":409}`,
	} {
		if err := parseAPIError(409, []byte(other)); AgentLimitsBusy(err) || strings.Contains(HintFor(err), "Nothing was sent.") {
			t.Errorf("%s: hint = %q", other, HintFor(err))
		}
	}
}

// The kill switch went on while a proposal was being applied: it stays staged,
// and no record is in its way.
func TestHintForAnApplyTheKillSwitchStopped(t *testing.T) {
	err := parseAPIError(409, []byte(`{"error":true,"message":"The AI agent limits' kill switch went on while this change was being applied, so it was not made. Apply it again if you still want it.","status":409,"code":"conflict","details":{"reason":"kill_switch_on"}}`))
	if h := HintFor(err); !strings.Contains(h, "still staged") || !strings.Contains(h, "p202 agent-guard show") || strings.Contains(h, "already exists") {
		t.Errorf("hint = %q", h)
	}
}

// A field the server does not write, or a read-only one that differs, is
// refused by name (Controller::validatePayload, PayloadKeys): the hint says
// nothing was written and how to drop it, rather than "fix the field".
func TestHintForAFieldTheServerRefuses(t *testing.T) {
	for _, msg := range []string{
		"is not a field of campaigns (accepted: aff_campaign_name)",
		"is set by the server: omit it when creating",
		"is read-only: send it only with the value the record holds (as GET returns it), or omit it",
	} {
		h := HintFor(&APIError{Status: 422, Message: "Validation failed", FieldErrors: map[string]string{"x": msg}})
		if !strings.Contains(h, "Nothing was written") || !strings.Contains(h, "p202 system version") {
			t.Errorf("field error %q: hint = %q", msg, h)
		}
	}
	if h := HintFor(&APIError{Status: 422, Message: "Validation failed", FieldErrors: map[string]string{"x": "must be a whole number"}}); h != "Fix the field(s) listed above and retry." {
		t.Errorf("an ordinary field error kept its own hint, got %q", h)
	}
}

// A key that recorded a different request, and a transaction id that is a
// different sale, are refused for good: "fix the fields and retry" would
// repeat the refusal, so the hint says what a retry must send and what a
// different event needs.
func TestHintForAKeyThatRecordedADifferentRequest(t *testing.T) {
	for _, msg := range []string{
		"Already used for revenue event 7 with a different amount; send a new key for a different event",
		"Already used for event 7 with a different amount; send a new idempotency_key for a different one",
		"Already used for a different request",
	} {
		h := HintFor(&APIError{Status: 422, Message: "Validation failed", FieldErrors: map[string]string{"idempotency_key": msg}})
		if !strings.Contains(h, "Nothing was written") || !strings.Contains(h, "exactly what the first request sent") || !strings.Contains(h, "--idempotency-key") {
			t.Errorf("field error %q: hint = %q", msg, h)
		}
	}
	h := HintFor(&APIError{Status: 422, Message: "Validation failed", FieldErrors: map[string]string{
		"transaction_id": "Already recorded as conversion 9 with a different payout; a different sale needs its own transaction_id",
	}})
	if !strings.Contains(h, "p202 click conversions") || !strings.Contains(h, "--status reversed") || !strings.Contains(h, "--transaction-id") {
		t.Errorf("a different sale: hint = %q", h)
	}
}

// A body (or If-Match) read from an older version of the record is a 409
// that says so; the generic 409 hint ("a matching record already exists,
// update it") is wrong advice for it.
func TestHintForAStaleVersion(t *testing.T) {
	h := HintFor(&APIError{Status: 409, Message: "Version mismatch"})
	if !strings.Contains(h, "changed since it was read") {
		t.Errorf("hint = %q", h)
	}
}

// A clone of a campaign that changed since the copy was previewed: neither
// "a matching record already exists" nor "send it without version" helps.
func TestHintForACloneOfAnOlderCampaign(t *testing.T) {
	h := HintFor(&APIError{Status: 409, Message: "Campaign 7 changed after this clone was previewed; nothing was created",
		Raw: map[string]interface{}{"details": map[string]interface{}{"source_version": "a", "current_version": "b"}}})
	for _, want := range []string{"Nothing was created", "p202 campaign clone <id> --dry-run", "p202 change discard <change_id>"} {
		if !strings.Contains(h, want) {
			t.Errorf("hint lacks %q: %q", want, h)
		}
	}
	if strings.Contains(h, "already exists") {
		t.Errorf("the duplicate's hint: %q", h)
	}
}

// An advanced landing page's delete refused while its text ads and trackers
// name it is a 409 too; "update it instead of creating" is wrong advice.
func TestHintForAPageItsTrackersName(t *testing.T) {
	h := HintFor(&APIError{Status: 409, Message: "Landing page 7 is advanced and 1 tracker (tracker_id 3) name it",
		Raw: map[string]interface{}{"details": map[string]interface{}{"text_ad_ids": []interface{}{}, "tracker_ids": []interface{}{3.0}}}})
	for _, want := range []string{"Nothing was deleted", "p202 text-ad update", "p202 tracker update", "p202 tracker delete", "p202 tracker list --landing-page-id"} {
		if !strings.Contains(h, want) {
			t.Errorf("hint lacks %q: %q", want, h)
		}
	}
	if strings.Contains(h, "already exists") {
		t.Errorf("the duplicate's hint: %q", h)
	}
}

// The public app routes are selected by the app's token; the account's API
// key must not travel with it (it is a credential those routes never read).
func TestAppTokenRequestsCarryNoAPIKey(t *testing.T) {
	var auth []string
	var token []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		auth = append(auth, r.Header.Get("Authorization"))
		token = append(token, r.Header.Get("X-P202-App-Token"))
		w.WriteHeader(200)
		w.Write([]byte(`{"data":{}}`))
	}))
	defer srv.Close()

	c := newTestClient(srv.URL)
	if _, err := c.PostWithHeaders("apps/installs", map[string]string{"a": "b"}, map[string]string{AppTokenHeader: "tok"}); err != nil {
		t.Fatalf("PostWithHeaders: %v", err)
	}
	if _, err := c.GetWithHeaders("apps/schema", nil, map[string]string{AppTokenHeader: "tok"}); err != nil {
		t.Fatalf("GetWithHeaders: %v", err)
	}
	if _, err := c.Post("campaigns", map[string]string{"a": "b"}); err != nil {
		t.Fatalf("Post: %v", err)
	}
	if auth[0] != "" || auth[1] != "" {
		t.Errorf("an app-token request sent Authorization %q / %q; want none", auth[0], auth[1])
	}
	if token[0] != "tok" || token[1] != "tok" {
		t.Errorf("app token = %q / %q, want tok", token[0], token[1])
	}
	if auth[2] != "Bearer test-api-key-1234" {
		t.Errorf("an ordinary request lost its API key: Authorization = %q", auth[2])
	}
}

// A 429 is its own category, and carries the wait: the body's
// retry_after_seconds first, else a Retry-After header in seconds (a proxy
// in front of the install sends no body), else nothing.
func TestA429IsRateLimitedAndCarriesItsWait(t *testing.T) {
	for _, tc := range []struct {
		name, header, body string
		want               int
	}{
		{"body", "60", `{"error":true,"status":429,"message":"slow down","retry_after_seconds":37}`, 37},
		{"header only", "12", ``, 12},
		{"a date is not read as seconds", "Wed, 21 Oct 2026 07:28:00 GMT", ``, 0},
		{"neither", "", `{"error":true,"status":429,"message":"slow down"}`, 0},
		// A fraction is not cut to fewer seconds than asked: the header's whole seconds are read instead.
		{"a fractional body", "38", `{"error":true,"status":429,"message":"slow down","retry_after_seconds":37.5}`, 38},
		{"a negative header", "-5", ``, 0},
		{"a zero header", "0", ``, 0},
	} {
		t.Run(tc.name, func(t *testing.T) {
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				if tc.header != "" {
					w.Header().Set("Retry-After", tc.header)
				}
				w.WriteHeader(http.StatusTooManyRequests)
				w.Write([]byte(tc.body))
			}))
			defer srv.Close()

			_, err := newTestClient(srv.URL).Get("/campaigns", nil)
			var apiErr *APIError
			if !errors.As(err, &apiErr) {
				t.Fatalf("err = %v, want an APIError", err)
			}
			if ErrorCategory(err) != "rate_limited" || apiErr.RetryAfter != tc.want {
				t.Errorf("category %q, RetryAfter %d; want rate_limited, %d", ErrorCategory(err), apiErr.RetryAfter, tc.want)
			}
			hint := HintFor(err)
			wantWait := "Wait a minute"
			if tc.want > 0 {
				wantWait = fmt.Sprintf("Wait %d seconds", tc.want)
			}
			if !strings.Contains(hint, wantWait) || !strings.Contains(hint, "nothing in the request is wrong") {
				t.Errorf("hint %q lacks %q", hint, wantWait)
			}
		})
	}
}

func TestParseAPIErrorReadsTheCode(t *testing.T) {
	ae := parseAPIError(409, []byte(`{"error":true,"message":"Username already exists","status":409,"code":"name_taken"}`))
	if ae.Code != "name_taken" || ae.Message != "Username already exists" {
		t.Errorf("parsed %+v", ae)
	}
	if ae := parseAPIError(502, []byte(`<html>Bad gateway</html>`)); ae.Code != "" {
		t.Errorf("a body that is not JSON has no code, got %q", ae.Code)
	}
	if ae := parseAPIError(409, []byte(`{"code":7}`)); ae.Code != "" {
		t.Errorf("a code that is not a string is not read, got %q", ae.Code)
	}
}

func parseError(address string) error {
	_, err := url.Parse(address)
	return err
}

// An error names the address a request was sent to, and leaves out what that
// address carries for the server alone: query values, a sign-in, an API key.
func TestRequestErrorsLeaveOutWhatTheAddressCarries(t *testing.T) {
	sent := &url.Error{Op: "Get", URL: "https://ops:pass-word@shop.example.com/tracking202/static/gpb.php?amount=1&p202_token=tok-1234#top", Err: errors.New("EOF")}
	for _, tc := range []struct {
		err  error
		want string
	}{
		{RedactURLs(sent), `Get "https://shop.example.com/tracking202/static/gpb.php?…": EOF`},
		{RedactURLs(fmt.Errorf("click request failed: %w", sent)), `click request failed: Get "https://shop.example.com/tracking202/static/gpb.php?…": EOF`},
		{&RequestError{Kind: "network", Op: "send_request", Err: &url.Error{Op: "Delete", URL: "https://shop.example.com/api/v3/users/7/api-keys/key-1234?staged=1", Err: errors.New("EOF")}},
			`network error (send_request): Delete "https://shop.example.com/api/v3/users/7/api-keys/…?…": EOF`},
		{&RequestError{Kind: "network", Op: "send_request", Err: &url.Error{Op: "Post", URL: "https://shop.example.com/api/v3/users/7/api-keys/replace", Err: errors.New("EOF")}},
			`network error (send_request): Post "https://shop.example.com/api/v3/users/7/api-keys/replace": EOF`},
		{RedactURLs(&url.Error{Op: "Get", URL: "https://shop.example.com/api/v3/users", Err: errors.New("dial tcp 192.0.2.1:443: connection refused")}),
			`Get "https://shop.example.com/api/v3/users": dial tcp 192.0.2.1:443: connection refused`},
		{RedactURLs(&url.Error{Op: "Get", URL: "http://shop.example.com/p?name=Jane Smith&token=tok-1234", Err: errors.New("EOF")}),
			`Get "http://shop.example.com/p?…": EOF`},
		{RedactURLs(&url.Error{Op: "Get", URL: `http://shop.example.com/p?name="Jane"\&token=tok-1234`, Err: errors.New("EOF")}),
			`Get "http://shop.example.com/p?…": EOF`},
		{RedactURLs(&url.Error{Op: "Get", URL: "http://shop.example.com/p#token=tok-1234", Err: errors.New("EOF")}),
			`Get "http://shop.example.com/p#…": EOF`},
		{RedactURLs(parseError("http://ops:pass/word@shop.example.com/p?a=1")),
			`parse "http://…@shop.example.com/p?…": invalid port "…" after host`},
		{RedactURLs(parseError("http://ops:pass?word@shop.example.com/p")),
			`parse "http://…@shop.example.com/p": invalid port "…" after host`},
		{RedactURLs(&url.Error{Op: "Get", URL: "http://ops:12/word@shop.example.com/p", Err: errors.New("EOF")}),
			`Get "http://…@shop.example.com/p": EOF`},
		{RedactURLs(parseError("http://ops:pass/word@shop.example.com/p?email=jane@example.com&token=tok-1234")),
			`parse "http://…@shop.example.com/p?…": invalid port "…" after host`},
		{RedactURLs(parseError("http://ops:pass-word/p?token=tok-1234")),
			`parse "http://…": invalid port "…" after host`},
		{RedactURLs(&url.Error{Op: "Get", URL: "https://shop.example.com/@jane/p", Err: errors.New("EOF")}),
			`Get "https://shop.example.com/…@jane/p": EOF`},
		{RedactURLs(&url.Error{Op: "Get", URL: "http://[2001:db8::1]:8080/p", Err: errors.New("EOF")}),
			`Get "http://[2001:db8::1]:8080/p": EOF`},
		{&RequestError{Kind: "validation", Op: "build_path", Err: errors.New(`"users/7/api-keys/key 1234" is not an address this command makes`)},
			`validation error (build_path): "users/7/api-keys/…" is not an address this command makes`},
	} {
		if got := tc.err.Error(); got != tc.want {
			t.Errorf("error = %s\nwant    %s", got, tc.want)
		}
		var urlErr *url.Error
		if errors.Unwrap(tc.err) == nil || (!strings.Contains(tc.want, "build_path") && !errors.As(tc.err, &urlErr)) {
			t.Errorf("%v no longer unwraps to its cause", tc.err)
		}
	}
	if RedactURLs(nil) != nil {
		t.Error("no error must stay none")
	}
}
