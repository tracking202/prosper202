package cmd

import (
	"strings"
	"testing"
)

func TestLtvOfferTestActions(t *testing.T) {
	for _, tc := range []struct {
		args                      []string
		method, path, query, body string
	}{
		{[]string{"discover", "--after", strings.Repeat("a", 64)}, "GET", "", "after=" + strings.Repeat("a", 64), ""},
		{[]string{"discover", "--campaign", "8"}, "GET", "", "campaign=8", ""},
		{[]string{"preview", "--customer-id", "42", "--plan", `{"version":4}`}, "POST", "/preview", "", `{"customer_id":42,"plan":{"version":4}}`},
		{[]string{"publish", "--approval", "approved", "--plan", `{"version":4}`}, "POST", "/publish", "", `{"approval":"approved","plan":{"version":4}}`},
		{[]string{"shown", "--approval", "approved", "--receipt", "signed", "--customer-id", "42", "--consent", "--rendered"}, "POST", "/shown", "", `{"approval":"approved","receipt":"signed","customer_id":42,"consent":true,"rendered":true}`},
		{[]string{"shown", "--approval", "approved", "--receipt", "signed", "--customer-id", "42", "--consent", "--rendered=false"}, "POST", "/shown", "", `{"approval":"approved","receipt":"signed","customer_id":42,"consent":true,"rendered":false}`},
		{[]string{"shown", "--approval", "approved", "--receipt", "signed", "--customer-id", "42"}, "POST", "/shown", "", `{"approval":"approved","receipt":"signed","customer_id":42,"consent":false,"rendered":false}`},
		{[]string{"report", "--approval", "approved", "--decision", "opaque", "--after", "43", "--limit", "1"}, "GET", "/report", "after=43&approval=approved&decision=opaque&limit=1", ""},
		{[]string{"pause", "--approval", "approved"}, "POST", "/pause", "", `{"approval":"approved"}`},
	} {
		t.Run(tc.args[0], func(t *testing.T) {
			s := newLtvServer(t, nil)
			if _, _, err := executeCommand(append([]string{"ltv", "offer-tests"}, tc.args...)...); err != nil {
				t.Fatal(err)
			}
			r := s.only(t)
			if r.Method != tc.method || r.Path != "/ltv/offer-tests"+tc.path || r.RawQuery != tc.query {
				t.Fatalf("wrong request %+v", r)
			}
			if tc.body != "" {
				assertJSON(t, r.Body, tc.body)
			}
		})
	}
}

func TestLtvOfferTestInputRefusals(t *testing.T) {
	s := newLtvServer(t, nil)
	for _, args := range [][]string{{"discover", "--after", "bad"}, {"discover", "--after", ""}, {"preview", "--plan", "[]"}, {"preview", "--plan", "{}", "--file", "missing"}, {"publish", "--plan", "{}"}, {"shown", "--approval", "test", "--receipt", "r"}, {"shown", "--approval", "approved", "--receipt", "signed", "--customer-id", "42", "--consent"}, {"report"}, {"pause", "--approval", "test", "--staged"}} {
		if _, _, err := executeCommand(append([]string{"ltv", "offer-tests"}, args...)...); err == nil {
			t.Fatalf("accepted %v", args)
		}
	}
	if len(s.seen()) != 0 {
		t.Fatal(s.seen())
	}
}

func TestLtvOfferTestDiscoveryMCP(t *testing.T) {
	s := newLtvServer(t, nil)
	cursor := strings.Repeat("a", 64)
	if _, stderr, err := mcpExecute(t, "mcp", "call", "offer_test_discover", "--input", `{"after":"`+cursor+`","campaign":"8"}`); err != nil {
		t.Fatal(err, stderr)
	}
	if r := s.only(t); r.RawQuery != "after="+cursor+"&campaign=8" {
		t.Fatal(r)
	}
}
