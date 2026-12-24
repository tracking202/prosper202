package cmd

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

const usdElsewhere = `,"other_currencies":[{"currency":"USD","conversions":8,"amount":300}]`

// mixedReadersServer answers a EUR account whose campaign 5 earned EUR 10 and USD 300, whose campaign 6 earned in EUR
// alone, and whose campaign 9 loses money.
func mixedReadersServer(t *testing.T) {
	t.Helper()
	const mixed = `{"id":5,"name":"mixed","total_clicks":100,"total_click_throughs":100,"total_leads":9,"total_income":10,"total_cost":40,` +
		`"total_net":null,"epc":null,"avg_cpc":0.4,"conv_rate":9,"roi":null,"cpa":4.44` + usdElsewhere + `}`
	const plain = `{"id":6,"name":"plain","total_clicks":100,"total_click_throughs":100,"total_leads":1,"total_income":2,"total_cost":10,` +
		`"total_net":-8,"epc":0.02,"avg_cpc":0.1,"conv_rate":1,"roi":-80,"cpa":10}`
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/campaigns/9"), strings.HasSuffix(r.URL.Path, "/campaigns/5"):
			_, _ = w.Write([]byte(`{"data":{"aff_campaign_id":9,"aff_campaign_payout":10}}`))
		case strings.HasSuffix(r.URL.Path, "/campaigns"):
			_, _ = w.Write([]byte(`{"data":[{"aff_campaign_id":5,"aff_campaign_name":"mixed"},{"aff_campaign_id":6,"aff_campaign_name":"plain"},{"aff_campaign_id":7,"aff_campaign_name":"idle"}],"pagination":{"total":3,"limit":50,"offset":0}}`))
		case strings.HasSuffix(r.URL.Path, "/reports/summary") && r.URL.Query().Get("aff_campaign_id") == "5":
			_, _ = w.Write([]byte(`{"data":{"total_clicks":100,"total_leads":9,"total_income":10,"total_cost":40,"total_net":null}` + usdElsewhere + `}`))
		case strings.HasSuffix(r.URL.Path, "/reports/summary"):
			_, _ = w.Write([]byte(`{"data":{"total_clicks":100,"total_leads":1,"total_income":5,"total_cost":50,"total_net":-45},"other_currencies":[]}`))
		case strings.HasSuffix(r.URL.Path, "/reports/breakdown") && r.URL.Query().Get("period") == "today":
			_, _ = w.Write([]byte(`{"data":[` + mixed + `,` + plain + `,{"id":8,"name":"won","total_clicks":100,"total_click_throughs":100,"total_leads":9,"total_income":90,"total_cost":10,"total_net":80,"epc":0.9,"avg_cpc":0.1,"conv_rate":9,"roi":800,"cpa":1.1}],"truncated":false}`))
		case strings.HasSuffix(r.URL.Path, "/reports/breakdown"):
			_, _ = w.Write([]byte(`{"data":[` + mixed + `,` + plain + `],"truncated":false,"currency":"EUR"` + usdElsewhere + `}`))
		case strings.HasSuffix(r.URL.Path, "/reports/late-sales"):
			_, _ = w.Write([]byte(`{"data":{"days":[{"date":"2026-12-01","total_income":10}],"totals":{"total_income":10},"curve":{"basis":"own"}},"horizon_days":30,"currency":"EUR"` + usdElsewhere + `}`))
		case strings.HasSuffix(r.URL.Path, "/reports/timeseries"):
			var days []string
			for i := 0; i < 40; i++ {
				day := time.Date(2026, 10, 1+i, 0, 0, 0, 0, time.UTC)
				net, others := "-1", ""
				if i >= 10 {
					net, others = "null", usdElsewhere
				}
				days = append(days, fmt.Sprintf(`{"bucket":"%s","total_clicks":%d,"total_leads":5,"total_income":10,"total_cost":11,"total_net":%s,"epc":%s,"roi":%s,"cpa":2.2%s}`,
					day.Format("2006-01-02"), 100+i%7, net, net, net, others))
			}
			_, _ = w.Write([]byte(`{"data":[` + strings.Join(days, ",") + `],"currency":"EUR"` + usdElsewhere + `}`))
		default:
			http.NotFound(w, r)
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
}

func runMixed(t *testing.T, args ...string) (string, string) {
	t.Helper()
	stdout, stderr, err := executeCommand(args...)
	if err != nil {
		t.Fatalf("%v: %v\n%s", args, err, stderr)
	}
	return stdout, stderr
}

func says(t *testing.T, where, text string, wants ...string) {
	t.Helper()
	for _, want := range wants {
		if !strings.Contains(text, want) {
			t.Errorf("%s does not say %q:\n%s", where, want, text)
		}
	}
}

// Income in the account's currency less the whole cost is no profit where part of the income is in another: forecast
// projected it as one, from the days it had thrown the null ones out of.
func TestForecastProjectsNoProfitFromRevenueInTwoCurrencies(t *testing.T) {
	mixedReadersServer(t)
	for _, metric := range []string{"profit", "roi", "epc"} {
		stdout, _, err := executeCommand("forecast", "--metric", metric, "--history", "last90", "--json")
		if err == nil || stdout != "" {
			t.Fatalf("forecast --metric %s answered %s", metric, stdout)
		}
		says(t, metric, err.Error(), "can't be forecast", "in another currency (USD 300)")
		if exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "--metric revenue for EUR alone") {
			t.Errorf("%s: exit %d, hint %q", metric, exitCodeForError(err), hintFor(err))
		}
	}

	stdout, stderr := runMixed(t, "forecast", "--metric", "revenue", "--history", "last90")
	says(t, "the revenue forecast", stderr, "the revenue in EUR alone. The history also holds USD 300")
	if !strings.Contains(stdout, "2026-") {
		t.Errorf("no revenue forecast: %s", stdout)
	}
	stdout, _ = runMixed(t, "forecast", "--all-metrics", "--history", "last90", "--json")
	var answer struct {
		Data []map[string]interface{} `json:"data"`
		Meta map[string]interface{}   `json:"meta"`
	}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatal(err)
	}
	if _, has := answer.Data[0]["total_net"]; has || answer.Data[0]["total_income"] == nil || answer.Data[0]["total_cost"] == nil {
		t.Errorf("--all-metrics row = %v, want income and cost and no total_net", answer.Data[0])
	}
	if others, _ := answer.Meta["other_currencies"].([]interface{}); len(others) != 1 || !strings.Contains(fmt.Sprint(answer.Meta["currency_note"]), "total_net is left out") {
		t.Errorf("--all-metrics meta = %v", answer.Meta)
	}
	if _, stderr = runMixed(t, "forecast", "--metric", "cost", "--history", "last90"); strings.Contains(stderr, "currenc") {
		t.Errorf("a cost forecast counts every currency's clicks: %s", stderr)
	}
}

// A mixed campaign's null profit was listed as 0, the figure of one without traffic.
func TestListStatsKeepsAnUnknownProfitUnknown(t *testing.T) {
	mixedReadersServer(t)
	stdout, _ := runMixed(t, "campaign", "list", "--with-stats", "--json")
	var answer struct {
		Data []map[string]interface{} `json:"data"`
	}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatal(err)
	}
	mixed, plain, idle := answer.Data[0], answer.Data[1], answer.Data[2]
	if v, has := mixed["total_net"]; !has || v != nil || mixed["other_currencies"] == nil || mixed["total_income"] != 10.0 {
		t.Errorf("mixed = %v, want total_net null beside other_currencies", mixed)
	}
	if plain["total_net"] != -8.0 || plain["other_currencies"] != nil || idle["total_net"] != 0.0 {
		t.Errorf("plain = %v, idle = %v", plain, idle)
	}
}

func TestASplitSaysWhatItsRevenueLeavesOut(t *testing.T) {
	mixedReadersServer(t)
	stdout, _ := runMixed(t, "analytics", "--group-by", "campaign", "--split-at", "2026-10-20", "--time-from", "1790812800", "--time-to", "1793491200", "--sort", "revenue", "--json")
	var answer struct {
		Data []map[string]interface{} `json:"data"`
		Meta map[string]interface{}   `json:"meta"`
	}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatal(err)
	}
	plain, mixed := answer.Data[0], answer.Data[1]
	if plain["name"] != "plain" || plain["revenue_change"] != 0.0 || plain["other_currencies_after"] != nil {
		t.Errorf("first by revenue change = %v, want the campaign whose change is known", plain)
	}
	if v, has := mixed["revenue_change"]; !has || v != nil || mixed["revenue_change_pct"] != nil || mixed["revenue_after"] != 10.0 || mixed["conversions_change"] != 0.0 {
		t.Errorf("mixed = %v, want no revenue change", mixed)
	}
	says(t, "the row", fmt.Sprint(mixed["other_currencies_after"]), "USD", "300")
	says(t, "the meta", fmt.Sprint(answer.Meta), "1 value(s) also earned in another currency", "other_currencies:[map[amount:300 conversions:8 currency:USD]]")
	_, stderr := runMixed(t, "analytics", "--group-by", "campaign", "--split-at", "2026-10-20", "--time-from", "1790812800", "--time-to", "1793491200")
	says(t, "the note", stderr, "their revenue change is empty")
	if note, totals := strings.Index(stderr, "also earned in another currency"), strings.Index(stderr, "revenue"); note < 0 || totals < note {
		t.Errorf("the totals' revenue is printed before what it leaves out is said:\n%s", stderr)
	}
}

// A sale in another currency that was refunded in full stays in other_currencies at 0, and the profit is known.
func TestOnlyAnAmountThatIsNotZeroIsMoney(t *testing.T) {
	entry := func(amount interface{}) interface{} {
		return map[string]interface{}{"currency": "USD", "conversions": 1.0, "amount": amount}
	}
	for _, c := range []struct {
		list interface{}
		want bool
	}{
		{nil, false}, {[]interface{}{}, false}, {[]interface{}{entry(0.0)}, false}, {[]interface{}{entry(json.Number("0.00000"))}, false},
		{[]interface{}{entry(nil)}, false}, {[]interface{}{entry(0.0), entry(-3.5)}, true}, {[]interface{}{entry(json.Number("0.00001"))}, true},
		{[]interface{}{entry("?")}, true},
	} {
		if got := hasOtherMoney(c.list); got != c.want {
			t.Errorf("hasOtherMoney(%v) = %v, want %v", c.list, got, c.want)
		}
	}
}

func TestACrosstabCellWhoseForeignSaleWasRefundedIsNotEmpty(t *testing.T) {
	goalServer(t, 200, `{"data":[{"id":5,"name":"refunded","total_clicks":100,"total_income":40,"total_cost":400,"total_net":-360,`+
		`"other_currencies":[{"currency":"USD","conversions":1,"amount":0}]}],"truncated":false}`)
	stdout, stderr := runMixed(t, "report", "crosstab", "--rows", "campaign", "--cols", "country")
	says(t, "the cell", stdout, "-360")
	if strings.Contains(stderr, "currency") {
		t.Errorf("its profit is known: %s", stderr)
	}
}

func TestOptimizeNamesNoEpcItCannotKnow(t *testing.T) {
	mixedReadersServer(t)
	_, stderr := runMixed(t, "campaign", "optimize", "5")
	says(t, "a mixed campaign", stderr, "EPC not known")
	_, stderr = runMixed(t, "campaign", "optimize", "9")
	says(t, "a losing campaign", stderr, "1 earned in more than one currency, so their EPC is not known")
	if strings.Contains(stderr, "no other campaign earned more per click") {
		t.Errorf("it says none earned more, of campaigns it could not rank: %s", stderr)
	}
}

func TestACrosstabCellInTwoCurrenciesIsNotNoTraffic(t *testing.T) {
	mixedReadersServer(t)
	args := []string{"report", "crosstab", "--rows", "campaign", "--cols", "country"}
	_, stderr := runMixed(t, args...)
	says(t, "a profit pivot", stderr, `2 cell(s) also earned in another currency, which nothing converts: they are empty, which is not "no traffic"`)
	_, stderr = runMixed(t, append(args, "--metric", "revenue")...)
	says(t, "a revenue pivot", stderr, "they leave it out")
	if _, stderr = runMixed(t, append(args, "--metric", "clicks")...); strings.Contains(stderr, "currency") {
		t.Errorf("clicks have no currency: %s", stderr)
	}
	stdout, _ := runMixed(t, append(args, "--json")...)
	says(t, "--json", stdout, `"cells_in_other_currencies"`, `"col": "mixed"`)
}

// The attribution check's notes replaced the ones before them, so the note was printed only with the check off.
func TestTheUnknownProfitIsSaidBesideTheAttributionCheck(t *testing.T) {
	mixedReadersServer(t)
	for _, command := range []string{"winners", "losers"} {
		args := []string{"report", command, "--breakdown", "campaign", "--period", "today"}
		if command == "losers" {
			args = append(args, "--max-cpc", "0.01")
		}
		_, stderr := runMixed(t, args...)
		says(t, command, stderr, "1 row(s) earned in more than one currency, so their profit is not known", "attribution")
	}
}

func TestATableSaysTheOtherCurrencyOfARow(t *testing.T) {
	mixedReadersServer(t)
	stdout, _ := runMixed(t, "report", "breakdown", "--breakdown", "campaign")
	says(t, "the cell", stdout, "USD 300")
	if strings.Contains(stdout, `{"`) {
		t.Errorf("the cell is JSON cut short:\n%s", stdout)
	}
	for _, args := range [][]string{{"report", "breakeven", "--aff-campaign-id", "9", "--breakdown", "campaign"}, {"report", "late-sales"}} {
		_, stderr := runMixed(t, args...)
		says(t, args[1], stderr, "not all revenue in this period is in EUR", "USD 300 (8 conversions)")
	}
}

// A command that draws a table of its own from the answer says what render says under the answer itself.
func TestATableOfItsOwnSaysWhatItsMoneyLeavesOut(t *testing.T) {
	const bids = `{"data":{"currency":"USD","result":{"target_cpa":6,"max_cpa":8},"platforms":[{"name":"Google Search","target_cpc":1.4,"max_cpc":2}]}}`
	for _, c := range []struct {
		body string
		args []string
	}{
		{bids, []string{"bids", "--aff-campaign-id", "12"}},
		{claimsBody, []string{"claims", "--claimed-conversions", "3:480,5:260"}},
		{geoBody, []string{"geo"}},
		{groupsBody, []string{"groups", "--by", "campaign,keyword"}},
		{hourByDayBody(), []string{"hour-by-day"}},
		{pacingAnswerJSON(t), []string{"pacing", "--budget", "60000"}},
		{wasteBody, []string{"waste"}},
	} {
		for amount, said := range map[string]bool{"37.5": true, "0": false} {
			var answer map[string]json.RawMessage
			if err := json.Unmarshal([]byte(c.body), &answer); err != nil {
				t.Fatalf("%s: %v", c.args[0], err)
			}
			answer["other_currencies"] = json.RawMessage(`[{"currency":"AUD","conversions":3,"amount":` + amount + `}]`)
			body, err := json.Marshal(answer)
			if err != nil {
				t.Fatal(err)
			}
			goalServer(t, 200, string(body))
			_, stderr := runMixed(t, append([]string{"report"}, c.args...)...)
			if strings.Contains(stderr, "AUD 37.5 (3 conversions)") != said {
				t.Errorf("report %s with AUD %s: said = %v, want %v:\n%s", c.args[0], amount, !said, said, stderr)
			}
			if n := strings.Count(stderr, "not all revenue"); n > 1 {
				t.Errorf("report %s says it %d times:\n%s", c.args[0], n, stderr)
			}
		}
	}
}
