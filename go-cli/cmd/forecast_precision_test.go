package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// subCentTimeseries is 40 days of traffic bought at about $0.004 a click: avg_cpc between 0.0040 and 0.0044, an epc
// of the same size, and the totals they come from (a day's cost is a dollar or two).
func subCentTimeseries() string {
	buckets := make([]map[string]interface{}, 40)
	for i := range buckets {
		clicks := 300.0 + float64(i%7)*10
		cpc := 0.0040 + float64(i%5)*0.0001
		leads := clicks * 0.05
		buckets[i] = map[string]interface{}{
			"bucket_start": 1704067200 + i*86400,
			"total_clicks": clicks,
			"total_leads":  leads,
			"total_cost":   clicks * cpc,
			"total_income": leads * 0.1,
			"total_net":    leads*0.1 - clicks*cpc,
			"avg_cpc":      cpc,
			"epc":          0.005 + float64(i%3)*0.0002,
		}
	}
	data, _ := json.Marshal(map[string]interface{}{"data": buckets})
	return string(data)
}

func subCentServer(t *testing.T) *httptest.Server {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(subCentTimeseries()))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return srv
}

// TestForecastKeepsSubCentPrecision holds a forecast of a sub-cent series to its figures in --json and --csv. Every
// prediction, bound and quantile was rounded to 2 decimals, so a $0.004 CPC forecast read 0 with a 0-0 band, and so
// did its rolling error. They carry the 5 decimals money is stored at; only the table rounds for display.
func TestForecastKeepsSubCentPrecision(t *testing.T) {
	subCentServer(t)

	for _, metric := range []string{"avg_cpc", "epc"} {
		stdout, _, err := executeCommand("forecast", "--metric="+metric, "--horizon=3", "--json")
		if err != nil {
			t.Fatalf("forecast --metric %s: %v", metric, err)
		}
		var out struct {
			Data []map[string]interface{} `json:"data"`
			Meta map[string]interface{}   `json:"meta"`
		}
		if err := json.Unmarshal([]byte(stdout), &out); err != nil {
			t.Fatalf("not JSON: %v\n%s", err, stdout)
		}
		if len(out.Data) != 3 {
			t.Fatalf("%s: %d rows, want 3\n%s", metric, len(out.Data), stdout)
		}
		for _, row := range out.Data {
			value, _ := row[metric].(float64)
			lower, _ := row["lower_bound"].(float64)
			upper, _ := row["upper_bound"].(float64)
			if value < 0.003 || value > 0.007 {
				t.Errorf("%s %v: forecast %v, want the series' level (about 0.004 to 0.005)", metric, row["date"], row[metric])
			}
			if !(lower > 0 && lower < upper && upper < 0.01) {
				t.Errorf("%s %v: band %v to %v, want a sub-cent band around the forecast", metric, row["date"], row["lower_bound"], row["upper_bound"])
			}
			if p50, _ := row["p50"].(float64); p50 < 0.003 || p50 > 0.007 {
				t.Errorf("%s %v: p50 %v, want the series' level", metric, row["date"], row["p50"])
			}
			for key, v := range row {
				if f, ok := v.(float64); ok && f != round(f, 5) {
					t.Errorf("%s %v: %s is %v, want at most 5 decimals", metric, row["date"], key, v)
				}
			}
		}
		// The series moves by a ten-thousandth of a dollar, so its measured error is not zero.
		for _, key := range []string{"mae", "rmse"} {
			if v, _ := out.Meta[key].(float64); v <= 0 || v >= 0.001 {
				t.Errorf("%s meta.%s = %v, want the sub-cent error measured", metric, key, out.Meta[key])
			}
		}
	}

	stdout, _, err := executeCommand("forecast", "--metric=avg_cpc", "--horizon=3", "--csv", "--fields=date,avg_cpc")
	if err != nil {
		t.Fatalf("forecast --csv: %v", err)
	}
	lines := strings.Split(strings.TrimSpace(stdout), "\n")
	if len(lines) != 4 {
		t.Fatalf("csv: %d lines, want a header and 3 rows\n%s", len(lines), stdout)
	}
	for _, line := range lines[1:] {
		if cell := line[strings.IndexByte(line, ',')+1:]; !strings.HasPrefix(cell, "0.004") {
			t.Errorf("csv row %q: avg_cpc %s, want 0.004…", line, cell)
		}
	}
}

// TestForecastAllMetricsKeepSubCentPrecision: the same for --all-metrics, whose cost is a dollar or two a day and
// whose income is about 15 cents, with rolling errors below a cent.
func TestForecastAllMetricsKeepSubCentPrecision(t *testing.T) {
	subCentServer(t)

	stdout, _, err := executeCommand("forecast", "--all-metrics", "--horizon=3", "--json")
	if err != nil {
		t.Fatalf("forecast --all-metrics: %v", err)
	}
	var out struct {
		Data []map[string]interface{} `json:"data"`
		Meta struct {
			MAE map[string]float64 `json:"mae"`
		} `json:"meta"`
	}
	if err := json.Unmarshal([]byte(stdout), &out); err != nil {
		t.Fatalf("not JSON: %v\n%s", err, stdout)
	}
	if len(out.Data) != 3 {
		t.Fatalf("%d rows, want 3\n%s", len(out.Data), stdout)
	}
	fine := 0
	for _, row := range out.Data {
		for key, v := range row {
			f, ok := v.(float64)
			if !ok {
				continue
			}
			if f != round(f, 5) {
				t.Errorf("%v: %s is %v, want at most 5 decimals", row["date"], key, v)
			}
			if f != round(f, 2) {
				fine++
			}
		}
	}
	if fine == 0 {
		t.Errorf("every figure has 2 decimals or fewer, so the rows were rounded to the cent:\n%s", stdout)
	}
	if mae := out.Meta.MAE["total_income"]; mae <= 0 {
		t.Errorf("meta.mae.total_income = %v, want the error measured on a 15-cent series", mae)
	}
}

// TestForecastTableRoundsForDisplay: the table shows the sub-cent forecast as it shows a report's sub-cent CPC (4
// decimals, never 0), and a forecast in dollars to 4 decimals at most.
func TestForecastTableRoundsForDisplay(t *testing.T) {
	subCentServer(t)

	stdout, _, err := executeCommand("forecast", "--metric=avg_cpc", "--horizon=3", "--fields=date,avg_cpc,lower_bound,upper_bound")
	if err != nil {
		t.Fatalf("forecast: %v", err)
	}
	lines := strings.Split(strings.TrimSpace(stdout), "\n")
	if len(lines) != 5 {
		t.Fatalf("table: %d lines, want a header, a rule and 3 rows\n%s", len(lines), stdout)
	}
	for _, line := range lines[2:] {
		cells := strings.Fields(line)
		if len(cells) != 4 {
			t.Fatalf("row %q: %d cells, want 4", line, len(cells))
		}
		for _, cell := range cells[1:] {
			if !strings.HasPrefix(cell, "0.00") || strings.Trim(cell, "0.") == "" || len(cell) > len("0.0000") {
				t.Errorf("row %q: cell %s, want a sub-cent figure at 4 decimals", line, cell)
			}
		}
	}

	stdout, _, err = executeCommand("forecast", "--metric=cost", "--horizon=3", "--fields=date,total_cost")
	if err != nil {
		t.Fatalf("forecast: %v", err)
	}
	for _, line := range strings.Split(strings.TrimSpace(stdout), "\n")[2:] {
		cells := strings.Fields(line)
		cell := cells[len(cells)-1]
		if dot := strings.IndexByte(cell, '.'); dot >= 0 && len(cell)-dot-1 > 4 {
			t.Errorf("row %q: total_cost %s, want 4 decimals at most in the table", line, cell)
		}
	}
}
