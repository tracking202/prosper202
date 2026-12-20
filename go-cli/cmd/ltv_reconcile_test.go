package cmd

import (
	"strings"
	"testing"
)

func TestLtvReconciliationFromCLIAndMCP(t *testing.T) {
	const export = `{"version":1,"profiles":[{"customer_id":42,"events":[]}]}`
	batch := strings.Repeat("a1", 32)
	approved := `{"batch_id":"` + batch + `"}`
	for _, tc := range []struct {
		args                      []string
		method, path, query, body string
	}{
		{[]string{"ltv", "ledger", "42", "--after", "0100", "--limit", "008"}, "GET", "/ltv/customers/42/ledger", "after=100&limit=8", ""},
		{[]string{"ltv", "reconcile", "apply", "--batch", batch, "--limit", "010"}, "POST", "/ltv/revenue/reconcile/apply", "", `{"batch_id":"` + batch + `","limit":10}`},
		{[]string{"ltv", "ledger", "42", "--after", "5", "--limit", "20", "--transaction-id", "a:B"}, "GET", "/ltv/customers/42/ledger", "after=5&limit=20&transaction_id=a%3AB", ""},
		{[]string{"mcp", "call", "ltv_ledger", "--input", `{"customer_id":"42","after":5}`}, "GET", "/ltv/customers/42/ledger", "after=5", ""},
		{[]string{"ltv", "reconcile", "preview", "--export", export}, "POST", "/ltv/revenue/reconcile/preview", "", `{"export":` + export + `}`},
		{[]string{"mcp", "call", "ltv_reconcile_preview", "--read-only", "--input", `{"export":` + export + `}`}, "POST", "/ltv/revenue/reconcile/preview", "", `{"export":` + export + `}`},
		{[]string{"ltv", "reconcile", "apply", "--batch", batch, "--export", export, "--limit", "2"}, "POST", "/ltv/revenue/reconcile/apply", "", `{"batch_id":"` + batch + `","export":` + export + `,"limit":2}`},
		{[]string{"mcp", "call", "ltv_reconcile_receipt", "--input", `{"batch":"` + batch + `"}`}, "GET", "/ltv/revenue/receipts/" + batch, "", ""},
		{[]string{"mcp", "call", "ltv_reconcile_apply", "--input", `{"batch":"` + batch + `"}`}, "POST", "/ltv/revenue/reconcile/apply", "", approved},
	} {
		srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, `{"data":{"outstanding":0}}` })
		if _, _, err := executeCommand(tc.args...); err != nil {
			t.Fatalf("%v: %v", tc.args, err)
		}
		r := srv.only(t)
		if r.Method != tc.method || r.Path != tc.path || r.RawQuery != tc.query {
			t.Fatalf("%v sent %+v", tc.args, r)
		}
		if tc.body != "" {
			assertJSON(t, r.Body, tc.body)
		}
	}
	for _, args := range [][]string{{"ltv", "ledger", "42", "--after", "0x10"}, {"ltv", "reconcile", "apply", "--batch", batch, "--limit", "1_0"}, {"ltv", "ledger", "42", "--limit", "201"}, {"ltv", "reconcile", "apply", "--batch", "bad"}, {"ltv", "reconcile", "apply", "--batch", batch, "--limit", "0"}, {"--staged", "ltv", "reconcile", "apply", "--batch", batch}, {"ltv", "reconcile", "preview", "--export", "{}"}} {
		srv := newLtvServer(t, nil)
		if _, _, err := executeCommand(args...); err == nil || len(srv.seen()) != 0 {
			t.Fatal(args)
		}
	}
}
