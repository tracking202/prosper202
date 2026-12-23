package cmd

import (
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// mixedCreditServer answers an account in EUR whose clicks campaign 3 paid
// for closed nothing but began USD 300 of sales, whose campaign 4 closes EUR
// sales it began USD ones of, and whose campaign 5 spent for nothing.
func mixedCreditServer(t *testing.T) {
	t.Helper()
	credited := `{"data":[
 {"key":"3","clicks":100,"cost":"100.00000","attributed_conversions":"3.00000000","attributed_revenue":"0.00000","roi":null,"assisted_conversions":0,"currency":"EUR",
  "other_currencies":[{"currency":"USD","attributed_conversions":"3.00000000","attributed_revenue":"300.00000"}],"compare_attributed_conversions":"0.00000000"},
 {"key":"4","clicks":100,"cost":"100.00000","attributed_conversions":"1.00000000","attributed_revenue":"0.00000","roi":null,"assisted_conversions":0,"currency":"EUR",
  "other_currencies":[{"currency":"USD","attributed_conversions":"1.00000000","attributed_revenue":"9.00000"}],"compare_attributed_conversions":"9.00000000"},
 {"key":"5","clicks":100,"cost":"0.00000","attributed_conversions":"0.00000000","attributed_revenue":"0.00000","roi":null,"assisted_conversions":0,"currency":"EUR"}],
 "totals":{"conversions":4,"attributed_conversions":"4.00000000","attributed_revenue":"0.00000","currency":"EUR",
  "other_currencies":[{"currency":"USD","attributed_conversions":"4.00000000","attributed_revenue":"309.00000"},{"currency":null,"attributed_conversions":"0.50000000","attributed_revenue":"2.50000"}]},
 "meta":{"groups":3,"offset":0,"cohort":"click","backfill":null},"truncated":false}`
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/attribution/reports/breakdown"):
			_, _ = w.Write([]byte(credited))
		case strings.HasSuffix(r.URL.Path, "/attribution/models"):
			_, _ = w.Write([]byte(`{"data":[{"model_id":7,"model_name":"First touch","model_type":"` + r.URL.Query().Get("type") + `","status":"active","recompute_pending":false}]}`))
		case strings.HasSuffix(r.URL.Path, "/reports/breakdown"):
			_, _ = w.Write([]byte(`{"data":[
 {"id":3,"name":"starts","total_clicks":100,"total_leads":0,"total_income":0,"total_cost":100,"total_net":-100,"avg_cpc":1},
 {"id":4,"name":"closes","total_clicks":100,"total_leads":9,"total_income":900,"total_cost":100,"total_net":800,"avg_cpc":1},
 {"id":5,"name":"idle","total_clicks":100,"total_leads":0,"total_income":0,"total_cost":10,"total_net":-10,"avg_cpc":0.1}],"truncated":false}`))
		default:
			http.NotFound(w, r)
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
}

// First-touch ROI is null where a row's credited revenue is in two
// currencies. Read as "no cost in the range", losers said CUT to a row
// credited USD 300 and winners SCALE to a closer, both as checked.
func TestFirstTouchRevenueInAnotherCurrencyIsNotChecked(t *testing.T) {
	mixedCreditServer(t)
	for _, c := range []struct {
		name, id, bucket string
		args             []string
	}{
		{"losers", "3", "CUT", []string{"report", "losers", "--breakdown", "campaign", "--period", "last30", "--min-assists", "0", "--min-sure", "0", "--json"}},
		{"winners", "4", "SCALE", []string{"report", "winners", "--breakdown", "campaign", "--period", "last30", "--json"}},
	} {
		stdout, stderr, err := executeCommand(c.args...)
		if err != nil {
			t.Fatalf("%s: %v\n%s", c.name, err, stderr)
		}
		rows := triageRowsByID(t, stdout)
		row := rows[c.id]
		if row == nil || row["bucket"] != c.bucket || row["attribution_checked"] != false || !strings.Contains(row["reason"].(string), "in another currency, so its ROI is not known") {
			t.Errorf("%s: row %s = %v, want %s marked attribution_checked: false with why", c.name, c.id, row, c.bucket)
		}
		if _, has := row["first_touch_roi"]; has {
			t.Errorf("%s: row %s has a first_touch_roi: %v", c.name, c.id, row)
		}
		if !strings.Contains(stderr, "1 row(s) could not be checked on first-touch ROI") {
			t.Errorf("%s says nothing of the row it could not check: %s", c.name, stderr)
		}
		if idle := rows["5"]; idle != nil && idle["attribution_checked"] != nil {
			t.Errorf("%s: a null ROI for want of cost is no unread currency: %v", c.name, idle)
		}
	}

	// --payout needs no revenue: 3 sales at 160 on 100 spent.
	stdout, stderr, err := executeCommand("report", "losers", "--breakdown", "campaign", "--period", "last30", "--min-assists", "0", "--min-sure", "0", "--payout", "160", "--json")
	if err != nil {
		t.Fatalf("losers --payout: %v\n%s", err, stderr)
	}
	if row := triageRowsByID(t, stdout)["3"]; row == nil || row["bucket"] != "TEST" || fmt.Sprint(row["first_touch_roi"]) != "380" || row["attribution_checked"] != nil {
		t.Errorf("losers --payout: row 3 = %v, want TEST at a first-touch ROI of 380", row)
	}
}

// A row whose revenue in the account's own currency covers its cost pays
// whatever the rest is worth: losers said CUT, unchecked, to one credited
// EUR 150 and USD 1 on EUR 100. An amount taken back in the other currency
// ends that, and so does a cost the own currency does not cover.
func TestTheOwnCurrencyRevenueAnswersTheCheckWhereItCoversTheCost(t *testing.T) {
	for _, c := range []struct {
		name, revenue, other, answered string
	}{
		{"covers it", "150.00000", "1.00000", "50"},
		{"exactly covers it", "100.00000", "1.00000", "0"},
		{"falls just short", "99.99999", "500.00000", ""},
		{"a refund in the other currency", "150.00000", "-60.00000", ""},
	} {
		a := map[string]interface{}{"cost": "100.00000", "attributed_conversions": "2.00000000", "attributed_revenue": c.revenue, "roi": nil, "assisted_conversions": 0, "currency": "EUR",
			"other_currencies": []interface{}{map[string]interface{}{"currency": "GBP", "attributed_revenue": "3.00000"}, map[string]interface{}{"currency": "USD", "attributed_revenue": c.other}}}
		for _, winners := range []bool{false, true} {
			check := &starterCheck{model: "First touch", minAssists: 1, byKey: map[string]map[string]interface{}{"3": a}}
			row := map[string]interface{}{"id": 3, "bucket": "CUT", "reason": "why"}
			want := "TEST"
			if winners {
				row["bucket"], want = "SCALE", "SCALE"
				applyCloserCheck(row, check)
			} else {
				applyStarterCheck(row, check)
			}
			reason := row["reason"].(string)
			if c.answered != "" {
				if row["bucket"] != want || row["attribution_checked"] != nil || fmt.Sprint(row["first_touch_roi_at_least"]) != c.answered || check.unread != 0 ||
					!strings.Contains(reason, "from its revenue in EUR alone; it was credited more in another currency") {
					t.Errorf("%s (winners %v): %v, want %s with a ROI of at least %s", c.name, winners, row, want, c.answered)
				}
			} else if row["attribution_checked"] != false || row["first_touch_roi_at_least"] != nil || row["bucket"] == "TEST" || check.unread != 1 {
				t.Errorf("%s (winners %v): %v, want it unchecked", c.name, winners, row)
			}
			if row["first_touch_roi"] != nil {
				t.Errorf("%s (winners %v): a ROI that is not known is given as one: %v", c.name, winners, row)
			}
		}
	}
}

// A row with no cost has no ROI, whatever it earned: any revenue covers it, and the percentage would divide by it.
func TestARowWithNoCostHasNoOwnCurrencyROI(t *testing.T) {
	for _, cost := range []interface{}{"0.00000", "-5.00000", nil} {
		a := map[string]interface{}{"cost": cost, "attributed_conversions": "2.00000000", "attributed_revenue": "150.00000", "roi": nil, "currency": "EUR",
			"other_currencies": []interface{}{map[string]interface{}{"currency": "USD", "attributed_revenue": "1.00000"}}}
		check := &starterCheck{model: "First touch", minAssists: 1, byKey: map[string]map[string]interface{}{"3": a}}
		if roi, ok := check.ownCurrencyROI(a); ok || roi != 0 {
			t.Errorf("cost %v: a ROI of %v", cost, roi)
		}
		for _, apply := range []func(map[string]interface{}, *starterCheck){applyStarterCheck, applyCloserCheck} {
			row := map[string]interface{}{"id": 3, "bucket": "CUT", "reason": "why"}
			apply(row, check)
			if row["first_touch_roi_at_least"] != nil {
				t.Errorf("cost %v: %v", cost, row)
			}
		}
	}
}

func TestAnAttributionTableSaysWhatWasCreditedInOtherCurrencies(t *testing.T) {
	mixedCreditServer(t)
	stdout, stderr, err := executeCommand("attribution", "breakdown", "--group-by", "campaign", "--table")
	if err != nil {
		t.Fatalf("attribution breakdown: %v\n%s", err, stderr)
	}
	if !strings.Contains(stdout, "USD 300") || strings.Contains(stdout, `{"`) {
		t.Errorf("the row does not say what it was credited in the other currency:\n%s", stdout)
	}
	for _, want := range []string{"not all credited revenue is in EUR", "USD 309 (4 conversions)", "2.5 with no currency recorded (0.5 conversions)"} {
		if !strings.Contains(stderr, want) {
			t.Errorf("the note does not say %q: %s", want, stderr)
		}
	}
	if _, stderr, err = executeCommand("attribution", "breakdown", "--group-by", "campaign", "--json"); err != nil || strings.Contains(stderr, "Note") {
		t.Errorf("--json carries the list itself: %v %s", err, stderr)
	}
}

func TestACreditedSaleRefundedInFullIsNotNoted(t *testing.T) {
	answer := func(others, compared string) []byte {
		return []byte(`{"data":[],"totals":{"currency":"EUR","other_currencies":[` + others + `],"compare_other_currencies":[` + compared + `]}}`)
	}
	refunded := `{"currency":"USD","attributed_conversions":"1.00000000","attributed_revenue":"0.00000"}`
	earned := `{"currency":"GBP","attributed_conversions":"1.00000000","attributed_revenue":"0.50000"}`
	if note := otherCurrenciesNote(answer(refunded, refunded)); note != "" {
		t.Errorf("a sale refunded in full is noted: %s", note)
	}
	for _, data := range [][]byte{answer(refunded+","+earned, ""), answer(refunded, earned)} {
		if note := otherCurrenciesNote(data); !strings.Contains(note, "GBP 0.5 (1 conversions)") || strings.Contains(note, "USD") {
			t.Errorf("the note names what was earned and nothing else: %s", note)
		}
	}
}
