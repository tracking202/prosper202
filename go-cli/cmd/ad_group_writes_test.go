package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
)

// strategyServer answers a destination, an ad group with two hints, and every write with a dry-run record.
func strategyServer(t *testing.T, destination string) (*[]string, *[]map[string]interface{}) {
	t.Helper()
	calls := []string{}
	bodies := []map[string]interface{}{}
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		calls = append(calls, r.Method+" "+r.URL.RequestURI())
		raw, _ := io.ReadAll(r.Body)
		body := map[string]interface{}{}
		_ = json.Unmarshal(raw, &body)
		bodies = append(bodies, body)
		switch {
		case r.Method == "GET" && r.URL.Path == "/api/v3/destinations/3":
			w.Write([]byte(destination))
		case r.Method == "GET" && strings.HasPrefix(r.URL.Path, "/api/v3/ad-connections/1/ad-groups/"):
			w.Write([]byte(`{"data":{"id":"adgrp_2","context_hints":["budget trips","cheap flights"]}}`))
		default:
			w.Write([]byte(`{"data":{"dry_run":true}}`))
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return &calls, &bodies
}

// Hints go with the list they were made against; --add and --remove edit the list read just before.
func TestSetHintsSendsTheListItWasMadeAgainst(t *testing.T) {
	calls, bodies := strategyServer(t, "")
	if _, _, err := executeCommand("ad-campaign", "set-hints", "1", "adgrp_2", "--add", "weekend getaways", "--remove", "cheap flights", "--dry-run", "--json"); err != nil {
		t.Fatal(err)
	}
	want := []string{"GET /api/v3/ad-connections/1/ad-groups/adgrp_2", "POST /api/v3/ad-connections/1/ad-groups/adgrp_2/hints?dry_run=1"}
	if !reflect.DeepEqual(*calls, want) {
		t.Fatalf("requests %v, want %v", *calls, want)
	}
	if got := (*bodies)[1]; !reflect.DeepEqual(got, map[string]interface{}{
		"hints":    []interface{}{"budget trips", "weekend getaways"},
		"expected": []interface{}{"budget trips", "cheap flights"},
	}) {
		t.Errorf("body %v", got)
	}
	if _, _, err := executeCommand("ad-campaign", "set-hints", "1", "adgrp_2", "--hint", "a", "--hint", "b", "--json"); err != nil {
		t.Fatal(err)
	}
	if got := (*bodies)[3]["hints"]; !reflect.DeepEqual(got, []interface{}{"a", "b"}) {
		t.Errorf("whole list %v", got)
	}
}

func TestAdGroupWritesNeverSendPartOfPipedHints(t *testing.T) {
	const limit = 4 << 20
	// feedStdin adds a final newline. Blank lines are allowed and still count toward the byte limit.
	input := "first\n" + strings.Repeat("\n", limit-len("first\nlast\n")) + "last"
	for _, tc := range []struct {
		name string
		args []string
	}{
		{"replace", []string{"set-hints", "1", "adgrp_2"}},
		{"create", []string{"create-ad-group", "1", "cmpn_1", "--name", "City breaks", "--theme", "city", "--like", "adgrp_2"}},
	} {
		t.Run(tc.name, func(t *testing.T) {
			calls, bodies := strategyServer(t, "")
			args := append([]string{"ad-campaign"}, tc.args...)
			args = append(args, "--hints-file", "-", "--json")
			feedStdin(t, input+"\nextra")
			_, _, err := executeCommand(args...)
			if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "--hints-file") || len(*calls) != 0 {
				t.Fatalf("oversized input: err=%v, calls=%v", err, *calls)
			}
			feedStdin(t, input)
			if _, _, err := executeCommand(args...); err != nil {
				t.Fatal(err)
			}
			if len(*bodies) == 0 || !reflect.DeepEqual((*bodies)[len(*bodies)-1]["hints"], []interface{}{"first", "last"}) {
				t.Fatalf("at the limit, wanted both hints, got %v", *bodies)
			}
		})
	}
}

func TestAdGroupWritesRefuseBadInputBeforeTheServer(t *testing.T) {
	calls, _ := strategyServer(t, "")
	for name, args := range map[string][]string{
		"neither list nor changes":   {"ad-campaign", "set-hints", "1", "adgrp_2"},
		"both list and changes":      {"ad-campaign", "set-hints", "1", "adgrp_2", "--hint", "a", "--add", "b"},
		"a hint twice":               {"ad-campaign", "set-hints", "1", "adgrp_2", "--hint", "a", "--hint", "a"},
		"a hint with a tab":          {"ad-campaign", "set-hints", "1", "adgrp_2", "--hint", "a\tb"},
		"a hint too long":            {"ad-campaign", "set-hints", "1", "adgrp_2", "--hint", strings.Repeat("x", 501)},
		"no target":                  {"ad-campaign", "set-target", "1", "adgrp_2"},
		"a zero target":              {"ad-campaign", "set-target", "1", "adgrp_2", "--target", "0.00"},
		"a target with letters":      {"ad-campaign", "set-target", "1", "adgrp_2", "--target", "42.5x"},
		"a target too fine":          {"ad-campaign", "set-target", "1", "adgrp_2", "--target", "1.0000001"},
		"a theme with capitals":      {"ad-campaign", "create-ad-group", "1", "cmpn_1", "--name", "Budget", "--theme", "Budget", "--like", "adgrp_2", "--hint", "a"},
		"no hints for a new group":   {"ad-campaign", "create-ad-group", "1", "cmpn_1", "--name", "Budget", "--theme", "budget", "--like", "adgrp_2"},
		"a like that is not an id":   {"ad-campaign", "create-ad-group", "1", "cmpn_1", "--name", "Budget", "--theme", "budget", "--like", "2", "--hint", "a"},
		"a short name":               {"ad-campaign", "create-ad-group", "1", "cmpn_1", "--name", "ab", "--theme", "budget", "--like", "adgrp_2", "--hint", "a"},
		"a template setting oppref":  {"ad-campaign", "create-ad-group", "1", "cmpn_1", "--name", "Budget", "--theme", "budget", "--like", "adgrp_2", "--hint", "a", "--template", "oppref=1"},
		"strategy with nothing":      {"destination", "set-strategy", "3"},
		"strategy on and off":        {"destination", "set-strategy", "3", "--on", "--off"},
		"remove with a setting":      {"destination", "set-strategy", "3", "--remove", "--hold-days", "2"},
		"a wait OpenAI refuses":      {"destination", "set-strategy", "3", "--hold-days", "7"},
		"a refund share of 0":        {"destination", "set-strategy", "3", "--max-refund-pct", "0"},
		"an unknown part":            {"destination", "strategy", "3", "--parts", "preview,keywords"},
		"a breakeven of 0":           {"destination", "strategy", "3", "--breakeven", "0"},
		"a campaign that is not one": {"destination", "strategy", "3", "--campaign-id", "101"},
	} {
		_, _, err := executeCommand(append(args, "--json")...)
		if err == nil || exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("%s: err %v (exit %d), hint %q", name, err, exitCodeForError(err), hintFor(err))
		}
	}
	if len(*calls) != 0 {
		t.Errorf("bad input reached the server: %v", *calls)
	}
}

// A strategy change sends the stored rules with the flags given over them, never the since the server keeps.
func TestSetStrategyKeepsTheRulesItDoesNotChange(t *testing.T) {
	calls, bodies := strategyServer(t, `{"data":{"destination_id":3,"type":"openai_ads","settings":{"optimize":{"enabled":false,"hold_days":4,"max_refund_pct":50,"new_customers_only":true,"min_value":"10.00","min_profit":null,"others":"custom","value":"revenue","margin_pct":null,"since":1765000000}}}}`)
	if _, _, err := executeCommand("destination", "set-strategy", "3", "--on", "--value", "profit", "--margin-pct", "35", "--min-value", "none", "--new-customers-only=false", "--dry-run", "--json"); err != nil {
		t.Fatal(err)
	}
	want := []string{"GET /api/v3/destinations/3", "POST /api/v3/destinations/3/strategy?dry_run=1"}
	if !reflect.DeepEqual(*calls, want) {
		t.Fatalf("requests %v, want %v", *calls, want)
	}
	if got := (*bodies)[1]["optimize"]; !reflect.DeepEqual(got, map[string]interface{}{
		"enabled": true, "hold_days": float64(4), "max_refund_pct": float64(50), "new_customers_only": false, "min_value": nil,
		"min_profit": nil, "others": "custom", "value": "profit", "margin_pct": float64(35),
	}) {
		t.Errorf("optimize %v", got)
	}
	if _, _, err := executeCommand("destination", "set-strategy", "3", "--remove", "--json"); err != nil {
		t.Fatal(err)
	}
	// A removal reads the stored rules first and sends them as the ones it expects to remove.
	if got := (*calls)[2:4]; !reflect.DeepEqual(got, []string{"GET /api/v3/destinations/3", "POST /api/v3/destinations/3/strategy"}) {
		t.Errorf("remove requests %v", got)
	}
	if got := (*bodies)[3]; got["optimize"] != nil || !reflect.DeepEqual(got["expected_optimize"], map[string]interface{}{
		"enabled": false, "hold_days": float64(4), "max_refund_pct": float64(50), "new_customers_only": true, "min_value": "10.00",
		"min_profit": nil, "others": "custom", "value": "revenue", "margin_pct": nil, "since": float64(1765000000),
	}) {
		t.Errorf("remove %v", got)
	}
	if _, ok := (*bodies)[3]["optimize"]; !ok {
		t.Error("remove sent no optimize")
	}
	if _, _, err := executeCommand("destination", "strategy", "3", "--parts", "target,preview", "--breakeven", "40", "--campaign-id", "cmpn_9", "--json"); err != nil {
		t.Fatal(err)
	}
	if got := (*calls)[4]; got != "GET /api/v3/destinations/3/strategy?breakeven=40&campaign_ref=cmpn_9&parts=target%2Cpreview" {
		t.Errorf("read %s", got)
	}
}

func TestSetStrategyRefusesAnotherKindOfDestination(t *testing.T) {
	calls, _ := strategyServer(t, `{"data":{"destination_id":3,"type":"ga4","settings":{}}}`)
	_, _, err := executeCommand("destination", "set-strategy", "3", "--on", "--json")
	if err == nil || !strings.Contains(err.Error(), "for ChatGPT Ads destinations") || exitCodeForError(err) != ExitValidation {
		t.Fatalf("err %v", err)
	}
	if len(*calls) != 1 {
		t.Errorf("sent a change for a GA4 destination: %v", *calls)
	}
}

// The new group goes to its campaign with the theme, the copied group and the hints; --staged proposes it.
func TestCreateAdGroupGoesToItsCampaignAndStages(t *testing.T) {
	calls, bodies := strategyServer(t, "")
	if _, _, err := executeCommand("--staged", "ad-campaign", "create-ad-group", "1", "cmpn_1", "--name", "Budget trips", "--theme", "budget", "--like", "adgrp_2",
		"--hint", "budget trips", "--target", "25", "--json"); err != nil {
		t.Fatal(err)
	}
	if got := (*calls)[len(*calls)-1]; got != "POST /api/v3/ad-connections/1/campaigns/cmpn_1/ad-groups?staged=1" {
		t.Errorf("request %s", got)
	}
	if got := (*bodies)[len(*bodies)-1]; !reflect.DeepEqual(got, map[string]interface{}{
		"name": "Budget trips", "theme": "budget", "like_ad_group": "adgrp_2", "hints": []interface{}{"budget trips"}, "target": "25",
	}) {
		t.Errorf("body %v", got)
	}
}

func TestCreateAdGroupUnconfirmedHintsReconcileDirectAndStagedWrites(t *testing.T) {
	for _, tc := range []struct {
		name string
		path string
		args []string
	}{
		{"direct", "/api/v3/ad-connections/3/campaigns/cmpn_1/ad-groups",
			[]string{"ad-campaign", "create-ad-group", "3", "cmpn_1", "--name", "Budget trips", "--theme", "budget", "--like", "adgrp_2", "--hint", "budget trips", "--json"}},
		{"staged apply", "/api/v3/staged-changes/chg_1/apply", []string{"change", "apply", "chg_1", "--force", "--json"}},
	} {
		t.Run(tc.name, func(t *testing.T) {
			srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
				if r.Method != http.MethodPost || r.URL.Path != tc.path {
					t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
				}
				w.Header().Set("Content-Type", "application/json")
				w.WriteHeader(http.StatusBadGateway)
				w.Write([]byte(`{"error":true,"status":502,"message":"OpenAI did not confirm this creation.","details":{"upstream":"openai_ads","reason":"unconfirmed","action":"create-ad-group","connection_id":3,"campaign_id":"cmpn_1"}}`))
			}))
			t.Cleanup(srv.Close)
			tmp := t.TempDir()
			setTestHome(t, tmp)
			writeTestConfig(t, tmp, srv.URL, "test-key")
			_, _, err := executeCommand(tc.args...)
			if err == nil || exitCodeForError(err) != ExitServer {
				t.Fatalf("expected an upstream error, got %v", err)
			}
			hint := hintFor(err)
			if !strings.Contains(hint, "p202 ad-campaign list 3 --level ad-groups --campaign-id cmpn_1 --json") ||
				!strings.Contains(hint, "reconcile the result before resubmitting") || strings.Contains(hint, "Wait a minute") {
				t.Errorf("unsafe or unscoped recovery hint: %q", hint)
			}
		})
	}
}

// Any write can be staged, so a lost answer to an apply is not about ads: the
// change's record says what happened. A platform's own answer keeps its hint.
func TestALostAnswerToAnApplyPointsAtTheChange(t *testing.T) {
	const page = "<html><head><title>Bad Gateway</title></head></html>"
	upstream := func(platform, action string) string {
		return `{"error":true,"status":502,"message":"Not confirmed.","details":{"upstream":"` + platform + `","reason":"unconfirmed","action":"` + action + `","connection_id":3}}`
	}
	apply := []string{"change", "apply", "chg_1", "--force", "--json"}
	create := []string{"ad-campaign", "create-ad-group", "3", "cmpn_1", "--name", "Budget trips", "--theme", "budget", "--like", "adgrp_2", "--hint", "budget trips", "--json"}
	const ofChange = "p202 change show chg_1"
	const checkGroups = "p202 ad-campaign list 3 --level ad-groups --campaign-id cmpn_1 --json"
	for _, tc := range []struct {
		name, body string
		status     int
		args       []string
		want       string
	}{
		{"a proxy's 502", page, http.StatusBadGateway, apply, ofChange},
		{"a proxy's 503", page, http.StatusServiceUnavailable, apply, ofChange},
		{"an upgrade is pending", `{"code":"upgrade_pending","message":"Upgrade required."}`, http.StatusServiceUnavailable, apply, "202-config/upgrade.php"},
		{"a proxy's 504", page, http.StatusGatewayTimeout, apply, ofChange},
		{"OpenAI on a target", upstream("openai_ads", "set-target"), http.StatusBadGateway, apply, "OpenAI's Advertiser API did not confirm it"},
		{"Google Ads", upstream("google_ads", ""), http.StatusBadGateway, apply, "Google Ads did not confirm it"},
		{"a 503 on a direct create", page, http.StatusServiceUnavailable, create, checkGroups},
		{"a 504 on a direct create", page, http.StatusGatewayTimeout, create, checkGroups},
		{"a preview cannot create a group", page, http.StatusBadGateway, append(create, "--dry-run"), "p202 system health"},
		{"a proposal cannot create a group", page, http.StatusBadGateway, append(create, "--staged"), "p202 system health"},
		{"a direct target update", upstream("openai_ads", "set-target"), http.StatusBadGateway,
			[]string{"ad-campaign", "set-target", "3", "adgrp_2", "--target", "42.50", "--json"},
			"p202 ad-campaign get 3 adgrp_2 --level ad-groups --json"},
		{"the target changed", `{"error":true,"status":409,"message":"The bid changed.","details":{"reason":"stale"}}`, http.StatusConflict,
			[]string{"ad-campaign", "set-target", "3", "adgrp_2", "--target", "42.50", "--json"},
			"preview the change again with --dry-run"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
				w.WriteHeader(tc.status)
				w.Write([]byte(tc.body))
			}))
			t.Cleanup(srv.Close)
			tmp := t.TempDir()
			setTestHome(t, tmp)
			writeTestConfig(t, tmp, srv.URL, "test-key")
			_, _, err := executeCommand(tc.args...)
			exit := ExitServer
			if tc.status == http.StatusConflict {
				exit = ExitValidation
			}
			if err == nil || exitCodeForError(err) != exit {
				t.Fatalf("expected exit %d, got %v", exit, err)
			}
			hint := hintFor(err)
			if !strings.Contains(hint, tc.want) || (tc.want != ofChange) == strings.Contains(hint, ofChange) {
				t.Errorf("hint %q, want %q", hint, tc.want)
			}
			if tc.want == ofChange && strings.Contains(hint, "ad group") {
				t.Errorf("speaks of an ad: %q", hint)
			}
		})
	}
}
