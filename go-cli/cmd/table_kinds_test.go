package cmd

import (
	"net/url"
	"strings"
	"testing"
)

// tableRow is the cells of the first line of a table that starts with first.
func tableRow(t *testing.T, stdout, first string) []string {
	t.Helper()
	for _, line := range strings.Split(stdout, "\n") {
		if strings.HasPrefix(line, first) {
			return strings.Fields(strings.TrimPrefix(line, first))
		}
	}
	t.Fatalf("no row %q in\n%s", first, stdout)
	return nil
}

// A pivot's columns are named by their values, so the metric decides how the
// cells read: 1.5 is 1.50 of profit and a 1.5% rate.
func TestCrosstabCellsReadInTheMetricsKind(t *testing.T) {
	depthServer(t, func(_ string, q url.Values) (int, string) {
		if q.Get("breakdown") == "ppc_account" {
			return 200, `{"data":[{"id":1,"name":"Ads","total_net":1.5,"conv_rate":1.5}]}`
		}
		return 200, `{"data":[{"id":2,"name":"Canada","total_net":1.5,"conv_rate":1.5}]}`
	})
	for metric, want := range map[string]string{"profit": "1.50", "conv_rate": "1.5%"} {
		stdout, _, err := executeCommand("report", "crosstab", "--rows", "ppc_account", "--cols", "country", "--metric", metric)
		if err != nil {
			t.Fatal(err)
		}
		if cells := tableRow(t, stdout, "Ads"); len(cells) != 1 || cells[0] != want {
			t.Errorf("--metric %s: cells %v, want %s", metric, cells, want)
		}
	}
}

// A geo estimate is a cost per sale or a return, as the answer's metric says.
func TestReportGeoEstimatesReadInTheMetricsKind(t *testing.T) {
	body := strings.Replace(geoBody, `"estimate":20.0966`, `"estimate":20.5`, 1)
	for metric, want := range map[string]string{"cpa": "20.50", "roas": "20.5"} {
		geoServer(t, true, geoAnswers(strings.Replace(body, `"metric":"cpa"`, `"metric":"`+metric+`"`, 1)))
		stdout, _, err := executeCommand("report", "geo", "--fields", "location,estimate")
		if err != nil {
			t.Fatal(err)
		}
		if cells := tableRow(t, stdout, "United States"); len(cells) != 1 || cells[0] != want {
			t.Errorf("metric %s: cells %v, want %s", metric, cells, want)
		}
	}
	// Nothing judged: the answer has no model.
	geoServer(t, true, geoAnswers(`{"data":[{"location":"Chad","estimate":null,"total_cost":0}],"level":"country","judged":false,"not_judged_because":"no sales","model":null}`))
	if _, _, err := executeCommand("report", "geo", "--fields", "location,estimate"); err != nil {
		t.Errorf("an answer with no model: %v", err)
	}
}

// A forecast's band is in the unit of the metric it is a band of.
func TestForecastBandReadsInTheMetricsKind(t *testing.T) {
	depthServer(t, func(string, url.Values) (int, string) {
		return 200, strings.ReplaceAll(subCentTimeseries(), `"epc":`, `"conv_rate":`)
	})
	stdout, _, err := executeCommand("forecast", "--metric=conv_rate", "--horizon=3", "--fields=date,conv_rate,lower_bound,upper_bound,p50")
	if err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(stdout), "\n")
	if len(lines) != 5 {
		t.Fatalf("%d lines, want a header, a rule and 3 rows\n%s", len(lines), stdout)
	}
	for _, line := range lines[2:] {
		cells := strings.Fields(line)
		if len(cells) != 5 {
			t.Fatalf("row %q: %d cells, want 5", line, len(cells))
		}
		for _, cell := range cells[1:] {
			if !strings.HasSuffix(cell, "%") {
				t.Errorf("row %q: %s, want a percentage", line, cell)
			}
		}
	}
}
