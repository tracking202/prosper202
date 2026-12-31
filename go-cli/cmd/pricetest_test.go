package cmd

import (
	"net/url"
	"strings"
	"testing"
)

func TestPriceTestCommandsReadTheirEndpointsWithEveryFlag(t *testing.T) {
	cases := []struct {
		args []string
		path string
	}{
		{[]string{"landing-page", "price-test", "12"}, "landing-pages/12/price-test"},
		{[]string{"rotator", "price-test", "3", "7"}, "rotators/3/rules/7/price-test"},
	}
	for _, c := range cases {
		t.Run(strings.Join(c.args[:2], " "), func(t *testing.T) {
			_, requests := depthServer(t, func(string, url.Values) (int, string) {
				return 200, `{"data":{"analysis":{"verdict":{"kind":"open","summary":"Too early to call: 29 leads."}}}}`
			})
			args := append(append([]string{}, c.args...), "--confidence", "90", "--mde", "5", "--cost-per-sale", "4.5",
				"--prices", "29,39.99", "--segment", "country", "--segment-limit", "5", "--period", "last30")
			out, _, err := executeCommand(append(append(args, reportFilterArgs...), "--json")...)
			if err != nil {
				t.Fatalf("%v: %v", c.args, err)
			}
			got := requests()
			if len(got) != 1 || got[0].path != c.path {
				t.Fatalf("requests = %+v, want one to %s", got, c.path)
			}
			want := map[string]string{"confidence": "90", "mde": "5", "cost_per_sale": "4.5", "prices": "29,39.99", "segment": "country", "segment_limit": "5"}
			for k, v := range reportFilterQuery {
				want[k] = v
			}
			for k, w := range want {
				if v := got[0].query.Get(k); v != w {
					t.Errorf("%s = %q, want %q", k, v, w)
				}
			}
			if !strings.Contains(out, "Too early to call: 29 leads.") {
				t.Errorf("output = %s", out)
			}
		})
	}
}

// A setting the server would refuse is refused before any request, naming
// the flag, with the form it takes.
func TestPriceTestSettingsAreRefusedBeforeAnyRequest(t *testing.T) {
	for _, bad := range [][]string{
		{"--confidence", "100"}, {"--confidence", "50"}, {"--confidence", "0.95"},
		{"--mde", "0"}, {"--mde", "1000.01"}, {"--mde", "5%"},
		{"--cost-per-sale", "-1"}, {"--cost-per-sale", "$4"}, {"--cost-per-sale", "4,50"},
		{"--prices", "29,0"}, {"--prices", "29,abc"}, {"--prices", "29,,39"},
		{"--segment-limit", "3"}, {"--segment", "country", "--segment-limit", "0"}, {"--segment", "country", "--segment-limit", "26"},
		{"--segment", "country", "--segment-limit", "05"},
	} {
		_, requests := depthServer(t, nil)
		args := append([]string{"rotator", "price-test", "3", "7"}, bad...)
		_, _, err := executeCommand(append(args, "--json")...)
		if err == nil {
			t.Fatalf("%v was accepted", bad)
		}
		if code := exitCodeForError(err); code != exitCodeForError(validationError("x")) {
			t.Errorf("%v: exit code %d, want the validation one", bad, code)
		}
		flag := bad[len(bad)-2]
		if !strings.Contains(err.Error(), flag) || hintFor(err) == "" {
			t.Errorf("%v: error %q, hint %q", bad, err.Error(), hintFor(err))
		}
		if n := len(requests()); n != 0 {
			t.Errorf("%v: %d requests sent", bad, n)
		}
	}
	if _, _, err := executeCommand("landing-page", "price-test", "12", "--segment", "keyword", "--json"); err == nil || !strings.Contains(err.Error(), "segment") {
		t.Errorf("--segment keyword: %v", err)
	}
}

func TestPriceTestNotFoundSaysWhatToDo(t *testing.T) {
	for _, c := range []struct {
		args          []string
		message, hint string
	}{
		{[]string{"landing-page", "price-test", "12"}, "Landing page 12 has no split test. Set one up under Setup › Landing Pages (Split test).", "Setup > Landing Pages"},
		{[]string{"rotator", "price-test", "3", "7"}, "Rule 7 sends every visitor to one destination: a rule split-tests when it has two destinations or more.", "second destination"},
		{[]string{"rotator", "price-test", "3", "8"}, "Rotator rule not found", "p202 rotator get 3"},
		{[]string{"rotator", "price-test", "3", "8"}, "Rotator not found", "p202 rotator list"},
		{[]string{"rotator", "price-test", "3", "9"}, "Not found", "/price-test; upgrade it"},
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
