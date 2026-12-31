package cmd

import (
	"net/http"
	"reflect"
	"strings"
	"testing"
)

func TestSavedPostbackCommandsSendWhatTheyName(t *testing.T) {
	for _, tc := range []struct {
		args   []string
		method string
		path   string
		query  string
		body   map[string]interface{}
	}{
		{[]string{"list"}, "GET", "", "", nil},
		{[]string{"get", "3"}, "GET", "/3", "", nil},
		{[]string{"readiness", "3"}, "GET", "/3/readiness", "", nil},
		{[]string{"create", "--name", "MaxBounty"}, "POST", "", "", map[string]interface{}{"name": "MaxBounty"}},
		{[]string{"create", "--name", "Server", "--mode", "signed"}, "POST", "", "", map[string]interface{}{"name": "Server", "mode": "signed"}},
		{[]string{"update", "3", "--mode", "account"}, "PUT", "/3", "", map[string]interface{}{"mode": "account"}},
		{[]string{"update", "3", "--name", "EU"}, "PUT", "/3", "", map[string]interface{}{"name": "EU"}},
		{[]string{"rotate", "3"}, "POST", "/3/rotate", "", map[string]interface{}{"credential": "token", "grace_hours": float64(168)}},
		{[]string{"rotate", "3", "--credential", "signing_secret", "--grace-hours", "0"}, "POST", "/3/rotate", "",
			map[string]interface{}{"credential": "signing_secret", "grace_hours": float64(0)}},
		{[]string{"apply-mode", "--dry-run"}, "POST", "/apply-mode", "dry_run=1", map[string]interface{}{}},
		{[]string{"apply-mode", "--override-ids", "3, 5"}, "POST", "/apply-mode", "", map[string]interface{}{"override_ids": []interface{}{float64(3), float64(5)}}},
		{[]string{"delete", "3", "--force"}, "DELETE", "/3", "", nil},
	} {
		_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) {
			if got := r.Header.Get("X-P202-Skip-Initialization"); (got == "1") != (tc.method == http.MethodGet) {
				t.Errorf("%v sent skip initialization = %q", tc.args, got)
			}
			return 200, `{"data":{}}`
		})
		if tc.method == http.MethodGet {
			path := "p202 conversion saved-postback " + tc.args[0]
			if got := effectOf(path); got != effectRead {
				t.Errorf("%s effect = %q, want read", path, got)
			}
		}
		if _, stderr, err := executeCommand(append([]string{"--json", "conversion", "saved-postback"}, tc.args...)...); err != nil {
			t.Fatalf("%v: %v\nstderr: %s", tc.args, err, stderr)
		}
		if len(*seen) != 1 {
			t.Fatalf("%v sent %+v, want one request", tc.args, *seen)
		}
		got := (*seen)[0]
		if got.Method != tc.method || got.Path != "/api/v3/conversions/postbacks"+tc.path || got.Query.Encode() != tc.query {
			t.Errorf("%v sent %s %s?%s", tc.args, got.Method, got.Path, got.Query.Encode())
		}
		if (len(tc.body) != 0 || len(got.Body) != 0) && !reflect.DeepEqual(got.Body, tc.body) {
			t.Errorf("%v sent body %v, want %v", tc.args, got.Body, tc.body)
		}
	}
}

func TestSavedPostbackRefusesBeforeAnyRequest(t *testing.T) {
	_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, `{"data":{}}` })
	for _, tc := range []struct {
		args []string
		hint string
	}{
		{[]string{"saved-postback", "create"}, "--name"},
		{[]string{"saved-postback", "create", "--name", "x", "--mode", "none"}, ""},
		{[]string{"saved-postback", "get", "abc"}, "saved-postback list"},
		{[]string{"saved-postback", "get", "0"}, "saved-postback list"},
		{[]string{"saved-postback", "update", "3"}, "saved-postback get 3"},
		{[]string{"saved-postback", "rotate", "3", "--grace-hours", "721"}, "Use 0"},
		{[]string{"saved-postback", "delete", "1x", "--force"}, "saved-postback list"},
		{[]string{"saved-postback", "apply-mode", "--override-ids", "3,x"}, "saved-postback list"},
		{[]string{"postback-url", "--postback-id", "x"}, "saved-postback list"},
		{[]string{"inbound-log", "--postback-id", "x"}, "saved-postback list"},
		{[]string{"--staged", "saved-postback", "create", "--name", "x"}, "without --staged"},
		{[]string{"--staged", "saved-postback", "update", "3", "--name", "x"}, "without --staged"},
		{[]string{"--staged", "saved-postback", "rotate", "3"}, "without --staged"},
		{[]string{"--staged", "saved-postback", "delete", "3"}, "without --staged"},
		{[]string{"--staged", "saved-postback", "apply-mode"}, "without --staged"},
	} {
		_, _, err := executeCommand(append([]string{"conversion"}, tc.args...)...)
		if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), tc.hint) {
			t.Errorf("%v: %v (exit %d, hint %q), want a validation error whose hint has %q", tc.args, err, exitCodeForError(err), hintFor(err), tc.hint)
		}
	}
	if len(*seen) != 0 {
		t.Fatalf("refused commands sent %+v", *seen)
	}
}

func TestSavedPostbackServerRefusalsSayWhatToDo(t *testing.T) {
	for _, tc := range []struct {
		status int
		body   string
		hint   string
	}{
		{403, `{"error":true,"message":"This API key's user does not have the 'access_to_api_integrations' permission.","status":403}`, "access_to_api_integrations"},
		{404, `{"error":true,"message":"Saved postback 9 is not yours, or it was deleted; GET /conversions/postbacks lists yours.","status":404}`, "saved-postback list"},
		{404, `{"error":true,"message":"Not found","status":404}`, "1.9.81"},
	} {
		newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return tc.status, tc.body })
		if _, _, err := executeCommand("conversion", "saved-postback", "get", "9"); err == nil || !strings.Contains(hintFor(err), tc.hint) {
			t.Errorf("HTTP %d: %v (hint %q), want a hint with %q", tc.status, err, hintFor(err), tc.hint)
		}
	}
	newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) {
		return 422, `{"error":true,"message":"Invalid postback code request","status":422,"field_errors":{"postback_id":"Must be one of your saved postbacks"}}`
	})
	if _, _, err := executeCommand("conversion", "postback-url", "--postback-id", "9"); err == nil || !strings.Contains(hintFor(err), "saved-postback list") {
		t.Errorf("postback-url: %v (hint %q)", err, hintFor(err))
	}
}

func TestApplyModeSaysWhatItLeftAlone(t *testing.T) {
	newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) {
		return 200, `{"data":{"dry_run":false,"mode":"signed","changed":[{"postback_id":1,"name":"One","mode":"token"}],` +
			`"left_alone":[{"postback_id":2,"name":"Two","mode":"off"}],"already":[{"postback_id":3,"name":"Three","mode":"signed"}]}}`
	})
	out, _, err := executeCommand("--csv", "conversion", "saved-postback", "apply-mode")
	if err != nil {
		t.Fatal(err)
	}
	for _, line := range []string{"One", "Two", "Three", "changed", "left alone: set individually", "already the account's"} {
		if !strings.Contains(out, line) {
			t.Errorf("output lacks %q:\n%s", line, out)
		}
	}
	if strings.Contains(out, "would change") {
		t.Errorf("a run that applied reads as a preview:\n%s", out)
	}
}

func TestSavedPostbackURLRespectsMCPMode(t *testing.T) {
	for _, tc := range []struct {
		name  string
		flags []string
		want  string
	}{
		{"ordinary", nil, ""},
		{"read-only", []string{"--read-only"}, "1"},
		{"staged", []string{"--staged"}, "1"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) {
				if got := r.Header.Get("X-P202-Skip-Initialization"); got != tc.want {
					t.Errorf("skip initialization = %q, want %q", got, tc.want)
				}
				return 200, `{"data":{"simple":{"postback_url":"https://t.example/gpb.php?p202_postback=demo&p202_token=existing"}}}`
			})
			args := []string{"mcp", "call", "conversion_postback_url", "--input", `{"postback_id":3}`, "--json"}
			out, stderr, err := mcpExecute(t, append(args, tc.flags...)...)
			if err != nil || !strings.Contains(out, "p202_postback=demo&p202_token=existing") {
				t.Fatalf("saved URL = %q, %v (%s)", out, err, stderr)
			}
			if len(*seen) != 1 || (*seen)[0].Path != "/api/v3/conversions/postback-code" || (*seen)[0].Query.Get("postback_id") != "3" {
				t.Errorf("unexpected request %+v", *seen)
			}
		})
	}
}

func TestPostbackURLAndInboundLogTakeASavedPostback(t *testing.T) {
	_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) {
		if strings.HasSuffix(r.URL.Path, "/postback-code") {
			return 200, `{"data":{"scheme":"https","campaign_id":null,"simple":{"pixel":"<img>","postback_url":"https://t.example/tracking202/static/gpb.php?amount=&subid=&p202_postback=abc&p202_token=tok"}}}`
		}
		return 200, `{"data":[{"inbound_id":1,"postback":{"postback_id":3,"name":"MaxBounty","deleted":false}},` +
			`{"inbound_id":2,"postback":{"postback_id":null,"name":null,"deleted":false}},{"inbound_id":3,"postback":null}]}`
	})
	out, _, err := executeCommand("conversion", "postback-url", "--postback-id", "3")
	if err != nil || strings.TrimSpace(out) != "https://t.example/tracking202/static/gpb.php?amount=&subid=&p202_postback=abc&p202_token=tok" {
		t.Fatalf("postback-url: %q, %v", out, err)
	}
	out, _, err = executeCommand("--csv", "conversion", "inbound-log", "--postback-id", "3")
	if err != nil || strings.Count(out, "MaxBounty") != 1 || strings.Count(out, "not one of yours") != 1 {
		t.Fatalf("inbound-log: %q, %v", out, err)
	}
	for i, r := range *seen {
		if r.Query.Get("postback_id") != "3" {
			t.Errorf("request %d sent %v, want postback_id=3", i, r.Query)
		}
	}
}
