package cmd

import (
	"strings"
	"testing"
)

func TestOfferPoolWorkflow(t *testing.T) {
	const policy = `{"pools":[{"id":"shop","name":"Shop","campaigns":[8]}],"offers":[]}`
	cases := []struct {
		args                      []string
		method, path, query, body string
	}{
		{[]string{"ltv", "offer-pools", "compare", "--after", "7", "--limit", "2", "--revision", "0"}, "POST", "/ltv/offer-pools/compare", "", `{"after":7,"limit":2,"revision":0}`},
		{[]string{"mcp", "call", "offer_pools_compare", "--read-only", "--input", `{"policy":` + policy + "}"}, "POST", "/ltv/offer-pools/compare", "", `{"policy":` + policy + "}"},
		{[]string{"ltv", "offer-pools", "show"}, "GET", "/ltv/offer-pools", "", ""},
		{[]string{"ltv", "offer-pools", "preview", "--customer-id", "42", "--pool", "shop", "--policy", policy}, "POST", "/ltv/offer-pools/preview", "", `{"customer_id":42,"pool":"shop","policy":` + policy + "}"},
		{[]string{"ltv", "offer-pools", "apply", "--revision", "0", "--policy", policy}, "PUT", "/ltv/offer-pools", "", `{"revision":0,"policy":` + policy + "}"},
		{[]string{"ltv", "next-offer", "get", "42", "--pool", "shop"}, "GET", "/ltv/customers/42/next-offer", "pool=shop", ""},
		{[]string{"ltv", "next-offer", "impression", "42", "--pool", "shop", "--campaign-id", "8"}, "POST", "/ltv/customers/42/next-offer/impression", "", `{"campaign_id":8,"pool":"shop"}`},
		{[]string{"mcp", "call", "offer_pools_preview", "--input", `{"customer_id":"42","policy":` + policy + "}"}, "POST", "/ltv/offer-pools/preview", "", `{"customer_id":42,"policy":` + policy + "}"},
		{[]string{"mcp", "call", "offer_pools_apply", "--input", `{"revision":3,"policy":` + policy + "}"}, "PUT", "/ltv/offer-pools", "", `{"revision":3,"policy":` + policy + "}"},
	}
	for _, tt := range cases {
		srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, `{"data":{"revision":1}}` })
		pinFixture(t, srv.URL)
		if _, _, err := executeCommand(tt.args...); err != nil {
			t.Fatalf("%v: %v", tt.args, err)
		}
		reqs := srv.seen()
		if len(reqs) == 2 && tt.args[0] == "mcp" && tt.method == "PUT" && reqs[0].Method == "GET" {
			reqs = reqs[1:] // the tool reads what the policy would leave out first
		}
		if len(reqs) != 1 {
			t.Fatalf("%v sent %+v, want one request", tt.args, reqs)
		}
		r := reqs[0]
		if r.Method != tt.method || r.Path != tt.path || r.RawQuery != tt.query {
			t.Fatalf("%v sent %+v", tt.args, r)
		}
		if tt.body != "" {
			assertJSON(t, r.Body, tt.body)
		}
	}
	for _, args := range [][]string{{"--policy", policy}, {"--revision", "1"}, {"--revision", "1", "--policy", "{}"}} {
		srv := newLtvServer(t, nil)
		if _, _, err := executeCommand(append([]string{"ltv", "offer-pools", "apply"}, args...)...); err == nil || len(srv.seen()) != 0 {
			t.Fatal(args)
		}
	}
}

func TestOfferComparisonRestartsAfterRevisionConflict(t *testing.T) {
	cases := [][]string{
		{"ltv", "offer-pools", "compare", "--after", "42", "--revision", "3"},
		{"mcp", "call", "offer_pools_compare", "--read-only", "--input", `{"after":42,"revision":3}`},
	}
	for _, args := range cases {
		srv := newLtvServer(t, func(ltvRequest) (int, string) {
			return 409, `{"message":"The saved offer policy changed. Restart the comparison."}`
		})
		_, _, err := executeCommand(args...)
		if err == nil {
			t.Fatalf("%v: expected a revision conflict", args)
		}
		hint := hintFor(err)
		if !strings.Contains(hint, "Restart") || !strings.Contains(hint, "--after") || strings.Contains(hint, "applying") {
			t.Errorf("%v: unexpected hint %q", args, hint)
		}
		if request := srv.only(t); request.Path != "/ltv/offer-pools/compare" || request.Method != "POST" {
			t.Errorf("%v: unexpected request %+v", args, request)
		}
	}
}
