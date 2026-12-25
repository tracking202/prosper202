package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"testing"
)

// The multi-touch attribution commands: every flag check runs before a
// client is built (these tests run with no config at all, as CI does), and
// every error carries the validation category and, where the message alone
// leaves a choice, a hint.
func TestAttributionCommandsValidateBeforeTheyConnect(t *testing.T) {
	setTestHome(t, t.TempDir())

	for _, tc := range []struct {
		name    string
		args    []string
		message string
		hint    string
	}{
		{"create without a name", []string{"attribution", "model", "create", "--model-type", "linear"}, "required flag --model-name is missing", ""},
		{"create without a type", []string{"attribution", "model", "create", "--model-name", "Linear"}, "required flag --model-type is missing; valid: last_touch, first_touch, linear, time_decay, position_based", ""},
		{"create with a model the engine cannot compute", []string{"attribution", "model", "create", "--model-name", "A", "--model-type", "algorithmic"}, `--model-type must be one of: last_touch, first_touch, linear, time_decay, position_based; got "algorithmic"`, ""},
		{"create with unparseable weighting config", []string{"attribution", "model", "create", "--model-name", "L", "--model-type", "linear", "--weighting-config", "{"}, "invalid --weighting-config: a JSON object is required", "half_life_hours"},
		{"a weighting config that is not an object", []string{"attribution", "model", "create", "--model-name", "L", "--model-type", "linear", "--weighting-config", "[1]"}, "invalid --weighting-config", "position_based"},
		{"snake_case flags still work", []string{"attribution", "model", "create", "--model-name", "L", "--model-type", "linear", "--lookback_days", "0"}, "invalid --lookback-days 0", ""},
		{"a lookback over a year", []string{"attribution", "model", "update", "3", "--lookback-days", "400"}, "invalid --lookback-days 400", ""},
		{"a status the engine sets", []string{"attribution", "model", "update", "3", "--status", "invalid"}, `--status must be one of: active, inactive; got "invalid"`, ""},
		{"update with no fields", []string{"attribution", "model", "update", "1"}, "no fields specified", ""},
		{"a model id that is not an id", []string{"attribution", "model", "get", "abc"}, `model id must be a positive whole number, got "abc"`, "p202 attribution model list"},
		{"list with an unknown type", []string{"attribution", "model", "list", "--type", "assisted"}, `--type must be one of: last_touch, first_touch, linear, time_decay, position_based; got "assisted"`, ""},
		{"breakdown by an unknown dimension", []string{"attribution", "breakdown", "--group-by", "browser"}, `--group-by must be one of: campaign, traffic_source, landing_page, keyword, c1, c2, c3, c4, country, device, day; got "browser"`, ""},
		{"breakdown with a model name instead of an id or a type", []string{"attribution", "breakdown", "--model", "Our model"}, `invalid --model "Our model": a model id or a model type (last_touch, first_touch, linear, time_decay, position_based)`, "p202 attribution model list"},
		{"breakdown with a model id too long to be one", []string{"attribution", "breakdown", "--model", "99999999999999999999"}, "invalid --model", "p202 attribution model list"},
		{"breakdown comparing a type with itself", []string{"attribution", "breakdown", "--model", "first_touch", "--compare-model", "First-Touch"}, "--compare-model must differ from --model", ""},
		{"breakdown sorted by a field its rows lack", []string{"attribution", "breakdown", "--sort", "epc"}, "--sort must be one of: attributed_revenue", ""},
		{"breakdown sorted by a comparison it does not make", []string{"attribution", "breakdown", "--sort", "compare_attributed_revenue"}, "--sort compare_attributed_revenue needs --compare-model", "--compare-model first_touch"},
		{"a direction with nothing to sort", []string{"attribution", "breakdown", "--sort-dir", "asc"}, "--sort-dir needs --sort", "--sort cost --sort-dir ASC"},
		{"breakdown of a source by name", []string{"attribution", "breakdown", "--ppc-network-id", "google"}, `invalid --ppc-network-id "google"`, "p202 ppc-network list"},
		{"breakdown of an account by name", []string{"attribution", "breakdown", "--ppc-account-id", "0"}, `invalid --ppc-account-id "0"`, "p202 ppc-account list"},
		{"journeys touched by nothing", []string{"attribution", "journeys", "list", "--touched-by", "3"}, `invalid --touched-by "3": ppc_account:<id>`, "p202 ppc-account list"},
		{"journeys touched by a campaign", []string{"attribution", "journeys", "list", "--touched-by", "campaign:3"}, "invalid --touched-by", "p202 ppc-network list"},
		{"journeys list over the page", []string{"attribution", "journeys", "list", "--limit", "501"}, "invalid --limit 501; 1 to 500", ""},
		{"breakdown comparing a model with itself", []string{"attribution", "breakdown", "--model", "4", "--compare-model", "4"}, "--compare-model must differ from --model", ""},
		{"breakdown with a period and a range", []string{"attribution", "breakdown", "--period", "last7", "--time-from", "1"}, "--period and --time-from/--time-to are exclusive", "--period last30"},
		{"breakdown with an unknown period", []string{"attribution", "breakdown", "--period", "lastweek"}, `--period must be one of: today, yesterday, last7, last14, last30, last90, thismonth, lastmonth, thisyear, lastyear, alltime; got "lastweek"`, ""},
		{"breakdown with a date that is none", []string{"attribution", "breakdown", "--time-from", "2026-02-30"}, `invalid --time-from "2026-02-30": a date (2026-10-01)`, "account's timezone"},
		{"export with a time without its offset", []string{"attribution", "export", "create", "--time-to", "2026-10-01T09:30"}, "invalid --time-to", "account's timezone"},
		{"journeys with a bad time", []string{"attribution", "journeys", "--time-to", "soon"}, `invalid --time-to "soon"`, "--time-from starts at its first second"},
		{"journey of a non-id", []string{"attribution", "journey", "x1"}, `conversion id must be a positive whole number, got "x1"`, "p202 conversion list"},
		{"queue with a huge limit", []string{"attribution", "queue", "--limit", "5000"}, "invalid --limit 5000; 1 to 500", ""},
		{"breakdown with a limit over the server's", []string{"attribution", "breakdown", "--limit", "1001"}, `invalid --limit "1001"; 1 to 1000`, "1 to 1000"},
		{"breakdown with a limit too long to parse", []string{"attribution", "breakdown", "--limit", "99999999999999999999"}, `invalid --limit "99999999999999999999"; 1 to 1000`, ""},
	} {
		t.Run(tc.name, func(t *testing.T) {
			_, _, err := executeCommand(tc.args...)
			if err == nil {
				t.Fatalf("expected a validation error for %v", tc.args)
			}
			if !strings.Contains(err.Error(), tc.message) {
				t.Errorf("message = %q, want it to contain %q", err.Error(), tc.message)
			}
			assertValidationError(t, err)
			if code := exitCodeForError(err); code != ExitValidation {
				t.Errorf("exit code = %d, want %d", code, ExitValidation)
			}
			if tc.hint != "" {
				if hint := hintFor(err); !strings.Contains(hint, tc.hint) {
					t.Errorf("hint = %q, want it to contain %q", hint, tc.hint)
				}
			}
		})
	}
}

func TestAttributionRetryPostsToTheQueueAndSaysWhatToDoWhenItFails(t *testing.T) {
	var gotMethod, gotPath string
	status := 200
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		gotMethod, gotPath = r.Method, r.URL.Path
		w.WriteHeader(status)
		if status == 200 {
			w.Write([]byte(`{"data":{"made_due":{"conversions":2,"merges":0,"models":1},"worker":"ran","queue":{"failing":0}}}`))
			return
		}
		w.Write([]byte(`{"error":true,"message":"Internal server error","status":500}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	out, _, err := executeCommand("attribution", "retry", "--json")
	if err != nil {
		t.Fatalf("retry: %v", err)
	}
	if gotMethod != http.MethodPost || !strings.HasSuffix(gotPath, "/attribution/queue/retry") {
		t.Errorf("request = %s %q, want POST …/attribution/queue/retry", gotMethod, gotPath)
	}
	if !strings.Contains(out, `"worker"`) || !strings.Contains(out, `"made_due"`) {
		t.Errorf("output = %q, want the answer's made_due and worker", out)
	}

	status = 500
	_, _, err = executeCommand("attribution", "retry", "--json")
	if err == nil {
		t.Fatal("a 500 must be an error")
	}
	if code := exitCodeForError(err); code != ExitServer {
		t.Errorf("exit code = %d, want %d", code, ExitServer)
	}
	if hint := hintFor(err); !strings.Contains(hint, "p202 attribution queue") {
		t.Errorf("hint = %q, want it to name p202 attribution queue", hint)
	}

	// A failure of the server can follow a run that was made.
	if hint := hintFor(err); strings.Contains(hint, "Nothing was run") || !strings.Contains(hint, "may have been run") {
		t.Errorf("hint = %q after a 500, want it to say the work may have been run", hint)
	}
	for refused, want := range map[int]string{401: "p202 config set-key", 403: "p202 config set-key", 429: "Rate limited"} {
		status = refused
		_, _, err = executeCommand("attribution", "retry", "--json")
		if hint := hintFor(err); !strings.HasPrefix(hint, "Nothing was run again. ") || !strings.Contains(hint, want) {
			t.Errorf("hint = %q after a %d, want nothing run and %q", hint, refused, want)
		}
	}
	// No answer at all: the run may have been made, or, with no server to
	// connect to, was not.
	srv.CloseClientConnections()
	srv.Config.Handler = http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		conn, _, hijackErr := w.(http.Hijacker).Hijack()
		if hijackErr != nil {
			t.Error(hijackErr)
			return
		}
		conn.Close()
	})
	_, _, err = executeCommand("attribution", "retry", "--json")
	if hint := hintFor(err); exitCodeForError(err) != ExitNetwork || !strings.Contains(hint, "may have been run") {
		t.Errorf("err %v, hint = %q after a lost answer, want it to say the work may have been run", err, hint)
	}
	srv.Close()
	_, _, err = executeCommand("attribution", "retry", "--json")
	if hint := hintFor(err); exitCodeForError(err) != ExitNetwork || !strings.HasPrefix(hint, "Nothing was run again. ") {
		t.Errorf("err %v, hint = %q with no server, want nothing run", err, hint)
	}

	if _, _, err = executeCommand("attribution", "retry", "now"); err == nil {
		t.Error("an argument must be refused")
	}
}

func TestAttributionBreakdownMapsFlagsToTheReportsApi(t *testing.T) {
	var gotPath string
	var gotParams url.Values
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		gotPath = r.URL.Path
		gotParams = r.URL.Query()
		w.WriteHeader(200)
		w.Write([]byte(`{"data":[{"key":"1","name":"Campaign 1","attributed_revenue":"12.00000"}],"totals":{"attributed_revenue":"12.00000"},"meta":{}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	if _, _, err := executeCommand("attribution", "breakdown", "--group-by", "traffic_source", "--model", "3", "--compare-model", "4", "--period", "last7", "--limit", "20"); err != nil {
		t.Fatalf("breakdown: %v", err)
	}
	if !strings.HasSuffix(gotPath, "/attribution/reports/breakdown") {
		t.Errorf("path = %q", gotPath)
	}
	for param, want := range map[string]string{"group_by": "traffic_source", "model_id": "3", "compare_model_id": "4", "period": "last7", "limit": "20"} {
		if got := gotParams.Get(param); got != want {
			t.Errorf("param %s = %q, want %q", param, got, want)
		}
	}
}

func TestAttributionModelCreateSendsTheTypesTheApiTakes(t *testing.T) {
	var body map[string]interface{}
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		if err := json.Unmarshal(raw, &body); err != nil {
			t.Errorf("body is not JSON: %s", raw)
		}
		w.WriteHeader(201)
		w.Write([]byte(`{"data":{"model_id":9}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	if _, _, err := executeCommand("attribution", "model", "create", "--model-name", "Decay", "--model-type", "time_decay",
		"--weighting-config", `{"half_life_hours":24}`, "--lookback-days", "60", "--default"); err != nil {
		t.Fatalf("create: %v", err)
	}
	// A lookback sent as the string "60" is refused by the server (no
	// casting), so the CLI must send a number, and the config an object.
	if v, ok := body["lookback_days"].(float64); !ok || v != 60 {
		t.Errorf("lookback_days = %#v, want the number 60", body["lookback_days"])
	}
	if cfg, ok := body["weighting_config"].(map[string]interface{}); !ok || cfg["half_life_hours"] != float64(24) {
		t.Errorf("weighting_config = %#v, want an object", body["weighting_config"])
	}
	if body["is_default"] != true {
		t.Errorf("is_default = %#v, want true", body["is_default"])
	}
	if _, sent := body["status"]; sent {
		t.Errorf("status was sent though no --status was given")
	}
}

func TestDeletingTheDefaultModelSaysWhatToDoInstead(t *testing.T) {
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(409)
		w.Write([]byte(`{"error":true,"message":"Model 1 is the default model and cannot be deleted; make another model the default first.","status":409}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	_, _, err := executeCommand("attribution", "model", "delete", "1", "--force")
	if err == nil {
		t.Fatal("expected the 409 to surface")
	}
	if hint := hintFor(err); !strings.Contains(hint, "p202 attribution model update <other-id> --default") {
		t.Errorf("hint = %q", hint)
	}
}
