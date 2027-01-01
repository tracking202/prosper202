package cmd

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// refusedSalesAnswerJSON is GET /reports/refused-sales's answer as RefusedSalesController writes it.
const refusedSalesAnswerJSON = `{"data":[{"day":"2026-12-23","aff_campaign_id":null,"aff_campaign_name":null,"currency":"USD","sales":3,"without_amount":3,"amount":0},` +
	`{"day":"2026-12-23","aff_campaign_id":12,"aff_campaign_name":"Offer A","currency":"USD","sales":11,"without_amount":0,"amount":620}],` +
	`"totals":[{"currency":"USD","sales":14,"without_amount":3,"amount":620},{"currency":null,"sales":1,"without_amount":1,"amount":0}],` +
	`"window":{"from_day":"2026-12-01","to_day":"2026-12-24","timezone":"UTC"},"truncated":true}`

// refusedSalesServer answers the report with status and body, and records what was asked of it.
func refusedSalesServer(t *testing.T, status int, body, features string) *[]string {
	t.Helper()
	var asked []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			_, _ = w.Write([]byte(`{"data":{"features":{` + features + `}}}`))
		case strings.HasSuffix(r.URL.Path, "/versions"):
			_, _ = w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
		case strings.HasSuffix(r.URL.Path, "/reports/refused-sales"):
			asked = append(asked, r.URL.Query().Encode())
			w.WriteHeader(status)
			_, _ = w.Write([]byte(body))
		default:
			t.Errorf("unexpected request %s", r.URL)
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return &asked
}

func TestRefusedSalesSendsItsFlagsAndSaysTheTotals(t *testing.T) {
	asked := refusedSalesServer(t, http.StatusOK, refusedSalesAnswerJSON, `"report_refused_sales":true`)
	stdout, stderr, err := executeCommand("report", "refused-sales", "--period", "last30", "--aff-campaign-id", "12", "--limit", "2")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	if want := "aff_campaign_id=12&limit=2&period=last30"; len(*asked) != 1 || (*asked)[0] != want {
		t.Errorf("asked %v, want %q", *asked, want)
	}
	if !strings.Contains(stdout, "Offer A") {
		t.Errorf("the table has no campaign:\n%s", stdout)
	}
	for _, want := range []string{
		"Sales from visitors who refused tracking: 14, 620 USD (3 with no amount)\n",
		"Sales from visitors who refused tracking: 1 (1 with no amount)\n",
		"only the newest 2 rows are listed",
		"no ad or traffic source can be credited with them",
	} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr does not say %q:\n%s", want, stderr)
		}
	}

	stdout, stderr, err = executeCommand("report", "refused-sales", "--time-from", "2026-12-01", "--time-to", "2026-12-24", "--json")
	if err != nil || stderr != "" || !strings.Contains(stdout, `"totals"`) {
		t.Errorf("--json: %v, stderr %q, stdout:\n%s", err, stderr, stdout)
	}
	if want := "time_from=2026-12-01&time_to=2026-12-24"; len(*asked) != 2 || (*asked)[1] != want {
		t.Errorf("asked %v, want %q last", *asked, want)
	}
}

func TestRefusedSalesRefusesABadLimitAndSaysUpgradeWhereItIsMissing(t *testing.T) {
	asked := refusedSalesServer(t, http.StatusNotFound, `{"error":{"message":"Not found","code":404}}`, ``)
	for _, limit := range []string{"0", "5001", "1e2", "ten"} {
		_, _, err := executeCommand("report", "refused-sales", "--limit", limit)
		if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "--limit") {
			t.Errorf("--limit %s: %v (exit %d, hint %q)", limit, err, exitCodeForError(err), hintFor(err))
		}
	}
	if len(*asked) != 0 {
		t.Errorf("asked %v before refusing", *asked)
	}
	_, _, err := executeCommand("report", "refused-sales")
	if err == nil {
		t.Fatal("a 404 was not an error")
	}
	if hint := hintFor(err); !strings.Contains(hint, "features.report_refused_sales") || !strings.Contains(hint, "upgrade") {
		t.Errorf("hint %q does not say to upgrade", hint)
	}
}
