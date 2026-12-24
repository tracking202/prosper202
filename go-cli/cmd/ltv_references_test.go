package cmd

import (
	"strings"
	"testing"
)

func ltvFillArgs(extra ...string) []string {
	return append([]string{"ltv", "references", "fill", "812", "--customer-id", "42", "--idempotency-key", "INV-1",
		"--event-type", "purchase", "--amount", "49.95", "--currency", "usd", "--occurred-at", "1764000000",
		"--reason", "June export"}, extra...)
}

func TestLtvReferencesSendWhatTheServerChecks(t *testing.T) {
	const stated = `"customer_id":42,"idempotency_key":"INV-1","event_type":"purchase","amount":49.95,"currency":"USD","occurred_at":1764000000,"reason":"June export"`
	for _, tc := range []struct {
		args                      []string
		method, path, query, body string
	}{
		{[]string{"ltv", "references", "missing"}, "GET", "/ltv/revenue/missing-references", "", ""},
		{[]string{"ltv", "references", "missing", "--after", "9007199254740993", "--limit", "20", "--customer-id", "42", "--source", "api"},
			"GET", "/ltv/revenue/missing-references", "after=9007199254740993&customer_id=42&limit=20&source=api", ""},
		{[]string{"ltv", "references", "show", "812"}, "GET", "/ltv/revenue/812/references", "", ""},
		{ltvFillArgs("--transaction-id", "pi_77"), "POST", "/ltv/revenue/812/references", "", `{` + stated + `,"transaction_id":"pi_77"}`},
		{ltvFillArgs("--external-ref", "pi_7", "--dry-run"), "POST", "/ltv/revenue/812/references", "dry_run=1", `{` + stated + `,"external_ref":"pi_7"}`},
		// A preview is a read, so --staged neither stops nor stamps it.
		{ltvFillArgs("--transaction-id", "pi_77", "--dry-run", "--staged"), "POST", "/ltv/revenue/812/references", "dry_run=1", `{` + stated + `,"transaction_id":"pi_77"}`},
	} {
		srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, `{"data":{"status":"filled"}}` })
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
}

func TestLtvReferencesRefuseBeforeSending(t *testing.T) {
	for _, tc := range []struct {
		says string
		args []string
	}{
		{"--transaction-id, --external-ref or both", ltvFillArgs()},
		{"--customer-id, --event-type, --amount, --currency, --occurred-at, --reason required", []string{"ltv", "references", "fill", "812", "--transaction-id", "pi_1"}},
		{`starts with "void:"`, ltvFillArgs("--transaction-id", "VOID:x")},
		{"no space at either end", ltvFillArgs("--external-ref", " pi_1")},
		{"given an empty value", ltvFillArgs("--transaction-id", "")},
		{"--amount must be a plain decimal", ltvFillArgs("--transaction-id", "pi_1", "--amount", "ten")},
		{"--occurred-at must be a unix time", ltvFillArgs("--transaction-id", "pi_1", "--occurred-at", "2026-12-11")},
		{"--currency must be", ltvFillArgs("--transaction-id", "pi_1", "--currency", "dollars")},
		{"--reason must be", ltvFillArgs("--transaction-id", "pi_1", "--reason", strings.Repeat("x", 256))},
		{"--limit must be 1 to 200", []string{"ltv", "references", "missing", "--limit", "201"}},
		{"invalid", []string{"ltv", "references", "show", "INV-1"}},
	} {
		srv := newLtvServer(t, nil)
		_, _, err := executeCommand(tc.args...)
		if err == nil || !strings.Contains(err.Error(), tc.says) || exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("%v: err %v, exit %d, hint %q", tc.args, err, exitCodeForError(err), hintFor(err))
		}
		if len(srv.seen()) != 0 {
			t.Errorf("%v was sent", tc.args)
		}
	}
}

func TestLtvReferencesConflictSaysToReadTheEventAgain(t *testing.T) {
	for status, hint := range map[int]string{409: "p202 ltv references show 812", 404: "p202 ltv references missing"} {
		newLtvServer(t, func(ltvRequest) (int, string) { return status, `{"message":"amount differs"}` })
		_, _, err := executeCommand(ltvFillArgs("--transaction-id", "pi_1")...)
		if err == nil || !strings.Contains(hintFor(err), hint) {
			t.Errorf("%d: %v, hint %q", status, err, hintFor(err))
		}
	}
}
