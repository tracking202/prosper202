package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"reflect"
	"regexp"
	"strings"
	"sync"
	"testing"

	"github.com/spf13/pflag"
)

// mcpTestChildEnv makes this test binary run the CLI (see TestMain), so the
// server under test is `p202 mcp` as a real process, and each of its tool
// calls a real `p202 mcp call` child.
const mcpTestChildEnv = "P202_TEST_RUN_CLI"

func TestMCPCatalogBuilds(t *testing.T) {
	cat, err := buildMCPCatalog(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	if len(cat.Tools) != len(mcpToolSpecs) {
		t.Fatalf("catalogue has %d tools, specs %d", len(cat.Tools), len(mcpToolSpecs))
	}
	// The deferred tools are listed the moment get_more_tools loads them: every
	// spec in a native build, and in the hosted engine (js/wasm, mcpHostedRun)
	// only those not marked NotHosted.
	deferred, err := buildMCPDeferredTools(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	want, got := []string{}, []string{}
	for _, s := range mcpDeferredToolSpecs {
		if !mcpHostedRun || !s.NotHosted {
			want = append(want, s.Name)
		}
	}
	for _, tool := range deferred {
		got = append(got, tool.Name)
	}
	if strings.Join(got, ",") != strings.Join(want, ",") {
		t.Fatalf("deferred tools (hosted %v): %v, want %v", mcpHostedRun, got, want)
	}
	valid := regexp.MustCompile(`^[a-z][a-z0-9_]{0,63}$`)
	seen := map[string]bool{}
	for _, tool := range append(append([]mcpTool{}, cat.Tools...), deferred...) {
		if !valid.MatchString(tool.Name) {
			t.Errorf("tool name %q: want lowercase letters, digits and underscores, at most 64", tool.Name)
		}
		if seen[tool.Name] {
			t.Errorf("tool %s is listed twice", tool.Name)
		}
		seen[tool.Name] = true
		if tool.Title == "" || tool.Annotations.Title == "" {
			t.Errorf("tool %s has no title (the directory refuses a tool without one)", tool.Name)
		}
		if strings.Contains(tool.Description, "--") {
			t.Errorf("tool %s's description still names a CLI flag: %s", tool.Name, tool.Description)
		}
		for name, prop := range tool.InputSchema.Properties {
			if strings.Contains(prop.Description, "--") {
				t.Errorf("tool %s argument %s still names a CLI flag: %s", tool.Name, name, prop.Description)
			}
		}
	}
	// A flag a spec leaves out is no argument, however the command spelled it.
	for _, spec := range mcpAllToolSpecs() {
		tool, err := spec.tool(rootCmd)
		if err != nil {
			t.Fatal(err)
		}
		for _, f := range spec.Omit {
			for _, name := range []string{f, strings.ReplaceAll(f, "-", "_"), strings.ReplaceAll(f, "_", "-")} {
				if _, ok := tool.InputSchema.Properties[name]; ok {
					t.Errorf("tool %s omits %s and still takes %s", spec.Name, f, name)
				}
			}
		}
	}
	read, _ := buildMCPCatalog(rootCmd, true, false)
	for _, tool := range read.Tools {
		if !tool.Annotations.ReadOnlyHint {
			t.Errorf("read-only catalogue lists %s, which writes", tool.Name)
		}
	}
	if len(read.Tools) == 0 || len(read.Tools) == len(cat.Tools) {
		t.Fatalf("read-only catalogue has %d of %d tools", len(read.Tools), len(cat.Tools))
	}
}

// A tool's declared positionals must be exactly what its command accepts;
// the command's Args validator is the authority.
func TestMCPToolPositionalsMatchCommands(t *testing.T) {
	for _, s := range mcpAllToolSpecs() {
		c, err := s.command(rootCmd)
		if err != nil {
			t.Error(err)
			continue
		}
		args := make([]string, len(s.Args))
		for i := range args {
			args[i] = "1"
		}
		if c.Args != nil {
			if err := c.Args(c, args); err != nil {
				t.Errorf("%s: `p202 %s` refuses %d positional(s): %v", s.Name, strings.Join(s.Command, " "), len(args), err)
			}
			if err := c.Args(c, append(args, "1")); err == nil {
				t.Errorf("%s: `p202 %s` takes more positionals than the tool declares", s.Name, strings.Join(s.Command, " "))
			}
		} else if len(s.Args) > 0 {
			t.Errorf("%s: `p202 %s` has no Args validator to check its positionals against", s.Name, strings.Join(s.Command, " "))
		}
	}
}

// A command that confirms, deletes or discards is never offered as a read,
// and a delete is marked destructive.
func TestMCPWriteToolsAreMarked(t *testing.T) {
	deleting := regexp.MustCompile(`^(delete|remove|discard|erase)`)
	for _, s := range mcpAllToolSpecs() {
		c, err := s.command(rootCmd)
		if err != nil {
			t.Fatal(err)
		}
		if s.readOnly() && (c.Flags().Lookup("force") != nil || c.Flags().Lookup("dry-run") != nil) {
			t.Errorf("%s is listed as a read, but `p202 %s` has --force or --dry-run", s.Name, strings.Join(s.Command, " "))
		}
		if deleting.MatchString(c.Name()) && s.Kind != mcpDelete {
			t.Errorf("%s runs `p202 %s` and is not kind delete", s.Name, strings.Join(s.Command, " "))
		}
	}
}

func TestMCPToolArgv(t *testing.T) {
	cases := []struct {
		tool, input string
		want        []string
		wantErr     string
	}{
		{"campaign_list", `{}`, []string{"campaign", "list"}, ""},
		{"campaign_list", ``, []string{"campaign", "list"}, ""},
		{"campaign_list", `{"limit":"5","with_stats":true,"period":"last7"}`, []string{"campaign", "list", "--limit=5", "--period=last7", "--with-stats=true"}, ""},
		{"campaign_list", `{"limit":5}`, []string{"campaign", "list", "--limit=5"}, ""},
		{"campaign_list", `{"with_stats":false}`, []string{"campaign", "list", "--with-stats=false"}, ""},
		{"campaign_list", `{"days":7}`, []string{"campaign", "list", "--days=7"}, ""},
		{"campaign_list", `{"days":1.5}`, nil, "days must be a whole number"},
		{"campaign_list", `{"days":"7"}`, nil, "days must be a number"},
		{"campaign_list", `{"limt":"5"}`, nil, "does not take limt"},
		{"campaign_list", `{"limit":null}`, nil, "limit is null"},
		{"campaign_list", `{"limit":true}`, nil, "limit must be a string"},
		{"campaign_list", `{"url_contains":"--force"}`, []string{"campaign", "list", "--url-contains=--force"}, ""},
		{"campaign_list", `[]`, nil, "must be a JSON object"},
		{"campaign_list", `{} {}`, nil, "must be one JSON object"},
		{"campaign_list", `{"force":true}`, nil, "does not take force"},
		{"campaign_get", `{"id":"12"}`, []string{"campaign", "get", "--", "12"}, ""},
		{"campaign_get", `{"id":12}`, []string{"campaign", "get", "--", "12"}, ""},
		{"campaign_get", `{"id":"-5"}`, nil, "id must be a numeric id"},
		{"campaign_get", `{"id":"1/conversions"}`, nil, "id must be a numeric id"},
		{"campaign_get", `{"id":"../users"}`, nil, "id must be a numeric id"},
		{"campaign_get", `{}`, nil, "campaign_get needs id"},
		{"campaign_get", `{"id":""}`, nil, "id must be a numeric id"},
		{"campaign_get", `{"id":null}`, nil, "id is null; it needs a value"},
		{"campaign_get", `{"id":"1","id":"2"}`, nil, "give id once"},
		{"campaign_get", `{"id":true}`, nil, "id must be a string"},
		{"change_discard", `{"change_id":"chg_1/apply?"}`, nil, "change_id must be a change id"},
		{"change_show", `{"change_id":"chg_abc123"}`, []string{"change", "show", "--", "chg_abc123"}, ""},
		{"report_groups", `{}`, nil, "report_groups needs by"},
		{"campaign_optimize", `{"campaign_id":"5","aff_campaign_id":"9"}`, nil, "does not take aff_campaign_id"},
		{"campaign_delete", `{"id":"7"}`, []string{"campaign", "delete", "--force", "--", "7"}, ""},
		{"campaign_delete", `{"id":"7","dry_run":true}`, []string{"campaign", "delete", "--dry-run=true", "--force", "--", "7"}, ""},
		{"campaign_delete", `{"ids":"7,8"}`, []string{"campaign", "delete", "--ids=7,8", "--force"}, ""},
		{"change_apply", `{"change_id":"chg_abc"}`, []string{"change", "apply", "--force", "--", "chg_abc"}, ""},
		{"ppc_network_update", `{"id":"4","ppc_network_name":"Main"}`, []string{"ppc-network", "update", "--ppc-network-name=Main", "--", "4"}, ""},
		{"ppc_network_update", `{"ppc_network_name":"Main"}`, nil, "ppc_network_update needs id"},
		{"ppc_network_delete", `{"id":"4","dry_run":true}`, []string{"ppc-network", "delete", "--dry-run=true", "--force", "--", "4"}, ""},
		{"ppc_account_update", `{"id":"9","ppc_account_default":"1","ppc_network_id":"4"}`, []string{"ppc-account", "update", "--ppc-account-default=1", "--ppc-network-id=4", "--", "9"}, ""},
		{"ppc_account_update", `{"id":"9","ppc_network_id":"../4"}`, nil, "ppc_network_id must be a numeric id"},
		{"ppc_account_update", `{"id":"9","ppc_network_id":"none"}`, nil, "ppc_network_id must be a numeric id"},
		{"ppc_account_create", `{"ppc_account_name":"A","ppc_network_id":"none"}`, nil, "ppc_network_id must be a numeric id"},
		{"report_summary", `{"ppc_network_id":"none"}`, []string{"report", "summary", "--ppc-network-id=none"}, ""},
		{"ppc_account_delete", `{"ids":"9,10"}`, []string{"ppc-account", "delete", "--ids=9,10", "--force"}, ""},
		{"category_update", `{"id":"2","aff_network_name":"Offers"}`, []string{"aff-network", "update", "--aff-network-name=Offers", "--", "2"}, ""},
		{"category_delete", `{"id":"2","dry_run":true}`, []string{"aff-network", "delete", "--dry-run=true", "--force", "--", "2"}, ""},
		{"text_ad_create", `{"text_ad_name":"N","text_ad_headline":"H","text_ad_description":"D","text_ad_display_url":"example.com","aff_campaign_id":3}`,
			[]string{"text-ad", "create", "--aff-campaign-id=3", "--text-ad-description=D", "--text-ad-display-url=example.com", "--text-ad-headline=H", "--text-ad-name=N"}, ""},
		{"text_ad_create", `{"text_ad_name":"N","text_ad_headline":"H","text_ad_description":"D","text_ad_display_url":"example.com","text_ad_type":"1","landing_page_id":"7"}`,
			[]string{"text-ad", "create", "--landing-page-id=7", "--text-ad-description=D", "--text-ad-display-url=example.com", "--text-ad-headline=H", "--text-ad-name=N", "--text-ad-type=1"}, ""},
		{"text_ad_create", `{"text_ad_name":"N","text_ad_headline":"H","text_ad_description":"D","text_ad_display_url":"x","landing_page_id":"../7"}`, nil, "landing_page_id must be a numeric id"},
		{"text_ad_update", `{"id":"5","text_ad_type":"1","landing_page_id":"7"}`, []string{"text-ad", "update", "--landing-page-id=7", "--text-ad-type=1", "--", "5"}, ""},
		{"text_ad_update", `{"text_ad_headline":"H"}`, nil, "text_ad_update needs id"},
		{"text_ad_delete", `{"id":"5","dry_run":true}`, []string{"text-ad", "delete", "--dry-run=true", "--force", "--", "5"}, ""},
		{"text_ad_delete", `{"ids":"5,6"}`, []string{"text-ad", "delete", "--ids=5,6", "--force"}, ""},
		{"report_summary", `{"all_profiles":true}`, nil, "does not take all_profiles"},
		{"click_list", `{"follow":true}`, nil, "does not take follow"},
	}
	for _, tc := range cases {
		spec, ok := findMCPSpec(tc.tool)
		if !ok {
			t.Fatalf("no tool %s", tc.tool)
		}
		got, err := mcpToolArgv(rootCmd, spec, []byte(tc.input))
		if tc.wantErr != "" {
			if err == nil || !strings.Contains(err.Error(), tc.wantErr) {
				t.Errorf("%s %s: want error containing %q, got %v (argv %q)", tc.tool, tc.input, tc.wantErr, err, got)
			} else if exitCodeForError(err) != 1 {
				t.Errorf("%s %s: exit code %d, want 1 (validation)", tc.tool, tc.input, exitCodeForError(err))
			} else if strings.Contains(err.Error(), tc.tool) && !strings.Contains(hintFor(err), tc.tool+" takes: ") {
				t.Errorf("%s %s: hint %q does not list what the tool takes", tc.tool, tc.input, hintFor(err))
			}
			continue
		}
		if err != nil {
			t.Errorf("%s %s: %v", tc.tool, tc.input, err)
			continue
		}
		if !reflect.DeepEqual(got, tc.want) {
			t.Errorf("%s %s:\n got %q\nwant %q", tc.tool, tc.input, got, tc.want)
		}
	}
}

func TestMCPTextNamesToolsAndArguments(t *testing.T) {
	got := mcpText("Filter by ID (from `p202 aff-network list`, or `campaign list`); with --with-stats, see `p202 shell` or `breakdown device_type`; `p202 destination deliveries`")
	want := "Filter by ID (from category_list, or campaign_list); with with_stats, see `p202 shell` or `breakdown device_type`; destination_deliveries"
	if got != want {
		t.Fatalf("got  %q\nwant %q", got, want)
	}
}

// mcpFakeInstall answers every GET with an empty list and records every
// request, so a test can see what a tool sent.
type mcpFakeInstall struct {
	mu   sync.Mutex
	hits []string
}

func (f *mcpFakeInstall) server(t *testing.T) *httptest.Server {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		f.mu.Lock()
		f.hits = append(f.hits, r.Method+" "+r.URL.RequestURI())
		f.mu.Unlock()
		switch {
		case r.URL.Path == "/api/versions":
			_, _ = w.Write([]byte(`{"data":{"preferred":"v3","supported":["v3"]}}`))
		case r.URL.Path == "/api/v3/capabilities":
			_, _ = w.Write([]byte(`{"data":{"features":{"staged_writes":true,"delete_dry_run":true},"cli":true,"principal":{"target_id":"` + fixtureTargetID + `","user_id":1,"roles":["Super user"],"scopes":["*"]}}}`))
		case r.Method == http.MethodGet:
			_, _ = w.Write([]byte(`{"data":[],"pagination":{"total":0,"limit":50,"offset":0}}`))
		case r.Method == http.MethodDelete && r.URL.Query().Get("staged") == "1":
			// A staged write answers 202 with the change it recorded.
			w.WriteHeader(http.StatusAccepted)
			_, _ = w.Write([]byte(`{"data":{"change_id":"chg_1","status":"pending"}}`))
		case r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusNoContent)
		default:
			w.WriteHeader(http.StatusCreated)
			_, _ = w.Write([]byte(`{"data":{"aff_campaign_id":9,"aff_campaign_name":"X"}}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv
}

func (f *mcpFakeInstall) requests() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	return append([]string(nil), f.hits...)
}

func mcpExecute(t *testing.T, args ...string) (string, string, error) {
	t.Helper()
	t.Cleanup(func() { mcpToolRun = false })
	return executeCommand(args...)
}

// mcpReadToolRequired are the arguments a read tool needs before it sends a
// request, beyond its ids.
var mcpReadToolRequired = map[string]map[string]interface{}{
	"ltv_reconcile_preview":     {"export": map[string]any{"version": 1, "profiles": []any{map[string]any{"customer_id": 1, "events": []any{}}}}},
	"ltv_reconcile_receipt":     {"batch": "1111111111111111111111111111111111111111111111111111111111111111"},
	"goal_plan_preview":         {"plan": map[string]interface{}{"version": 1}},
	"offer_test_preview":        {"plan": map[string]any{}},
	"offer_test_report":         {"approval": "example"},
	"integration_get":           {"key": "webhook-4"},
	"report_groups":             {"by": "campaign"},
	"report_crosstab":           {"rows": "country", "cols": "ppc_account"},
	"report_breakeven":          {"aff_campaign_id": "1"},
	"report_client":             {"period": "last30"},
	"report_account_health":     {"export": "Campaign,Cost\nBrand,10"},
	"report_bids":               {"aff_campaign_id": "1"},
	"forecast":                  {"metric": "clicks"},
	"click_filter_test":         {"ip": "203.0.113.7"},
	"destination_check_payload": {"payload": `{"data":[{"event_name":"Purchase"}]}`},
	"destination_hash_match":    {"value": "jo@example.com"},
	"report_claims":             {"claimed_conversions": "3:480"},
	// Maxx's keys go into the request path, so "1" is refused before any request.
	"maxx_site_seen":            {"site_key": "p202_abcdefgh1234"},
	"maxx_experiment_get":       {"key": "exp_abcdefgh1234"},
	"maxx_experiment_changes":   {"key": "exp_abcdefgh1234"},
	"maxx_experiment_stats":     {"key": "exp_abcdefgh1234"},
	"maxx_experiment_sources":   {"key": "exp_abcdefgh1234"},
	"maxx_experiment_results":   {"key": "exp_abcdefgh1234"},
	"maxx_experiment_insights":  {"key": "exp_abcdefgh1234"},
	"maxx_experiment_live":      {"key": "exp_abcdefgh1234"},
	"maxx_experiment_test_plan": {"key": "exp_abcdefgh1234"},
	"report_test_plan":          {"baseline": "3.2", "visitors_per_day": "4000"},
	"agent_guard_check":         {"tool": "ad_campaign_activate"},
	"tracker_check_links":       {"link": []string{"https://example.com/lp?utm_source=google"}},
	// It needs one source of copy; pasted copy is the one with no ids.
	"text_ad_check_copy": {"copy": "H1: Spring sale on boots"},
}

// A read tool's POST that changes no setup (api.isReadOnlyPost), with why.
var mcpReadToolPosts = map[string]string{
	"POST /api/v3/ltv/revenue/reconcile/preview": "ltv_reconcile_preview",
	"POST /api/v3/ltv/offer-pools/preview":       "offer_pools_preview",
	"POST /api/v3/ltv/offer-pools/compare":       "offer_pools_compare",
	"POST /api/v3/goals/plan/preview":            "goal_plan_preview",
	"POST /api/v3/ltv/offer-tests/preview":       "offer_test_preview",
	// The server fetches the page's own saved URL and keeps what it found
	// beside the page; it asks a read scope.
	"POST /api/v3/landing-pages/1/check": "landing_page_check",
	// A check logs the decision it answers; it asks a read scope and changes no setup.
	"POST /api/v3/agent-guard/check": "agent_guard_check",
	// The server checks the export it is sent and keeps nothing; it asks a
	// read scope.
	"POST /api/v3/reports/account-health": "report_account_health",
	// The install reads the body or the value it is sent, answers, and keeps nothing.
	"POST /api/v3/destinations/payload-check": "destination_check_payload",
	"POST /api/v3/destinations/hash-match":    "destination_hash_match",
	// Each link is checked and nothing is stored; it posts because 300 links do not fit in an address.
	"POST /api/v3/trackers/check-links": "tracker_check_links",
	// The server checks the copy it is sent, or the account's saved text ads,
	// and keeps nothing; it asks a read scope.
	"POST /api/v3/text-ads/check-copy": "text_ad_check_copy",
}

// Every read tool, run with placeholder arguments, asks the install for data
// and sends no write.
func TestMCPReadToolsSendNoWrites(t *testing.T) {
	for _, s := range mcpAllToolSpecs() {
		if !s.readOnly() {
			continue
		}
		fake := &mcpFakeInstall{}
		srv := fake.server(t)
		tmp := t.TempDir()
		setTestHome(t, tmp)
		writeTestConfig(t, tmp, srv.URL, "test-key-123456")
		input := map[string]interface{}{}
		for _, a := range s.Args {
			input[a.Name] = "1"
			if a.Pattern == mcpChangeID {
				input[a.Name] = "chg_1"
			}
		}
		for name, value := range mcpReadToolRequired[s.Name] {
			input[name] = value
		}
		body, err := json.Marshal(input)
		if err != nil {
			t.Fatal(err)
		}
		_, stderr, err := mcpExecute(t, "mcp", "call", s.Name, "--input", string(body))
		data := 0
		for _, hit := range fake.requests() {
			if !strings.HasPrefix(hit, "GET ") && mcpReadToolPosts[hit] != s.Name {
				t.Errorf("%s is a read tool and sent %s", s.Name, hit)
			}
			if !strings.HasPrefix(hit, "GET /api/versions") && !strings.HasPrefix(hit, "GET /api/v3/capabilities") {
				data++
			}
		}
		// A tool that fails before asking for any data has proved nothing
		// about what it sends.
		if data == 0 && err != nil {
			t.Errorf("%s sent no data request (err %v, stderr %s); give it the arguments it needs in mcpReadToolRequired", s.Name, err, stderr)
		}
	}
}

func TestMCPCallCarriesProfileAndStaged(t *testing.T) {
	first, second := &mcpFakeInstall{}, &mcpFakeInstall{}
	firstSrv, secondSrv := first.server(t), second.server(t)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfigWithProfiles(t, tmp, "first", map[string]map[string]interface{}{
		"first":  {"url": firstSrv.URL, "api_key": "first-key-123456"},
		"second": {"url": secondSrv.URL, "api_key": "second-key-123456"},
	})
	pinFixture(t, secondSrv.URL)
	stdout, stderr, err := mcpExecute(t, "--profile", "second", "--staged", "mcp", "call", "campaign_create",
		"--input", `{"aff_campaign_name":"X","aff_campaign_url":"https://example.com/o","aff_campaign_payout":"1","aff_network_id":"1"}`)
	if err != nil {
		t.Fatalf("mcp call: %v\nstderr: %s", err, stderr)
	}
	if len(first.requests()) != 0 {
		t.Fatalf("the active profile's install was called: %q", first.requests())
	}
	var post string
	for _, hit := range second.requests() {
		if strings.HasPrefix(hit, "POST ") {
			post = hit
		}
	}
	if !strings.Contains(post, "staged=1") {
		t.Fatalf("the write was not staged: %q", second.requests())
	}
	if strings.Contains(strings.TrimSpace(stdout), "\n") || !json.Valid([]byte(stdout)) {
		t.Fatalf("stdout is not one line of JSON: %q", stdout)
	}
}

// The report tools that can leave rows out answer with truncated; what a
// page's truncated means, and that offset + limit reads on, the instructions
// say once for every tool (every API answer to a request taking offset
// carries it); crosstab's, which also counts columns, its description says.
// The one-page ones take the offset that reads on.
func TestMCPReportToolsSayWhenRowsRemain(t *testing.T) {
	cat, err := buildMCPCatalog(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	tools := map[string]mcpTool{}
	for _, tool := range cat.Tools {
		tools[tool.Name] = tool
	}
	if !strings.Contains(cat.Instructions, "truncated: true: rows remain") || !strings.Contains(cat.Instructions, "offset + limit") {
		t.Errorf("the instructions do not say what a page's truncated means: %q", cat.Instructions)
	}
	if !strings.Contains(tools["report_crosstab"].Description, "truncated: true") {
		t.Errorf("report_crosstab's description does not say what its truncated means: %q", tools["report_crosstab"].Description)
	}
	for _, name := range []string{"report_breakdown", "report_breakeven"} {
		for _, arg := range []string{"limit", "offset"} {
			if _, ok := tools[name].InputSchema.Properties[arg]; !ok {
				t.Errorf("%s takes no %s", name, arg)
			}
		}
	}

	_, requests := depthServer(t, pagedBreakdown(80, true))
	for tool, input := range map[string]string{
		"report_breakdown": `{"breakdown":"keyword","offset":"20"}`,
		"report_breakeven": `{"aff_campaign_id":"3","limit":"20","offset":"20"}`,
		"report_losers":    `{"breakdown":"keyword","no_attribution_check":true}`,
	} {
		stdout, stderr, err := mcpExecute(t, "mcp", "call", tool, "--input", input)
		if err != nil {
			t.Fatalf("%s: %v\nstderr: %s", tool, err, stderr)
		}
		want := `"truncated":true`
		if tool == "report_losers" {
			want = `"truncated":false`
		}
		if !strings.Contains(stdout, want) {
			t.Errorf("%s: the answer must carry %s, got %.200s", tool, want, stdout)
		}
	}
	if n := len(requests()); n < 4 {
		t.Errorf("the calls reached the install %d times", n)
	}
}

func TestMCPCallIsCompactJSONWhateverTheConfigSays(t *testing.T) {
	fake := &mcpFakeInstall{}
	srv := fake.server(t)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfigWithDefaults(t, tmp, srv.URL, "test-key-123456", map[string]string{"output.format": "table"})
	t.Setenv(outputEnvVar, "csv")
	stdout, stderr, err := mcpExecute(t, "mcp", "call", "campaign_list")
	if err != nil {
		t.Fatalf("mcp call: %v\nstderr: %s", err, stderr)
	}
	if strings.TrimSpace(stdout) != `{"data":[],"pagination":{"limit":50,"offset":0,"total":0}}` {
		t.Fatalf("stdout = %q", stdout)
	}
}

func TestMCPCallDeleteNeedsNoTerminal(t *testing.T) {
	fake := &mcpFakeInstall{}
	srv := fake.server(t)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	pinFixture(t, srv.URL)
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	_, stderr, err := mcpExecute(t, "mcp", "call", "campaign_delete", "--input", `{"id":"7"}`)
	if err != nil {
		t.Fatalf("mcp call: %v\nstderr: %s", err, stderr)
	}
	found := false
	for _, hit := range fake.requests() {
		found = found || strings.HasPrefix(hit, "DELETE /api/v3/campaigns/7")
	}
	if !found {
		t.Fatalf("no DELETE sent: %q", fake.requests())
	}
}

func TestMCPCallRefusals(t *testing.T) {
	fake := &mcpFakeInstall{}
	srv := fake.server(t)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	for _, tc := range []struct {
		args []string
		want string
	}{
		{[]string{"mcp", "call", "campaign_delete", "--read-only", "--input", `{"id":"7"}`}, "this server is read-only"},
		{[]string{"mcp", "call", "no_such_tool"}, `there is no MCP tool "no_such_tool"`},
		{[]string{"mcp", "call", "campaign_list", "--input", `{"bogus":1}`}, "does not take bogus"},
		{[]string{"--staged", "mcp", "call", "change_apply", "--input", `{"change_id":"chg_1"}`}, "only proposes changes"},
		{[]string{"--staged", "mcp", "call", "change_discard", "--input", `{"change_id":"chg_1"}`}, "only proposes changes"},
		{[]string{"--staged", "mcp", "call", "destination_test", "--input", `{"id":"4"}`}, "only proposes changes"},
	} {
		_, _, err := mcpExecute(t, tc.args...)
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%q: want %q, got %v", tc.args, tc.want, err)
		}
		// The staged refusal is true of a test fire as of an apply: the hint
		// names the tool's own command, never another's.
		if tc.args[0] == "--staged" {
			want := "`p202 " + strings.ReplaceAll(strings.Join(tc.args[3:4], ""), "_", " ")
			if hint := hintFor(err); !strings.Contains(hint, want) || strings.Count(hint, "`p202 ") != 1 || strings.Contains(err.Error(), "acts on a proposed change") {
				t.Errorf("%q: hint %q, want one command, %s", tc.args, hint, want)
			}
		}
		if exitCodeForError(err) != 1 {
			t.Errorf("%q: exit %d, want 1", tc.args, exitCodeForError(err))
		}
	}
	if len(fake.requests()) != 0 {
		t.Fatalf("a refused call reached the install: %q", fake.requests())
	}
}

// A server that only proposes changes cannot apply or discard them: a model
// that could stage a write and then apply it would make --staged mean
// nothing.
func TestMCPStagedCatalogLeavesOutApplying(t *testing.T) {
	cat, err := buildMCPCatalog(rootCmd, false, true)
	if err != nil {
		t.Fatal(err)
	}
	for _, tool := range cat.Tools {
		if tool.Name == "change_apply" || tool.Name == "change_discard" {
			t.Errorf("a staged server lists %s", tool.Name)
		}
	}
	if !strings.Contains(cat.Instructions, "only proposes changes") {
		t.Errorf("a staged server's instructions do not say it only proposes: %q", cat.Instructions)
	}
	full, _ := buildMCPCatalog(rootCmd, false, false)
	if strings.Join(full.StagedExcludes, ",") != "change_apply,change_discard" {
		t.Errorf("staged_excludes = %q", full.StagedExcludes)
	}
}

// No tool argument may be a root flag in disguise: a command's own flag
// named like one would be listed, and the model could set it.
func TestMCPToolsTakeNoRootFlag(t *testing.T) {
	root := map[string]bool{"help": true, "version": true}
	rootCmd.PersistentFlags().VisitAll(func(f *pflag.Flag) { root[strings.ReplaceAll(f.Name, "-", "_")] = true })
	cat, err := buildMCPCatalog(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	deferred, err := buildMCPDeferredTools(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	for _, tool := range append(append([]mcpTool{}, cat.Tools...), deferred...) {
		for name := range tool.InputSchema.Properties {
			if name == "task_target" && (!tool.Annotations.ReadOnlyHint || tool.Name == "change_list" || tool.Name == "change_show" || tool.Name == "offer_pools_preview" || tool.Name == "offer_pools_get" || tool.Name == "tracker_get_url") {
				// A precondition only. An argument cannot override the server pin.
				continue
			}
			if root[name] {
				t.Errorf("%s takes %s, a root flag", tool.Name, name)
			}
		}
	}
}

func TestMCPCallReadsItsArgumentsFromStdin(t *testing.T) {
	fake := &mcpFakeInstall{}
	srv := fake.server(t)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	t.Setenv(outputEnvVar, "xml") // not an output format; mcp ignores it
	withStdinText(t, `{"limit":"7"}`)
	if _, stderr, err := mcpExecute(t, "mcp", "call", "campaign_list", "--input", "-"); err != nil {
		t.Fatalf("mcp call: %v\n%s", err, stderr)
	}
	if !mcpHit(fake.requests(), "GET /api/v3/campaigns?limit=7") {
		t.Fatalf("requests: %q", fake.requests())
	}
	withStdinText(t, `{"url_contains":"`+strings.Repeat("x", mcpMaxInputBytes)+`"}`)
	_, _, err := mcpExecute(t, "mcp", "call", "campaign_list", "--input", "-")
	if err == nil || !strings.Contains(err.Error(), "over 262144 bytes") || exitCodeForError(err) != 1 {
		t.Fatalf("an oversized input answered %v", err)
	}
}

func withStdinText(t *testing.T, text string) {
	t.Helper()
	r, w, err := os.Pipe()
	if err != nil {
		t.Fatal(err)
	}
	go func() {
		_, _ = w.WriteString(text)
		_ = w.Close()
	}()
	old := os.Stdin
	os.Stdin = r
	t.Cleanup(func() {
		os.Stdin = old
		_ = r.Close()
	})
}

func mcpHit(hits []string, want string) bool {
	for _, h := range hits {
		if h == want {
			return true
		}
	}
	return false
}

func TestMCPCatalogNamesRenamedToolsForTheRelay(t *testing.T) {
	cat, err := buildMCPCatalog(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	if cat.Renamed["aff_network_list"] != "category_list" {
		t.Fatalf("renamed = %v, want aff_network_list -> category_list", cat.Renamed)
	}
	for _, tool := range cat.Tools {
		if _, old := mcpRenamedTools[tool.Name]; old {
			t.Errorf("the catalogue lists %s, an older name", tool.Name)
		}
	}
}
