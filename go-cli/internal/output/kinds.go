package output

import (
	"encoding/json"
	"regexp"
	"strconv"
	"strings"
)

// Kind is what a numeric field counts, which decides how a table writes it.
// JSON, NDJSON and CSV never read it: they carry the value itself.
type Kind int

const (
	// KindOther is a field whose name says nothing about its unit: the value
	// itself, to four decimals at most.
	KindOther Kind = iota
	// KindMoney is an amount: two decimals always, and up to four when it is
	// finer (a CPC of 0.00422 is 0.0042).
	KindMoney
	// KindPercent is a rate stated per hundred: 12.5%.
	KindPercent
	// KindRatio is a rate stated as a fraction or a multiple: 0.125.
	KindRatio
	// KindCount is a number of things: 3, and 2.5 when credit was split or the
	// count is forecast.
	KindCount
	// KindMeasure is a quantity: 1.5.
	KindMeasure
)

// kindByName is the fields whose name alone, read by the rules below, would
// say something else than what the API documents.
var kindByName = map[string]Kind{
	"margin":                          KindMoney, // breakeven's: break-even CPC less the CPC paid
	"money":                           KindMoney,
	"per_sale":                        KindMoney,
	"refunded":                        KindMoney,
	"saves":                           KindMoney,
	"wasted":                          KindMoney,
	"arpa_kept":                       KindMoney,
	"arpa_start":                      KindMoney,
	"cost_needed":                     KindMoney,
	"cost_planned":                    KindMoney,
	"event_value":                     KindMoney,
	"ledger_value":                    KindMoney,
	"loss_per_month":                  KindMoney,
	"ltv_formula":                     KindMoney,
	"order_value":                     KindMoney,
	"predicted_subscriber_pool_value": KindMoney,
	"revenue_first_month":             KindMoney,
	"revenue_override":                KindMoney,
	"revenue_retained_per_month":      KindMoney,
	"sale_value":                      KindMoney,
	"spend_month":                     KindMoney,
	"spend_tired_7d":                  KindMoney,
	"value_per_conversion":            KindMoney,
	"m0":                              KindMoney,
	"m1":                              KindMoney,
	"m2":                              KindMoney,
	"m3":                              KindMoney,
	"m4":                              KindMoney,
	"m5_plus":                         KindMoney,

	"conv_rate":       KindPercent,
	"click_conv_rate": KindPercent,
	"refund_rate":     KindPercent,
	"step_rate":       KindPercent,

	"quantity": KindMeasure,
	"units":    KindMeasure,

	"over_claim":           KindRatio,
	"revenue_over_claim":   KindRatio,
	"trust_client_revenue": KindOther, // a switch
}

// kindQualifiers are the words after a figure's name that say which one it is
// and not what it counts: cpa_expected and cost_per_sale_7d are money.
var kindQualifiers = map[string]bool{
	"high": true, "low": true, "mid": true, "highest": true, "lowest": true,
	"lower": true, "upper": true, "expected": true, "seen": true, "claimed": true,
	"tracked": true, "now": true, "today": true, "before": true, "after": true,
	"change": true, "7d": true, "12m": true,
}

// kindByWord is what a figure's last word says it counts.
var kindByWord = map[string]Kind{
	"cost": KindMoney, "spend": KindMoney, "overspend": KindMoney, "revenue": KindMoney,
	"income": KindMoney, "payout": KindMoney, "profit": KindMoney, "amount": KindMoney,
	"budget": KindMoney, "price": KindMoney, "cash": KindMoney, "cpc": KindMoney,
	"cpa": KindMoney, "epc": KindMoney, "aov": KindMoney, "arpa": KindMoney,
	"mrr": KindMoney, "arr": KindMoney, "ltv": KindMoney, "cac": KindMoney,
	"net": KindMoney,

	"pct": KindPercent, "percent": KindPercent, "roi": KindPercent,

	"rate": KindRatio, "share": KindRatio, "churn": KindRatio, "retention": KindRatio,
	"roas": KindRatio,

	"clicks": KindCount, "throughs": KindCount, "leads": KindCount, "conversions": KindCount,
	"sales": KindCount, "refunds": KindCount, "visitors": KindCount, "customers": KindCount,
	"orders": KindCount, "subscriptions": KindCount, "installs": KindCount, "events": KindCount,
	"count": KindCount,
}

// kindJoins are the words that end a figure's own name: cost_per_sale is a
// cost, share_of_spend a share and conversions_at_budget conversions.
var kindJoins = map[string]bool{
	"per": true, "of": true, "at": true, "over": true, "before": true, "after": true,
	"without": true, "in": true, "to": true, "not": true, "for": true, "by": true,
}

// KindOf is the kind of the API field called name.
func KindOf(name string) Kind {
	if k, ok := kindByName[name]; ok {
		return k
	}
	words := strings.Split(name, "_")
	for len(words) > 1 && kindQualifiers[words[len(words)-1]] {
		words = words[:len(words)-1]
	}
	// A name's first and last words join nothing: at_budget is a budget, and
	// revenue_to is the end of a window.
	for i := 1; i < len(words)-1; i++ {
		if kindJoins[words[i]] {
			words = words[:i]
			break
		}
	}
	if k, ok := kindByName[strings.Join(words, "_")]; ok {
		return k
	}
	if n := len(words); n > 1 && words[n-2] == "ltv" && words[n-1] == "cac" {
		return KindRatio // one over the other
	}
	return kindByWord[words[len(words)-1]]
}

// plainDecimal is a number written out, as the API sends one in a string.
var plainDecimal = regexp.MustCompile(`^-?[0-9]+(\.[0-9]+)?$`)

// formatKind is a cell of a table or an object view: the field's value in the
// form its kind has. Text, booleans and nested values are kind-less.
func formatKind(v interface{}, kind Kind) string {
	var text string
	exact := false
	switch val := v.(type) {
	case float64:
		text = strconv.FormatFloat(val, 'f', -1, 64)
	case json.Number:
		// RenderExactObject's: shown whole, never rounded.
		text, exact = val.String(), true
	case string:
		text = val
	default:
		return formatValue(v)
	}
	if kind == KindOther || !plainDecimal.MatchString(text) {
		return formatValue(v)
	}
	if !exact {
		text = trimLongDecimal(text)
	}
	if strings.IndexByte(text, '.') >= 0 {
		text = strings.TrimRight(strings.TrimRight(text, "0"), ".")
	}
	if text == "-0" {
		text = "0"
	}
	switch kind {
	case KindMoney:
		dot := strings.IndexByte(text, '.')
		if dot < 0 {
			return text + ".00"
		}
		if len(text)-dot-1 < 2 {
			return text + "0"
		}
		return text
	case KindPercent:
		return text + "%"
	default:
		return text
	}
}
