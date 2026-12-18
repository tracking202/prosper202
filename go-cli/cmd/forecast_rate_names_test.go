package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"regexp"
	"strings"
	"testing"
)

// landingPageTimeseries is 40 days of landing-page traffic, where half the clicks go on to the offer: the server's
// conv_rate is leads per click-through (about 50%), and leads per click, the rate the forecast composes leads from,
// is about 25%.
func landingPageTimeseries() string {
	buckets := make([]map[string]interface{}, 40)
	for i := range buckets {
		clicks := 400.0 + float64(i%7)*10
		through := clicks / 2
		leads := clicks*0.25 + float64(i%3)
		buckets[i] = map[string]interface{}{
			"bucket_start":         1704067200 + i*86400,
			"total_clicks":         clicks,
			"total_click_throughs": through,
			"total_leads":          leads,
			"total_income":         leads * 10,
			"total_cost":           clicks * 0.5,
			"total_net":            leads*10 - clicks*0.5,
			"conv_rate":            round(leads/through*100, 4),
		}
	}
	data, _ := json.Marshal(map[string]interface{}{"data": buckets})
	return string(data)
}

// leadsTimesConvRate is the identity as the help and the docs gave it: leads = clicks × conv_rate.
var leadsTimesConvRate = regexp.MustCompile(`clicks\s*[x×*]\s*conv_rate`)

// TestForecastNamesItsPerClickRate holds the name of the rate a forecast composes leads from. It is leads ÷ clicks,
// which the help and the docs called conv_rate, the reports' name for leads ÷ click-throughs: on landing-page traffic
// one name was two figures. It is click_conv_rate, as `report breakeven` names it, and conv_rate is the reports'.
func TestForecastNamesItsPerClickRate(t *testing.T) {
	help, _, err := executeCommand("forecast", "--help")
	if err != nil {
		t.Fatalf("forecast --help: %v", err)
	}
	doc, err := os.ReadFile(repoPath("docs", "cli-agent.md"))
	if err != nil {
		t.Fatal(err)
	}
	section := string(doc)
	if at := strings.Index(section, "\n### Forecasting\n"); at >= 0 {
		section = section[at+1:]
		if end := strings.Index(section[1:], "\n### "); end >= 0 {
			section = section[:end+1]
		}
	} else {
		t.Fatal("docs/cli-agent.md has no Forecasting section")
	}
	for where, text := range map[string]string{"p202 forecast --help": help, "docs/cli-agent.md, Forecasting": section} {
		if m := leadsTimesConvRate.FindString(text); m != "" {
			t.Errorf("%s says %q: the rate leads are composed from is leads ÷ clicks, click_conv_rate; conv_rate is the reports' leads ÷ click-throughs", where, m)
		}
		if !strings.Contains(text, "click_conv_rate") || !strings.Contains(text, "click-throughs") {
			t.Errorf("%s does not name click_conv_rate and say how the reports' conv_rate differs (click-throughs)", where)
		}
	}
}

// TestForecastConvRateIsTheReports pins what the two names are in the output: --metric conv_rate forecasts the
// server's conv_rate column under that name (about 50 here), and the forecast of leads is clicks × leads per click
// (about a quarter of the clicks), with no rate among its fields.
func TestForecastConvRateIsTheReports(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(landingPageTimeseries()))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	type answer struct {
		Data []map[string]interface{} `json:"data"`
		Meta map[string]interface{}   `json:"meta"`
	}
	run := func(args ...string) (answer, string) {
		t.Helper()
		stdout, _, err := executeCommand(append([]string{"forecast", "--horizon=2", "--json"}, args...)...)
		if err != nil {
			t.Fatalf("forecast %v: %v", args, err)
		}
		var a answer
		if err := json.Unmarshal([]byte(stdout), &a); err != nil || len(a.Data) != 2 {
			t.Fatalf("forecast %v: want 2 rows of JSON, got %v\n%s", args, err, stdout)
		}
		return a, stdout
	}

	rate, _ := run("--metric=conv_rate")
	if rate.Meta["metric"] != "conv_rate" {
		t.Errorf("--metric conv_rate: meta.metric = %v, want conv_rate", rate.Meta["metric"])
	}
	for _, row := range rate.Data {
		if v, _ := row["conv_rate"].(float64); v < 48 || v > 53 {
			t.Errorf("--metric conv_rate %v: %v, want the reports' conv_rate (leads ÷ click-throughs, about 50), not leads ÷ clicks (about 25)", row["date"], row["conv_rate"])
		}
		if _, ok := row["click_conv_rate"]; ok {
			t.Errorf("--metric conv_rate %v: the row has a click_conv_rate", row["date"])
		}
	}

	for _, args := range [][]string{{"--all-metrics"}, {"--metric=leads"}} {
		a, stdout := run(args...)
		if strings.Contains(stdout, "conv_rate") {
			t.Errorf("forecast %v names a conversion rate in its output; the rate it composes leads from is not a field:\n%s", args, stdout)
		}
		if args[0] != "--all-metrics" {
			if a.Meta["composition"] != "derived" {
				t.Errorf("forecast %v: composition %v, want derived", args, a.Meta["composition"])
			}
			continue
		}
		for _, row := range a.Data {
			leads, _ := row["total_leads"].(float64)
			clicks, _ := row["total_clicks"].(float64)
			if clicks <= 0 || leads/clicks < 0.24 || leads/clicks > 0.27 {
				t.Errorf("--all-metrics %v: %v leads on %v clicks, want leads per click (about 0.25)", row["date"], row["total_leads"], row["total_clicks"])
			}
		}
	}

}
