package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"testing"

	"p202/internal/api"
)

// removalInstall records what a tool sends, and answers as a server does: a
// proposal for staged=1, what a rule set would remove for its dry run, and a
// change that removes for a GET of one.
type removalInstall struct {
	mu      sync.Mutex
	writes  []removalWrite
	removed int
	change  string
	answer  func(w http.ResponseWriter, r *http.Request) bool
}

type removalWrite struct {
	Method, Path, Query, Agent string
	Body                       interface{}
}

func (f *removalInstall) start(t *testing.T) *httptest.Server {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		path := strings.TrimPrefix(r.URL.Path, "/api/v3")
		if r.Method != http.MethodGet {
			var body interface{}
			raw, err := io.ReadAll(r.Body)
			if err != nil {
				t.Error(err)
			}
			if len(raw) > 0 {
				if err := json.Unmarshal(raw, &body); err != nil {
					t.Error(err)
				}
			}
			f.mu.Lock()
			f.writes = append(f.writes, removalWrite{r.Method, path, r.URL.RawQuery, r.Header.Get(api.AgentHeader), body})
			f.mu.Unlock()
		}
		if f.answer != nil && f.answer(w, r) {
			return
		}
		switch {
		case r.URL.Path == "/api/versions":
			_, _ = w.Write([]byte(`{"data":{"preferred":"v3","supported":["v3"]}}`))
		case path == "/capabilities":
			_, _ = w.Write([]byte(`{"data":{"features":{"staged_writes":true,"delete_dry_run":true,"write_dry_run":true},"cli":true,"principal":{"target_id":"` + fixtureTargetID + `","user_id":1,"roles":["Super user"],"scopes":["*"]}}}`))
		case strings.HasPrefix(path, "/staged-changes/") && r.Method == http.MethodGet:
			_, _ = w.Write([]byte(f.change))
		case r.URL.Query().Get("staged") == "1":
			w.WriteHeader(http.StatusAccepted)
			_, _ = w.Write([]byte(`{"data":{"change_id":"chg_0a1b2c3d4e5f60718293a4b5","status":"staged"}}`))
		case strings.HasSuffix(path, "/rules") && r.URL.Query().Get("dry_run") == "1":
			_ = json.NewEncoder(w).Encode(map[string]interface{}{"data": map[string]interface{}{"dry_run": true, "changes": map[string]int{"removed": f.removed}}})
		case r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusNoContent)
		default:
			_, _ = w.Write([]byte(`{"data":[],"pagination":{"total":0,"limit":50,"offset":0}}`))
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	pinFixture(t, srv.URL)
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	return srv
}

// Every write tool, run on a server with full access: what it sends says it
// comes from an agent, and nothing that removes goes out except as a proposal.
func TestNoMCPToolRemovesWithoutAPerson(t *testing.T) {
	want := map[string]bool{
		"campaign_delete": true, "tracker_delete": true, "landing_page_delete": true, "ppc_network_delete": true,
		"ppc_account_delete": true, "category_delete": true, "text_ad_delete": true, "rotator_delete": true,
		"click_filter_list_remove": true, "ppc_account_pixel_delete": true, "maxx_site_revoke": true,
		"maxx_experiment_archive": true, "maxx_experiment_delete": true, "review_plan_delete": true,
	}
	proposed := map[string]bool{}
	for _, s := range mcpAllToolSpecs() {
		if s.readOnly() || s.Name == "change_apply" || s.Name == "change_discard" {
			continue
		}
		f := &removalInstall{removed: 1}
		f.start(t)
		input := map[string]interface{}{}
		for _, a := range s.Args {
			input[a.Name] = "1"
		}
		for name, value := range mcpWriteToolInput[s.Name] {
			input[name] = value
		}
		body, err := json.Marshal(input)
		if err != nil {
			t.Fatal(err)
		}
		_, stderr, err := mcpExecute(t, "mcp", "call", s.Name, "--input", string(body))
		for _, w := range f.writes {
			if w.Agent != "mcp" {
				t.Errorf("%s sent %s %s without %s", s.Name, w.Method, w.Path, api.AgentHeader)
			}
			if w.Query == "dry_run=1" || !api.Removes(w.Method, w.Path, w.Body) {
				continue
			}
			if w.Query != "staged=1" {
				t.Errorf("%s sent %s %s?%s, a removal that is not a proposal", s.Name, w.Method, w.Path, w.Query)
			}
			proposed[s.Name] = true
		}
		if proposed[s.Name] && (err != nil || !strings.Contains(stderr, "Nothing was removed.")) {
			t.Errorf("%s: err %v, said %q; want it to say it only proposed", s.Name, err, stderr)
		}
		if api.AgentMode() || api.StagedMode() || stagedWrites {
			t.Fatalf("%s left agent mode %v, staged %v, --staged %v on", s.Name, api.AgentMode(), api.StagedMode(), stagedWrites)
		}
	}
	want["rotator_set_rules"] = true // it drops a rule here
	for name := range want {
		if !proposed[name] {
			t.Errorf("%s proposed nothing", name)
		}
	}
	for name := range proposed {
		if !want[name] {
			t.Errorf("%s proposes a removal and is not in this test's list", name)
		}
	}
}

func TestARuleSetIsProposedOnlyWhenItDropsARule(t *testing.T) {
	body, err := json.Marshal(map[string]interface{}{"id": "3", "rules": mcpWriteToolInput["rotator_set_rules"]["rules"]})
	if err != nil {
		t.Fatal(err)
	}
	for removed, query := range map[int]string{0: "", 2: "staged=1"} {
		f := &removalInstall{removed: removed}
		f.start(t)
		if _, _, err := mcpExecute(t, "mcp", "call", "rotator_set_rules", "--input", string(body)); err != nil {
			t.Fatal(err)
		}
		if len(f.writes) != 2 || f.writes[0].Query != "dry_run=1" || f.writes[1].Query != query {
			t.Errorf("a set dropping %d rules sent %+v, want its dry run, then %q", removed, f.writes, query)
		}
	}
	// A dry run that does not say how many it drops sends nothing.
	f := &removalInstall{answer: func(w http.ResponseWriter, r *http.Request) bool {
		if r.URL.Query().Get("dry_run") != "1" {
			return false
		}
		_, _ = w.Write([]byte(`{"data":{}}`))
		return true
	}}
	f.start(t)
	if _, _, err := mcpExecute(t, "mcp", "call", "rotator_set_rules", "--input", string(body)); err == nil || len(f.writes) != 1 {
		t.Errorf("err %v, sent %+v; want a refusal after the dry run", err, f.writes)
	}
	// In a terminal the set is written as before, with no dry run.
	f = &removalInstall{removed: 2}
	f.start(t)
	rules, err := json.Marshal(mcpWriteToolInput["rotator_set_rules"]["rules"])
	if err != nil {
		t.Fatal(err)
	}
	if _, _, err := executeCommand("rotator", "set-rules", "3", "--rules", string(rules)); err != nil {
		t.Fatal(err)
	}
	if len(f.writes) != 1 || f.writes[0].Query != "" || f.writes[0].Agent != "" {
		t.Errorf("the command sent %+v, want one plain write", f.writes)
	}
}

// A tool's bulk delete answers each proposal in a line, under the size a tool
// may answer, where whole previews would pass it.
func TestAToolsBulkDeleteAnswersShortProposals(t *testing.T) {
	f := &removalInstall{answer: func(w http.ResponseWriter, r *http.Request) bool {
		if r.Method != http.MethodDelete {
			return false
		}
		w.WriteHeader(http.StatusAccepted)
		id := strings.TrimPrefix(r.URL.Path, "/api/v3/campaigns/")
		_, _ = w.Write([]byte(`{"data":{"change_id":"chg_` + id + `","status":"staged","expires_at_epoch":9,"summary":"DELETE /campaigns/` + id +
			`","preview":{"record":{"aff_campaign_name":"Offer ` + id + `","aff_campaign_url":"` + strings.Repeat("x", 2000) + `"}}}}`))
		return true
	}}
	f.start(t)
	ids := make([]string, 100)
	for i := range ids {
		ids[i] = strconv.Itoa(i + 1)
	}
	stdout, _, err := mcpExecute(t, "mcp", "call", "campaign_delete", "--input", `{"ids":"`+strings.Join(ids, ",")+`"}`)
	if err != nil || len(stdout) > mcpMaxResultChars || strings.Count(stdout, "chg_") != 100 || !strings.Contains(stdout, `DELETE /campaigns/100, \"Offer 100\"`) {
		t.Fatalf("err %v, %d characters, %d ids: %.300s", err, len(stdout), strings.Count(stdout, "chg_"), stdout)
	}
}

func TestATerminalDeleteIsNotAnAgents(t *testing.T) {
	f := &removalInstall{}
	f.start(t)
	if _, _, err := executeCommand("campaign", "delete", "7", "--force"); err != nil {
		t.Fatal(err)
	}
	if len(f.writes) != 1 || f.writes[0].Query != "" || f.writes[0].Agent != "" {
		t.Fatalf("sent %+v, want one plain delete", f.writes)
	}
}

func TestAnAgentCannotApplyARemoval(t *testing.T) {
	const id = "chg_0a1b2c3d4e5f60718293a4b5"
	for name, tc := range map[string]struct {
		change  string
		applied bool
	}{
		"a delete":              {`{"data":{"change_id":"` + id + `","method":"DELETE","path":"/campaigns/7","summary":"DELETE /campaigns/7","payload":[],"preview":{"record":{"aff_campaign_name":"Spring"}}}}`, false},
		"a merge":               {`{"data":{"change_id":"` + id + `","method":"POST","path":"/ltv/customers/7/merge","summary":"POST /ltv/customers/7/merge","payload":{"source_customer_id":4}}}`, false},
		"a rule set":            {`{"data":{"change_id":"` + id + `","method":"PUT","path":"/rotators/7/rules","payload":{"rules":[]}}}`, false},
		"a change with no path": {`{"data":{"change_id":"` + id + `"}}`, false},
		"an update":             {`{"data":{"change_id":"` + id + `","method":"PUT","path":"/campaigns/7","payload":{"aff_campaign_payout":9}}}`, true},
	} {
		t.Run(name, func(t *testing.T) {
			f := &removalInstall{change: tc.change}
			f.start(t)
			_, _, err := mcpExecute(t, "mcp", "call", "change_apply", "--input", `{"change_id":"`+id+`"}`)
			if tc.applied {
				if err != nil || len(f.writes) != 1 {
					t.Fatalf("err %v, sent %+v", err, f.writes)
				}
				return
			}
			if err == nil || len(f.writes) != 0 {
				t.Fatalf("err %v, sent %+v; want nothing sent", err, f.writes)
			}
			if exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "p202 change apply "+id) {
				t.Errorf("exit %d, hint %q", exitCodeForError(err), hintFor(err))
			}
		})
	}
	f := &removalInstall{}
	f.start(t)
	if _, _, err := executeCommand("change", "apply", id, "--force"); err != nil || len(f.writes) != 1 {
		t.Fatalf("a person's apply: err %v, sent %+v", err, f.writes)
	}
}

// The client refuses an agent's removal itself: a server from before the rule
// would run it.
func TestTheClientSendsNoUnstagedRemovalForAnAgent(t *testing.T) {
	f := &removalInstall{}
	f.start(t)
	c, err := api.NewFromConfig()
	if err != nil {
		t.Fatal(err)
	}
	api.SetTaskTarget("", false) // no command set it for this client
	api.SetAgentMode(true)
	defer api.SetAgentMode(false)
	prune := map[string]interface{}{"prune": true}
	for name, send := range map[string]func() error{
		"delete": func() error { return c.Delete("campaigns/7") },
		"undo":   func() error { _, err := c.PostUpdate("conversions/uploads/7/undo", nil, nil); return err },
		"merge":  func() error { _, err := c.Post("/ltv/customers/7/merge", nil); return err },
		"prune":  func() error { _, err := c.Post("sync/jobs", prune); return err },
	} {
		if err := send(); err == nil || api.ErrorCategory(err) != "validation" || !strings.Contains(err.Error(), "nothing was sent") {
			t.Errorf("%s: err %v, want the refusal", name, err)
		}
	}
	if len(f.writes) != 0 {
		t.Fatalf("sent %+v", f.writes)
	}
	if _, err := c.Post("sync/jobs", map[string]interface{}{"prune": false}); err != nil {
		t.Errorf("a sync that prunes nothing: %v", err)
	}
}

func TestPersonApprovalAnswersSayWhatToDo(t *testing.T) {
	for details, want := range map[string]string{
		`{"source":"write","stageable":true}`:                     "Run it again with --staged",
		`{"source":"write","stageable":false}`:                    "Ask the user to do this one themselves",
		`{"source":"apply","stageable":true,"change_id":"chg_9"}`: "`p202 change apply chg_9`",
	} {
		f := &removalInstall{answer: func(w http.ResponseWriter, r *http.Request) bool {
			if r.Method != http.MethodDelete {
				return false
			}
			w.WriteHeader(http.StatusForbidden)
			_, _ = w.Write([]byte(`{"error":true,"status":403,"code":"person_approval_required","message":"waits","details":` + details + `}`))
			return true
		}}
		f.start(t)
		_, _, err := executeCommand("campaign", "delete", "7", "--force")
		if err == nil || !strings.Contains(hintFor(err), want) || strings.Contains(hintFor(err), "Verify your API key") {
			t.Errorf("%s: err %v, hint %q", details, err, hintFor(err))
		}
	}
}

// An install that cannot record the proposal: the assistant is told to leave
// it to the user, not to drop --staged.
func TestAnUnstageableRemovalIsLeftToTheUser(t *testing.T) {
	f := &removalInstall{answer: func(w http.ResponseWriter, r *http.Request) bool {
		if r.Method != http.MethodDelete {
			return false
		}
		w.WriteHeader(http.StatusUnprocessableEntity)
		_, _ = w.Write([]byte(`{"error":true,"status":422,"message":"staged is not supported for this endpoint"}`))
		return true
	}}
	f.start(t)
	_, _, err := mcpExecute(t, "mcp", "call", "review_plan_delete", "--input", `{"id":"1"}`)
	if err == nil || !strings.Contains(hintFor(err), "Ask the user to do it themselves") || strings.Contains(hintFor(err), "drop --staged") {
		t.Errorf("err %v, hint %q", err, hintFor(err))
	}
	if _, _, err = executeCommand("--staged", "review-plan", "delete", "1"); !strings.Contains(hintFor(err), "drop --staged") {
		t.Errorf("a terminal's hint is %q", hintFor(err))
	}
}

func TestSeveralChangesAreAppliedWithOneAnswer(t *testing.T) {
	refuse := "chg_b"
	f := &removalInstall{change: `{"data":{"change_id":"chg_a","method":"DELETE","path":"/campaigns/7","summary":"DELETE /campaigns/7","preview":{"record":{"aff_campaign_name":"Spring"}}}}`,
		answer: func(w http.ResponseWriter, r *http.Request) bool {
			if r.Method != http.MethodPost {
				return false
			}
			if strings.Contains(r.URL.Path, refuse) {
				w.WriteHeader(http.StatusConflict)
				_, _ = w.Write([]byte(`{"error":true,"status":409,"message":"chg_b is applied"}`))
				return true
			}
			_, _ = w.Write([]byte(`{"data":{"change":{"change_id":"done","status":"applied"}}}`))
			return true
		}}
	f.start(t)
	stdout, _, err := executeCommand("change", "apply", "chg_a", "chg_b", "chg_c", "chg_a", "--force", "--json")
	if exitCodeForError(err) != ExitPartialFailure || !strings.Contains(err.Error(), "Failed to apply chg_b") || strings.Count(stdout, `"applied"`) != 2 {
		t.Fatalf("err %v, printed %s", err, stdout)
	}
	if len(f.writes) != 3 {
		t.Fatalf("sent %+v, want each id once", f.writes)
	}
	refuse = "none"
	if _, _, err := executeCommand("change", "discard", "chg_a", "chg_b", "--json"); err != nil {
		t.Fatal(err)
	}
	if last := f.writes[len(f.writes)-1].Path; last != "/staged-changes/chg_b/discard" {
		t.Fatalf("last sent %s", last)
	}
	// Without --force and with nobody to answer it, nothing is applied.
	sent := len(f.writes)
	if _, _, err := executeCommand("change", "apply", "chg_a", "chg_c"); err == nil || len(f.writes) != sent {
		t.Fatalf("err %v, sent %+v", err, f.writes[sent:])
	}
	if got := changeSummary(map[string]interface{}{"summary": "DELETE /campaigns/7", "preview": map[string]interface{}{"record": map[string]interface{}{"aff_campaign_name": "Spring"}}}); got != `DELETE /campaigns/7, "Spring"` {
		t.Errorf("summary %q", got)
	}
}

// The client's list of removing writes is the server's, both ways.
func TestRemovingWritesAreTheServers(t *testing.T) {
	src, err := os.ReadFile(repoPath("202-config", "AgentGuard", "RouteTool.php"))
	if err != nil {
		t.Fatal(err)
	}
	lists := regexp.MustCompile(`(?s)const (REMOVING|PRUNING) = \[(.*?)\];`).FindAllSubmatch(src, -1)
	if len(lists) != 2 {
		t.Fatalf("RouteTool.php has %d of the 2 lists", len(lists))
	}
	pattern := regexp.MustCompile(`'#(\^[^#]+\$)#D'`)
	server := map[string]bool{}
	method := ""
	for _, line := range strings.Split(string(lists[0][2]), "\n") {
		if m := regexp.MustCompile(`'(POST|PUT|PATCH)' =>`).FindStringSubmatch(line); m != nil {
			method = m[1]
		}
		for _, m := range pattern.FindAllStringSubmatch(line, -1) {
			server[m[1]] = true
			path := strings.ReplaceAll(strings.Trim(m[1], "^$"), "[^/]+", "7")
			if !api.Removes(method, path, nil) {
				t.Errorf("%s %s removes on the server and not here", method, path)
			}
		}
	}
	for _, m := range pattern.FindAllStringSubmatch(string(lists[1][2]), -1) {
		server[m[1]] = true
		path := strings.Trim(m[1], "^$")
		for value, removes := range map[string]bool{`{}`: false, `{"prune":false}`: false, `{"prune":"false"}`: false, `{"prune":0}`: false, `{"prune":true}`: true, `{"prune":"yes"}`: true, `{"prune":1}`: true} {
			if api.Removes("POST", path, json.RawMessage(value)) != removes {
				t.Errorf("POST %s %s: removes %v, want %v", path, value, !removes, removes)
			}
		}
	}
	if len(server) < 12 {
		t.Fatalf("read %d patterns from RouteTool.php", len(server))
	}
	client, err := os.ReadFile("../internal/api/agent_mode.go")
	if err != nil {
		t.Fatal(err)
	}
	here := regexp.MustCompile("MustCompile\\(`([^`]+)`\\)").FindAllSubmatch(client, -1)
	for _, m := range here {
		if !server[string(m[1])] {
			t.Errorf("%s removes here and not on the server", m[1])
		}
	}
	if len(here) == 0 || !api.Removes("delete", "campaigns/7", nil) || api.Removes("PUT", "/campaigns/7", nil) {
		t.Error("the client's list was not read, or a delete does not remove, or an update does")
	}
}
