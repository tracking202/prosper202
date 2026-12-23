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

// attributionServer answers the model list with models and everything else
// with answer, recording the last such request.
func attributionServer(t *testing.T, models, answer string) (query *url.Values, body *map[string]interface{}) {
	t.Helper()
	query, body = &url.Values{}, &map[string]interface{}{}
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		if strings.HasSuffix(r.URL.Path, "/attribution/models") {
			_, _ = w.Write([]byte(models))
			return
		}
		*query = r.URL.Query()
		if raw, _ := io.ReadAll(r.Body); len(raw) > 0 {
			if err := json.Unmarshal(raw, body); err != nil {
				t.Errorf("body is not JSON: %s", raw)
			}
			w.WriteHeader(http.StatusCreated)
		}
		_, _ = w.Write([]byte(answer))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return query, body
}

const twoFirstTouchModels = `{"data":[
	{"model_id":4,"model_name":"Old first","model_type":"first_touch","status":"inactive"},
	{"model_id":5,"model_name":"New first","model_type":"first_touch","status":"active","recompute_pending":true},
	{"model_id":6,"model_name":"First","model_type":"first_touch","status":"active","recompute_pending":false},
	{"model_id":7,"model_name":"First again","model_type":"first_touch","status":"active","recompute_pending":false}]}`

func TestAModelTypeStandsForItsFirstActiveModel(t *testing.T) {
	query, _ := attributionServer(t, twoFirstTouchModels, `{"data":[],"meta":{}}`)
	_, stderr, err := executeCommand("attribution", "breakdown", "--model", "first_touch", "--compare-model", "9", "--table")
	if err != nil {
		t.Fatal(err)
	}
	if query.Get("model_id") != "6" || query.Get("compare_model_id") != "9" {
		t.Errorf("sent %v, want model 6 (4 is inactive, 5 still computing) against 9", *query)
	}
	if want := "--model first_touch is model 6 (First), one of 3 active first_touch models (ids 5, 6, 7)"; !strings.Contains(stderr, want) {
		t.Errorf("stderr = %q, want %q", stderr, want)
	}

	stdout, stderr, err := executeCommand("attribution", "breakdown", "--compare-model", "First-Touch", "--json")
	if err != nil {
		t.Fatal(err)
	}
	var answer struct{ Note string }
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil || !strings.Contains(answer.Note, "model 6") || stderr != "" {
		t.Errorf("--json: note %q, stderr %q, err %v; want the note in the answer", answer.Note, stderr, err)
	}

	_, body := attributionServer(t, twoFirstTouchModels, `{"data":{"export_id":1}}`)
	if _, stderr, err = executeCommand("attribution", "export", "create", "--model", "first_touch", "--table"); err != nil {
		t.Fatal(err)
	}
	if (*body)["model_id"] != float64(6) || !strings.Contains(stderr, "model 6 (First)") {
		t.Errorf("export sent %v with stderr %q, want the number 6 and the note", *body, stderr)
	}
}

func TestAModelTypeWithNoActiveModelSaysHowToGetOne(t *testing.T) {
	for _, tc := range []struct{ models, hint string }{
		{`{"data":[]}`, "`p202 attribution model create --model-name \"First touch\" --model-type first_touch`"},
		{`{"data":[{"model_id":4,"model_type":"first_touch","status":"inactive"}]}`, "`p202 attribution model update 4 --status active`"},
		// A server that ignored ?type= must not have another type's model taken for it.
		{`{"data":[{"model_id":1,"model_type":"last_touch","status":"active"}]}`, "attribution model create"},
	} {
		for _, args := range [][]string{{"attribution", "breakdown"}, {"attribution", "export", "create"}} {
			attributionServer(t, tc.models, `{"data":[]}`)
			_, _, err := executeCommand(append(args, "--model", "first_touch")...)
			if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), "no active first_touch model") {
				t.Errorf("%v: err = %v, exit %d", args, err, exitCodeForError(err))
			}
			if hint := hintFor(err); !strings.Contains(hint, tc.hint) {
				t.Errorf("%v: hint = %q, want %q", args, hint, tc.hint)
			}
		}
	}
	attributionServer(t, `{"data":[{"model_id":3,"model_type":"linear","status":"active"}]}`, `{"data":[]}`)
	if _, _, err := executeCommand("attribution", "breakdown", "--model", "3", "--compare-model", "linear"); err == nil || !strings.Contains(err.Error(), "both are model 3") {
		t.Errorf("a type that is the other model: err = %v", err)
	}
}

func TestAttributionRangesTakeDatesAndSeconds(t *testing.T) {
	for _, args := range [][]string{{"attribution", "breakdown"}, {"attribution", "journeys"}, {"attribution", "journeys", "list"}} {
		query, _ := attributionServer(t, `{"data":[]}`, `{"data":[]}`)
		if _, _, err := executeCommand(append(args, "--time-from", "2026-10-01", "--time-to", "1790000000")...); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
		if query.Get("time_from") != "2026-10-01" || query.Get("time_to") != "1790000000" {
			t.Errorf("%v sent %v", args, *query)
		}
	}
	_, body := attributionServer(t, `{"data":[]}`, `{"data":{"export_id":1}}`)
	if _, _, err := executeCommand("attribution", "export", "create", "--time-from", "2026-10-01T09:30:00Z", "--time-to", "1790000000"); err != nil {
		t.Fatal(err)
	}
	if (*body)["time_from"] != "2026-10-01T09:30:00Z" || (*body)["time_to"] != float64(1790000000) {
		t.Errorf("export sent %v, want the time as text and the seconds as a number", *body)
	}

	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, _ *http.Request) {
		w.WriteHeader(http.StatusUnprocessableEntity)
		_, _ = w.Write([]byte(`{"error":true,"message":"Invalid time_from","status":422,"field_errors":{"time_from":"Unix time in seconds, as a JSON number"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	_, _, err := executeCommand("attribution", "export", "create", "--time-from", "2026-10-01")
	if hint := hintFor(err); !strings.Contains(hint, "dates need 1.9.83") {
		t.Errorf("an older server's refusal: hint = %q", hint)
	}
}

const sortableBreakdown = `{"data":[
	{"key":"1","name":"beta","attributed_revenue":"90.00000","roi":null,"compare_attributed_revenue":"5.00000"},
	{"key":"2","name":null,"attributed_revenue":"80.00000","roi":12.5,"compare_attributed_revenue":"100.00000"},
	{"key":"10","name":"Alpha","attributed_revenue":"70.00000","roi":-50,"compare_attributed_revenue":"9.00000"}],
	"truncated":false,"totals":{"attributed_revenue":"240.00000"},"meta":{"groups":3,"limit":1000,"offset":0}}`

func TestABreakdownSortsBeforeItCutsTheRows(t *testing.T) {
	keys := func(args ...string) (string, string) {
		t.Helper()
		query, _ := attributionServer(t, `{"data":[]}`, sortableBreakdown)
		stdout, _, err := executeCommand(append([]string{"attribution", "breakdown", "--compare-model", "4", "--json"}, args...)...)
		if err != nil {
			t.Fatalf("%v: %v", args, err)
		}
		if query.Get("limit") != "1000" || query.Has("offset") || query.Has("sort") {
			t.Errorf("%v sent %v, want the largest page and no sort", args, *query)
		}
		var answer struct {
			Data      []struct{ Key string }
			Truncated bool
			Note      string
		}
		if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
			t.Fatal(err)
		}
		var got []string
		for _, r := range answer.Data {
			got = append(got, r.Key)
		}
		line := strings.Join(got, ",")
		if answer.Truncated {
			line += " more"
		}
		return line, answer.Note
	}
	for _, tc := range []struct {
		want string
		args []string
	}{
		// As text 9 is over 100 and 5: the figures are compared as numbers.
		{"2,10,1", []string{"--sort", "compare_attributed_revenue"}},
		{"1,10,2", []string{"--sort", "compare_revenue", "--sort-dir", "asc"}},
		{"2,10,1", []string{"--sort", "roi"}},
		{"10,2,1", []string{"--sort", "roi", "--sort-dir", "ASC"}},
		{"10,1,2", []string{"--sort", "name"}},
		{"10,2,1", []string{"--sort", "key", "--sort-dir", "desc"}},
		{"2 more", []string{"--sort", "compare_attributed_revenue", "--limit", "1"}},
		{"10 more", []string{"--sort", "compare_attributed_revenue", "--limit", "1", "--offset", "1"}},
		{"1", []string{"--sort", "compare_attributed_revenue", "--limit", "1", "--offset", "2"}},
		{"", []string{"--sort", "cost", "--offset", "7"}},
	} {
		got, note := keys(tc.args...)
		if got != tc.want || note != "" {
			t.Errorf("%v = %q (note %q), want %q and no note", tc.args, got, note, tc.want)
		}
	}
}

func TestASortThatCouldNotSeeEveryRowSaysSo(t *testing.T) {
	attributionServer(t, `{"data":[]}`, strings.Replace(sortableBreakdown, `"groups":3`, `"groups":2300`, 1))
	_, stderr, err := executeCommand("attribution", "breakdown", "--sort", "cost", "--table")
	if err != nil {
		t.Fatal(err)
	}
	if want := "Note: Only the 3 rows with the most attributed revenue were sorted, of 2300"; !strings.Contains(stderr, want) {
		t.Errorf("stderr = %q, want %q", stderr, want)
	}
}

func TestKeysThatMatchNothingSayTheyAreIds(t *testing.T) {
	attributionServer(t, `{"data":[]}`, `{"data":[],"meta":{"groups":0}}`)
	_, stderr, err := executeCommand("attribution", "breakdown", "--group-by", "c1", "--keys", "summer-video", "--table")
	if err != nil || !strings.Contains(stderr, "the readable value is in name") {
		t.Errorf("err %v, stderr %q", err, stderr)
	}
}

func TestATrafficSourceNarrowsTheBreakdown(t *testing.T) {
	query, _ := attributionServer(t, `{"data":[]}`, `{"data":[]}`)
	// --traffic-source is the UI's word for the same flag.
	if _, _, err := executeCommand("attribution", "breakdown", "--group-by", "c1", "--traffic-source", "3", "--traffic-source-account", "8"); err != nil {
		t.Fatal(err)
	}
	if query.Get("ppc_network_id") != "3" || query.Get("ppc_account_id") != "8" {
		t.Errorf("sent %v", *query)
	}

	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, _ *http.Request) {
		w.WriteHeader(http.StatusUnprocessableEntity)
		_, _ = w.Write([]byte(`{"error":true,"message":"Unknown parameter(s): ppc_network_id","status":422,"field_errors":{"ppc_network_id":"Not a parameter"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	_, _, err := executeCommand("attribution", "breakdown", "--ppc-network-id", "3")
	if hint := hintFor(err); !strings.Contains(hint, "1.9.83") || !strings.Contains(hint, "--ppc-network-id") {
		t.Errorf("an older server's refusal: hint = %q", hint)
	}
}

func TestJourneysListAsksOnceForASourcesSales(t *testing.T) {
	query, _ := attributionServer(t, `{"data":[]}`, `{"data":[{"conv_id":9,"touches":2,"source_touches":1}],"truncated":false}`)
	stdout, stderr, err := executeCommand("attribution", "journeys", "list", "--touched-by", "ppc-account:12", "--limit", "5", "--table")
	if err != nil {
		t.Fatal(err)
	}
	if query.Encode() != "limit=5&ppc_account_id=12" || !strings.Contains(stdout, "9") {
		t.Errorf("sent %q, printed %q", query.Encode(), stdout)
	}
	if !strings.Contains(stderr, "1 in the last 30 days; --period alltime") {
		t.Errorf("a short answer over the default range: stderr = %q", stderr)
	}
	if out, _, err := executeCommand("attribution", "journeys", "list", "--touched-by", "ppc_network:2", "-q"); err != nil || strings.TrimSpace(out) != "9" {
		t.Errorf("-q = %q, %v; want the conversion ids", out, err)
	}
	if query.Get("ppc_network_id") != "2" || query.Has("ppc_account_id") {
		t.Errorf("ppc_network:2 sent %v", *query)
	}

	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, _ *http.Request) {
		w.WriteHeader(http.StatusNotFound)
		_, _ = w.Write([]byte(`{"error":true,"message":"Not found","status":404}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	_, _, err = executeCommand("attribution", "journeys", "list")
	if hint := hintFor(err); !strings.Contains(hint, "p202 attribution journey <conv_id>") {
		t.Errorf("an older server: hint = %q", hint)
	}
}
