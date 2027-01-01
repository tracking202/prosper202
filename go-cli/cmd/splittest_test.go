package cmd

import (
	"net/url"
	"strings"
	"testing"
)

func TestSplitTestCommandsReadTheirEndpointsWithEveryFlag(t *testing.T) {
	cases := []struct {
		args []string
		path string
		want map[string]string
	}{
		{[]string{"landing-page", "split-test", "12", "--metric", "click_throughs", "--control", "headline-a"},
			"landing-pages/12/split-test", map[string]string{"metric": "click_throughs", "control": "headline-a"}},
		{[]string{"rotator", "split-test", "3", "7", "--control", "41"},
			"rotators/3/rules/7/split-test", map[string]string{"control": "41"}},
	}
	for _, c := range cases {
		t.Run(strings.Join(c.args[:2], " "), func(t *testing.T) {
			_, requests := depthServer(t, func(string, url.Values) (int, string) {
				return 200, `{"data":{"analysis":{"verdict":{"kind":"running","summary":"Too early to call."}}}}`
			})
			args := append(append([]string{}, c.args...), "--confidence", "90", "--mde", "12.5", "--period", "last30")
			out, _, err := executeCommand(append(append(args, reportFilterArgs...), "--json")...)
			if err != nil {
				t.Fatalf("%v: %v", c.args, err)
			}
			got := requests()
			if len(got) != 1 || got[0].path != c.path {
				t.Fatalf("requests = %+v, want one to %s", got, c.path)
			}
			for k, v := range map[string]string{"confidence": "90", "mde": "12.5"} {
				c.want[k] = v
			}
			for k, v := range reportFilterQuery {
				c.want[k] = v
			}
			for k, want := range c.want {
				if v := got[0].query.Get(k); v != want {
					t.Errorf("%s = %q, want %q", k, v, want)
				}
			}
			if !strings.Contains(out, "Too early to call.") {
				t.Errorf("output = %s", out)
			}
		})
	}
}

// A setting the server would refuse is refused before any request, naming
// the flag, with the form it takes.
func TestSplitTestSettingsAreRefusedBeforeAnyRequest(t *testing.T) {
	for _, bad := range [][]string{
		{"--confidence", "100"}, {"--confidence", "50"}, {"--confidence", "95abc"}, {"--confidence", "0.95"},
		{"--mde", "0"}, {"--mde", "1001"}, {"--mde", "-5"}, {"--mde", "5.555"},
	} {
		_, requests := depthServer(t, nil)
		args := append([]string{"rotator", "split-test", "3", "7"}, bad...)
		_, _, err := executeCommand(append(args, "--json")...)
		if err == nil {
			t.Fatalf("%v was accepted", bad)
		}
		if code := exitCodeForError(err); code != exitCodeForError(validationError("x")) {
			t.Errorf("%v: exit code %d, want the validation one", bad, code)
		}
		if !strings.Contains(err.Error(), bad[0]) || hintFor(err) == "" {
			t.Errorf("%v: error %q, hint %q", bad, err.Error(), hintFor(err))
		}
		if n := len(requests()); n != 0 {
			t.Errorf("%v: %d requests sent", bad, n)
		}
	}
	_, _, err := executeCommand("landing-page", "split-test", "12", "--metric", "leads", "--json")
	if err == nil || !strings.Contains(err.Error(), "metric") {
		t.Errorf("--metric leads: %v", err)
	}
	// The rotator test has no metric to choose.
	if _, _, err := executeCommand("rotator", "split-test", "3", "7", "--metric", "conversions"); err == nil {
		t.Error("rotator split-test took --metric")
	}
}

func TestSplitTestNotFoundSaysWhatToDo(t *testing.T) {
	for _, c := range []struct {
		args          []string
		message, hint string
	}{
		{[]string{"landing-page", "split-test", "12"}, "Landing page 12 has no split test. Set one up under Setup › Landing Pages (Split test).", "Setup > Landing Pages"},
		{[]string{"rotator", "split-test", "3", "7"}, "Rule 7 sends every visitor to one destination: a rule split-tests when it has two destinations or more.", "p202 rotator rule-update 3 7"},
		{[]string{"rotator", "split-test", "3", "8"}, "Rotator rule not found", "p202 rotator get 3"},
		{[]string{"rotator", "split-test", "3", "8"}, "Rotator not found", "p202 rotator list"},
		{[]string{"rotator", "split-test", "3", "9"}, "Not found", "upgrade it"},
	} {
		depthServer(t, func(string, url.Values) (int, string) {
			return 404, `{"error":true,"message":"` + c.message + `"}`
		})
		_, _, err := executeCommand(c.args...)
		if err == nil {
			t.Fatalf("%v: no error", c.args)
		}
		if h := hintFor(err); !strings.Contains(h, c.hint) {
			t.Errorf("%v: hint %q, want it to mention %q", c.args, h, c.hint)
		}
	}
}

func TestSplitTestShowsItsOwnDefault(t *testing.T) {
	for _, path := range [][]string{{"landing-page", "split-test"}, {"rotator", "split-test"}} {
		cmd, _, err := rootCmd.Find(path)
		if err != nil {
			t.Fatal(err)
		}
		if usage := cmd.Flags().Lookup("show").Usage; !strings.Contains(usage, "(default real)") {
			t.Errorf("%v --show says %q", path, usage)
		}
	}
}
