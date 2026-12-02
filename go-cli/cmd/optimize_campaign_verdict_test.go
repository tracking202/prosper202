package cmd

import (
	"net/http"
	"net/http/httptest"
	"regexp"
	"strings"
	"testing"
)

// TestCampaignOptimizeCallsOnlyAGainProfitable holds `campaign optimize`'s verdict to what the window shows. It read
// net >= 0 as PROFITABLE, so a campaign with no clicks, no sales and no cost, or whose clicks no cost was recorded
// for, was called profitable and the advice was to scale it. The MCP tool campaign_optimize prints the same lines.
func TestCampaignOptimizeCallsOnlyAGainProfitable(t *testing.T) {
	cases := []struct {
		name, summary, verdict, advice string
	}{
		{"nothing", `{"total_clicks":0,"total_leads":0,"total_income":0,"total_cost":0}`, "NO DATA", "nothing to judge"},
		{"clicks, no sales, no cost", `{"total_clicks":40,"total_leads":0,"total_income":0,"total_cost":0}`, "NO COST RECORDED", "nothing says whether"},
		{"sales, no cost", `{"total_clicks":40,"total_leads":2,"total_income":20,"total_cost":0}`, "NO COST RECORDED", "profit is unknown"},
		{"even", `{"total_clicks":40,"total_leads":2,"total_income":20,"total_cost":20}`, "BREAK-EVEN", "neither scale nor cut"},
		{"gain", `{"total_clicks":40,"total_leads":2,"total_income":20,"total_cost":5}`, "PROFITABLE", "scale the winning sources"},
		{"loss", `{"total_clicks":40,"total_leads":1,"total_income":10,"total_cost":30}`, "LOSING", "losing money"},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
				switch {
				case strings.HasSuffix(r.URL.Path, "/campaigns/9"):
					_, _ = w.Write([]byte(`{"data":{"aff_campaign_id":9,"aff_campaign_payout":10}}`))
				case strings.HasSuffix(r.URL.Path, "/reports/summary"):
					_, _ = w.Write([]byte(`{"data":` + tc.summary + `}`))
				default:
					_, _ = w.Write([]byte(`{"data":[]}`))
				}
			}))
			defer srv.Close()
			tmp := t.TempDir()
			setTestHome(t, tmp)
			writeTestConfig(t, tmp, srv.URL, "test-key")
			_, stderr, err := executeCommand("campaign", "optimize", "9", "--json")
			if err != nil {
				t.Fatalf("campaign optimize: %v\n%s", err, stderr)
			}
			pl := regexp.MustCompile(`(?m)^P&L: .*$`).FindString(stderr)
			if !strings.HasSuffix(pl, "("+tc.verdict+")") {
				t.Errorf("P&L line %q: want verdict %s", pl, tc.verdict)
			}
			rec := regexp.MustCompile(`(?m)^Recommendation: .*$`).FindString(stderr)
			if !strings.Contains(rec, tc.advice) {
				t.Errorf("recommendation %q: want it to say %q", rec, tc.advice)
			}
			if tc.verdict != "PROFITABLE" && strings.Contains(rec, "scale the winning") {
				t.Errorf("%s: %q still says to scale", tc.name, rec)
			}
		})
	}
}
