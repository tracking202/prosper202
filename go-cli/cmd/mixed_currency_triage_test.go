package cmd

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// A row that earned in two currencies is served with total_net, epc and roi
// null. Read as 0 it was "break-even", and its income in the account's
// currency less its whole cost a loss.
func TestARowInTwoCurrenciesHasNoProfitToJudge(t *testing.T) {
	rows := `{"data":[
 {"id":5,"name":"mixed","total_clicks":100,"total_click_throughs":100,"total_leads":9,"total_income":10,"total_cost":40,
  "total_net":null,"epc":null,"avg_cpc":0.4,"conv_rate":9,"roi":null,"cpa":4.44,"other_currencies":[{"currency":"USD","conversions":8,"amount":300}]},
 {"id":6,"name":"plain","total_clicks":100,"total_click_throughs":100,"total_leads":2,"total_income":50,"total_cost":10,
  "total_net":40,"epc":0.5,"avg_cpc":0.1,"conv_rate":2,"roi":400,"cpa":5}],"truncated":false}`
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/campaigns/9"):
			_, _ = w.Write([]byte(`{"data":{"aff_campaign_id":9,"aff_campaign_payout":10}}`))
		case strings.HasSuffix(r.URL.Path, "/reports/summary"):
			_, _ = w.Write([]byte(`{"data":{"total_clicks":40,"total_leads":3,"total_income":10,"total_cost":30,"total_net":null},"other_currencies":[{"currency":"USD","conversions":2,"amount":90}]}`))
		case strings.HasSuffix(r.URL.Path, "/reports/breakdown"):
			_, _ = w.Write([]byte(rows))
		default:
			_, _ = w.Write([]byte(`{"data":[]}`))
		}
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	stdout, stderr, err := executeCommand("report", "winners", "--breakdown", "campaign", "--no-attribution-check", "--json")
	if err != nil {
		t.Fatalf("report winners: %v\n%s", err, stderr)
	}
	if got := triageRowsByID(t, stdout); len(got) != 1 || got["6"] == nil {
		t.Errorf("winners = %v, want campaign 6 alone", got)
	}
	if !strings.Contains(stderr, "1 row(s) earned in more than one currency, so their profit is not known") {
		t.Errorf("winners says nothing of the row it could not judge: %s", stderr)
	}

	stdout, stderr, err = executeCommand("campaign", "optimize", "9", "--json")
	if err != nil {
		t.Fatalf("campaign optimize: %v\n%s", err, stderr)
	}
	if !strings.Contains(stderr, "so the profit is not known") || strings.Contains(stderr, "LOSING") || strings.Contains(stderr, "losing money") {
		t.Errorf("campaign optimize judged a profit it cannot know: %s", stderr)
	}
	if strings.Index(stdout, `"plain"`) > strings.Index(stdout, `"mixed"`) {
		t.Errorf("a campaign whose EPC is not known ranks above one whose is: %s", stdout)
	}
}
