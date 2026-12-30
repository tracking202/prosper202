package cmd

import (
	"encoding/csv"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"testing"
	"time"
)

// The install the tests compare with: an account in New York, category 5, November 2026.
type reconcileServer struct {
	conversions []map[string]interface{}
	clicks      map[string]string // click id -> body of GET /clicks/{id}/conversions; others are 404
	ledger      string
	costs       string
	truncated   bool
	asked       []string
	oldServer   bool
}

func (s *reconcileServer) start(t *testing.T) {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		path := r.URL.Path[strings.Index(r.URL.Path, "/v3/")+4:]
		s.asked = append(s.asked, path+"?"+r.URL.RawQuery)
		reply := func(status int, body string) {
			w.WriteHeader(status)
			_, _ = w.Write([]byte(body))
		}
		q := r.URL.Query()
		switch {
		case r.Method != http.MethodGet:
			reply(500, `{"error":true,"message":"reconcile wrote to the server","status":500}`)
		case path == "me":
			reply(200, `{"data":{"account":{"timezone":"America/New_York","currency":"USD"}}}`)
		case path == "conversions":
			from, _ := strconv.ParseInt(q.Get("time_from"), 10, 64)
			limit, _ := strconv.Atoi(q.Get("limit"))
			offset, _ := strconv.Atoi(q.Get("offset"))
			rows := []map[string]interface{}{}
			for _, c := range s.conversions {
				if c["conv_time"].(int64) >= from {
					rows = append(rows, c)
				}
			}
			total := len(rows)
			rows = rows[min(offset, total):min(offset+limit, total)]
			body, _ := json.Marshal(map[string]interface{}{"data": rows, "pagination": map[string]int{"total": total}})
			if s.oldServer {
				body = []byte(strings.ReplaceAll(string(body), `"click_ad_id":null,`, ""))
			}
			reply(200, string(body))
		case strings.HasPrefix(path, "clicks/"):
			if body, ok := s.clicks[strings.Split(path, "/")[1]]; ok {
				reply(200, body)
				return
			}
			reply(404, `{"error":true,"message":"Click not found","status":404}`)
		case path == "aff-networks/5":
			reply(200, `{"data":{"aff_network_id":5,"aff_network_name":"Acme <Network>"}}`)
		case path == "ppc-accounts/4":
			reply(200, `{"data":{"ppc_account_id":4,"ppc_account_name":"Google main"}}`)
		case path == "spend-ledger":
			reply(200, fmt.Sprintf(`{"data":[%s],"truncated":%t}`, s.ledger, s.truncated))
		case path == "reports/timeseries":
			reply(200, `{"data":[`+s.costs+`],"truncated":false}`)
		default:
			reply(404, `{"error":true,"message":"Not found","status":404}`)
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
}

func nyTime(t *testing.T, s string) int64 {
	t.Helper()
	loc, err := time.LoadLocation("America/New_York")
	if err != nil {
		t.Fatal(err)
	}
	at, err := time.ParseInLocation("2006-01-02 15:04", s, loc)
	if err != nil {
		t.Fatal(err)
	}
	return at.Unix()
}

// conv is a row of GET /conversions; over overrides its fields.
func conv(t *testing.T, id, click int64, tx string, payout float64, at string, over map[string]interface{}) map[string]interface{} {
	t.Helper()
	row := map[string]interface{}{"conv_id": id, "click_id": click, "transaction_id": tx, "campaign_id": 9, "aff_campaign_name": "Offer",
		"aff_network_id": 5, "click_payout": payout, "click_time": nyTime(t, at) - 3600, "conv_time": nyTime(t, at), "source": "postback",
		"payable": true, "reverses_conv_id": nil, "superseded_by": nil, "superseded_reason": nil, "currency": "USD",
		"stated_amount": nil, "stated_currency": nil, "click_ad_id": nil}
	for k, v := range over {
		row[k] = v
	}
	return row
}

func reconcileFixture(t *testing.T, name, body string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), name)
	if err := os.WriteFile(path, []byte(body), 0o600); err != nil {
		t.Fatal(err)
	}
	return path
}

type reconcileAnswer struct {
	Data []map[string]interface{} `json:"data"`
	Meta map[string]interface{}   `json:"meta"`
}

func reconcileJSON(t *testing.T, args ...string) reconcileAnswer {
	t.Helper()
	stdout, stderr, err := executeCommand(append([]string{"reconcile", "--json"}, args...)...)
	if err != nil {
		t.Fatalf("reconcile: %v (%s)", err, stderr)
	}
	var out reconcileAnswer
	if err := json.Unmarshal([]byte(stdout), &out); err != nil {
		t.Fatalf("not JSON: %v\n%s", err, stdout)
	}
	return out
}

// said is each finding as "rule|payout lines|conv|ours|theirs|difference".
func said(a reconcileAnswer) []string {
	var out []string
	for _, r := range a.Data {
		out = append(out, fmt.Sprintf("%v|%v|%v|%v|%v|%v", r["rule"], r["payout_lines"], r["conv_id"], r["ours"], r["theirs"], r["difference"]))
	}
	return out
}

func wantSaid(t *testing.T, a reconcileAnswer, want ...string) {
	t.Helper()
	got := said(a)
	if strings.Join(got, "\n") != strings.Join(want, "\n") {
		t.Errorf("got\n  %s\nwant\n  %s", strings.Join(got, "\n  "), strings.Join(want, "\n  "))
	}
}

const clickBody = `{"data":[%s],"click":{"click_time":1793980000,"ad_id":%s,"campaign_id":9,"campaign_name":"Offer"}}`

func TestReconcilePayoutsByRule(t *testing.T) {
	reversal := func(of int64) map[string]interface{} { return map[string]interface{}{"reverses_conv_id": of} }
	s := &reconcileServer{clicks: map[string]string{
		"108": fmt.Sprintf(clickBody, "", `"ad_9"`),
		"109": fmt.Sprintf(clickBody, `{"conv_id":9,"amount":5,"currency":"USD","payable":true,"deleted":true,"source":"postback","transaction_id":"T9","conv_time":1}`, "null"),
	}}
	s.conversions = []map[string]interface{}{
		conv(t, 1, 101, "T1", 10, "2026-11-10 12:00", nil),
		conv(t, 2, 102, "T2", 12.5, "2026-11-10 12:00", nil),
		conv(t, 3, 103, "T3", 7, "2026-11-10 12:00", nil),
		conv(t, 4, 104, "T4", 8, "2026-11-10 12:00", nil),
		conv(t, 5, 105, "T5", 9, "2026-11-10 12:00", nil),
		// Reversed here a month after the window.
		conv(t, 6, 106, "T6", 6, "2026-11-10 12:00", nil),
		conv(t, 60, 106, "T6", -6, "2026-12-20 12:00", reversal(6)),
		conv(t, 7, 107, "T7", 3, "2026-11-10 12:00", map[string]interface{}{"superseded_reason": "replace", "superseded_by": 70}),
		conv(t, 70, 107, "T7b", 4, "2026-11-11 12:00", nil),
		conv(t, 10, 110, "T10", 11, "2026-11-10 12:00", nil),
		conv(t, 12, 112, "T12", 20, "2026-11-10 12:00", nil),
		conv(t, 13, 113, "T13", 21, "2026-11-01 00:20", nil),
		// Another category's sale, and one outside the window: not this file's to have.
		conv(t, 14, 114, "T14", 30, "2026-11-10 12:00", map[string]interface{}{"aff_network_id": 6}),
		conv(t, 15, 115, "T15", 31, "2026-12-02 12:00", nil),
		conv(t, 16, 116, "T16", 16, "2026-11-10 12:00", nil),
	}
	s.start(t)
	file := reconcileFixture(t, "net.csv", `Click ID,Order ID,Commission,Status,Currency,Date
101,T1,10.00,Approved,USD,2026-11-01 12:00
102,T2,12.00,Approved,USD,2026-11-10 12:00
103,T3,7.00,Rejected,USD,2026-11-10 12:00
104,T4,8.00,Paid,USD,2026-11-10 12:00
104,T4,8.00,Paid,USD,2026-11-10 12:00
105,T5,9.00,Paid,EUR,2026-11-10 12:00
106,T6,6.00,Paid,USD,2026-11-10 12:00
107,T7,3.00,Paid,USD,2026-11-10 12:00
107,T7b,4.00,Paid,USD,2026-11-10 12:00
108,T8,5.00,Paid,USD,2026-11-10 12:00
109,T9,5.00,Paid,USD,2026-11-10 12:00
999,T10,11.00,Paid,USD,2026-11-10 12:00
998,T98,1.00,Paid,USD,2026-11-10 12:00
abc,T97,2.00,Paid,USD,2026-11-10 12:00
120,T99,x,Paid,USD,2026-11-10 12:00
116,T16,16.00,Pending,USD,2026-11-30 12:00
`)
	a := reconcileJSON(t, "--payouts", file)
	wantSaid(t, a,
		"not_paid|[]|12|20|0|20",
		"amount_differs|[3]|2|12.5|12|0.5",
		"reversed_by_network|[4]|3|7|0|7",
		"duplicate_in_file|[5 6]|4|8|16|-8",
		"click_unknown|[15]|<nil>|0|2|-2",
		"click_unknown|[14]|<nil>|0|1|-1",
		"click_differs|[13]|10|11|11|0",
		"currency_differs|[7]|5|9|9|<nil>",
		"not_recorded|[11]|<nil>|0|5|-5",
		"not_counted|[9]|7|0|3|-3",
		"deleted_here|[12]|9|0|5|-5",
		"reversed_here|[8]|6|0|6|-6",
		"unreadable_row|[16]|<nil>|<nil>|<nil>|<nil>",
	)
	p := a.Meta["payouts"].(map[string]interface{})
	if p["aff_network_id"] != 5.0 || p["timezone"] != "America/New_York" || p["time_from"] != float64(nyTime(t, "2026-11-01 00:00")) ||
		p["time_to"] != float64(nyTime(t, "2026-12-01 00:00")-1) {
		t.Errorf("meta.payouts = %v", p)
	}
	for _, r := range a.Data {
		if r["rule"] == "not_recorded" && r["ad_id"] != "ad_9" {
			t.Errorf("a click with no conversion still names its ad: %v", r)
		}
		if r["rule"] == "not_counted" && !strings.Contains(r["explanation"].(string), "conversion 70 of the click replaced it") {
			t.Errorf("not_counted says why: %v", r["explanation"])
		}
	}

	all := said(reconcileJSON(t, "--payouts", file, "--all"))
	rest := strings.Join(all[13:], "\n")
	want := "matched|[2]|1|10|10|0\nmatched|[10]|70|4|4|0\npending|[17]|16|16|16|0\nwindow_edge|[]|13|21|<nil>|<nil>"
	if rest != want {
		t.Errorf("--all adds\n%s\nwant\n%s", rest, want)
	}
}

// Without ids in the file, a click's sales are paired by amount before time.
func TestReconcileMatchesByClickWithoutTransactionIDs(t *testing.T) {
	s := &reconcileServer{clicks: map[string]string{"201": fmt.Sprintf(clickBody, "", "null")}, conversions: []map[string]interface{}{
		conv(t, 1, 201, "A", 10, "2026-11-10 12:00", nil),
		conv(t, 2, 201, "B", 20, "2026-11-12 12:00", nil),
		conv(t, 3, 202, "C", 5, "2026-11-12 12:00", nil),
	}}
	s.start(t)
	file := reconcileFixture(t, "net.csv", "subid,payout,date\n201,20,2026-11-10\n201,10,2026-11-12\n201,10,2026-11-12\n202,5,2026-11-12\n")
	a := reconcileJSON(t, "--payouts", file, "--all")
	wantSaid(t, a,
		"duplicate_in_file|[4]|<nil>|0|10|-10",
		"matched|[3]|1|10|10|0",
		"matched|[2]|2|20|20|0",
		"matched|[5]|3|5|5|0",
	)
}

// Two transaction ids on a click that can only be one sale are one sale, and said to differ.
func TestReconcilePairsTheClicksOnlySaleUnderAnotherID(t *testing.T) {
	s := &reconcileServer{clicks: map[string]string{"302": fmt.Sprintf(clickBody, "", "null"), "303": fmt.Sprintf(clickBody, "", "null")}, conversions: []map[string]interface{}{
		conv(t, 1, 301, "ORDER-1", 10, "2026-11-10 12:00", nil),
		conv(t, 2, 302, "ORDER-2", 10, "2026-11-10 12:00", nil),
		conv(t, 3, 302, "ORDER-3", 10, "2026-11-10 13:00", nil),
		conv(t, 4, 303, "ORDER-4", 6, "2026-11-10 12:00", nil),
	}}
	s.start(t)
	file := reconcileFixture(t, "net.csv", "subid,txid,payout,date\n301,N1,8,2026-11-10\n302,N2,10,2026-11-10\n303,N3,6,2026-11-10\n303,N4,6,2026-11-10\n")
	a := reconcileJSON(t, "--payouts", file)
	wantSaid(t, a,
		"not_paid|[]|2|10|0|10",
		"not_paid|[]|3|10|0|10",
		"not_paid|[]|4|6|0|6",
		"amount_differs|[2]|1|10|8|2",
		"not_recorded|[3]|<nil>|0|10|-10",
		"not_recorded|[4]|<nil>|0|6|-6",
		"not_recorded|[5]|<nil>|0|6|-6",
	)
	if x := a.Data[3]["explanation"].(string); !strings.Contains(x, `"N1" in the file, "ORDER-1" here`) {
		t.Errorf("the ids are said to differ: %s", x)
	}
}

// A negative line takes its sale back, and a pending line leaves it undecided.
func TestReconcileNetsTheFilesOwnReversals(t *testing.T) {
	s := &reconcileServer{conversions: []map[string]interface{}{
		conv(t, 1, 401, "T1", 10, "2026-11-10 12:00", nil),
		conv(t, 2, 402, "T2", 10, "2026-11-10 12:00", nil),
	}}
	s.start(t)
	file := reconcileFixture(t, "net.csv", "subid,txid,payout,date\n401,T1,10,2026-11-10\n401,T1,-10,2026-11-20\n402,T2,10,2026-11-10\n402,T2,-4,2026-11-20\n")
	a := reconcileJSON(t, "--payouts", file)
	wantSaid(t, a,
		"amount_differs|[4 5]|2|10|6|4",
		"reversed_by_network|[2 3]|1|10|0|10",
	)
	if x := a.Data[0]["explanation"].(string); !strings.Contains(x, "pays 6.00 over lines 4 and 5") {
		t.Errorf("the lines are named: %s", x)
	}
}

// The same amount again on another day can be a second payment, so the lines are not called copies.
func TestReconcileALineOnAnotherDayIsNotCalledACopy(t *testing.T) {
	s := &reconcileServer{conversions: []map[string]interface{}{conv(t, 1, 451, "T1", 10, "2026-11-10 12:00", nil)}}
	s.start(t)
	file := reconcileFixture(t, "net.csv", "subid,txid,payout,date\n451,T1,10,2026-11-10\n451,T1,10,2026-11-20\n")
	wantSaid(t, reconcileJSON(t, "--payouts", file), "amount_differs|[2 3]|1|10|20|-10")
}

// A campaign paid in another currency: the file's amount is what the postback stated.
func TestReconcileComparesTheAmountThePostbackStated(t *testing.T) {
	stated := map[string]interface{}{"stated_amount": 10, "stated_currency": "EUR"}
	s := &reconcileServer{conversions: []map[string]interface{}{
		conv(t, 1, 501, "T1", 11.6, "2026-11-10 12:00", stated),
		conv(t, 2, 502, "T2", 11.6, "2026-11-10 12:00", stated),
		conv(t, 3, 503, "T3", 11.6, "2026-11-10 12:00", stated),
	}}
	s.start(t)
	file := reconcileFixture(t, "net.csv", "subid,txid,payout,currency,date\n501,T1,10,EUR,2026-11-10\n502,T2,11.60,USD,2026-11-10\n503,T3,9,EUR,2026-11-10\n")
	a := reconcileJSON(t, "--payouts", file, "--all")
	wantSaid(t, a, "amount_differs|[4]|3|10|9|1", "matched|[2]|1|10|10|0", "matched|[3]|2|11.6|11.6|0")
	if a.Data[0]["currency"] != "EUR" {
		t.Errorf("the difference is in the file's currency: %v", a.Data[0])
	}
}

// Sales left out of the file are looked for in one category only, never in one it was guessed from.
func TestReconcileLooksForUnpaidSalesOnlyInTheFilesCategory(t *testing.T) {
	s := &reconcileServer{conversions: []map[string]interface{}{
		conv(t, 1, 601, "T1", 10, "2026-11-10 12:00", nil),
		conv(t, 2, 602, "T2", 10, "2026-11-10 12:00", map[string]interface{}{"aff_network_id": 6}),
		conv(t, 3, 603, "T3", 10, "2026-11-10 12:00", nil),
		conv(t, 4, 604, "T4", 10, "2026-11-10 12:00", map[string]interface{}{"source": "revenue_upload"}),
	}}
	s.start(t)
	file := reconcileFixture(t, "net.csv", "subid,txid,payout,date\n601,T1,10,2026-11-10\n602,T2,10,2026-11-10\n")
	a := reconcileJSON(t, "--payouts", file)
	wantSaid(t, a)
	if notes := fmt.Sprint(a.Meta["notes"]); !strings.Contains(notes, "2 categories") || !strings.Contains(notes, "--aff-network-id") {
		t.Errorf("notes = %s", notes)
	}
	wantSaid(t, reconcileJSON(t, "--payouts", file, "--aff-network-id", "5"), "not_paid|[]|3|10|0|10")
}

func TestReconcileReadsEveryPageOfConversions(t *testing.T) {
	s := &reconcileServer{}
	var body strings.Builder
	body.WriteString("subid,txid,payout,date\n")
	for i := int64(1); i <= 1203; i++ {
		s.conversions = append(s.conversions, conv(t, i, 7000+i, fmt.Sprintf("T%d", i), 1, "2026-11-10 12:00", nil))
		if i != 1201 {
			fmt.Fprintf(&body, "%d,T%d,1,2026-11-10\n", 7000+i, i)
		}
	}
	s.start(t)
	a := reconcileJSON(t, "--payouts", reconcileFixture(t, "net.csv", body.String()))
	wantSaid(t, a, "not_paid|[]|1201|1|0|1")
}

func TestReconcileSaysWhenTheFileIsInAnotherZone(t *testing.T) {
	s := &reconcileServer{}
	body := "subid,txid,payout,date\n"
	for i := int64(1); i <= 6; i++ {
		s.conversions = append(s.conversions, conv(t, i, 800+i, fmt.Sprintf("T%d", i), 1, fmt.Sprintf("2026-11-1%d 12:00", i), nil))
		body += fmt.Sprintf("%d,T%d,1,2026-11-1%d 17:00:20\n", 800+i, i, i)
	}
	s.start(t)
	file := reconcileFixture(t, "net.csv", body)
	if notes := fmt.Sprint(reconcileJSON(t, "--payouts", file).Meta["notes"]); !strings.Contains(notes, "about 5 hours later than Prosper202's") {
		t.Errorf("notes = %s", notes)
	}
	if notes := fmt.Sprint(reconcileJSON(t, "--payouts", file, "--timezone", "UTC").Meta["notes"]); strings.Contains(notes, "hours later") {
		t.Errorf("with the zone given: %s", notes)
	}
}

func TestReconcileDoesNotGuessALinesMissingStatus(t *testing.T) {
	s := &reconcileServer{conversions: []map[string]interface{}{conv(t, 1, 901, "T1", 10, "2026-11-10 12:00", nil),
		conv(t, 3, 903, "T3", 7, "2026-11-10 12:00", nil), conv(t, 4, 904, "T4", 6, "2026-11-10 12:00", nil)}}
	s.start(t)
	// The sale of a line that was not read is in the file: it is not said to be missing from it.
	some := reconcileFixture(t, "net.csv", "subid,txid,payout,status,date\n901,T1,10,,2026-11-10\n902,T2,5,Rejected,2026-11-10\n903,,x,Paid,2026-11-10\n")
	a := reconcileJSON(t, "--payouts", some, "--aff-network-id", "5")
	wantSaid(t, a, "not_paid|[]|4|6|0|6", "unreadable_row|[2]|<nil>|<nil>|<nil>|<nil>", "unreadable_row|[4]|<nil>|<nil>|<nil>|<nil>")
	none := reconcileFixture(t, "net.csv", "subid,txid,payout,status,date\n901,T1,10,,2026-11-10\n")
	wantSaid(t, reconcileJSON(t, "--payouts", none, "--all"), "not_paid|[]|3|7|0|7", "not_paid|[]|4|6|0|6", "matched|[2]|1|10|10|0")
}

const ledgerRow = `{"period":"%s","platform":"openai_ads","account_ref":"%s","campaign_ref":"cmp_1","ad_ref":"%s","spend":%s,"currency":"USD"}`

func ledgerRows(rows ...[4]string) string {
	out := make([]string, len(rows))
	for i, r := range rows {
		out[i] = fmt.Sprintf(ledgerRow, r[0], r[1], r[2], r[3])
	}
	return strings.Join(out, ",")
}

func TestReconcileSpendByRule(t *testing.T) {
	s := &reconcileServer{ledger: ledgerRows(
		[4]string{"2026-11-10", "act_1", "ad_1", "18.42"},
		[4]string{"2026-11-10", "act_1", "ad_2", "5"},
		[4]string{"2026-11-10", "act_1", "ad_3", "7"},
		// The platform's day starts elsewhere: 1 + 4 on both sides.
		[4]string{"2026-11-10", "act_1", "ad_5", "2"},
		[4]string{"2026-11-11", "act_1", "ad_5", "3"},
		// Another ad account's spend, and a day the file does not reach.
		[4]string{"2026-11-10", "act_2", "ad_8", "99"},
		[4]string{"2026-11-12", "act_1", "ad_1", "50"},
	)}
	s.start(t)
	file := reconcileFixture(t, "ads.csv", `Ad ID,Day,"Amount spent (USD)"
AD_1,2026-11-10,18.42
ad_2,2026-11-10,6
ad_4,2026-11-10,2.50
ad_5,2026-11-10,1
ad_5,2026-11-11,4
1.2021E+17,2026-11-10,4
`)
	a := reconcileJSON(t, "--spend", file, "--all")
	var got []string
	for _, r := range a.Data {
		got = append(got, fmt.Sprintf("%v|%v|%v|%v|%v|%v|%v", r["rule"], r["spend_lines"], r["ad_id"], r["spend_day"], r["ours"], r["theirs"], r["difference"]))
	}
	want := []string{
		"spend_differs|[3]|ad_2|2026-11-10|5|6|-1",
		"spend_not_recorded|[4]|ad_4|2026-11-10|0|2.5|-2.5",
		"spend_not_billed|[]|ad_3|2026-11-10|7|0|7",
		"spend_unreadable_row|[7]|<nil>|<nil>|<nil>|<nil>|<nil>",
		"spend_matched|[2]|AD_1|2026-11-10|18.42|18.42|0",
		"spend_day_shift|[5]|ad_5|2026-11-10|2|1|1",
		"spend_day_shift|[6]|ad_5|2026-11-11|3|4|-1",
	}
	if strings.Join(got, "\n") != strings.Join(want, "\n") {
		t.Errorf("got\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
}

func TestReconcileSpendAgainstWhatClicksCost(t *testing.T) {
	s := &reconcileServer{costs: `{"period":"2026-11-10","total_cost":10.5},{"period":"2026-11-11","total_cost":3}`}
	s.start(t)
	file := reconcileFixture(t, "google.csv", "Campaign ID,Day,Cost\n1,2026-11-10,8\n2,2026-11-10,2.5\n1,2026-11-11,4\n")
	a := reconcileJSON(t, "--spend", file, "--ppc-account-id", "4")
	if len(a.Data) != 1 || a.Data[0]["rule"] != "spend_differs" || a.Data[0]["spend_day"] != "2026-11-11" || a.Data[0]["difference"] != -1.0 {
		t.Errorf("rows = %v", a.Data)
	}
	if sp := a.Meta["spend"].(map[string]interface{}); sp["against"] != "click_cost" || sp["compared_by"] != "day" || sp["name"] != "Google main" {
		t.Errorf("meta.spend = %v", sp)
	}
	if !strings.Contains(strings.Join(s.asked, "\n"), "ppc_account_id=4") {
		t.Errorf("the account was not asked for: %v", s.asked)
	}
}

// The three-way match: a payout difference names the bill's lines and the install's spend for the
// ad its click carried, on the day the click arrived.
func TestReconcileAPayoutDifferenceNamesTheBillItsClickIsIn(t *testing.T) {
	ad := map[string]interface{}{"click_ad_id": "ad_1"}
	s := &reconcileServer{
		conversions: []map[string]interface{}{
			conv(t, 1, 101, "T1", 10, "2026-11-10 12:00", ad),
			conv(t, 2, 102, "T2", 20, "2026-11-10 12:00", ad),
			conv(t, 3, 103, "T3", 30, "2026-11-10 12:00", nil),
		},
		ledger: ledgerRows([4]string{"2026-11-10", "act_1", "ad_1", "18.42"}),
	}
	s.start(t)
	payouts := reconcileFixture(t, "net.csv", "subid,txid,payout,date\n101,T1,10,2026-11-10\n")
	for name, bill := range map[string]string{
		"ad":       "ad_id,date,spend\nad_0,2026-11-10,1\nad_1,2026-11-10,18.42\nad_1,2026-11-10,0\n",
		"campaign": "campaign_id,date,spend\ncmp_0,2026-11-10,1\ncmp_1,2026-11-10,18.42\ncmp_1,2026-11-10,0\n",
	} {
		a := reconcileJSON(t, "--payouts", payouts, "--spend", reconcileFixture(t, "ads.csv", bill))
		found := map[string]map[string]interface{}{}
		for _, r := range a.Data {
			found[fmt.Sprint(r["conv_id"])] = r
		}
		r := found["2"]
		if fmt.Sprint(r["rule"], r["spend_lines"], r["spend_day"], r["recorded_spend"]) != "not_paid[3 4]2026-11-1018.42" {
			t.Errorf("by %s: %v", name, r)
		}
		if r := found["3"]; fmt.Sprint(r["spend_lines"], r["recorded_spend"]) != "[] <nil>" {
			t.Errorf("by %s, a click with no ad names no spend: %v", name, r)
		}
	}
}

func TestReconcilePacket(t *testing.T) {
	ad := map[string]interface{}{"click_ad_id": "ad_1"}
	s := &reconcileServer{
		conversions: []map[string]interface{}{
			conv(t, 1, 101, "T1", 10, "2026-11-10 12:00", ad),
			conv(t, 2, 102, `=HYPERLINK("http://x")`, 20, "2026-11-10 12:00", ad),
		},
		clicks: map[string]string{"103": fmt.Sprintf(clickBody, "", "null")},
		ledger: ledgerRows([4]string{"2026-11-10", "act_1", "ad_1", "18.42"}),
	}
	s.start(t)
	payouts := reconcileFixture(t, "net.csv", "subid,txid,payout,date\n101,T1,10,2026-11-10\n103,T3,5,2026-11-10\n")
	bill := reconcileFixture(t, "ads.csv", "ad_id,date,spend\nad_1,2026-11-10,17\n")
	dir := filepath.Join(t.TempDir(), "new", "dispute")
	args := []string{"--payouts", payouts, "--spend", bill, "--packet", dir, "--prepared-by", "Me & Co"}
	a := reconcileJSON(t, args...)
	if got := fmt.Sprint(a.Meta["packet"]); got != fmt.Sprintf("[%s %s %s]", filepath.Join(dir, packetNetwork), filepath.Join(dir, packetPlatform), filepath.Join(dir, packetFindings)) {
		t.Errorf("meta.packet = %s", got)
	}
	read := func(name string) string {
		data, err := os.ReadFile(filepath.Join(dir, name))
		if err != nil {
			t.Fatal(err)
		}
		if info, _ := os.Stat(filepath.Join(dir, name)); info.Mode().Perm() != 0o600 {
			t.Errorf("%s is %v", name, info.Mode())
		}
		return string(data)
	}
	network, platform := read(packetNetwork), read(packetPlatform)
	for _, want := range []string{"Acme &lt;Network&gt;", "Me &amp; Co", "Sales missing from your report (1)", "20.00 USD", "net.csv", "In your report and not in our records"} {
		if !strings.Contains(network, want) {
			t.Errorf("the network's page has no %q", want)
		}
	}
	// The network does not learn what its sales cost, nor the platform what they paid.
	for _, never := range []string{"18.42", "17.00", "ad_1", "ads.csv", "openai"} {
		if strings.Contains(network, never) {
			t.Errorf("the network's page has %q", never)
		}
	}
	for _, never := range []string{"net.csv", "T1", "Acme", "20.00"} {
		if strings.Contains(platform, never) {
			t.Errorf("the platform's page has %q", never)
		}
	}
	if !strings.Contains(platform, "18.42 USD") || !strings.Contains(platform, "Days billed at another amount (1)") {
		t.Errorf("the platform's page misses its difference:\n%s", platform)
	}

	rows, err := csv.NewReader(strings.NewReader(read(packetFindings))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	col := map[string]int{}
	for i, h := range rows[0] {
		col[h] = i
	}
	if len(rows) != 5 {
		t.Fatalf("findings.csv has %d rows: %v", len(rows)-1, rows)
	}
	r := rows[1]
	for h, want := range map[string]string{"rule": "not_paid", "transaction_id": `'=HYPERLINK("http://x")`, "conv_id": "2", "difference": "20.00",
		"spend_file": "ads.csv", "spend_lines": "2", "ad_id": "ad_1", "recorded_spend": "18.42", "payouts_file": ""} {
		if r[col[h]] != want {
			t.Errorf("findings.csv %s = %q, want %q", h, r[col[h]], want)
		}
	}

	// A packet may have been sent: it is never written over, and nothing is asked before that is said.
	s.asked = nil
	_, _, err = executeCommand(append([]string{"reconcile"}, args...)...)
	if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), "already holds a packet") || len(s.asked) != 0 {
		t.Errorf("a second run: %v, asked %v", err, s.asked)
	}
}

func TestReconcileRefusals(t *testing.T) {
	payouts := "subid,txid,payout,date\n101,T1,10,2026-11-10\n"
	bill := "ad_id,date,spend\nad_1,2026-11-10,17\n"
	twoPlatforms := ledgerRows([4]string{"2026-11-10", "a", "ad_7", "1"}) + `,{"period":"2026-11-10","platform":"other_ads","account_ref":"b","campaign_ref":null,"ad_ref":"ad_8","spend":2,"currency":"USD"}`
	for name, c := range map[string]struct {
		payouts, bill string
		args          []string
		server        reconcileServer
		message, hint string
		code          int
	}{
		"no file":             {message: "needs a file", hint: "--payouts", code: ExitValidation},
		"a flag of the other": {payouts: payouts, args: []string{"--platform", "x"}, message: "--platform is about the --spend file", hint: "Add --spend", code: ExitValidation},
		"both spend sources":  {bill: bill, args: []string{"--platform", "x", "--ppc-account-id", "4"}, message: "give one", hint: "--platform", code: ExitValidation},
		"a bad id":            {payouts: payouts, args: []string{"--aff-network-id", "x"}, message: "--aff-network-id must be", hint: "aff-network list", code: ExitValidation},
		"another's category":  {payouts: payouts, args: []string{"--aff-network-id", "77"}, message: "Not found", hint: "aff-network list", code: ExitValidation},
		"no payout column":    {payouts: "subid,date\n1,2026-11-10\n", message: "no payout column", hint: "--payout-column", code: ExitValidation},
		"no key column":       {payouts: "payout,date\n1,2026-11-10\n", message: "no subid or transaction id column", hint: "--subid-column <header> or --txid-column <header>", code: ExitValidation},
		"no time":             {payouts: "subid,payout\n1,1\n", message: "no time column", hint: "--time-from", code: ExitValidation},
		"a status word":       {payouts: "subid,payout,status,date\n1,1,Scrubbed,2026-11-10\n", message: `does not know: "Scrubbed"`, hint: "--status-as", code: ExitValidation},
		"a bad status-as":     {payouts: payouts, args: []string{"--status-as", "x=maybe"}, message: "--status-as", hint: "one word", code: ExitValidation},
		"two meanings":        {payouts: payouts, args: []string{"--status-as", "x=paid", "--status-as", "X=unpaid"}, message: "two meanings", hint: "Keep one", code: ExitValidation},
		"unreadable dates":    {payouts: "subid,payout,date\n1,1,11/10/2026\n", message: "no line could be read", hint: "--time-format", code: ExitValidation},
		"a bad tolerance":     {payouts: payouts, args: []string{"--tolerance", "-1"}, message: "--tolerance", hint: "0.01", code: ExitValidation},
		"a bad window":        {payouts: payouts, args: []string{"--time-from", "11/01"}, message: "--time-from", hint: "first and last day", code: ExitValidation},
		"a window backwards":  {payouts: payouts, args: []string{"--time-from", "2026-11-12", "--time-to", "2026-11-11"}, message: "ends before it starts", hint: "--time-to", code: ExitValidation},
		"no spend column":     {bill: "ad_id,date\n1,2026-11-10\n", message: "no spend column", hint: "--spend-column", code: ExitValidation},
		"no spend day":        {bill: "ad_id,spend\n1,1\n", message: "no day column", hint: "--spend-date-column", code: ExitValidation},
		"an empty ledger":     {bill: bill, message: "the spend ledger holds nothing", hint: "--ppc-account-id", code: ExitValidation},
		"two platforms":       {bill: bill, server: reconcileServer{ledger: twoPlatforms}, message: "openai_ads, other_ads", hint: "--platform", code: ExitValidation},
		"a cut ledger":        {bill: bill, server: reconcileServer{ledger: twoPlatforms, truncated: true}, message: "more than 5000", hint: "--platform", code: ExitValidation},
		"an older server": {payouts: payouts, server: reconcileServer{oldServer: true, conversions: []map[string]interface{}{conv(t, 1, 101, "T1", 10, "2026-11-10 12:00", nil)}},
			message: "do not say which ad", hint: "1.9.80", code: ExitServer},
		"a role without money": {payouts: payouts, server: reconcileServer{conversions: []map[string]interface{}{conv(t, 1, 101, "T1", 10, "2026-11-10 12:00", map[string]interface{}{"click_payout": nil})}},
			message: "leaves out the conversions' amounts", hint: "whoami", code: ExitAuth},
	} {
		t.Run(name, func(t *testing.T) {
			s := c.server
			s.start(t)
			args := []string{"reconcile"}
			if c.payouts != "" {
				args = append(args, "--payouts", reconcileFixture(t, "net.csv", c.payouts))
			}
			if c.bill != "" {
				args = append(args, "--spend", reconcileFixture(t, "ads.csv", c.bill))
			}
			stdout, _, err := executeCommand(append(args, c.args...)...)
			if err == nil {
				t.Fatal("not refused")
			}
			if !strings.Contains(err.Error(), c.message) || !strings.Contains(hintFor(err), c.hint) && !strings.Contains(strings.ToLower(hintFor(err)), c.hint) {
				t.Errorf("message %q, hint %q", err, hintFor(err))
			}
			if got := exitCodeForError(err); got != c.code {
				t.Errorf("exit %d, want %d", got, c.code)
			}
			if stdout != "" {
				t.Errorf("stdout = %q", stdout)
			}
		})
	}
}

// The file of a wrong column names thousands of clicks: it is refused, not looked up one by one.
func TestReconcileDoesNotLookUpThousandsOfClicks(t *testing.T) {
	s := &reconcileServer{}
	s.start(t)
	var body strings.Builder
	body.WriteString("subid,payout,date\n")
	for i := 1; i <= reconcileMaxClickReads+1; i++ {
		fmt.Fprintf(&body, "%d,1,2026-11-10\n", i)
	}
	_, _, err := executeCommand("reconcile", "--payouts", reconcileFixture(t, "net.csv", body.String()))
	if err == nil || !strings.Contains(err.Error(), "2001 clicks") || !strings.Contains(hintFor(err), "--subid-column") || len(s.asked) > 3 {
		t.Errorf("%v (%v)", err, len(s.asked))
	}
}

func TestReconcileSaysWhenTheFilesLastDayIsNotOver(t *testing.T) {
	s := &reconcileServer{}
	s.start(t)
	const note = "last day is not over"
	today := fmt.Sprintf("subid,payout,date\nx,1,%d\n401,1,%d\n", time.Now().Unix()-1, time.Now().Unix()-1)
	if notes := fmt.Sprint(reconcileJSON(t, "--payouts", reconcileFixture(t, "net.csv", today)).Meta["notes"]); !strings.Contains(notes, note) {
		t.Errorf("notes = %s", notes)
	}
	if notes := fmt.Sprint(reconcileJSON(t, "--payouts", reconcileFixture(t, "net.csv", "subid,payout,date\n401,1,2026-11-10\n")).Meta["notes"]); strings.Contains(notes, note) {
		t.Errorf("a day that is over: %s", notes)
	}
}

func TestReconcileTodaysFileEndsAtItsLastSale(t *testing.T) {
	loc, err := time.LoadLocation("America/New_York")
	if err != nil {
		t.Fatal(err)
	}
	cmd := newReconcileCmd()
	now := time.Date(2026, 11, 10, 15, 0, 0, 0, loc)
	last := now.Add(-2 * time.Hour)
	from, to, err := reconcileWindow(cmd, []payoutLine{{at: last.Unix()}, {at: 1, bad: "x"}}, loc, now)
	if err != nil || from != time.Date(2026, 11, 10, 0, 0, 0, 0, loc).Unix() || to != last.Unix() {
		t.Errorf("%d to %d, %v", from, to, err)
	}
	// A day with a clock change is not 24 hours.
	from, to, err = reconcileWindow(cmd, []payoutLine{{at: time.Date(2026, 11, 1, 5, 0, 0, 0, loc).Unix()}}, loc, now)
	if err != nil || to-from+1 != 25*3600 {
		t.Errorf("%d seconds, %v", to-from+1, err)
	}
}

// Every rule is in the command's help, has a word for the page it is on, and is said once.
func TestEveryReconcileRuleIsExplained(t *testing.T) {
	help := newReconcileCmd().Long
	for _, r := range reconcileRules {
		if r.settle != "" && r.rule != ruleUnreadable && r.rule != ruleSpendUnreadable && !regexp.MustCompile(`\b`+r.rule+`\b`).MatchString(help) {
			t.Errorf("--help does not name %s", r.rule)
		}
		toThem := r.settle == "network" || r.settle == "platform"
		if _, ok := packetAsks[r.rule]; ok != toThem {
			t.Errorf("%s: asked of the counterparty is %v, and it is settled with %q", r.rule, ok, r.settle)
		}
		if _, ok := outwardWords[r.rule]; ok == toThem {
			t.Errorf("%s: outwardWords has it: %v", r.rule, ok)
		}
	}
}

func TestReconcileTableSaysWhatEachRuleAddsUpTo(t *testing.T) {
	s := &reconcileServer{conversions: []map[string]interface{}{
		conv(t, 1, 101, "T1", 10, "2026-11-10 12:00", nil), conv(t, 2, 102, "T2", 20, "2026-11-10 12:00", nil)}}
	s.start(t)
	stdout, stderr, err := executeCommand("reconcile", "--payouts", reconcileFixture(t, "net.csv", "subid,txid,payout,date\n101,T1,9,2026-11-10\n"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(stdout, "amount_differs") || !strings.Contains(stderr, "not_paid               1, 20.00 USD: You recorded the sale") ||
		!strings.Contains(stderr, "Every matched sale is in category 5 (Acme <Network>)") {
		t.Errorf("stdout:\n%s\nstderr:\n%s", stdout, stderr)
	}
}
