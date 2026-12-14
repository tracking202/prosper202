package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
)

const (
	maxxTestSite = "p202_abcdefgh1234"
	maxxTestExp  = "exp_abcdefgh1234"
)

func maxxServer(t *testing.T) (*[]string, *[]map[string]interface{}) {
	t.Helper()
	calls := []string{}
	bodies := []map[string]interface{}{}
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		calls = append(calls, r.Method+" "+r.URL.RequestURI())
		raw, _ := io.ReadAll(r.Body)
		body := map[string]interface{}{}
		_ = json.Unmarshal(raw, &body)
		bodies = append(bodies, body)
		w.Write([]byte(`{"data":{"experiment_key":"` + maxxTestExp + `","version":3}}`))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return &calls, &bodies
}

// Each command goes to its own route with the verb the API serves, a dry run as ?dry_run=1, and the body
// holds only what was given, the JSON flags as the structures they spell.
func TestMaxxCommandsGoWhereTheySay(t *testing.T) {
	calls, bodies := maxxServer(t)
	for _, args := range [][]string{
		{"maxx", "site", "list"},
		{"maxx", "site", "create", "--name", "example.com", "--allowed-origin", "https://example.com", "--dry-run"},
		{"maxx", "site", "seen", maxxTestSite},
		{"maxx", "site", "connect", maxxTestSite, "--install-url", "https://track.example.com/"},
		{"maxx", "experiment", "create", "--site-key", maxxTestSite, "--name", "Banner", "--url-rules", `[{"type":"exact","value":"https://example.com/"}]`,
			"--sections", `[{"id":"banner","variants":[{"id":"top"},{"id":"bottom"}]}]`, "--goal", `{"type":"conversion"}`},
		{"maxx", "experiment", "update", maxxTestExp, "--expected-version", "3", "--algorithm", "auto", "--dry-run"},
		{"maxx", "experiment", "update", maxxTestExp, "--expected-version", "3", "--segments", "null"},
		{"maxx", "experiment", "set-sections", maxxTestExp, "--expected-version", "3", "--sections", `[{"id":"banner"}]`},
		{"maxx", "experiment", "set-goal", maxxTestExp, "--expected-version", "3", "--goal", `{"type":"conversion"}`, "--dry-run"},
		{"maxx", "experiment", "publish", maxxTestExp, "--expected-version", "3", "--dry-run"},
		{"maxx", "experiment", "pause", maxxTestExp},
		{"maxx", "experiment", "delete", maxxTestExp, "--dry-run"},
		{"maxx", "experiment", "stats", maxxTestExp, "--days", "14"},
		{"maxx", "experiment", "sources", maxxTestExp, "--days", "7"},
		{"maxx", "experiment", "results", maxxTestExp, "--days", "60", "--confidence", "90", "--mde", "5"},
		{"maxx", "experiment", "results", maxxTestExp},
		{"maxx", "experiment", "changes", maxxTestExp, "--since-id", "7"},
	} {
		if _, _, err := executeCommand(append(args, "--json")...); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	want := []string{
		"GET /api/v3/maxx/sites",
		"POST /api/v3/maxx/sites?dry_run=1",
		"GET /api/v3/maxx/sites/" + maxxTestSite + "/seen",
		"POST /api/v3/maxx/sites/" + maxxTestSite + "/connect",
		"POST /api/v3/maxx/experiments",
		"PATCH /api/v3/maxx/experiments/" + maxxTestExp + "?dry_run=1",
		"PATCH /api/v3/maxx/experiments/" + maxxTestExp,
		"PUT /api/v3/maxx/experiments/" + maxxTestExp + "/sections",
		"PUT /api/v3/maxx/experiments/" + maxxTestExp + "/goal?dry_run=1",
		"POST /api/v3/maxx/experiments/" + maxxTestExp + "/publish?dry_run=1",
		"POST /api/v3/maxx/experiments/" + maxxTestExp + "/pause",
		"DELETE /api/v3/maxx/experiments/" + maxxTestExp + "?dry_run=1",
		"GET /api/v3/maxx/experiments/" + maxxTestExp + "/stats?days=14",
		"GET /api/v3/maxx/experiments/" + maxxTestExp + "/sources?days=7",
		"GET /api/v3/maxx/experiments/" + maxxTestExp + "/results?confidence=90&days=60&mde=5",
		"GET /api/v3/maxx/experiments/" + maxxTestExp + "/results",
		"GET /api/v3/maxx/experiments/" + maxxTestExp + "/changes?since_id=7",
	}
	if !reflect.DeepEqual(*calls, want) {
		t.Fatalf("requests:\n%v\nwant\n%v", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	for i, wantBody := range map[int]map[string]interface{}{
		1: {"name": "example.com", "allowed_origins": []interface{}{"https://example.com"}},
		3: {"install_url": "https://track.example.com"},
		4: {"site_key": maxxTestSite, "name": "Banner", "url_rules": []interface{}{map[string]interface{}{"type": "exact", "value": "https://example.com/"}},
			"sections": []interface{}{map[string]interface{}{"id": "banner", "variants": []interface{}{map[string]interface{}{"id": "top"}, map[string]interface{}{"id": "bottom"}}}},
			"goal":     map[string]interface{}{"type": "conversion"}},
		5:  {"expected_version": float64(3), "algorithm": "auto"},
		6:  {"expected_version": float64(3), "segments": nil},
		7:  {"expected_version": float64(3), "sections": []interface{}{map[string]interface{}{"id": "banner"}}},
		9:  {"expected_version": float64(3)},
		10: {},
	} {
		if !reflect.DeepEqual((*bodies)[i], wantBody) {
			t.Errorf("%s body = %v, want %v", want[i], (*bodies)[i], wantBody)
		}
	}
}

func TestMaxxResultsKeepAnUnconfirmedComparisonNull(t *testing.T) {
	server := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet || r.URL.Path != "/api/v3/maxx/experiments/"+maxxTestExp+"/results" {
			http.NotFound(w, r)
			return
		}
		_, _ = io.WriteString(w, `{"data":{"warnings":["comparison_unconfirmed"],"sections":[{"section_key":"hero","analysis":null,"problems":["Maxx has not confirmed which measurements are final and from the current setup."]}]}}`)
	}))
	t.Cleanup(server.Close)
	home := t.TempDir()
	setTestHome(t, home)
	writeTestConfig(t, home, server.URL, "test-key")

	out, _, err := executeCommand("maxx", "experiment", "results", maxxTestExp, "--json")
	if err != nil {
		t.Fatal(err)
	}
	var payload struct {
		Data struct {
			Warnings []string `json:"warnings"`
			Sections []struct {
				Analysis json.RawMessage `json:"analysis"`
				Problems []string        `json:"problems"`
			} `json:"sections"`
		} `json:"data"`
	}
	if err := json.Unmarshal([]byte(out), &payload); err != nil {
		t.Fatal(err)
	}
	if !reflect.DeepEqual(payload.Data.Warnings, []string{"comparison_unconfirmed"}) ||
		len(payload.Data.Sections) != 1 || string(payload.Data.Sections[0].Analysis) != "null" ||
		len(payload.Data.Sections[0].Problems) != 1 {
		t.Fatalf("CLI did not preserve the incomplete comparison: %s", out)
	}
}

// What the API would refuse is refused here first, by flag, with nothing sent.
func TestMaxxRefusesBadInputBeforeTheServer(t *testing.T) {
	calls, _ := maxxServer(t)
	for name, args := range map[string][]string{
		"a site key that is not one":          {"maxx", "site", "seen", "../sites"},
		"an experiment key that is not one":   {"maxx", "experiment", "get", "exp_../config"},
		"a publish without the version":       {"maxx", "experiment", "publish", maxxTestExp},
		"an update with nothing to change":    {"maxx", "experiment", "update", maxxTestExp, "--expected-version", "1"},
		"sections that are not a list":        {"maxx", "experiment", "set-sections", maxxTestExp, "--expected-version", "1", "--sections", `{"id":"a"}`},
		"a goal given twice in one object":    {"maxx", "experiment", "set-goal", maxxTestExp, "--expected-version", "1", "--goal", `{"type":"a","type":"b"}`},
		"two JSON values in one flag":         {"maxx", "experiment", "set-goal", maxxTestExp, "--expected-version", "1", "--goal", `{"type":"a"}{"type":"b"}`},
		"an unknown algorithm":                {"maxx", "experiment", "update", maxxTestExp, "--expected-version", "1", "--algorithm", "random"},
		"a create without a name":             {"maxx", "experiment", "create", "--site-key", maxxTestSite},
		"an origin with no scheme":            {"maxx", "site", "create", "--name", "x", "--allowed-origin", "example.com"},
		"a stats window Maxx does not keep":   {"maxx", "experiment", "stats", maxxTestExp, "--days", "365"},
		"a sources window of no days":         {"maxx", "experiment", "sources", maxxTestExp, "--days", "0"},
		"a results window Maxx does not keep": {"maxx", "experiment", "results", maxxTestExp, "--days", "181"},
		"a results confidence as a fraction":  {"maxx", "experiment", "results", maxxTestExp, "--confidence", "0.95"},
		"a results mde of nothing":            {"maxx", "experiment", "results", maxxTestExp, "--mde", "0"},
		"a warm start that is not an insight": {"maxx", "experiment", "update", maxxTestExp, "--expected-version", "1", "--segments-warm-from", "DROP TABLE"},
		"a delete of a key and --ids":         {"maxx", "experiment", "delete", maxxTestExp, "--ids", maxxTestExp},
	} {
		before := len(*calls)
		_, _, err := executeCommand(append(args, "--json")...)
		if err == nil || exitCodeForError(err) != ExitValidation {
			t.Errorf("%s: err %v, want a validation error", name, err)
		}
		for _, call := range (*calls)[before:] {
			if strings.Contains(call, "/maxx/") {
				t.Errorf("%s: sent %s", name, call)
			}
		}
	}
}

// The tools take the keys as the commands do, the JSON flags as structures, and the writes their dry run.
func TestMaxxToolsTakeWhatTheCommandsDo(t *testing.T) {
	tools, err := buildMCPDeferredTools(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	byName := map[string]mcpTool{}
	for _, tool := range tools {
		byName[tool.Name] = tool
	}
	if got := byName["maxx_experiment_publish"].InputSchema.Properties["key"].Pattern; got != maxxExperimentKeyPattern.String() {
		t.Errorf("maxx_experiment_publish key pattern %q", got)
	}
	if got := byName["maxx_site_seen"].InputSchema.Properties["site_key"].Pattern; got != maxxSiteKeyPattern.String() {
		t.Errorf("maxx_site_seen site_key pattern %q", got)
	}
	create := byName["maxx_experiment_create"].InputSchema
	if create.Properties["sections"].Type != "array" || create.Properties["goal"].Type != "object" || create.Properties["url_rules"].Type != "array" {
		t.Errorf("maxx_experiment_create JSON arguments: %+v", create.Properties)
	}
	for _, name := range []string{"maxx_experiment_create", "maxx_experiment_update", "maxx_experiment_publish", "maxx_experiment_pause", "maxx_site_revoke"} {
		if _, ok := byName[name].InputSchema.Properties["dry_run"]; !ok {
			t.Errorf("%s takes no dry_run", name)
		}
	}
	for _, req := range []string{"expected_version", "key"} {
		found := false
		for _, r := range byName["maxx_experiment_publish"].InputSchema.Required {
			found = found || r == req
		}
		if !found {
			t.Errorf("maxx_experiment_publish does not require %s: %v", req, byName["maxx_experiment_publish"].InputSchema.Required)
		}
	}

	fake := &mcpFakeInstall{}
	srv := fake.server(t)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	input := `{"key":"` + maxxTestExp + `","expected_version":3,"sections":[{"id":"banner","variants":[{"id":"top"}]}],"dry_run":true}`
	if _, stderr, err := mcpExecute(t, "mcp", "call", "maxx_experiment_set_sections", "--input", input); err != nil {
		t.Fatalf("set_sections: %v %s", err, stderr)
	}
	hits := strings.Join(fake.requests(), "\n")
	if !strings.Contains(hits, "PUT /api/v3/maxx/experiments/"+maxxTestExp+"/sections?dry_run=1") {
		t.Errorf("set_sections sent:\n%s", hits)
	}
}

// --clear-segments sends segments: null, so the MCP tool (which takes no null) can end segmentation too.
func TestMaxxClearSegmentsSendsNull(t *testing.T) {
	_, bodies := maxxServer(t)
	if _, _, err := executeCommand("maxx", "experiment", "update", maxxTestExp, "--expected-version", "3", "--clear-segments", "--json"); err != nil {
		t.Fatal(err)
	}
	if want := map[string]interface{}{"expected_version": float64(3), "segments": nil}; !reflect.DeepEqual((*bodies)[0], want) {
		t.Fatalf("body = %v, want %v", (*bodies)[0], want)
	}
	if _, _, err := executeCommand("maxx", "experiment", "update", maxxTestExp, "--expected-version", "3", "--clear-segments", "--segments", `{"type":"auto"}`); err == nil {
		t.Fatal("--clear-segments with --segments was sent")
	}
}

// A write the server says may have landed (500 write_committed) says to look before sending it again; a
// 503 says nothing was done.
func TestMaxxWriteFailuresSayWhetherItMayHaveLanded(t *testing.T) {
	for status, want := range map[int]string{500: "may have been applied", 503: "Nothing was done"} {
		srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
			w.Header().Set("Content-Type", "application/json")
			w.WriteHeader(status)
			w.Write([]byte(`{"error":"x","message":"Maxx","code":"write_committed"}`))
		}))
		tmp := t.TempDir()
		setTestHome(t, tmp)
		writeTestConfig(t, tmp, srv.URL, "test-key")
		_, _, err := executeCommand("maxx", "experiment", "pause", maxxTestExp, "--expected-version", "3")
		srv.Close()
		if err == nil || !strings.Contains(hintFor(err), want) {
			t.Errorf("HTTP %d: hint %q, want it to say %q", status, hintFor(err), want)
		}
	}
}
