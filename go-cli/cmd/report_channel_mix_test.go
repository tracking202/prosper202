package cmd

import (
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync"
	"testing"
)

// channelMixAnswerJSON is GET /reports/channel-mix's answer as the server writes it
// (testdata/channel_mix_answer.json: ChannelMix::answer() on 104 synthetic weeks of three
// traffic sources, a 50% margin, revenue as the measure; the plan moves budget from Meta to Google Ads).
func channelMixAnswerJSON(t *testing.T) string {
	t.Helper()
	b, err := os.ReadFile("testdata/channel_mix_answer.json")
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

type channelMixFake struct {
	mu       sync.Mutex
	requests []string
	status   int
	body     string
	feature  bool
}

func (f *channelMixFake) start(t *testing.T) {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		f.mu.Lock()
		f.requests = append(f.requests, r.URL.Path+"?"+r.URL.RawQuery)
		f.mu.Unlock()
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			if f.feature {
				_, _ = w.Write([]byte(`{"data":{"features":{"report_channel_mix":true}}}`))
			} else {
				_, _ = w.Write([]byte(`{"data":{"features":{}}}`))
			}
		case strings.HasSuffix(r.URL.Path, "/versions"):
			_, _ = w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
		case strings.HasSuffix(r.URL.Path, "/reports/channel-mix"):
			if f.status != 0 {
				w.WriteHeader(f.status)
			}
			_, _ = w.Write([]byte(f.body))
		default:
			t.Errorf("unexpected request %s", r.URL)
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
}

func (f *channelMixFake) asked() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []string
	for _, r := range f.requests {
		if strings.Contains(r, "/reports/channel-mix") {
			out = append(out, r)
		}
	}
	return out
}

// The flags reach the server under its names, written either way, and nothing unasked is sent.
func TestChannelMixSendsWhatWasAsked(t *testing.T) {
	for _, args := range [][]string{
		{"report", "channel-mix", "--weeks", "156", "--sales", "conversions", "--margin", "42.5", "--aff-campaign-id", "12", "--json"},
		{"report", "channel-mix", "--weeks=156", "--sales=conversions", "--margin=42.5", "--aff-campaign-id=12", "--json"},
	} {
		fake := &channelMixFake{body: channelMixAnswerJSON(t), feature: true}
		fake.start(t)
		if _, stderr, err := executeCommand(args...); err != nil {
			t.Fatalf("%v: %v\n%s", args, err, stderr)
		}
		got := fake.asked()
		if len(got) != 1 {
			t.Fatalf("asked %v, want one GET /reports/channel-mix", got)
		}
		for _, want := range []string{"weeks=156", "sales=conversions", "margin=42.5", "aff_campaign_id=12"} {
			if !strings.Contains(got[0], want) {
				t.Errorf("%s does not carry %s", got[0], want)
			}
		}
	}
	fake := &channelMixFake{body: channelMixAnswerJSON(t), feature: true}
	fake.start(t)
	stdout, stderr, err := executeCommand("report", "channel-mix", "--json")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	if got := fake.asked(); len(got) != 1 || !strings.HasSuffix(got[0], "/reports/channel-mix?") {
		t.Errorf("a bare call asked %v, want no parameters", got)
	}
	for _, want := range []string{`"next_return"`, `"suggested_weekly_spend"`, `"weekly"`, `"warnings"`} {
		if !strings.Contains(stdout, want) {
			t.Errorf("--json does not carry the server's %s: %.300s", want, stdout)
		}
	}
}

// A value the server would refuse is refused before asking, naming the flag and what it takes;
// the traffic source filter and the window are not flags of this command.
func TestChannelMixRefusesBadFlagsBeforeAsking(t *testing.T) {
	cases := []struct {
		args []string
		want string
	}{
		{[]string{"--weeks", "19"}, "20 to 156"},
		{[]string{"--weeks", "157"}, "20 to 156"},
		{[]string{"--weeks", "52.5"}, "--weeks"},
		{[]string{"--weeks", "052"}, "--weeks"},
		{[]string{"--margin", "0"}, "above 0"},
		{[]string{"--margin", "100.01"}, "at most 100"},
		{[]string{"--margin", "40%"}, "no % sign"},
		{[]string{"--margin", "4e1"}, "--margin"},
		{[]string{"--margin", "42.555"}, "up to 2 decimals"},
		{[]string{"--sales", "profit"}, "revenue, conversions"},
		{[]string{"--period", "last30"}, "period"},
		{[]string{"--ppc-network-id", "3"}, "ppc-network-id"},
	}
	for _, c := range cases {
		fake := &channelMixFake{body: channelMixAnswerJSON(t), feature: true}
		fake.start(t)
		_, _, err := executeCommand(append([]string{"report", "channel-mix", "--json"}, c.args...)...)
		if err == nil {
			t.Fatalf("%v was accepted", c.args)
		}
		if !strings.Contains(err.Error(), c.want) {
			t.Errorf("%v: %q does not say %q", c.args, err.Error(), c.want)
		}
		if code := exitCodeForError(err); code != ExitValidation {
			t.Errorf("%v: exit code %d, want %d (a validation error)", c.args, code, ExitValidation)
		}
		if got := fake.asked(); len(got) != 0 {
			t.Errorf("%v: asked %v before refusing", c.args, got)
		}
	}
	fake := &channelMixFake{body: channelMixAnswerJSON(t), feature: true}
	fake.start(t)
	_, _, err := executeCommand("report", "channel-mix", "--weeks", "10")
	if hint := hintFor(err); !strings.Contains(hint, "--weeks 104") {
		t.Errorf("--weeks 10 hints %q", hint)
	}
}

// A server before the endpoint answers 404 and does not say features.report_channel_mix: the hint is to upgrade.
func TestChannelMixOnAServerWithoutItSaysUpgrade(t *testing.T) {
	fake := &channelMixFake{status: http.StatusNotFound, body: `{"error":{"message":"Not found","code":404}}`}
	fake.start(t)
	_, _, err := executeCommand("report", "channel-mix")
	if err == nil {
		t.Fatal("a 404 was not an error")
	}
	if hint := hintFor(err); !strings.Contains(hint, "features.report_channel_mix") || !strings.Contains(hint, "upgrade") {
		t.Errorf("hint %q does not say to upgrade", hint)
	}
}

// For people: a row per traffic source, then the answer in words on stderr; --weekly lists the weeks.
func TestChannelMixTablesAndWords(t *testing.T) {
	fake := &channelMixFake{body: channelMixAnswerJSON(t), feature: true}
	fake.start(t)
	stdout, stderr, err := executeCommand("report", "channel-mix", "--margin", "50")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	for _, want := range []string{"Google Ads", "Meta", "Newsletter sponsors", "pays back", "below break-even", "no effect found", "USD"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("the table has no %q:\n%s", want, stdout)
		}
	}
	for _, want := range []string{
		"104 weeks, 2024-12-02 to 2026-11-29, in America/New_York: paid traffic drove about 65%",
		"Move about 346.61 USD a week from Meta to Google Ads",
		"Break-even at a 50% margin is 2.00 USD in sales per $1.",
		"The model misses the last 8 weeks, held out, by 3% on average",
		"Note: Sales are counted in the week of the click",
	} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr does not say %q:\n%s", want, stderr)
		}
	}

	fake = &channelMixFake{body: channelMixAnswerJSON(t), feature: true}
	fake.start(t)
	stdout, stderr, err = executeCommand("report", "channel-mix", "--weekly", "--csv")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	lines := strings.Split(strings.TrimSpace(stdout), "\n")
	if len(lines) != 105 {
		t.Fatalf("--weekly --csv printed %d lines, want a header and 104 weeks:\n%.400s", len(lines), stdout)
	}
	if lines[0] != "week,start,sales,fitted,base,paid_traffic" || !strings.HasPrefix(lines[1], "2024-W49,2024-12-02,") {
		t.Errorf("the weeks start %q, %q", lines[0], lines[1])
	}
}

// Revenue recorded in other currencies is said under the table and under --weekly, as render() says it under every report.
func TestChannelMixSaysWhenSalesMixCurrencies(t *testing.T) {
	body := strings.Replace(channelMixAnswerJSON(t), `"other_currencies":[]`,
		`"other_currencies":[{"currency":"EUR","conversions":3,"amount":120.5}]`, 1)
	if !strings.Contains(body, `"EUR"`) {
		t.Fatal("the recorded answer has no other_currencies to fill")
	}
	for _, args := range [][]string{{"report", "channel-mix"}, {"report", "channel-mix", "--weekly"}} {
		fake := &channelMixFake{body: body, feature: true}
		fake.start(t)
		_, stderr, err := executeCommand(args...)
		if err != nil {
			t.Fatalf("%v\n%s", err, stderr)
		}
		if !strings.Contains(stderr, "Note: not all revenue in this period is in USD. The account also recorded EUR 120.5 (3 conversions)") {
			t.Errorf("%v does not say the currencies are mixed:\n%s", args, stderr)
		}
	}
}

// A source whose spend follows sales, or moves with them, reads so in the table, and its warning is said.
func TestChannelMixSaysWhenSpendFollowsSales(t *testing.T) {
	body := strings.Replace(channelMixAnswerJSON(t), `"verdict":"pays_back"`, `"verdict":"moves_with_sales"`, 1)
	body = strings.Replace(body, `"verdict":"below_break_even"`, `"verdict":"follows_demand"`, 1)
	body = strings.Replace(body, `"warnings":[]`, `"warnings":[{"level":"caution","code":"tracks_sales","title":"Google Ads spend moves with sales week by week (r = 0.90)","detail":"No budget is moved to it on these figures."}]`, 1)
	if !strings.Contains(body, "follows_demand") || !strings.Contains(body, "tracks_sales") {
		t.Fatal("the recorded answer has no verdicts or warnings to replace")
	}
	fake := &channelMixFake{body: body, feature: true}
	fake.start(t)
	stdout, stderr, err := executeCommand("report", "channel-mix", "--margin", "50")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	for _, want := range []string{"moves with sales", "follows your sales"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("the table has no %q:\n%s", want, stdout)
		}
	}
	if !strings.Contains(stderr, "Caution: Google Ads spend moves with sales week by week (r = 0.90). No budget is moved to it") {
		t.Errorf("stderr does not give the warning:\n%s", stderr)
	}
}

// With too few weeks the table is empty and the server's reason says why.
func TestChannelMixNotModelledSaysWhy(t *testing.T) {
	fake := &channelMixFake{feature: true, body: `{"data":{"state":"too_few_weeks","reason":"The model needs at least 20 weeks with clicks, and 26 or more to say much; there are 9.",` +
		`"sales":{"measure":"revenue","total":1200.0,"from_media":null,"base":null,"media_share":null},"weeks":{"asked":104,"used":9,"from":"2026-09-28","to":"2026-11-29"},` +
		`"margin":null,"break_even":null,"channels":[],"plan":null,"fit":null,"warnings":[],"notes":["Started at the week of 2026-09-28, the first with any clicks; the 95 weeks before it had none."],` +
		`"weekly":[],"timezone":"UTC","currency":"USD"},"other_currencies":[]}`}
	fake.start(t)
	_, stderr, err := executeCommand("report", "channel-mix")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	for _, want := range []string{"needs at least 20 weeks", "Note: Started at the week of 2026-09-28"} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr does not say %q: %s", want, stderr)
		}
	}
}
