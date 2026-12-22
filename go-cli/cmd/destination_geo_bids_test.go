package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

const geoBidsPreview = `{"data":{"dry_run":true,"destination_id":7,"customer_id":"4445556666","campaign":{"id":"9001","name":"Search US"},` +
	`"changes":[{"location":"Texas","class":"exclude","action":"exclude"},{"location":"Illinois","class":"scale","action":"set_bid","from":0,"to":0.25}],` +
	`"left_alone":[],"warnings":[],"plan":"1f0c9a2b7d3e4f50","plan_matches":null,"google_check":{"accepted":true,"message":null}}}`

func geoBidsServer(t *testing.T, status *int, answer *string) *[]geoBidsCall {
	t.Helper()
	calls := &[]geoBidsCall{}
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body := make([]byte, r.ContentLength)
		r.Body.Read(body)
		*calls = append(*calls, geoBidsCall{r.Method, r.URL.Path, r.URL.RawQuery, string(body)})
		w.WriteHeader(*status)
		w.Write([]byte(*answer))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	resetAllFlags(destinationGeoBidsCmd)
	t.Cleanup(func() { resetAllFlags(destinationGeoBidsCmd) })
	return calls
}

type geoBidsCall struct{ method, path, query, body string }

// A preview posts the report's window and filters with ?dry_run=1 and names the plan to apply; applying sends it.
func TestDestinationGeoBidsPreviewsThenAppliesThePlan(t *testing.T) {
	status, answer := http.StatusOK, geoBidsPreview
	calls := geoBidsServer(t, &status, &answer)

	_, stderr, err := executeCommand("destination", "geo-bids", "7", "--campaign", "9001", "--ppc-account-id", "3",
		"--period", "last30", "--level", "region", "--max-increase", "40", "--dry-run")
	if err != nil {
		t.Fatalf("preview: %v", err)
	}
	if len(*calls) != 1 || (*calls)[0].method != "POST" || (*calls)[0].path != "/api/v3/destinations/7/google-ads/geo-bids" || (*calls)[0].query != "dry_run=1" {
		t.Fatalf("preview requests = %v", *calls)
	}
	var body struct {
		Campaign   string            `json:"campaign_id"`
		Report     map[string]string `json:"report"`
		Plan       *string           `json:"plan"`
		AllSources *bool             `json:"all_traffic_sources"`
	}
	if err := json.Unmarshal([]byte((*calls)[0].body), &body); err != nil {
		t.Fatalf("preview body %s: %v", (*calls)[0].body, err)
	}
	want := map[string]string{"ppc_account_id": "3", "period": "last30", "level": "region", "metric": "cpa", "max_increase": "40"}
	if body.Campaign != "9001" || body.Plan != nil || body.AllSources != nil || len(body.Report) != len(want) {
		t.Errorf("preview body = %s", (*calls)[0].body)
	}
	for k, v := range want {
		if body.Report[k] != v {
			t.Errorf("report[%s] = %q, want %q (body %s)", k, body.Report[k], v, (*calls)[0].body)
		}
	}
	if !strings.Contains(stderr, "Nothing was changed") || !strings.Contains(stderr, "--plan 1f0c9a2b7d3e4f50") {
		t.Errorf("the preview should name the plan to apply, stderr %q", stderr)
	}

	*calls = nil
	resetAllFlags(destinationGeoBidsCmd)
	answer = strings.Replace(strings.Replace(geoBidsPreview, `"dry_run":true`, `"dry_run":false`, 1), `"plan_matches":null,"google_check":{"accepted":true,"message":null}`,
		`"applied":[{"location":"Texas"},{"location":"Illinois"}]`, 1)
	_, stderr, err = executeCommand("destination", "geo-bids", "7", "--campaign", "9001", "--all-traffic-sources", "--plan", "1f0c9a2b7d3e4f50")
	if err != nil {
		t.Fatalf("apply: %v", err)
	}
	if len(*calls) != 1 || (*calls)[0].query != "" || !strings.Contains((*calls)[0].body, `"plan":"1f0c9a2b7d3e4f50"`) || !strings.Contains((*calls)[0].body, `"all_traffic_sources":true`) {
		t.Errorf("apply requests = %v", *calls)
	}
	if !strings.Contains(stderr, "Applied 2 changes") {
		t.Errorf("stderr %q", stderr)
	}
}

func TestDestinationGeoBidsRefusesBeforeTheServer(t *testing.T) {
	status, answer := http.StatusOK, geoBidsPreview
	calls := geoBidsServer(t, &status, &answer)
	for _, c := range []struct {
		args []string
		hint string
	}{
		{[]string{"destination", "geo-bids", "seven", "--campaign", "9001", "--dry-run"}, "destination list"},
		{[]string{"destination", "geo-bids", "7", "--dry-run", "--ppc-account-id", "3"}, "p202 destination campaigns 7"},
		{[]string{"destination", "geo-bids", "7", "--campaign", "Search US", "--dry-run", "--ppc-account-id", "3"}, "p202 destination campaigns 7"},
		{[]string{"destination", "geo-bids", "7", "--campaign", "12345678901234567890", "--dry-run", "--ppc-account-id", "3"}, "p202 destination campaigns 7"},
		{[]string{"destination", "geo-bids", "7", "--campaign", "9001", "--ppc-account-id", "3"}, "--dry-run first"},
		{[]string{"destination", "geo-bids", "7", "--campaign", "9001", "--ppc-account-id", "3", "--plan", "1F0C9A2B7D3E4F50"}, "copy its plan"},
		{[]string{"destination", "geo-bids", "7", "--campaign", "9001", "--ppc-account-id", "3", "--plan", ""}, "Omit --plan"},
		{[]string{"destination", "geo-bids", "7", "--campaign", "9001", "--dry-run"}, "--all-traffic-sources"},
		{[]string{"destination", "geo-bids", "7", "--campaign", "9001", "--ppc-account-id", "3", "--dry-run", "--max-increase", "5"}, "--max-increase 50"},
		{[]string{"destination", "geo-bids", "7", "--campaign", "9001", "--ppc-account-id", "3", "--dry-run", "--level", "planet"}, ""},
		{[]string{"destination", "geo-bids", "7", "--campaign", "9001", "--ppc-account-id", "3", "--dry-run", "--staged"}, "--dry-run previews"},
	} {
		resetAllFlags(destinationGeoBidsCmd)
		_, _, err := executeCommand(c.args...)
		if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), c.hint) {
			t.Errorf("%v: err %v, exit %d, hint %q; want a refusal hinting %q", c.args, err, exitCodeForError(err), hintFor(err), c.hint)
		}
	}
	if len(*calls) != 0 {
		t.Errorf("a refused call reached the server: %v", *calls)
	}
}

// The answers a person acts on carry their next step: preview again after a move, and never apply twice a write that may have landed.
func TestDestinationGeoBidsHintsTheNextStepOnTheServersAnswers(t *testing.T) {
	status, answer := http.StatusOK, ""
	geoBidsServer(t, &status, &answer)
	for _, c := range []struct {
		name   string
		status int
		answer string
		exit   int
		hint   string
		not    string
	}{
		{"moved since the preview", http.StatusConflict,
			`{"error":true,"status":409,"message":"The changes are no longer the ones previewed. Nothing was changed; preview again.","details":{"previewed":"1f0c9a2b7d3e4f50"}}`,
			ExitValidation, "--time-from and --time-to", "already exists"},
		{"waiting for read-back", http.StatusConflict,
			`{"error":true,"status":409,"message":"Previous write pending","details":{"reason":"pending_verification"}}`,
			ExitValidation, "verification_pending", "--time-from"},
		{"campaign busy", http.StatusConflict,
			`{"error":true,"status":409,"message":"Campaign busy","details":{"reason":"campaign_busy"}}`,
			ExitValidation, "Retry with --dry-run", "--time-from"},
		{"may have been made", http.StatusBadGateway,
			`{"error":true,"status":502,"message":"Google Ads took the changes, but the campaign does not show 1 of the 2 as made.","details":{"upstream":"google_ads","reason":"unconfirmed","made":1,"not_shown":1}}`,
			ExitServer, "do not apply again", "run the same command again"},
		{"not reached", http.StatusServiceUnavailable,
			`{"error":true,"status":503,"message":"The changes were not made: timeout. Nothing in the campaign changed, so applying again is safe.","details":{"upstream":"google_ads","reason":"unreachable"}}`,
			ExitServer, "from Google Ads", ""},
		{"Google refused", http.StatusUnprocessableEntity,
			`{"error":true,"status":422,"message":"Validation failed","field_errors":{"google_ads":"Google Ads refused the changes, and none was made: invalid bid modifier"}}`,
			ExitValidation, "nothing in the campaign was changed", "Fix the field"},
		{"a campaign that takes none", http.StatusUnprocessableEntity,
			`{"error":true,"status":422,"message":"Validation failed","field_errors":{"campaign_id":"Campaign Shop is a Performance Max campaign"}}`,
			ExitValidation, "p202 destination campaigns 7", ""},
	} {
		status, answer = c.status, c.answer
		resetAllFlags(destinationGeoBidsCmd)
		_, _, err := executeCommand("destination", "geo-bids", "7", "--campaign", "9001", "--ppc-account-id", "3", "--plan", "1f0c9a2b7d3e4f50")
		if err == nil {
			t.Fatalf("%s: reported as done", c.name)
		}
		hint := hintFor(err)
		if exitCodeForError(err) != c.exit || !strings.Contains(hint, c.hint) || (c.not != "" && strings.Contains(hint, c.not)) {
			t.Errorf("%s: exit %d, hint %q; want exit %d hinting %q", c.name, exitCodeForError(err), hint, c.exit, c.hint)
		}
	}
}

// A 404 from a server that does not list the routes names the upgrade; from one that does, the destination ids.
func TestDestinationGeoBidsPendingPreviewExplainsReadBack(t *testing.T) {
	note := geoBidsNote([]byte(`{"data":{"dry_run":true,"changes":[],"verification_pending":true}}`))
	if !strings.Contains(note, "Run the same command with --dry-run") {
		t.Fatalf("pending preview note = %q", note)
	}
}

func TestDestinationGeoBidsNamesTheUpgradeOnAServerWithoutIt(t *testing.T) {
	for _, advertise := range []bool{false, true} {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			switch {
			case strings.HasSuffix(r.URL.Path, "/capabilities"):
				features := `"staged_writes":true`
				if advertise {
					features += `,"google_ads_geo_bids":true`
				}
				w.Write([]byte(`{"data":{"features":{` + features + `}}}`))
			case strings.HasSuffix(r.URL.Path, "/versions"):
				w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
			default:
				w.WriteHeader(http.StatusNotFound)
				w.Write([]byte(`{"error":true,"status":404,"message":"Not found"}`))
			}
		}))
		tmp := t.TempDir()
		setTestHome(t, tmp)
		writeTestConfig(t, tmp, srv.URL, "test-key")
		for _, args := range [][]string{
			{"destination", "campaigns", "7"},
			{"destination", "geo-bids", "7", "--campaign", "9001", "--ppc-account-id", "3", "--dry-run"},
		} {
			resetAllFlags(destinationGeoBidsCmd)
			_, _, err := executeCommand(args...)
			hint := hintFor(err)
			if upgrade := strings.Contains(hint, "upgrade Prosper202 to 1.9.81"); err == nil || upgrade == advertise {
				t.Errorf("%v advertised %v: err %v, hint %q", args, advertise, err, hint)
			}
		}
		srv.Close()
	}
	resetAllFlags(destinationGeoBidsCmd)
}

func TestDestinationGeoBidsRefusedPreviewOnlyOffersCorrection(t *testing.T) {
	note := geoBidsNote([]byte(strings.Replace(geoBidsPreview, `"accepted":true`, `"accepted":false`, 1)))
	if !strings.Contains(note, "new --dry-run") || strings.Contains(note, "--plan") {
		t.Fatalf("refused preview note = %q", note)
	}
}
