package cmd

import (
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"testing"
)

const campaignOverviewJSON = `{"data":[
 {"aff_campaign_id":3,"aff_campaign_name":"Busy","total_clicks":12,"total_leads":1,"total_income":9.5,"total_cost":4,"total_net":5.5,"roi":137.5},
 {"aff_campaign_id":4,"aff_campaign_name":"Quiet","total_clicks":0,"total_leads":0,"total_income":0,"total_cost":0,"total_net":0,"roi":0}],
 "truncated":false,"pagination":{"total":2,"limit":50,"offset":0},"currency":"USD","other_currencies":[]}`

// overviewServer answers GET /campaigns/overview with status and body, and
// returns the queries it was asked with.
func overviewServer(t *testing.T, status int, body string) *[]url.Values {
	t.Helper()
	asked := &[]url.Values{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			_, _ = w.Write([]byte(`{"data":{"features":{}}}`))
		case strings.HasSuffix(r.URL.Path, "/versions"):
			_, _ = w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
		case strings.HasSuffix(r.URL.Path, "/campaigns/overview") && r.Method == http.MethodGet:
			*asked = append(*asked, r.URL.Query())
			w.WriteHeader(status)
			_, _ = w.Write([]byte(body))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL)
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return asked
}

func TestCampaignOverviewSendsWhatWasAsked(t *testing.T) {
	for _, tc := range []struct {
		args []string
		want map[string]string
	}{
		{nil, map[string]string{"period": "last30"}},
		{[]string{"--period", "last7", "--sort", "profit", "--show", "real"},
			map[string]string{"period": "last7", "sort": "total_net", "sort_dir": "DESC", "show": "real"}},
		{[]string{"--time-from", "2026-10-01", "--search", "spring 50%", "--aff-network-id", "1,4", "--sort", "aff_campaign_name", "--limit", "5", "--offset", "10"},
			map[string]string{"time_from": "2026-10-01", "q": "spring 50%", "filter[aff_network_id]": "1,4", "sort": "aff_campaign_name", "sort_dir": "ASC", "limit": "5", "offset": "10"}},
		{[]string{"--sort", "total_clicks", "--sort-dir", "asc"}, map[string]string{"period": "last30", "sort": "total_clicks", "sort_dir": "ASC"}},
	} {
		asked := overviewServer(t, 200, campaignOverviewJSON)
		stdout, _, err := executeCommand(append([]string{"campaign", "overview", "--json"}, tc.args...)...)
		if err != nil {
			t.Fatalf("%v: %v", tc.args, err)
		}
		if !strings.Contains(stdout, `"Quiet"`) {
			t.Errorf("%v: the campaign with no clicks is not in the answer:\n%s", tc.args, stdout)
		}
		if len(*asked) != 1 {
			t.Fatalf("%v: %d requests, want 1", tc.args, len(*asked))
		}
		got := map[string]string{}
		for k, v := range (*asked)[0] {
			got[k] = strings.Join(v, "|")
		}
		if len(got) != len(tc.want) {
			t.Errorf("%v: sent %v, want %v", tc.args, got, tc.want)
		}
		for k, v := range tc.want {
			if got[k] != v {
				t.Errorf("%v: %s = %q, want %q", tc.args, k, got[k], v)
			}
		}
	}
}

func TestCampaignOverviewFailuresSayWhatToDo(t *testing.T) {
	for _, tc := range []struct {
		name          string
		args          []string
		status        int
		body          string
		message, hint string
		asked         int
	}{
		{"a server without it", nil, 404, `{"error":true,"message":"Not found","status":404}`, "Not found", "campaign list --with-stats", 1},
		{"a direction with no field", []string{"--sort-dir", "desc"}, 200, campaignOverviewJSON, "--sort-dir needs --sort", "--sort total_net", 0},
		{"a page too large", []string{"--limit", "501"}, 200, campaignOverviewJSON, "from 1 to 500", "", 0},
		{"an unknown sort", []string{"--sort", "clickz"}, 200, campaignOverviewJSON, "clickz", "", 0},
	} {
		asked := overviewServer(t, tc.status, tc.body)
		stdout, _, err := executeCommand(append([]string{"campaign", "overview", "--json"}, tc.args...)...)
		if err == nil {
			t.Errorf("%s: no error", tc.name)
			continue
		}
		if exitCodeForError(err) != 1 {
			t.Errorf("%s: exit code %d, want 1", tc.name, exitCodeForError(err))
		}
		if !strings.Contains(err.Error(), tc.message) || !strings.Contains(hintFor(err), tc.hint) {
			t.Errorf("%s: error %q, hint %q", tc.name, err, hintFor(err))
		}
		if stdout != "" {
			t.Errorf("%s: stdout is not empty: %s", tc.name, stdout)
		}
		if len(*asked) != tc.asked {
			t.Errorf("%s: %d requests, want %d", tc.name, len(*asked), tc.asked)
		}
	}
}
