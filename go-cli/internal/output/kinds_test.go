package output

import (
	"encoding/json"
	"strings"
	"testing"
)

// kindCase is a field and a value, and how a table shows it.
type kindCase struct {
	field string
	value string // as the API's JSON holds it
	want  string
}

// checkKindCells renders each case as a table and as an object, reads the cell
// back, and holds the field to kind.
func checkKindCells(t *testing.T, kind Kind, cases []kindCase) {
	t.Helper()
	for _, c := range cases {
		if got := KindOf(c.field); got != kind {
			t.Errorf("KindOf(%s) = %d, want %d", c.field, got, kind)
		}
		row := `{"` + c.field + `":` + c.value + `}`
		out := captureStdout(t, func() {
			if err := RenderWith([]byte(`{"data":[`+row+`]}`), Opts{RawHeaders: true}); err != nil {
				t.Error(err)
			}
		})
		lines := strings.Split(strings.TrimSuffix(out, "\n"), "\n")
		if len(lines) != 3 || strings.TrimSpace(lines[2]) != c.want {
			t.Errorf("table: %s %s shows\n%swant the cell %q", c.field, c.value, out, c.want)
		}
		out = captureStdout(t, func() {
			if err := RenderWith([]byte(`{"data":`+row+`}`), Opts{}); err != nil {
				t.Error(err)
			}
		})
		if _, cell, _ := strings.Cut(out, ":"); strings.TrimSpace(cell) != c.want {
			t.Errorf("object: %s %s shows %qwant the value %q", c.field, c.value, out, c.want)
		}
	}
}

func TestMoneyShowsCentsAndFinerAmountsToFourDecimals(t *testing.T) {
	checkKindCells(t, KindMoney, []kindCase{
		{"total_income", "1.5", "1.50"},
		{"total_cost", "500", "500.00"},
		{"total_net", "-54.807953180", "-54.808"},
		{"total_net", "0", "0.00"},
		{"avg_cpc", "0.00422", "0.0042"},
		{"avg_cpc", "0.015", "0.015"},
		{"epc", "0.00001", "0.00001"},
		{"cpa_expected", "12.3", "12.30"},
		{"cost_per_sale_7d", "8.1", "8.10"},
		{"total_net_lower", "3", "3.00"},
		{"revenue_per_day_change", "-2.5", "-2.50"},
		// Servers before 1.9.77 send MySQL's text.
		{"aff_campaign_payout", `"10.50000"`, "10.50"},
		{"total_cost", "null", ""},
	})
}

func TestRateShowsPercentWhereItsNameSaysPerHundred(t *testing.T) {
	checkKindCells(t, KindPercent, []kindCase{
		{"conv_rate", "1.5", "1.5%"},
		{"conv_rate", "50", "50%"},
		{"click_conv_rate", "0.004", "0.004%"},
		{"roi", "-54.807953180", "-54.808%"},
		{"roi_seen", "28.571428500", "28.5714%"},
		{"clicks_change_pct", "12.25", "12.25%"},
		{"conv_rate", `"n/a"`, "n/a"},
	})
	checkKindCells(t, KindRatio, []kindCase{
		{"repeat_rate", "0.5", "0.5"},
		{"logo_churn", "0.0325", "0.0325"},
		{"ltv_cac", "118.833333333", "118.8333"},
		{"share_of_spend", "0.1", "0.1"},
	})
}

func TestCountShowsNoDecimalsItDoesNotHave(t *testing.T) {
	checkKindCells(t, KindCount, []kindCase{
		{"total_clicks", "1200", "1200"},
		{"total_leads", `"3.00000"`, "3"},
		{"attributed_conversions", "2.5", "2.5"}, // credit split between touches
		{"total_clicks_lower", "429.33961", "429.3396"},
		{"conversions_at_budget", "4.5", "4.5"},
	})
}

func TestMeasureShowsItsOwnValue(t *testing.T) {
	checkKindCells(t, KindMeasure, []kindCase{
		{"units", "1.5", "1.5"},
		{"quantity", `"1.500"`, "1.5"},
		{"quantity", "2", "2"},
	})
}

// TestFieldsThatCarryAMoneyWordAndAreNotMoney: a timestamp, a switch or a
// number of weeks shown as 1.00 is the defect the kinds are there to end.
func TestFieldsThatCarryAMoneyWordAndAreNotMoney(t *testing.T) {
	for _, field := range []string{
		"revenue_from", "revenue_to", "trust_client_revenue", "weeks_without_spend",
		"lifetime_spend_limit_micros", "claimed_sources_conversions", "budget_id",
		"payout_rows", "revenue_over_claim", "chance_over_budget", "share_of_daily_budget", "target_ltv_cac",
	} {
		if KindOf(field) == KindMoney {
			t.Errorf("KindOf(%s) is money", field)
		}
	}
}

func TestUnknownFieldsAndTextKeepTheirOwnForm(t *testing.T) {
	checkKindCells(t, KindOther, []kindCase{
		{"median_days", "1.5", "1.5"},
		{"version", `"1.10"`, "1.10"},
		{"estimate", "0.00422", "0.0042"},
	})
}

func TestOptsKindsNameWhatAColumnHolds(t *testing.T) {
	out := captureStdout(t, func() {
		if err := RenderWith([]byte(`{"data":[{"US":1.5}]}`), Opts{Kinds: map[string]Kind{"US": KindMoney}}); err != nil {
			t.Error(err)
		}
	})
	if !strings.HasSuffix(strings.TrimSpace(out), "1.50") {
		t.Errorf("a pivot of money shows\n%s", out)
	}
}

// TestKindsLeaveMachineOutputAlone: JSON, NDJSON and CSV carry the value.
func TestKindsLeaveMachineOutputAlone(t *testing.T) {
	row := `{"avg_cpc":0.00422,"conv_rate":1.5,"total_cost":500,"units":1.5}`
	for _, c := range []struct {
		name string
		opts Opts
		want string
	}{
		{"compact json", Opts{JSON: true, Compact: true}, `{"data":[` + row + `]}`},
		{"ndjson", Opts{NDJSON: true}, row},
		{"csv", Opts{CSV: true, Fields: []string{"avg_cpc", "conv_rate", "total_cost", "units"}},
			"avg_cpc,conv_rate,total_cost,units\n0.00422,1.5,500,1.5"},
	} {
		out := captureStdout(t, func() {
			if err := RenderWith([]byte(`{"data":[`+row+`]}`), c.opts); err != nil {
				t.Error(err)
			}
		})
		if strings.TrimSpace(out) != c.want {
			t.Errorf("%s: %s\nwant %s", c.name, out, c.want)
		}
	}
}

// TestExactObjectsAreNeverRounded: a ledger receipt's figures carry a fifth
// decimal, and its ids more digits than a float holds.
func TestExactObjectsAreNeverRounded(t *testing.T) {
	doc := map[string]any{"data": map[string]any{
		"amount": json.Number("12.34567"), "total_revenue": json.Number("7.5"),
		"next_after": json.Number("9007199254740993"),
	}}
	out := captureStdout(t, func() {
		if err := RenderExactObject(doc, Opts{}); err != nil {
			t.Error(err)
		}
	})
	for _, want := range []string{"12.34567\n", "7.50\n", "9007199254740993\n"} {
		if !strings.Contains(out, want) {
			t.Errorf("want %q in\n%s", want, out)
		}
	}
}
