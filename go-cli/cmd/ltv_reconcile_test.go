package cmd

import (
	"encoding/json"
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
		{[]string{"mcp", "call", "ltv_ledger", "--read-only", "--input", `{"customer_id":"42","transaction_id":"order-71"}`}, "GET", "/ltv/customers/42/ledger", "transaction_id=order-71", ""},
		{[]string{"mcp", "call", "ltv_ledger", "--input", `{"customer_id":"42","transaction_id":"a:B +/7"}`}, "GET", "/ltv/customers/42/ledger", "transaction_id=a%3AB+%2B%2F7", ""},
		{[]string{"mcp", "call", "ltv_ledger", "--input", `{"customer_id":"42","transaction_id":"00123"}`}, "GET", "/ltv/customers/42/ledger", "transaction_id=00123", ""},
		{[]string{"mcp", "call", "ltv_ledger", "--input", `{"customer_id":"42","after":5}`}, "GET", "/ltv/customers/42/ledger", "after=5", ""},
		{[]string{"ltv", "reconcile", "preview", "--export", export}, "POST", "/ltv/revenue/reconcile/preview", "", `{"export":` + export + `}`},
		{[]string{"mcp", "call", "ltv_reconcile_preview", "--read-only", "--input", `{"export":` + export + `}`}, "POST", "/ltv/revenue/reconcile/preview", "", `{"export":` + export + `}`},
		{[]string{"ltv", "reconcile", "apply", "--batch", batch, "--export", export, "--limit", "2"}, "POST", "/ltv/revenue/reconcile/apply", "", `{"batch_id":"` + batch + `","export":` + export + `,"limit":2}`},
		{[]string{"mcp", "call", "ltv_reconcile_receipt", "--input", `{"batch":"` + batch + `"}`}, "GET", "/ltv/revenue/receipts/" + batch, "", ""},
		{[]string{"mcp", "call", "ltv_reconcile_apply", "--input", `{"batch":"` + batch + `"}`}, "POST", "/ltv/revenue/reconcile/apply", "", approved},
	} {
		srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, `{"data":{"outstanding":0}}` })
		pinFixture(t, srv.URL)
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
	for _, args := range [][]string{
		{"mcp", "call", "ltv_ledger", "--input", `{"customer_id":"order-71","transaction_id":"123"}`},
		{"mcp", "call", "ltv_ledger", "--input", `{"customer_id":"42","transaction_id":"   "}`},
		{"ltv", "ledger", "42", "--transaction-id", strings.Repeat("a", 256)},
		{"ltv", "ledger", "42", "--after", "0x10"}, {"ltv", "reconcile", "apply", "--batch", batch, "--limit", "1_0"}, {"ltv", "ledger", "42", "--limit", "201"}, {"ltv", "reconcile", "apply", "--batch", "bad"}, {"ltv", "reconcile", "apply", "--batch", batch, "--limit", "0"}, {"--staged", "ltv", "reconcile", "apply", "--batch", batch}, {"ltv", "reconcile", "preview", "--export", "{}"}} {
		srv := newLtvServer(t, nil)
		if _, _, err := executeCommand(args...); err == nil || len(srv.seen()) != 0 {
			t.Fatal(args)
		}
	}
}

// A review names a customer's MRR in other currencies in every format.
func TestLtvReviewShowsOtherCurrencies(t *testing.T) {
	const others = `"other_currencies":[{"currency":"USD","mrr":5}]`
	for _, mode := range []string{"--json", "--ndjson", "--csv", "table", "mcp"} {
		srv := newLtvServer(t, func(ltvRequest) (int, string) {
			return 200, `{"data":{"outstanding":0,"profiles":[{"status":"matched","customer_id":42,"mrr":20,"currency":"EUR",` + others + `}]}}`
		})
		pinFixture(t, srv.URL)
		args := []string{"ltv", "reconcile", "receipt", "--batch", strings.Repeat("a1", 32), mode}
		if mode == "table" {
			args = args[:len(args)-1]
		}
		if mode == "mcp" {
			args = []string{"mcp", "call", "ltv_reconcile_receipt", "--input", `{"batch":"` + strings.Repeat("a1", 32) + `"}`}
		}
		out, _, err := executeCommand(args...)
		if err != nil {
			t.Fatal(err)
		}
		plain := strings.NewReplacer(" ", "", "\n", "", `""`, `"`).Replace(out)
		if !strings.Contains(plain, others) {
			t.Errorf("%s left out the other currencies: %s", mode, out)
		}
	}
}

func TestLtvLedgerFollowsExactBigintCursor(t *testing.T) {
	for _, mode := range []string{"--json", "--ndjson", "mcp", "table", "--csv"} {
		t.Run(mode, func(t *testing.T) {
			after := "9007199254740992"
			for _, id := range []string{"9007199254740993", "9007199254740994", "9007199254740995", "9007199254740996"} {
				next := id
				if id == "9007199254740996" {
					next = "null"
				}
				page := `{"data":{"customer_id":7,"events":[{"event_id":` + id + `}],"next_after":` + next + `}}`
				srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, page })
				args := []string{"ltv", "ledger", "7", "--after", after, "--limit", "1", mode}
				if mode == "table" {
					args = args[:len(args)-1]
				}
				if mode == "mcp" {
					args = []string{"mcp", "call", "ltv_ledger", "--input", `{"customer_id":"7","after":` + after + `,"limit":1}`}
				}
				out, _, err := executeCommand(args...)
				if err != nil {
					t.Fatal(err)
				}
				if got := srv.only(t).RawQuery; got != "after="+after+"&limit=1" {
					t.Fatal(got)
				}
				if mode == "table" || mode == "--csv" {
					if !strings.Contains(out, id) {
						t.Fatalf("missing event %s: %s", id, out)
					}
					_, cursor, ok := strings.Cut(out, "next_after:")
					if mode == "--csv" {
						_, cursor, ok = strings.Cut(out, "next_after,")
					}
					if !ok || next != "null" && strings.TrimSpace(cursor) != next {
						t.Fatalf("lost cursor %s: %s", next, out)
					}
					after = strings.TrimSpace(cursor)
					continue
				}
				var doc map[string]json.RawMessage
				if err := json.Unmarshal([]byte(out), &doc); err != nil {
					t.Fatal(err)
				}
				if mode != "--ndjson" {
					if err := json.Unmarshal(doc["data"], &doc); err != nil {
						t.Fatal(err)
					}
				}
				var events []map[string]json.RawMessage
				if json.Unmarshal(doc["events"], &events) != nil || len(events) != 1 || string(events[0]["event_id"]) != id || string(doc["next_after"]) != next {
					t.Fatalf("lost event or cursor %s: %s", id, out)
				}
				after = string(doc["next_after"])
			}
		})
	}
}
