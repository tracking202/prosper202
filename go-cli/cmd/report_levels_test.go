package cmd

import (
	"encoding/json"
	"strings"
	"testing"
)

// The levels that split a click by its conversions, and a custom variable by
// its parameter, which the server compares exactly.
func TestReportLevelsAreSentAsTheServerSpellsThem(t *testing.T) {
	cases := []struct {
		args  []string
		param string
		want  string
	}{
		{[]string{"report", "breakdown", "--breakdown", "goal"}, "breakdown", "goal"},
		{[]string{"report", "breakdown", "-b", "Match_Method"}, "breakdown", "match_method"},
		{[]string{"report", "breakdown", "--group-by", " VAR:Ad_ID "}, "breakdown", "var:Ad_ID"},
		{[]string{"analytics", "--group-by", "var:Ad_ID"}, "breakdown", "var:Ad_ID"},
		{[]string{"analytics", "--group-by", "transaction"}, "breakdown", "transaction"},
		{[]string{"report", "waste", "--breakdown", "var:Ad_ID"}, "breakdown", "var:Ad_ID"},
		{[]string{"report", "groups", "--by", "offer, goal,var:Ad_ID,rotator_rule_redirect"}, "by", "campaign,goal,var:Ad_ID,rotator_rule_redirect"},
	}
	for _, c := range cases {
		_, requests := depthServer(t, nil)
		if _, _, err := executeCommand(append(c.args, "--json")...); err != nil {
			t.Fatalf("%v: %v", c.args, err)
		}
		if got := requests(); len(got) != 1 || got[0].query.Get(c.param) != c.want {
			t.Errorf("%v sent %+v, want %s=%s", c.args, got, c.param, c.want)
		}
	}
}

func TestReportLevelsRefuseWhatNamesNothing(t *testing.T) {
	setTestHome(t, t.TempDir()) // nothing configured: refused before the client is built
	for _, args := range [][]string{
		{"report", "breakdown", "--breakdown", "var:"},
		{"report", "groups", "--by", "campaign,var:"},
	} {
		_, _, err := executeCommand(args...)
		if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), "or var:<parameter>") {
			t.Errorf("%v: want a refusal that names var:<parameter>, got %v", args, err)
		}
	}
	_, _, err := executeCommand("report", "groups", "--by", "var:x,VAR:x")
	if err == nil || !strings.Contains(err.Error(), "names var:x twice") {
		t.Errorf("one variable at two levels: %v", err)
	}
}

// Rows by goal hold only clicks that converted, so a command that ranks spend
// without a sale refuses them, even though the server lists them.
func TestRankingCommandsRefuseTheConversionDimensions(t *testing.T) {
	var probes int32
	var queries []string
	srv := capabilitiesServer(t, breakdownDimensions, &probes, &queries)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	for _, command := range []string{"waste", "losers", "winners", "breakeven"} {
		for _, d := range []string{"goal", "Match_Method", "transaction"} {
			_, _, err := executeCommand("report", command, "--breakdown", d)
			if err == nil || exitCodeForError(err) != ExitValidation ||
				!strings.Contains(err.Error(), "--breakdown cannot be "+strings.ToLower(d)+": its rows hold only clicks that converted") {
				t.Errorf("report %s by %s: %v", command, d, err)
			}
			if hint := hintFor(err); !strings.Contains(hint, "campaign") || strings.Contains(hint, "match_method") {
				t.Errorf("report %s by %s: hint %q must list what it takes and nothing else", command, d, hint)
			}
		}
	}
	if len(queries) != 0 {
		t.Errorf("refused commands sent %v", queries)
	}
}

func TestClicksThatDidNotConvertAreNamedSo(t *testing.T) {
	rows := flattenGroups([]map[string]interface{}{
		{"breakdown": "goal", "id": "goal:4", "name": "Goal: Signup"},
		{"breakdown": "goal", "id": nil, "name": nil},
		{"breakdown": "var:ad_id", "id": nil, "name": nil},
	}, 0, nil)
	want := []string{"Goal: Signup", "[not converted]", "[no var:ad_id]"}
	for i, w := range want {
		if rows[i]["group"] != w {
			t.Errorf("row %d is %q, want %q", i, rows[i]["group"], w)
		}
	}
}

func TestWasteRowKeyReadsATextId(t *testing.T) {
	if got, ok := wasteRowKey(json.RawMessage(`"value:41442D31"`)); !ok || got != "value:41442D31" {
		t.Errorf("a custom variable's row id read as %q %v", got, ok)
	}
}

// A reader of the catalogue is told of var:<parameter> beside the list, and
// no tool's schema closes the list to it.
func TestTheCatalogueOffersACustomVariable(t *testing.T) {
	if f := describeFlag(reportBreakdownCmd.Flags().Lookup("breakdown"), false); f.ValuePrefix != "var:" {
		t.Errorf("report breakdown --breakdown has value_prefix %q", f.ValuePrefix)
	}
	tools, err := buildMCPCatalog(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	checked := 0
	for _, tool := range tools.Tools {
		for name, property := range map[string]string{"report_breakdown": "breakdown", "report_groups": "by", "report_crosstab": "cols", "report_losers": "breakdown"} {
			if tool.Name != name {
				continue
			}
			checked++
			p := tool.InputSchema.Properties[property]
			if len(p.Enum) > 0 || !strings.Contains(p.Description, "var:<parameter>") || !strings.Contains(p.Description, "rotator_rule_redirect") {
				t.Errorf("%s.%s = %+v", name, property, p)
			}
			if got := strings.Contains(p.Description, "match_method"); got != (name != "report_losers") {
				t.Errorf("%s.%s lists match_method: %v", name, property, got)
			}
		}
	}
	if checked != 4 {
		t.Errorf("read %d of the 4 tools", checked)
	}
}
