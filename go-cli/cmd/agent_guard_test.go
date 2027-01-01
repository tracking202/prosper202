package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
)

// agentGuardFake answers /agent-guard as the server does and records each request with its body.
type agentGuardFake struct {
	mu     sync.Mutex
	hits   []string
	bodies map[string]string
}

const agentGuardAnswer = `{"data":{"saved":true,"enabled":false,"applies_to":"ai_connections","killed":false,"killed_by":null,` +
	`"policy":{"version":1,"mode":"dry_run","currency":"USD","default_action":"ask",` +
	`"caps":{"daily_spend":0,"monthly_spend":0,"campaign_daily_budget":0},` +
	`"steps":{"max_budget_change_pct":20,"max_bid_change_pct":15,"max_changes_per_24h":12,"cooldown_hours":24},` +
	`"approval":{"budget_increase_over":0,"new_spend":true},` +
	`"kill_switch":{"target_cpa":0,"cpa_multiple":2,"hours":6,"min_spend":0,"roas_floor":0},` +
	`"anomaly":{"spend_multiple":3,"baseline_hours":24},"audit":["ts","agent"],` +
	`"tools":{"ad_campaign_activate":{"kind":"enable","action":"check","campaign_arg":"object_id"}}},` +
	`"status":{"kill_switch":{"tripped":false},"spend_today":12.5,"spend_month":240,"changes_24h":2,"unknown":{}}}}`

// agentGuardKilled is the answer of an install at 1.9.80 whose kill switch has just gone on.
const agentGuardKilled = `{"data":{"saved":true,"enabled":true,"applies_to":"ai_connections","killed":true,"killed_by":"Prosper202 user 1",` +
	`"policy":{"version":1,"mode":"enforce","currency":"USD","default_action":"ask","caps":{},"steps":{"max_changes_per_24h":12},` +
	`"approval":{"any_increase":true,"budget_increase_over":0,"new_spend":true},"kill_switch":{"pause_hours":72},"tools":{}},` +
	`"pauses":{"killed_at":"2026-12-25T09:30:00+00:00","listed":true,"counts":{"paused":1,"by_hand":2},"has_more":true,"items":[` +
	`{"platform":"google_ads","connection_id":null,"level":"campaign","object_id":"123","status":"by_hand","detail":null},` +
	`{"platform":"another","connection_id":null,"level":"campaign","object_id":null,"status":"by_hand","detail":"Asked about."},` +
	`{"platform":"chatgpt_ads","connection_id":4,"level":"campaigns","object_id":"cmpn_1","status":"paused","detail":null}]},` +
	`"status":{"kill_switch":{"tripped":false},"spend_today":0,"spend_month":0,"changes_24h":2,"unknown":{}}}}`

func agentGuardRun(t *testing.T, args ...string) (*agentGuardFake, string, error) {
	t.Helper()
	fake := &agentGuardFake{bodies: map[string]string{}}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		hit := r.Method + " " + r.URL.RequestURI()
		fake.mu.Lock()
		fake.hits = append(fake.hits, hit)
		fake.bodies[hit] = string(body)
		fake.mu.Unlock()
		switch {
		case r.URL.Path == "/api/versions":
			_, _ = w.Write([]byte(`{"data":{"preferred":"v3","supported":["v3"]}}`))
		case r.URL.Path == "/api/v3/capabilities":
			_, _ = w.Write([]byte(`{"data":{"features":{"agent_guard":true},"principal":{"target_id":"` + fixtureTargetID + `","user_id":1,"roles":["Admin"],"scopes":["*"]}}}`))
		case r.URL.Path == "/api/v3/agent-guard/log":
			_, _ = w.Write([]byte(`{"data":[{"id":9,"decision":"ask"}],"meta":{"has_more":true,"before":9}}`))
		case r.URL.Path == "/api/v3/agent-guard/check":
			_, _ = w.Write([]byte(`{"data":{"decision":"ask","may_run":false,"logged_as_run":false,"reasons":[]}}`))
		case r.URL.Path == "/api/v3/agent-guard/kill":
			_, _ = w.Write([]byte(agentGuardKilled))
		default:
			_, _ = w.Write([]byte(agentGuardAnswer))
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	pinFixture(t, srv.URL)
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	stdout, _, err := executeCommand(args...)
	return fake, stdout, err
}

func (f *agentGuardFake) data() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []string
	for _, h := range f.hits {
		if !strings.HasPrefix(h, "GET /api/versions") && !strings.HasPrefix(h, "GET /api/v3/capabilities") {
			out = append(out, h)
		}
	}
	return out
}

// set reads the limits as saved, changes only what its flags name, and saves them whole.
func TestAgentGuardSetChangesOnlyWhatItNames(t *testing.T) {
	fake, _, err := agentGuardRun(t, "agent-guard", "set", "--enabled", "1", "--daily-cap", "500", "--max-budget-step", "12.5", "--mode", "enforce", "--json")
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(fake.data(), " | "); got != "GET /api/v3/agent-guard | PUT /api/v3/agent-guard" {
		t.Fatalf("requests = %s", got)
	}
	var body struct {
		Enabled   bool                       `json:"enabled"`
		AppliesTo string                     `json:"applies_to"`
		Policy    map[string]json.RawMessage `json:"policy"`
	}
	if err := json.Unmarshal([]byte(fake.bodies["PUT /api/v3/agent-guard"]), &body); err != nil {
		t.Fatal(err)
	}
	if !body.Enabled || body.AppliesTo != "ai_connections" {
		t.Errorf("enabled %v, applies_to %q", body.Enabled, body.AppliesTo)
	}
	for key, want := range map[string]string{
		"mode":  `"enforce"`,
		"caps":  `{"campaign_daily_budget":0,"daily_spend":500,"monthly_spend":0}`,
		"steps": `{"cooldown_hours":24,"max_bid_change_pct":15,"max_budget_change_pct":12.5,"max_changes_per_24h":12}`,
		"tools": `{"ad_campaign_activate":{"action":"check","campaign_arg":"object_id","kind":"enable"}}`,
	} {
		if got := string(body.Policy[key]); got != want {
			t.Errorf("policy.%s = %s, want %s", key, got, want)
		}
	}
}

// What the server would refuse is refused before any request, naming the flag.
func TestAgentGuardSetRefusesBeforeAnyRequest(t *testing.T) {
	for _, c := range []struct {
		args []string
		want string
	}{
		{[]string{"agent-guard", "set"}, "nothing to change"},
		{[]string{"agent-guard", "set", "--daily-cap", "-5"}, "--daily-cap"},
		{[]string{"agent-guard", "set", "--daily-cap", "1e3"}, "--daily-cap"},
		{[]string{"agent-guard", "set", "--currency", "usd"}, "--currency"},
		{[]string{"agent-guard", "set", "--mode", "loose"}, "mode"},
		{[]string{"agent-guard", "set", "--policy-file", "/nonexistent/policy.json"}, "--policy-file"},
	} {
		fake, _, err := agentGuardRun(t, c.args...)
		if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%q: err %v (exit %d), want a validation error naming %s", c.args, err, exitCodeForError(err), c.want)
		}
		if got := fake.data(); len(got) != 0 {
			t.Errorf("%q sent %v", c.args, got)
		}
	}
	_, _, err := agentGuardRun(t, "agent-guard", "set")
	if !strings.Contains(hintFor(err), "p202 agent-guard show") {
		t.Errorf("hint = %q", hintFor(err))
	}
}

// check sends the call, the amounts read from the platform and will_run, as JSON values, not text.
func TestAgentGuardCheckSendsTheCall(t *testing.T) {
	fake, _, err := agentGuardRun(t, "agent-guard", "check", "--tool", "google_ads.set_budget",
		"--args", `{"campaign_id":"123","amount_micros":60000000}`, "--budgets", `{"123":50}`, "--will-run", "--json")
	if err != nil {
		t.Fatal(err)
	}
	var body map[string]interface{}
	if err := json.Unmarshal([]byte(fake.bodies["POST /api/v3/agent-guard/check"]), &body); err != nil {
		t.Fatal(err)
	}
	args, _ := body["args"].(map[string]interface{})
	budgets, _ := body["budgets"].(map[string]interface{})
	if body["tool"] != "google_ads.set_budget" || args["campaign_id"] != "123" || budgets["123"] != float64(50) || body["will_run"] != true {
		t.Errorf("body = %v", body)
	}
	if _, ok := body["bids"]; ok {
		t.Errorf("bids sent when not given: %v", body)
	}
	for _, bad := range [][]string{
		{"agent-guard", "check"},
		{"agent-guard", "check", "--tool", "a b"},
		{"agent-guard", "check", "--tool", "x", "--args", "[1]"},
		{"agent-guard", "check", "--tool", "x", "--budgets", `{"1":2}{"3":4}`},
	} {
		fake, _, err := agentGuardRun(t, bad...)
		if err == nil || exitCodeForError(err) != ExitValidation || len(fake.data()) != 0 {
			t.Errorf("%q: err %v, requests %v", bad, err, fake.data())
		}
	}
}

func TestAgentGuardLogAndKillSwitch(t *testing.T) {
	fake, _, err := agentGuardRun(t, "agent-guard", "log", "--limit", "20", "--before", "100", "--json")
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(fake.data(), " | "); got != "GET /api/v3/agent-guard/log?before=100&limit=20" {
		t.Errorf("requests = %s", got)
	}
	for _, bad := range [][]string{{"--limit", "0"}, {"--limit", "501"}, {"--before", "1x"}, {"--before", "0"}} {
		fake, _, err := agentGuardRun(t, append([]string{"agent-guard", "log"}, bad...)...)
		if err == nil || exitCodeForError(err) != ExitValidation || len(fake.data()) != 0 {
			t.Errorf("%q: err %v, requests %v", bad, err, fake.data())
		}
	}
	fake, _, err = agentGuardRun(t, "agent-guard", "kill", "--json")
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(fake.data(), " | "); got != "POST /api/v3/agent-guard/kill" || fake.bodies["POST /api/v3/agent-guard/kill"] != "{}" {
		t.Errorf("requests = %s, body %q", got, fake.bodies["POST /api/v3/agent-guard/kill"])
	}
}

// kill says what was paused and what is left for a person; an older server's answer, with no list, says nothing of it.
func TestAgentGuardKillSaysWhatItPaused(t *testing.T) {
	_, stdout, err := agentGuardRun(t, "agent-guard", "kill")
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		"waits for you        every raise of a budget or bid, turning on what spends\n",
		"kill switch          on (Prosper202 user 1)\n",
		"kill switch pauses   what agents changed in the last 72 hours\n",
		"What agents changed before it went on (2026-12-25T09:30:00+00:00):\n",
		"  pause it yourself  google_ads campaign 123\n",
		"  pause it yourself  another campaign (not named): Asked about.\n",
		"  paused             chatgpt_ads campaigns cmpn_1\n",
		"and more",
	} {
		if !strings.Contains(stdout, want) {
			t.Errorf("kill lacks %q:\n%s", want, stdout)
		}
	}
	for _, c := range []struct{ pauses, want string }{
		{`{"killed_at":"x","listed":false,"counts":{},"items":[],"has_more":false}`, "The cron job pauses what agents changed within a minute"},
		{`{"killed_at":"x","listed":true,"counts":{},"items":[],"has_more":false}`, "there was nothing to pause in the hours it looks back: no agent changed"},
	} {
		var p agentGuardPauses
		if err := json.Unmarshal([]byte(c.pauses), &p); err != nil {
			t.Fatal(err)
		}
		var out strings.Builder
		if err := agentGuardPaused(&out, &p); err != nil || !strings.Contains(out.String(), c.want) {
			t.Errorf("%s: %v, %q, want %q", c.pauses, err, out.String(), c.want)
		}
	}
	_, stdout, err = agentGuardRun(t, "agent-guard", "show")
	if err != nil || strings.Contains(stdout, "agents changed before") || !strings.Contains(stdout, "kill switch pauses   nothing\n") {
		t.Errorf("an older server's answer: %v\n%s", err, stdout)
	}
}

// The flags of what waits for a person, the cut limit and the look-back reach their places, and the others stay.
func TestAgentGuardSetApprovalsCutAndLookBack(t *testing.T) {
	fake, _, err := agentGuardRun(t, "agent-guard", "set", "--ask-any-raise", "0", "--max-budget-cut", "25", "--pause-hours", "24", "--json")
	if err != nil {
		t.Fatal(err)
	}
	var body struct {
		Policy map[string]json.RawMessage `json:"policy"`
	}
	if err := json.Unmarshal([]byte(fake.bodies["PUT /api/v3/agent-guard"]), &body); err != nil {
		t.Fatal(err)
	}
	for key, want := range map[string]string{
		"approval":    `{"any_increase":false,"budget_increase_over":0,"new_spend":true}`,
		"steps":       `{"cooldown_hours":24,"max_bid_change_pct":15,"max_budget_change_pct":20,"max_budget_cut_pct":25,"max_changes_per_24h":12}`,
		"kill_switch": `{"cpa_multiple":2,"hours":6,"min_spend":0,"pause_hours":24,"roas_floor":0,"target_cpa":0}`,
	} {
		if got := string(body.Policy[key]); got != want {
			t.Errorf("policy.%s = %s, want %s", key, got, want)
		}
	}
	fake, _, err = agentGuardRun(t, "agent-guard", "set", "--ask-any-raise", "maybe")
	if err == nil || exitCodeForError(err) != ExitValidation || len(fake.data()) != 0 {
		t.Errorf("--ask-any-raise maybe: err %v, requests %v", err, fake.data())
	}
}

// The table shows the state in words; spend has its currency and an unset cap reads as none.
func TestAgentGuardShowTable(t *testing.T) {
	_, stdout, err := agentGuardRun(t, "agent-guard", "show")
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"limits               off", "daily cap            none", "spend today          12.5 USD", "changes in 24h       2 of 12"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("show lacks %q:\n%s", want, stdout)
		}
	}
}

func TestAgentGuardRestrictedChecksDoNotReserveChanges(t *testing.T) {
	for _, args := range [][]string{
		{"--staged", "agent-guard", "check", "--tool", "ad_campaign_activate", "--will-run", "--json"},
		{"--staged", "mcp", "call", "agent_guard_check", "--input", `{"tool":"ad_campaign_activate","will_run":true}`, "--json"},
		{"mcp", "call", "agent_guard_check", "--read-only", "--input", `{"tool":"ad_campaign_activate","will_run":true}`, "--json"},
	} {
		fake, _, err := agentGuardRun(t, args...)
		if err == nil || exitCodeForError(err) != ExitValidation || hintFor(err) == "" || len(fake.data()) > 0 {
			t.Errorf("%v: got %v, sent %v, want a local refusal with a hint", args, err, fake.data())
		}
	}
}

// The connector's agent_guard_check takes will_run, as its Note tells an agent to send it, and passes it on:
// without it an agent's changes on an ad platform would never count toward the change limits or the cooldown.
func TestAgentGuardCheckToolTakesWillRun(t *testing.T) {
	if effectOfLine("p202 agent-guard check", "p202 agent-guard check --will-run") != effectWrite ||
		mcpToolEffect("agent_guard_check") != effectWrite || mcpToolEffect("agent_guard_show") != effectRead {
		t.Error("a check records a decision, while show only reads the limits")
	}
	reads, err := buildMCPDeferredTools(rootCmd, true, false)
	if err != nil {
		t.Fatal(err)
	}
	for _, tool := range reads {
		if tool.Name == "agent_guard_check" {
			t.Error("read-only discovery offered a tool that can reserve a change")
		}
	}
	tools, err := buildMCPDeferredTools(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	found := false
	for _, tool := range tools {
		if tool.Name == "agent_guard_check" {
			found = true
			if tool.Annotations.ReadOnlyHint || tool.Annotations.IdempotentHint {
				t.Error("a check records each decision")
			}
			if p, ok := tool.InputSchema.Properties["will_run"]; !ok || p.Type != "boolean" {
				t.Errorf("agent_guard_check will_run: %+v (present %v)", p, ok)
			}
		}
	}
	if !found {
		t.Fatal("agent_guard_check is not offered")
	}
	fake, _, err := agentGuardRun(t, "mcp", "call", "agent_guard_check", "--input", `{"tool":"ad_campaign_activate","args":{"object_id":"cmp_1"},"will_run":true}`)
	if err != nil {
		t.Fatal(err)
	}
	var body map[string]interface{}
	if err := json.Unmarshal([]byte(fake.bodies["POST /api/v3/agent-guard/check"]), &body); err != nil {
		t.Fatalf("%v: %q", err, fake.data())
	}
	if body["will_run"] != true || body["tool"] != "ad_campaign_activate" {
		t.Errorf("body = %v", body)
	}
}
