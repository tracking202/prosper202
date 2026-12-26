package cmd

import (
	"errors"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"sync"
	"testing"
)

// reportIntentOf runs the intent step alone over the real command tree.
func reportIntentOf(query string) *reportChoice {
	tree := buildCommandTree(rootCmd)
	return recognizeReport(tree, strings.Fields(query), nil, loadedSearchIndex())
}

// reportShapes are requests of the shape "<measure> by <grouping> <window>"
// and its kin, each with the command line search must offer first.
var reportShapes = map[string]string{
	// Account totals keep their window and per-ad or campaign requests still group.
	"ad spend yesterday":                                      "p202 report summary --period yesterday",
	"what did we spend today":                                 "p202 report summary --period today",
	"what was my profit yesterday":                            "p202 report summary --period yesterday",
	"what did we spend last seven days":                       "p202 report summary --period last7",
	"can you tell me how much we've spent so far this month?": "p202 report summary --period thismonth",
	"how much did it cost us last month":                      "p202 report summary --period lastmonth",
	"spend per ad yesterday":                                  "p202 report breakdown --breakdown text_ad --sort cost --period yesterday",
	"spend by campaign yesterday":                             "p202 report breakdown --breakdown campaign --sort cost --period yesterday",
	"what did we spend in February 2024":                      "p202 report summary --time-from 2024-02-01 --time-to 2024-02-29",

	"overview this month":                         "p202 dashboard --period thismonth",
	"show my dashboard for the last seven days":   "p202 dashboard --period last7",
	"report summary last 30 days":                 "p202 report summary --period last30",
	"show me a summary for last 7 days":           "p202 report summary --period last7",
	"summary yesterday":                           "p202 report summary --period yesterday",
	"profit by country this month":                "p202 report breakdown --breakdown country --sort profit --period thismonth",
	"clicks by country last seven days":           "p202 report breakdown --breakdown country --sort clicks --period last7",
	"daily clicks past fourteen days":             "p202 report timeseries --interval day --period last14",
	"profit by country May 2026":                  "p202 report breakdown --breakdown country --sort profit --time-from 2026-05-01 --time-to 2026-05-31",
	"ROAS by campaign last 7 days":                "p202 report breakdown --breakdown campaign --period last7",
	"clicks per day in october":                   "p202 report timeseries --interval day --time-from 2026-10-01 --time-to 2026-10-31",
	"clicks per hour in october 2024":             "p202 report timeseries --interval hour --time-from 2024-10-01 --time-to 2024-10-31",
	"which landing page converts best":            "p202 report breakdown --breakdown landing_page --sort conv_rate --sort-dir DESC",
	"top 10 campaigns by profit":                  "p202 report breakdown --breakdown campaign --sort profit --sort-dir DESC --limit 10",
	"profit by country and device":                "p202 report groups --by country,device --sort profit",
	"conversions grouped by browser":              "p202 report breakdown --breakdown browser --sort conversions",
	"show clicks broken down by device yesterday": "p202 report breakdown --breakdown device --sort clicks --period yesterday",
	"revenue for each landing page last month":    "p202 report breakdown --breakdown landing_page --sort revenue --period lastmonth",
	"profit by traffic source":                    "p202 report breakdown --breakdown source --sort profit",
	"lowest conversion rate by landing page":      "p202 report breakdown --breakdown landing_page --sort conv_rate --sort-dir ASC",
	"daily clicks by campaign last 30 days":       "p202 report timeseries --group-by campaign --interval day --period last30",
	"spend per day":                               "p202 spend list --interval day",
	"forecast revenue per week":                   "p202 forecast --interval week --metric revenue",
	// best and worst follow the measure: less of a cost is better
	"worst 5 campaigns by profit":                "p202 report breakdown --breakdown campaign --sort profit --sort-dir ASC --limit 5",
	"worst 10 landing pages by roi last 30 days": "p202 report breakdown --breakdown landing_page --sort roi --sort-dir ASC --limit 10 --period last30",
	"which landing page converts worst":          "p202 report breakdown --breakdown landing_page --sort conv_rate --sort-dir ASC",
	"worst campaigns by cpa":                     "p202 report breakdown --breakdown campaign --sort cpa --sort-dir DESC",
	"best campaigns by cpa":                      "p202 report breakdown --breakdown campaign --sort cpa --sort-dir ASC",
	"best 5 campaigns by cost":                   "p202 report breakdown --breakdown campaign --sort cost --sort-dir ASC --limit 5",
	"best countries by epc":                      "p202 report breakdown --breakdown country --sort epc --sort-dir DESC",
	"worst 3 traffic sources by cpc this month":  "p202 report breakdown --breakdown source --sort avg_cpc --sort-dir DESC --limit 3 --period thismonth",
	"bottom 5 campaigns by profit":               "p202 report breakdown --breakdown campaign --sort profit --sort-dir ASC --limit 5",
	"top 5 campaigns with the lowest cpa":        "p202 report breakdown --breakdown campaign --sort cpa --sort-dir ASC --limit 5",
	"top 5 worst campaigns by profit":            "p202 report breakdown --breakdown campaign --sort profit --sort-dir ASC --limit 5",
	"top 10 campaigns":                           "p202 report breakdown --breakdown campaign --limit 10",
	"daily clicks by day":                        "p202 report timeseries --interval day",
	// one figure over a window, with nothing to group it by
	"how much did I spend yesterday":              "p202 report summary --period yesterday",
	"how many clicks and conversions last 7 days": "p202 report summary --period last7",
	"total revenue in october":                    "p202 report summary --time-from 2026-10-01 --time-to 2026-10-31",
	"how much money did we make last month":       "p202 report summary --period lastmonth",
	"how much ad spend yesterday":                 "p202 report summary --period yesterday",
	"how much did I spend last seven days":        "p202 report summary --period last7",
	"total revenue May 2026":                      "p202 report summary --time-from 2026-05-01 --time-to 2026-05-31",
	// earning and groupings in people's words
	"which country earned the most":   "p202 report breakdown --breakdown country --sort profit --sort-dir DESC",
	"clicks by operating system":      "p202 report breakdown --breakdown platform --sort clicks",
	"clicks by OS":                    "p202 report breakdown --breakdown platform --sort clicks",
	"clicks by state":                 "p202 report breakdown --breakdown region --sort clicks",
	"clicks by carrier":               "p202 report breakdown --breakdown isp --sort clicks",
	"conversions by lander":           "p202 report breakdown --breakdown landing_page --sort conversions",
	"revenue by search term":          "p202 report breakdown --breakdown keyword --sort revenue",
	"profit per creative last 7 days": "p202 report breakdown --breakdown text_ad --sort profit --period last7",
	// an ad beside a measure is no second grouping, nor "made" a second measure
	"which country had the most ad clicks last month":  "p202 report breakdown --breakdown country --sort clicks --sort-dir DESC --period lastmonth",
	"which campaign had the most ad clicks yesterday":  "p202 report breakdown --breakdown campaign --sort clicks --sort-dir DESC --period yesterday",
	"most ad revenue by country last month":            "p202 report breakdown --breakdown country --sort revenue --sort-dir DESC --period lastmonth",
	"which ad had the most clicks yesterday":           "p202 report breakdown --breakdown text_ad --sort clicks --sort-dir DESC --period yesterday",
	"which campaign made the most sales":               "p202 report breakdown --breakdown campaign --sort conversions --sort-dir DESC",
	"how many sales did we make by country last month": "p202 report breakdown --breakdown country --sort conversions --period lastmonth",
	// two measures: nothing to sort by
	"cost per conversion by campaign": "p202 report breakdown --breakdown campaign",
}

func TestSearchReadsReportRequests(t *testing.T) {
	setTestHome(t, t.TempDir())
	setSearchClock(t, 2026, 12, 20)
	for query, want := range reportShapes {
		a := searchJSON(t, strings.Fields(query)...)
		if len(a.Results) == 0 || a.Results[0].Try != want {
			t.Errorf("%q: first %+v, want try %q", query, a.Results, want)
			continue
		}
		if !a.GoodMatch || len(a.UnknownTerms) > 0 || !strings.HasPrefix(want, a.Results[0].Command+" ") {
			t.Errorf("%q: good_match %v, unknown %v, first %q", query, a.GoodMatch, a.UnknownTerms, a.Results[0].Command)
		}
	}
}

// A month after today's is last year's.
func TestSearchReadsAMonthAsItsLatestPast(t *testing.T) {
	setSearchClock(t, 2026, 3, 5)
	ch := reportIntentOf("clicks per day in october")
	if ch == nil || ch.try != "p202 report timeseries --interval day --time-from 2025-10-01 --time-to 2025-10-31" {
		t.Errorf("clicks per day in october, in March: %+v", ch)
	}
	ch = reportIntentOf("clicks per day in february")
	if ch == nil || !strings.HasSuffix(ch.try, "--time-from 2026-02-01 --time-to 2026-02-28") {
		t.Errorf("clicks per day in february, in March: %+v", ch)
	}
}

// Without the structure, or with any word a report does not explain, the
// step stays out and search answers as before.
func TestSearchLeavesOtherRequestsToTheRankers(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, query := range []string{
		// bare nouns: a grouping's word with no cue before it
		"country profit", "profit country this month", "campaign clicks", "landing page conversions",
		// a grouping inside a request to change something
		"block clicks by ip", "delete clicks by ip", "redirect traffic by country",
		"send mobile visitors by country to another offer", "create a campaign per country",
		"pause the campaign with the most cost", "limit how much the agent can spend per day",
		// "which X" with nothing ranked, and two windows
		"which campaign is this click from", "compare revenue this month to last month by campaign",
		// a total with no window, one of something no measure is, and "make"
		// as a verb of doing
		"how many clicks", "how many tracking domains this month", "how much did google charge yesterday",
		"make a report by country", "make a campaign by country",
		// what may or will happen, not what has
		"how much can I spend today", "how much should we spend this month", "how much will I make this month",
		"how much could I spend this month", "how much would we spend today",
		"how much do I need to spend today", "how much do I want to spend today",
		// a grouping no flag takes, and parts of a day or week (other commands)
		"conversions by sub id", "which day of the week performs worst", "best hours of the day for conversions",
	} {
		if ch := reportIntentOf(query); ch != nil {
			t.Errorf("%q read as a report: %s", query, ch.try)
		}
		a := searchJSON(t, strings.Fields(query)...)
		if len(a.Results) > 0 && len(a.Results[0].Matched) > 0 && strings.HasPrefix(a.Results[0].Matched[0], "grouped by") {
			t.Errorf("%q: the first result says it was read as a report: %+v", query, a.Results[0])
		}
	}
}

// --quiet prints a report request's command: every word was read.
func TestSearchOnlyNamesAReportThatTakesTheWindow(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, query := range []string{"open campaign summary this month", "remove dashboard last 7 days"} {
		a := searchJSON(t, strings.Fields(query)...)
		if a.GoodMatch || quietRefusal(a) == "" || reportIntentOf(query) != nil {
			t.Errorf("%q became a report or a confident answer: %+v", query, a)
		}
	}
	a := searchJSON(t, strings.Fields("import a network conversion export last 7 days")...)
	if !a.GoodMatch || len(a.Results) == 0 || a.Results[0].Command != "p202 conversion import" || strings.Contains(a.Results[0].Try, "--period") {
		t.Errorf("import request changed: %+v", a)
	}

	// An install with no such period on its dashboard gets no invented flag.
	tree := buildCommandTree(rootCmd)
	for i := range tree.Commands {
		c := &tree.Commands[i]
		if c.Path == "p202 dashboard" {
			for j := range c.Flags {
				if c.Flags[j].Name == "period" {
					c.Flags[j].AllowedValues = []string{"today"}
				}
			}
		}
	}
	if ch := recognizeReport(tree, strings.Fields("overview this month"), nil, loadedSearchIndex()); ch != nil {
		t.Errorf("dashboard cannot take this month: %s", ch.try)
	}
}

func TestSearchQuietPrintsARecognisedReport(t *testing.T) {
	setTestHome(t, t.TempDir())
	stdout, _, err := executeCommand("search", "--quiet", "profit", "by", "country", "this", "month")
	if err != nil || strings.TrimSpace(stdout) != "p202 report breakdown" {
		t.Errorf("--quiet profit by country this month: %q, %v", stdout, err)
	}
}

// A window no --period value names is never offered as another span (last7
// for seven hours or thirty weeks) or dropped from a confident line: the
// answer is not a good match and says how to give the window (CLAUDE.md #4).
func TestSearchRefusesAWindowNoPeriodNames(t *testing.T) {
	setTestHome(t, t.TempDir())
	setSearchClock(t, 2026, 12, 20)
	for query, window := range map[string]string{
		"overview since yesterday":            "since yesterday",
		"summary until yesterday":             "until yesterday",
		"report summary not yesterday":        "not yesterday",
		"daily clicks last week":              "last week",
		"profit by country since yesterday":   "since yesterday",
		"profit by country until yesterday":   "until yesterday",
		"profit by country not today":         "not today",
		"clicks by device since last month":   "since last month",
		"profit by country last seven hours":  "last seven hours",
		"profit by country last three days":   "last three days",
		"profit by country last quarter":      "last quarter",
		"profit by country last 3 days":       "last 3 days",
		"clicks per hour last 2 hours":        "last 2 hours",
		"profit by country last 7 hours":      "last 7 hours",
		"daily clicks last 30 weeks":          "last 30 weeks",
		"clicks by device this week":          "this week",
		"top 5 campaigns by roi past 2 weeks": "past 2 weeks",
	} {
		if ch := reportIntentOf(query); ch != nil {
			t.Errorf("%q read as a report: %s", query, ch.try)
		}
		a := searchJSON(t, strings.Fields(query)...)
		if a.GoodMatch || !strings.Contains(a.Hint, "No --period value covers \""+window+"\"") {
			t.Errorf("%q: good_match %v, hint %q", query, a.GoodMatch, a.Hint)
		}
		for _, r := range a.Results {
			if strings.Contains(r.Try, "--period") {
				t.Errorf("%q: offered %q", query, r.Try)
			}
		}
		_, _, err := executeCommand(append([]string{"search", "--quiet"}, strings.Fields(query)...)...)
		if err == nil || !strings.Contains(err.Error(), "no --period value covers \""+window+"\"") {
			t.Errorf("--quiet %q: %v", query, err)
		}
	}
}

// What no one command line can carry (an order with no measure or two
// directions, a second bucket, a row count or order the bucketed command does
// not take) is left unread, never marked as used and dropped.
func TestSearchLeavesWhatNoLineCarriesUnread(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, query := range []string{
		"worst campaigns", "which country performs worst", "bottom 5 campaigns", "best and worst campaigns by profit",
		"worst campaigns by cost per conversion", "worst campaigns by roas",
		"clicks per hour per day", "weekly clicks by day", "hourly clicks per week",
		"top 5 campaigns per day", "top 5 campaigns by profit per day last 7 days", "highest revenue per day",
		"top 5 campaigns by country and device", "campaigns with at least 10 clicks by country",
		"top 5 profit by country and device", "conversions by country at least 10",
		"forecast revenue per week in october",
	} {
		if ch := reportIntentOf(query); ch != nil {
			t.Errorf("%q read as a report: %s", query, ch.try)
		}
	}
	for _, query := range []string{"worst campaigns", "which country performs worst"} {
		if a := searchJSON(t, strings.Fields(query)...); a.Results[0].Command != "p202 report losers" {
			t.Errorf("%q: first %+v, want the ranking's report losers", query, a.Results[0])
		}
	}
	for query, buckets := range map[string]string{"hourly clicks per week": "hourly, week", "clicks per hour per day": "hour, day"} {
		a := searchJSON(t, strings.Fields(query)...)
		if a.GoodMatch || !strings.Contains(a.Hint, "more than one time bucket ("+buckets+")") {
			t.Errorf("%s: good_match %v, hint %q", query, a.GoodMatch, a.Hint)
		}
	}
	_, _, err := executeCommand("search", "--quiet", "hourly", "clicks", "per", "week")
	if err == nil || !strings.Contains(err.Error(), "--interval takes one time bucket, not hourly and week") {
		t.Errorf("--quiet hourly clicks per week: %v", err)
	}
}

// "matched" says which way a ranked report is ordered, and why.
func TestSearchReportSaysItsOrder(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"worst 5 campaigns by profit": `"worst": lowest first (--sort-dir ASC)`,
		"top campaigns":               `"top": the command's own order`,
		"worst campaigns by cpa":      `"worst": highest first (--sort-dir DESC)`,
	} {
		a := searchJSON(t, strings.Fields(query)...)
		if len(a.Results) == 0 || !containsString(a.Results[0].Matched, want) {
			t.Errorf("%q: %+v, want matched %s", query, a.Results, want)
		}
	}
}

// Every measure a report can be sorted by says whether less is better, or
// "best" by it is not answered.
func TestEverySortMeasureHasADirection(t *testing.T) {
	seen := 0
	for _, rc := range reportCommandsOf(buildCommandTree(rootCmd)) {
		f := rc.flags["sort"]
		if f == nil {
			continue
		}
		for _, v := range f.AllowedValues {
			if _, ok := reportMeasureLessIsBetter[v]; !ok && v != "name" {
				t.Errorf("%s --sort %s is not in reportMeasureLessIsBetter", rc.info.Path, v)
			}
			seen++
		}
	}
	if seen == 0 {
		t.Error("no report command with a --sort list was read")
	}
}

// A window in a request no report answers is not a reason to refuse it.
func TestSearchWindowOutsideAReportIsNotRefused(t *testing.T) {
	setTestHome(t, t.TempDir())
	a := searchJSON(t, strings.Fields("import a network conversion export last week")...)
	if !a.GoodMatch || len(a.Results) == 0 || takesAWindow(buildCommandTree(rootCmd), a.Results[0].Command) {
		t.Errorf("good_match %v, first %+v, hint %q", a.GoodMatch, a.Results, a.Hint)
	}
	if why := quietRefusal(a); strings.Contains(why, "--period") {
		t.Errorf("--quiet refuses: %s", why)
	}
}

// A window a --period value names is set on each line whose command takes
// it, and its words are never another flag's value (this month is not
// --interval month); a bucket the query asks for still is.
func TestSearchLinesCarryTheWindowNotABucketFromIt(t *testing.T) {
	setTestHome(t, t.TempDir())
	setSearchClock(t, 2026, 12, 20)
	for query, want := range map[string]string{
		"clicks over time this month": "p202 report timeseries --period thismonth",
		"daily clicks last 7 days":    "p202 report timeseries --interval day --period last7",
		"clicks by month last month":  "p202 report timeseries --interval month --period lastmonth",
	} {
		a := searchJSON(t, strings.Fields(query)...)
		if !a.GoodMatch || len(a.Results) == 0 || a.Results[0].Try != want {
			t.Errorf("%q: good_match %v, first %+v, want %q", query, a.GoodMatch, a.Results, want)
		}
	}
	for window, want := range map[string]string{
		"last 7 days": "last7", "past 30 day": "last30", "this month": "thismonth", "previous year": "lastyear",
		"last 7 hours": "", "last 30 weeks": "", "last week": "", "this quarter": "", "last day": "", "this 7 days": "",
	} {
		toks, written := searchTokensAsWritten(window)
		ws := timeWindowsOf(toks, written, map[string]bool{"last7": true, "last30": true, "thismonth": true, "lastyear": true})
		if len(ws) != 1 || ws[0].period != want || ws[0].text != window {
			t.Errorf("%q: %+v, want period %q", window, ws, want)
		}
	}
}

// Each command line the step offers parses, passes flag validation and sends
// its values to the server: the flags and values are the commands' own.
func TestSearchReportLinesRunAgainstAServer(t *testing.T) {
	setSearchClock(t, 2026, 12, 20)
	var mu sync.Mutex
	var seen []url.Values
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		seen = append(seen, r.URL.Query())
		mu.Unlock()
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"data":[]}`))
	}))
	defer srv.Close()
	tree := buildCommandTree(rootCmd)
	flagsOf := map[string]map[string]flagInfo{}
	for _, c := range tree.Commands {
		flagsOf[c.Path] = map[string]flagInfo{}
		for _, f := range c.Flags {
			flagsOf[c.Path][f.Name] = f
		}
	}
	for query, line := range reportShapes {
		dir := t.TempDir()
		setTestHome(t, dir)
		writeTestConfig(t, dir, srv.URL, "test-key")
		mu.Lock()
		seen = nil
		mu.Unlock()
		words := strings.Fields(line)[1:]
		path := ""
		for i, w := range words {
			if strings.HasPrefix(w, "--") {
				path = "p202 " + strings.Join(words[:i], " ")
				break
			}
		}
		_, _, err := executeCommand(words...)
		var cliErr *CLIError
		if errors.As(err, &cliErr) && cliErr.Category == "validation" {
			t.Errorf("%q: %s refused: %v", query, line, err)
			continue
		}
		mu.Lock()
		got := append([]url.Values{}, seen...)
		mu.Unlock()
		for i := len(strings.Fields(path)) - 1; i+1 < len(words); i++ {
			if !strings.HasPrefix(words[i], "--") {
				continue
			}
			name, value := strings.TrimPrefix(words[i], "--"), words[i+1]
			f, ok := flagsOf[path][name]
			if !ok {
				t.Errorf("%q: %s has no --%s", query, path, name)
				continue
			}
			if len(f.AllowedValues) == 0 {
				continue
			}
			if len(got) == 0 {
				t.Errorf("%q: %s sent no request", query, line)
			}
			for _, item := range strings.Split(value, ",") {
				if !containsString(f.AllowedValues, item) && f.ValueAliases[item] == "" {
					t.Errorf("%q: --%s does not take %q", query, name, item)
				}
			}
			// The grouping, bucket and window are the server's to apply; a
			// measure may be sorted or computed by the CLI itself.
			if !reportGroupingFlags[name] && name != "interval" && name != "period" {
				continue
			}
			sent := false
			for _, q := range got {
				for _, v := range q {
					for _, s := range v {
						sent = sent || strings.Contains(s, strings.Split(value, ",")[0]) || strings.Contains(s, resolveAny(f, value))
					}
				}
			}
			if !sent {
				t.Errorf("%q: no request carried --%s %s (requests %v)", query, name, value, got)
			}
		}
	}
}

// resolveAny is the value an alias stands for, or the value itself.
func resolveAny(f flagInfo, value string) string {
	first := strings.Split(value, ",")[0]
	if v, ok := f.ValueAliases[first]; ok {
		return v
	}
	return first
}
