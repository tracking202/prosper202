package cmd

import (
	"slices"
	"strconv"
	"strings"
)

// "How much did I spend yesterday" asks for one figure for the whole account,
// which is report summary's. The words alone don't tell it from "what did
// each ad cost yesterday" (a breakdown) or a ChatGPT Ads bill, so it is read
// whole, as an order is (search_order.go): each word has to be one that such a
// request is made of. "Per ad", "by campaign", "on ChatGPT", "can I" and "vs"
// have no place in one, and leave the request to the table.

type totalWord int

const (
	totalFiller  totalWord = iota
	totalSubject           // who spent it: "i spent money yesterday" only tells
	totalHowMuch
	totalHowMany
	totalWhat
	totalWhole  // "in total"
	totalAds    // what the money went on
	totalSpend  // spend, as a thing or an act
	totalCost   // "the cost" is also a price
	totalEarn   // "how many sales did we make" asks for a count
	totalAct    // paid: a total only of "how much" or "what"
	totalLoss   // the same, and "the sales we lost" is not the sales
	totalResult // profit, revenue
	totalCount  // clicks: a total only of "how many", or in total
	totalAnd
)

var totalPhrases = func() map[totalWord][][]string {
	out := map[totalWord][][]string{}
	for word, spec := range map[totalWord]string{
		totalFiller: "please|hey|hi|hello|ok|okay|so|just|quick question|can you|could you|tell me|show me|show|give me|get me|get|find out|check|remind me|" +
			"let me know|let me see|i want to know|i need to know|i d like to know|we want to know|we need to know|i want to see|i need|i want|we need|" +
			"my boss wants to know|my client wants to know|the client wants to know|the client asks|my client asks|my boss asks|finance wants|finance asks|accounting wants|" +
			"me|us|my|our|the|a|did|have|ve|has|had|been|was|were|is|are|s|so far|to date|come in|came in|already|exactly|roughly|thanks|thank you",
		totalSubject: "i|we",
		totalHowMuch: "how much money|how much cash|how much ad money|how much|amount|sum of|amount of money",
		totalHowMany: "how many",
		totalWhat:    "what|whats",
		totalWhole: "in total|total|totals|overall|altogether|all together|all in|all in all|combined|in all|for the whole account|across the whole account|for the entire account|" +
			"account wide|across everything|on everything|for everything|across all campaigns|across all my campaigns|across all our campaigns|" +
			"across all accounts|all accounts together|for all accounts|for all campaigns|for all my campaigns|for all our campaigns|all campaigns|all my campaigns|all our campaigns|of all campaigns|of all my campaigns|of all our campaigns|as one number|in one number|one number|as a single number|" +
			"a single number|as a single figure|a single figure|one figure|as one figure",
		totalAds: "ads|advertising|on ads|on my ads|on our ads|on the ads|on all ads|on all my ads|on all our ads|on advertising|on traffic|on paid traffic|on media|on marketing|on ad campaigns|" +
			"for ads|for my ads|for our ads|for advertising|for traffic|for paid traffic|on all campaigns|on all my campaigns|on all our campaigns",
		totalSpend:  "spend|spent|spending|ad spend|ads spend|ad spending|adspend|advertising spend|marketing spend|media spend|traffic spend|money spent",
		totalCost:   "cost|costs|it cost me|it cost us|ad cost|ad costs|ads cost|advertising cost|advertising costs|traffic cost|traffic costs|media cost|media costs|marketing cost|marketing costs",
		totalEarn:   "make|made|earn|earned",
		totalAct:    "bring in|brought in|pay|paid|burn|burned|burnt|burn through|go through|gone through|go out|went out|gone out",
		totalLoss:   "lose|lost",
		totalResult: "profit|profits|net profit|profit or loss|revenue|income|earnings|roi|roas|conversion rate|cpc|cpa|epc",
		totalCount:  "clicks|conversions|sales|leads",
		totalAnd:    "and",
	} {
		for _, phrase := range strings.Split(spec, "|") {
			out[word] = append(out[word], strings.Fields(phrase))
		}
	}
	return out
}()

// accountTotal recognizes an account-wide question and returns the complete
// window it names. The shared report parser checks whether that whole span
// can be carried by the command. A weekday, for example, is a request for
// a total but cannot be replaced by the default period.
func accountTotal(query string) (window string, ok bool) {
	text := strings.TrimRight(strings.TrimSpace(strings.ReplaceAll(datesInWords(query), ": ", ", ")), "?! ")
	if !onlyPlainSigns(text) {
		return "", false
	}
	words := rawWords(text)
	if did := slices.Index(words, "did"); did >= 0 && slices.Contains(words[did:], "ad") {
		return "", false // "what did the ad cost" is one ad's
	}
	seen := map[totalWord]bool{}
	last := totalFiller
	for i := 0; i < len(words); {
		if end := afterWindow(words, i); end > i {
			if last == totalAnd || window != "" {
				return "", false // "today and yesterday" are two figures
			}
			window, i, last = strings.Join(words[i:end], " "), end, totalFiller
			continue
		}
		word, n := totalFiller, 0
		for w, phrases := range totalPhrases {
			for _, p := range phrases {
				if len(p) > n && startsWith(words[i:], p) {
					word, n = w, len(p)
				}
			}
		}
		if n == 0 {
			return "", false
		}
		seen[word] = true
		i, last = i+n, word
	}
	if last == totalAnd {
		return "", false
	}
	asks := seen[totalHowMuch] || seen[totalWhat]
	switch {
	case seen[totalSubject] && !asks && !seen[totalHowMany] && !seen[totalWhole]:
		return "", false
	case seen[totalEarn] && !asks && !seen[totalHowMany]:
		return "", false
	case (seen[totalAct] || seen[totalLoss]) && !asks:
		return "", false
	case seen[totalLoss] && (seen[totalSpend] || seen[totalCost] || seen[totalResult] || seen[totalCount] || seen[totalAct] || seen[totalEarn]):
		return "", false
	case seen[totalHowMany] && !seen[totalCount], seen[totalCount] && !seen[totalHowMany] && !seen[totalWhole]:
		return "", false
	}
	when := window != ""
	switch {
	case seen[totalSpend], seen[totalResult]:
		return window, when || seen[totalWhole] || seen[totalHowMuch]
	case seen[totalCost], seen[totalAct], seen[totalLoss], seen[totalEarn]:
		return window, when || seen[totalWhole]
	case seen[totalCount]:
		return window, when
	}
	return "", false
}

var (
	windowStarts = wordsOf("for in on over during since from between within until through before after not except excluding")
	windowUnits  = wordsOf("hour hours day days week weeks weekend weekends month months quarter quarters year years")
	windowCounts = wordsOf("few couple")
	weekdays     = wordsOf("monday tuesday wednesday thursday friday saturday sunday")
	quarters     = wordsOf("q1 q2 q3 q4")
)

func wordsOf(words string) map[string]bool {
	out := map[string]bool{}
	for _, w := range strings.Fields(words) {
		out[w] = true
	}
	return out
}

// afterWindow is where the time a request is about ends ("yesterday", "in the
// last 7 days", "from dec 1 to dec 7"), i when none stands there. No time to
// come is one.
func afterWindow(words []string, i int) int {
	at, started, ranges := i, false, false
	if windowStarts[words[at]] {
		started, ranges = true, words[at] == "from" || words[at] == "between"
		at++
	}
	end := afterMoment(words, at, started)
	if end == at {
		return i
	}
	if ranges && end < len(words) && slices.Contains([]string{"to", "until", "till", "through", "and"}, words[end]) {
		if to := afterMoment(words, end+1, true); to > end+1 {
			return to
		}
		return i
	}
	return end
}

// afterMoment is where a day or a span ends. A bare year or "may" is one only
// after a word like "in": "we spent 2000", "how much may I spend".
func afterMoment(words []string, i int, started bool) int {
	word := func(j int) string {
		if j < len(words) {
			return words[j]
		}
		return ""
	}
	year := func(j int) int { // the year after a month or a quarter
		if n, err := strconv.Atoi(word(j)); err == nil && n >= 1990 && n <= searchClock().Year() {
			return j + 1
		}
		return j
	}
	day := func(j int) int {
		n, err := strconv.Atoi(strings.TrimRight(word(j), "sthndr"))
		if err == nil && n >= 1 && n <= 31 {
			return j + 1
		}
		return j
	}
	at := i
	if word(at) == "the" {
		at++
	}
	if (word(at) == "start" || word(at) == "beginning") && word(at+1) == "of" {
		at += 2
		if word(at) == "the" {
			at++
		}
	}
	switch w := word(at); {
	case slices.Contains(reportPeriods, w):
		return at + 1
	case w == "all" && word(at+1) == "time", w == "right" && word(at+1) == "now", w == "this" && word(at+1) == "morning":
		return at + 2
	case w == "last" || w == "past" || w == "previous" || w == "this" || w == "current":
		at++
		if _, err := strconv.Atoi(word(at)); err == nil || windowCounts[word(at)] || reportWindowCounts[word(at)] != "" {
			at++
			if word(at) == "of" {
				at++
			}
			if windowUnits[word(at)] {
				return at + 1
			}
			return i
		}
		if windowUnits[word(at)] || weekdays[word(at)] || quarters[word(at)] || isMonth(word(at)) {
			return at + 1
		}
		return i
	case at > i && windowUnits[w]: // "for the month"
		return at + 1
	case (w == "month" || w == "year" || w == "week" || w == "quarter") && word(at+1) == "to" && word(at+2) == "date":
		return at + 3
	case weekdays[w]:
		return at + 1
	case quarters[w]:
		return year(at + 1)
	case isMonth(w) && (w != "may" || started || year(day(at+1)) > at+1):
		return year(day(at + 1))
	case day(at) > at && isMonth(word(at+1)):
		return year(at + 2)
	case started && year(at) > at:
		return at + 1
	}
	return i
}

// isMonth is a month's name or its first three letters.
func isMonth(w string) bool {
	return slices.ContainsFunc(months, func(m string) bool { return w == m || len(w) == 3 && strings.HasPrefix(m, w) }) || w == "sept"
}
