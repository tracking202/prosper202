package cmd

import (
	"strings"
	"testing"
	"time"
)

func TestAsksForATotal(t *testing.T) {
	now := searchClock
	searchClock = func() time.Time { return time.Date(2026, 12, 26, 12, 0, 0, 0, time.UTC) }
	t.Cleanup(func() { searchClock = now })
	for _, q := range []string{
		// who asks, and how
		"how much did I spend yesterday", "how much did we spend yesterday?", "what did we spend yesterday", "what've we spent this week",
		"total spend yesterday", "yesterday's total spend", "ad spend yesterday", "spend yesterday", "our ad spend for last month in total",
		"can you tell me how much we've spent so far this month?", "please show me total ad spend for last week", "one number: ad spend, last quarter",
		"my client wants to know what we spent on ads this week", "how much is our ad spend", "total spend",
		// what is counted
		"how much did it cost us yesterday", "what did all our campaigns cost last month", "how much did we pay for traffic last week",
		"what was my profit yesterday", "how much did we make yesterday", "how much money did we lose yesterday", "revenue last month",
		"how much revenue came in today", "how many clicks last 7 days", "total clicks and spend today", "how many sales did we get last week",
		// when
		"how much did we spend in november", "how much did we spend on friday", "how much have we spent since monday", "spend in the past three weeks",
		"how much did we spend from 2026-12-01 to 2026-12-07", "how much did we spend between dec 1 and dec 7", "how much did we spend in q3 2026",
		"total spend this year to date", "how much did we spend in may", "total ad spend for 2025", "spend since the start of the month",
	} {
		if _, ok := accountTotal(q); !ok {
			t.Errorf("%q asks for a total", q)
		}
	}
	for _, q := range []string{
		"", "?", "yesterday", "how much", "ad spend", "spend", "cost", "clicks yesterday", "my ads today",
		// split, or part of the account
		"how much did I spend per ad yesterday", "total spend by country yesterday", "how much did each campaign spend yesterday",
		"how much did we spend on google last week", "how much did campaign 4 cost yesterday", "total cost of campaign 4",
		"what did the ad cost yesterday", "daily spend last week", "how much did we spend / day last week", "total spend yesterday without bots",
		// another figure
		"how much can I spend today", "how much may I spend", "how much will we spend this month", "total spend next week", "how much are we spending a day",
		"how much did customers spend last month", "how much did I spend yesterday vs today", "how much did I spend today and yesterday",
		"how many sales did we lose yesterday", "how many leads did we pay yesterday",
		"how many sales did we lose last week", "how much revenue did we lose yesterday", "how much ad spend was lost yesterday", "how many spend yesterday",
		"how much does it cost", "how much is the cost", "what did I spend it on", "what is our spend", "total spend yesterday and", "total spend and yesterday", "total spend yesterday last week", "total spend < yesterday",
		// not a question about it
		"i spent money yesterday", "we spent 2000", "we spent 2000 yesterday", "did we spend today", "earned yesterday", "paid for ads yesterday", "stop spending today",
		"don't show total spend today", "upload yesterday's ad spend", "set yesterday's cost to 40", "delete all clicks yesterday", "total spend yesterday (not today)",
	} {
		if _, ok := accountTotal(q); ok {
			t.Errorf("%q does not ask for a total, or not only for one", q)
		}
	}
}

// Two readings of one phrase would be chosen between by map order.
func TestEachTotalPhraseHasOneReading(t *testing.T) {
	seen := map[string]totalWord{}
	for word, phrases := range totalPhrases {
		for _, p := range phrases {
			phrase := strings.Join(p, " ")
			if other, ok := seen[phrase]; ok {
				t.Errorf("%q is read as %d and as %d", phrase, other, word)
			}
			seen[phrase] = word
		}
	}
}

func TestAfterWindow(t *testing.T) {
	now := searchClock
	searchClock = func() time.Time { return time.Date(2026, 12, 26, 12, 0, 0, 0, time.UTC) }
	t.Cleanup(func() { searchClock = now })
	for query, want := range map[string]int{
		"yesterday": 1, "for yesterday": 2, "last 7 days": 3, "in the last few weeks": 5, "last couple of months": 4, "this month": 2, "this morning": 2,
		"last monday": 2, "for the month": 3, "month to date": 3, "all time": 2, "right now": 2, "since the beginning of the year": 6, "q4": 1, "in q4 2025": 3,
		"november": 1, "nov 3rd 2026": 3, "3 november": 2, "from monday to friday": 4, "from dec 1 until yesterday": 5, "in 2025": 2,
		"in may": 2, "last may": 2, "may 3 2026": 3,
		"may": 0, "2025": 0, "in 2027": 0, "in": 0, "last": 0, "last 7": 0, "last ads": 0, "next week": 0, "the": 0, "month": 0, "from monday to": 0,
		"from monday to nowhere": 0, "tomorrow": 0, "40": 0, "november 40": 1,
	} {
		if got := afterWindow(strings.Fields(query), 0); got != want {
			t.Errorf("%q: a time ends at %d, want %d", query, got, want)
		}
	}
}

// A whole-account question names the summary. A grouping, a platform
// bill or a budget question keeps its own command.
func TestSearchAnswersATotalWithTheAccountsTotals(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, try := range map[string]string{
		"total spend last7":                     "p202 report summary --period last7",
		"total revenue thismonth":               "p202 report summary --period thismonth",
		"how many sales did we make yesterday":  "p202 report summary --period yesterday",
		"how many leads did we earn last month": "p202 report summary --period lastmonth",
		"how much did I spend yesterday":        "p202 report summary --period yesterday",
		"how much did we spend yesterday":       "p202 report summary --period yesterday",
		"what did we spend today":               "p202 report summary --period today",
		"what was my profit yesterday":          "p202 report summary --period yesterday",
		"ad spend yesterday":                    "p202 report summary --period yesterday",
		"total revenue last fourteen days":      "p202 report summary --period last14",
		"what did we spend last seven days":     "p202 report summary --period last7",
		"total ad spend last month":             "p202 report summary --period lastmonth",
		"what did we spend in February 2024":    "p202 report summary --time-from 2024-02-01 --time-to 2024-02-29",
		"how much did we spend last 7 days":     "p202 report summary --period last7",
	} {
		a := searchJSON(t, strings.Fields(query)...)
		if len(a.Results) == 0 || a.Results[0].Command != reportTotalsCommand || !a.GoodMatch || a.Results[0].Try != try {
			t.Errorf("%q: sure %v, %+v", query, a.GoodMatch, a.Results)
		}
		if out, _, err := executeCommand("search", "--quiet", query); err != nil || strings.TrimSpace(out) != reportTotalsCommand {
			t.Errorf("--quiet %q printed %q (%v)", query, out, err)
		}
	}
	for query, want := range map[string]string{
		"spend per ad yesterday":                   "p202 report breakdown",
		"what did openai charge us yesterday":      "p202 ad-campaign spend",
		"how much will we spend this month":        "p202 report pacing",
		"how much can the agent still spend today": "p202 agent-guard show",
		"who spent the most last month":            "p202 ltv customers",
		"ad spend":                                 "p202 spend list",
	} {
		if a := searchJSON(t, strings.Fields(query)...); len(a.Results) == 0 || a.Results[0].Command != want {
			t.Errorf("%q: %+v, want %s first", query, a.Results, want)
		}
	}
}

// The account report is still the right place to look when no period
// covers the request. Do not hand an agent a line that silently runs for
// another span, including when just one word of a range names a period.
func TestSearchDoesNotDropATotalsWindow(t *testing.T) {
	setTestHome(t, t.TempDir())
	setSearchClock(t, 2026, 12, 26)
	for _, query := range []string{
		"how much did we spend last week", "total revenue last 7 hours",
		"how much did we spend last three days", "total spend since the start of the month",
		"how much did we spend since yesterday", "how much did we spend until yesterday",
		"how much did we spend not yesterday", "how much did we spend since monday",
		"how much did we spend on Friday", "spend in the past three weeks",
		"how much did we spend from 2026-12-01 to 2026-12-07",
		"what did we spend between December 1 and yesterday",
		"total ad spend for 2025", "total profit in q3 2026",
	} {
		a := searchJSON(t, strings.Fields(query)...)
		if a.GoodMatch || len(a.Results) == 0 || a.Results[0].Command != reportTotalsCommand || a.Results[0].Try != "" || !strings.Contains(a.Hint, "--time-from") {
			t.Errorf("%q: sure %v, hint %q, results %+v", query, a.GoodMatch, a.Hint, a.Results)
		}
		if out, _, err := executeCommand("search", "--quiet", query); err == nil || out != "" || !strings.Contains(err.Error(), "no --period value covers") {
			t.Errorf("--quiet %q printed %q (%v)", query, out, err)
		}
	}
}
