package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// `analytics` filters its rows as `report breakdown`, which it is short for, does.
func TestAnalyticsFiltersItsRowsLikeReportBreakdown(t *testing.T) {
	const rows = `{"data":[
		{"id":1,"name":"a","total_clicks":100,"total_leads":0,"total_cost":50,"roi":-100},
		{"id":2,"name":"b","total_clicks":100,"total_leads":3,"total_cost":5,"roi":40},
		{"id":3,"name":"c","total_clicks":2,"total_leads":1,"total_cost":30,"roi":-10}],"truncated":true,"limit":3,"offset":0}`
	requests := 0
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		requests++
		_, _ = w.Write([]byte(rows))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	for flags, want := range map[string]string{
		"--having roi<0":                 "1,3",
		"--min-cost 20 --min-clicks 10":  "1",
		"--zero-leads":                   "1",
		"--having leads>0 --min-cost 20": "3",
	} {
		var got [2]string
		for i, base := range [][]string{{"analytics", "--group-by", "campaign"}, {"report", "breakdown", "--breakdown", "campaign"}} {
			out, _, err := executeCommand(append(append(base, "--json"), strings.Fields(flags)...)...)
			if err != nil {
				t.Fatalf("%v %s: %v", base, flags, err)
			}
			var answer struct {
				Data []struct{ ID json.Number }
				Note string
			}
			if err := json.Unmarshal([]byte(out), &answer); err != nil {
				t.Fatal(err)
			}
			var ids []string
			for _, r := range answer.Data {
				ids = append(ids, r.ID.String())
			}
			got[i] = strings.Join(ids, ",")
			if !strings.Contains(answer.Note, "filter only the rows read") {
				t.Errorf("%v %s: a filtered page with rows after it says nothing: %q", base, flags, answer.Note)
			}
		}
		if got[0] != want || got[1] != want {
			t.Errorf("%s: analytics %q, report breakdown %q, want %q", flags, got[0], got[1], want)
		}
	}

	requests = 0
	for flags, want := range map[string]string{
		"--having roi": "--having", "--having nope>1": "--having names", "--zero-leads --split-at 2026-10-01 --days 400": "--split-at compares every row",
	} {
		_, _, err := executeCommand(append([]string{"analytics", "--group-by", "campaign"}, strings.Fields(flags)...)...)
		if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), want) || hintFor(err) == "" {
			t.Errorf("%s: %v (hint %q)", flags, err, hintFor(err))
		}
	}
	if requests != 0 {
		t.Errorf("a filter that cannot run made %d requests", requests)
	}
}
