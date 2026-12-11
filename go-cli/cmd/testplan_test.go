package cmd

import (
	"net/url"
	"strings"
	"testing"
)

const testPlanAnswer = `{"data":{"plan":{"status":"ok","weeks":2,"planned_end":"2026-12-16"}}}`

func TestTestPlanCommandsReadTheirEndpointsWithEveryFlag(t *testing.T) {
	figures := []string{"--baseline", "3.2", "--mde", "12.5", "--confidence", "90", "--power", "85.5",
		"--visitors-per-day", "4000", "--cost-per-visitor", "0.42", "--upstream", "18",
		"--start", "2026-12-02", "--end", "2026-12-30"}
	sent := map[string]string{"baseline": "3.2", "mde": "12.5", "confidence": "90", "power": "85.5",
		"visitors_per_day": "4000", "cost_per_visitor": "0.42", "upstream": "18",
		"start": "2026-12-02", "end": "2026-12-30"}
	cases := []struct {
		args    []string
		path    string
		want    map[string]string
		filters bool
	}{
		{[]string{"report", "test-plan", "--weights", "70,30"}, "reports/test-plan", map[string]string{"weights": "70,30"}, false},
		{[]string{"report", "test-plan", "--variants", "4", "--per-variant"}, "reports/test-plan", map[string]string{"variants": "4", "per_variant": "1"}, false},
		{[]string{"landing-page", "test-plan", "12", "--metric", "click_throughs"}, "landing-pages/12/test-plan", map[string]string{"metric": "click_throughs"}, true},
		{[]string{"rotator", "test-plan", "3", "7"}, "rotators/3/rules/7/test-plan", map[string]string{}, true},
		{[]string{"maxx", "experiment", "test-plan", "exp_abcdefgh1234", "--section", "headline", "--days", "60", "--one-sided", "--correction", "none"},
			"maxx/experiments/exp_abcdefgh1234/test-plan", map[string]string{"section": "headline", "days": "60", "one_sided": "1", "correction": "none"}, false},
	}
	for _, c := range cases {
		t.Run(strings.Join(c.args, " "), func(t *testing.T) {
			_, requests := depthServer(t, func(string, url.Values) (int, string) { return 200, testPlanAnswer })
			args := append(append([]string{}, c.args...), figures...)
			if c.filters {
				args = append(append(args, "--period", "last30"), reportFilterArgs...)
			}
			out, _, err := executeCommand(append(args, "--json")...)
			if err != nil {
				t.Fatalf("%v: %v", c.args, err)
			}
			got := requests()
			if len(got) != 1 || got[0].path != c.path {
				t.Fatalf("requests = %+v, want one to %s", got, c.path)
			}
			want := map[string]string{}
			for k, v := range sent {
				want[k] = v
			}
			for k, v := range c.want {
				want[k] = v
			}
			if c.filters {
				want["period"] = "last30"
				for k, v := range reportFilterQuery {
					want[k] = v
				}
			}
			for k, v := range want {
				if g := got[0].query.Get(k); g != v {
					t.Errorf("%s = %q, want %q", k, g, v)
				}
			}
			if len(got[0].query) != len(want) {
				t.Errorf("sent %v, want exactly %v", got[0].query, want)
			}
			if !strings.Contains(out, "2026-12-16") {
				t.Errorf("output = %s", out)
			}
		})
	}
}

// A figure the server would refuse is refused before any request, naming
// the flag, with the form it takes.
func TestTestPlanFiguresAreRefusedBeforeAnyRequest(t *testing.T) {
	base := []string{"--baseline", "3.2", "--visitors-per-day", "4000"}
	for _, c := range []struct {
		args []string
		flag string
	}{
		{[]string{"--baseline", "0"}, "--baseline"},
		{[]string{"--baseline", "100"}, "--baseline"},
		{[]string{"--baseline", "3.21234"}, "--baseline"},
		{[]string{"--baseline", "0.5%"}, "--baseline"},
		{[]string{"--mde", "0"}, "--mde"},
		{[]string{"--mde", "1001"}, "--mde"},
		{[]string{"--confidence", "50"}, "--confidence"},
		{[]string{"--confidence", "0.95"}, "--confidence"},
		{[]string{"--power", "49"}, "--power"},
		{[]string{"--power", "99.95"}, "--power"},
		{[]string{"--visitors-per-day", "0"}, "--visitors-per-day"},
		{[]string{"--visitors-per-day", "12abc"}, "--visitors-per-day"},
		{[]string{"--visitors-per-day", "4000.5"}, "--visitors-per-day"},
		{[]string{"--visitors-per-day", "100000001"}, "--visitors-per-day"},
		{[]string{"--cost-per-visitor", "-1"}, "--cost-per-visitor"},
		{[]string{"--upstream", "100"}, "--upstream"},
		{[]string{"--start", "2026-02-30"}, "--start"},
		{[]string{"--end", "12/30/2026"}, "--end"},
		{[]string{"--start", "2026-12-30", "--end", "2026-12-30"}, "--end"},
		{[]string{"--weights", "70"}, "--weights"},
		{[]string{"--weights", "70,0"}, "--weights"},
		{[]string{"--weights", "50,50", "--variants", "3"}, "--variants"},
		{[]string{"--weights", "50,50", "--per-variant"}, "--per-variant"},
		{[]string{"--variants", "11"}, "--variants"},
	} {
		_, requests := depthServer(t, nil)
		args := append(append([]string{"report", "test-plan"}, base...), c.args...)
		_, _, err := executeCommand(append(args, "--json")...)
		if err == nil {
			t.Fatalf("%v was accepted", c.args)
		}
		if code := exitCodeForError(err); code != exitCodeForError(validationError("x")) {
			t.Errorf("%v: exit code %d, want the validation one", c.args, code)
		}
		if !strings.Contains(err.Error(), c.flag) || hintFor(err) == "" {
			t.Errorf("%v: error %q, hint %q", c.args, err.Error(), hintFor(err))
		}
		if n := len(requests()); n != 0 {
			t.Errorf("%v: %d requests sent", c.args, n)
		}
	}
	for _, missing := range [][]string{{"--baseline", "3.2"}, {"--visitors-per-day", "4000"}} {
		_, requests := depthServer(t, nil)
		_, _, err := executeCommand(append(append([]string{"report", "test-plan"}, missing...), "--json")...)
		if err == nil || hintFor(err) == "" || exitCodeForError(err) != exitCodeForError(validationError("x")) {
			t.Errorf("%v alone: %v", missing, err)
		}
		if n := len(requests()); n != 0 {
			t.Errorf("%v alone: %d requests sent", missing, n)
		}
	}
	// A test's own plan reads its shape from the test.
	for _, path := range [][]string{{"landing-page", "test-plan", "12"}, {"rotator", "test-plan", "3", "7"}} {
		if _, _, err := executeCommand(append(path, "--weights", "50,50")...); err == nil {
			t.Errorf("%v took --weights", path)
		}
	}
}

func TestTestPlanRefusalsSayWhatToDo(t *testing.T) {
	for _, c := range []struct {
		args         []string
		status       int
		body, hint   string
		validationOK bool
	}{
		{[]string{"landing-page", "test-plan", "12"}, 404, `{"error":true,"message":"Landing page 12 has no split test."}`, "Setup > Landing Pages", false},
		{[]string{"rotator", "test-plan", "3", "8"}, 404, `{"error":true,"message":"Rotator rule not found"}`, "p202 rotator get 3", false},
		{[]string{"rotator", "test-plan", "3", "9"}, 404, `{"error":true,"message":"Not found"}`, "upgrade it", false},
		{[]string{"rotator", "test-plan", "3", "7"}, 409, `{"error":true,"message":"The test sends visitors to one version: give a second version a weight above 0 to plan it."}`, "p202 rotator split-test 3 7", false},
		{[]string{"landing-page", "test-plan", "12"}, 422, `{"error":true,"message":"Missing figures","field_errors":{"baseline":"The test has no conversions in this window"}}`, "--baseline", true},
		{[]string{"landing-page", "test-plan", "12"}, 422, `{"error":true,"message":"Missing figures","field_errors":{"visitors_per_day":"no clicks"}}`, "--visitors-per-day", true},
		{[]string{"maxx", "experiment", "test-plan", "exp_abcdefgh1234"}, 422, `{"error":true,"message":"Which section?","field_errors":{"section":"Required: name one: a, b"}}`, "--section", true},
		{[]string{"maxx", "experiment", "test-plan", "exp_abcdefgh1234"}, 409, `{"error":true,"message":"Section a has 1 variant: a plan covers 2 to 10."}`, "set-sections", false},
		{[]string{"report", "test-plan", "--baseline", "3", "--visitors-per-day", "10"}, 404, `{"error":true,"message":"Not found"}`, "upgrade it", false},
	} {
		depthServer(t, func(string, url.Values) (int, string) { return c.status, c.body })
		_, _, err := executeCommand(c.args...)
		if err == nil {
			t.Fatalf("%v: no error", c.args)
		}
		if h := hintFor(err); !strings.Contains(h, c.hint) {
			t.Errorf("%v (%d): hint %q, want it to mention %q", c.args, c.status, h, c.hint)
		}
		if c.validationOK && exitCodeForError(err) != exitCodeForError(validationError("x")) {
			t.Errorf("%v: exit code %d, want the validation one", c.args, exitCodeForError(err))
		}
	}
}

func TestTestPlanShowsItsOwnDefault(t *testing.T) {
	for _, path := range [][]string{{"landing-page", "test-plan"}, {"rotator", "test-plan"}} {
		cmd, _, err := rootCmd.Find(path)
		if err != nil {
			t.Fatal(err)
		}
		if usage := cmd.Flags().Lookup("show").Usage; !strings.Contains(usage, "(default real)") {
			t.Errorf("%v --show says %q", path, usage)
		}
	}
}

// The split test results' rule is two-sided and Bonferroni, so their plans
// take neither --one-sided nor --correction; only Maxx's fixed-sample plan does.
func TestSplitTestPlansTakeNoFixedSampleFlags(t *testing.T) {
	for _, args := range [][]string{{"report", "test-plan"}, {"landing-page", "test-plan", "12"}, {"rotator", "test-plan", "3", "7"}} {
		for _, flag := range []string{"--one-sided", "--correction"} {
			cmd, _, err := rootCmd.Find(args)
			if err != nil {
				t.Fatal(err)
			}
			if cmd.Flags().Lookup(strings.TrimPrefix(flag, "--")) != nil {
				t.Errorf("%v has %s", args, flag)
			}
		}
	}
}
