package cmd

import (
	"bytes"
	"encoding/json"
	"fmt"
	"net/url"
	"os"
	"slices"
	"strings"
	"testing"

	"p202/internal/outputspec"
)

// outputFieldCommands are the reports an agent plans --fields, --keys and
// filters for, so their rows are known before the first call.
var outputFieldCommands = []string{
	"p202 report summary", "p202 report breakdown", "p202 report timeseries", "p202 report daypart",
	"p202 report weekpart", "p202 report crosstab", "p202 report breakeven", "p202 report winners",
	"p202 report losers", "p202 report groups", "p202 dashboard", "p202 analytics",
	"p202 attribution breakdown", "p202 attribution journeys", "p202 attribution journey",
	"p202 ltv summary", "p202 ltv breakdown", "p202 ltv customers", "p202 user apikey create",
}

func TestOutputFieldsMatchTheOpenAPIDocument(t *testing.T) {
	doc, err := os.ReadFile(repoPath("docs", "openapi.yaml"))
	if err != nil {
		t.Fatal(err)
	}
	want, err := outputspec.Generate(doc, outputspec.Commands)
	if err != nil {
		t.Fatalf("internal/outputspec/commands.go no longer fits docs/openapi.yaml: %v", err)
	}
	got, err := os.ReadFile("output_fields_gen.go")
	if err != nil {
		t.Fatal(err)
	}
	if bytes.Equal(got, want) {
		return
	}
	have, now := strings.Split(string(got), "\n"), strings.Split(string(want), "\n")
	for i := range now {
		if i >= len(have) || have[i] != now[i] {
			old := "nothing"
			if i < len(have) {
				old = have[i]
			}
			t.Fatalf("cmd/output_fields_gen.go is not what docs/openapi.yaml says; run `go generate ./...` in go-cli/ and commit it.\n"+
				"line %d has  %s\nit should be %s", i+1, strings.TrimSpace(old), strings.TrimSpace(now[i]))
		}
	}
	t.Fatal("cmd/output_fields_gen.go is longer than docs/openapi.yaml says; run `go generate ./...` in go-cli/ and commit it")
}

func TestCommandsJSONListsOutputFields(t *testing.T) {
	setTestHome(t, t.TempDir())
	listed := map[string]commandInfo{}
	for _, c := range commandsJSON(t).Commands {
		listed[c.Path] = c
	}
	for _, path := range outputFieldCommands {
		c := listed[path]
		if len(c.OutputFields) == 0 || c.OutputRows == "" {
			t.Errorf("%s lists no output_fields", path)
		}
		for _, f := range c.OutputFields {
			if f.Name == "" || f.Type == "" {
				t.Errorf("%s: a field without a name or a type: %+v", path, f)
			}
		}
	}
	for path := range outputFieldsGen {
		if !listed[path].Runnable {
			t.Errorf("%s has output fields and is not a command that runs", path)
		}
	}
	names := []string{}
	for _, f := range listed["p202 attribution journey"].OutputFields {
		names = append(names, f.Name)
	}
	if !slices.Contains(names, "touches[].signals") || !slices.Contains(names, "credits[].touches[].credit") {
		t.Errorf("attribution journey does not list its touches' fields: %v", names)
	}
}

func TestLongHelpNamesTheOutput(t *testing.T) {
	for path, want := range map[string]string{
		"p202 attribution breakdown": "Output: data[] with key, name, clicks,",
		"p202 attribution journeys":  "length_distribution (touches, conversions), time_to_convert,",
		"p202 attribution journey":   "credits (model_id, model_name, model_type, touches (position, click_id, credit, revenue)), pending (",
		"p202 report losers":         "bucket, reason, payout, payout_net, sales, assisted_conversions, first_touch_roi, first_touch_roi_at_least, attribution_checked, sure_over_target.",
		"p202 report winners":        "Beside it: truncated. `p202 commands --json report winners` says",
		"p202 user apikey create":    "Output: data with user_id, api_key, scope, label, created_at.",
	} {
		out, _, err := executeCommand(append(strings.Fields(path)[1:], "--help")...)
		if err != nil {
			t.Fatal(err)
		}
		if !strings.Contains(strings.Join(strings.Fields(out), " "), want) {
			t.Errorf("%s --help does not say %q:\n%s", path, want, out)
		}
		// The tree says it in output_fields, and search ranks its long text.
		for _, c := range commandsJSON(t, strings.Fields(path)[1:]...).Commands {
			if strings.Contains(c.Long, "Output:") {
				t.Errorf("%s: long repeats output_fields:\n%s", path, c.Long)
			}
		}
	}
}

// The fields a command computes are written by hand in
// internal/outputspec/commands.go. Between them these runs print every one,
// and print nothing the table leaves out.
func TestComputedOutputFieldsAreListed(t *testing.T) {
	const metrics = `"total_clicks":100,"total_click_throughs":90,"total_leads":%d,"total_income":%d,"total_cost":500,"total_net":%d,"epc":1,"avg_cpc":5,"conv_rate":5,"roi":-10,"cpa":100`
	row := func(id, leads, income int) string {
		return fmt.Sprintf(`{"id":%d,"name":"row %d",`+metrics+`}`, id, id, leads, income, income-500)
	}
	// Row 21 loses and row 22 earns; the attribution report has both.
	answer := func(attribution string) func(string, url.Values) (int, string) {
		return func(path string, q url.Values) (int, string) {
			switch {
			case strings.HasSuffix(path, "/attribution/models") && q.Get("type") == "last_touch":
				return 200, lastTouchModels
			case strings.HasSuffix(path, "/attribution/models"):
				return 200, firstTouchModels
			case strings.HasSuffix(path, "/attribution/reports/breakdown"):
				if attribution == "" {
					if q.Has("keys") || q.Has("offset") {
						return 422, `{"error":true,"message":"Unknown parameter(s): keys, offset","status":422,"field_errors":{"keys":"Valid parameters: group_by"}}`
					}
					return 200, `{"data":[{"key":"99","roi":1,"assisted_conversions":0}],"meta":{"groups":3,"backfill":null}}`
				}
				return 200, attribution
			case strings.HasSuffix(path, "/reports/waste"):
				return 200, `{"data":[{"id":21,"sure_over_target":97}],"matching":1,"limit":500,"offset":0}`
			case strings.HasSuffix(path, "/campaigns/1"):
				return 200, `{"data":{"aff_campaign_id":1,"aff_campaign_payout":12.5}}`
			case strings.HasSuffix(path, "/reports/breakdown"):
				return 200, `{"data":[` + row(21, 1, 60) + `,` + row(22, 30, 1800) + `],"breakdown":"ppc_account","available_breakdowns":[],` +
					`"truncated":false,"limit":50,"offset":0,"currency":"USD","other_currencies":[]}`
			}
			return 404, `{"error":true,"message":"not here","status":404}`
		}
	}
	const both = `{"data":[
		{"key":"21","cost":"500.00","attributed_conversions":"1.00000000","roi":-88.0,"assisted_conversions":2,"compare_attributed_conversions":"2.00000000"},
		{"key":"22","cost":"500.00","attributed_conversions":"30.00000000","roi":120.0,"assisted_conversions":4,"compare_attributed_conversions":"31.00000000"}],
		"totals":{},"meta":{"groups":2,"backfill":null,"cohort":"click"}}`
	// Each row earned more than its cost in USD, and something in EUR.
	mixed := strings.NewReplacer(`"roi":-88.0`, `"attributed_revenue":"600.00000","roi":null,"currency":"USD","other_currencies":[{"currency":"EUR","attributed_conversions":"1.00000000","attributed_revenue":"5.00000"}]`,
		`"roi":120.0`, `"attributed_revenue":"900.00000","roi":null,"currency":"USD","other_currencies":[{"currency":"EUR","attributed_conversions":"1.00000000","attributed_revenue":"5.00000"}]`).Replace(both)

	printed := map[string]map[string]bool{}
	for _, tc := range []struct{ command, attribution, args string }{
		{"p202 report losers", both, "--breakdown ppc_account --payout 60 --min-sure 0"},
		{"p202 report losers", "", "--breakdown ppc_account --payout 60 --min-sure 0"},
		{"p202 report losers", mixed, "--breakdown ppc_account --max-cpc 1"},
		{"p202 report winners", both, "--breakdown ppc_account --payout 60"},
		{"p202 report winners", mixed, "--breakdown ppc_account"},
		{"p202 report winners", "", "--breakdown ppc_account --payout 60"},
		{"p202 report breakeven", both, "--breakdown ppc_account --aff-campaign-id 1"},
		{"p202 report crosstab", both, "--rows campaign --cols country --metric total_cost"},
	} {
		wasteServer(t, true, answer(tc.attribution))
		out, stderr, err := executeCommand(append(strings.Fields(tc.command)[1:], append(strings.Fields(tc.args), "--json")...)...)
		if err != nil {
			t.Fatalf("%s %s: %v\n%s", tc.command, tc.args, err, stderr)
		}
		var top map[string]json.RawMessage
		var rows struct {
			Data []map[string]interface{} `json:"data"`
		}
		if err := json.Unmarshal([]byte(out), &top); err != nil {
			t.Fatalf("%s: %v\n%s", tc.command, err, out)
		}
		if err := json.Unmarshal([]byte(out), &rows); err != nil || len(rows.Data) == 0 {
			t.Fatalf("%s %s printed no rows (%v):\n%s\n%s", tc.command, tc.args, err, out, stderr)
		}
		spec := outputFieldsGen[tc.command]
		for k := range top {
			if k != "data" && !slices.Contains(spec.Beside, k) {
				t.Errorf("%s prints %s beside its rows and output_envelope leaves it out", tc.command, k)
			}
		}
		if printed[tc.command] == nil {
			printed[tc.command] = map[string]bool{}
		}
		for _, r := range rows.Data {
			for k := range r {
				if tc.command == "p202 report crosstab" {
					k = map[string]string{"campaign": "<--rows>", "row 21": "<--cols value>", "row 22": "<--cols value>"}[k]
				}
				printed[tc.command][k] = true
				if !slices.ContainsFunc(spec.Fields, func(f outputField) bool { return f.Name == k }) {
					t.Errorf("%s prints %q and output_fields leaves it out", tc.command, k)
				}
			}
		}
	}
	for _, c := range outputspec.Commands {
		for _, f := range c.Add {
			if !printed[c.Path][f.Name] {
				t.Errorf("%s lists %s, which none of these runs printed", c.Path, f.Name)
			}
		}
	}
}
