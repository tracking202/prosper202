package cmd

import (
	"encoding/json"
	"fmt"
	"math/big"
	"net/url"
	"regexp"
	"strings"
)

// What `p202 migrate` reads out of another tracker's files, before any of it is given a place here.

type foreignSetup struct {
	tool      string
	networks  []foreignNetwork
	sources   []foreignSource
	offers    []foreignOffer
	landers   []foreignLander
	campaigns []foreignCampaign
	tokens    foreignTokens
	notes     []migrateNote
}

// migrateNote is something the operator has to know or do. Record is the name it has in the other tracker.
type migrateNote struct {
	Kind   string `json:"kind"`
	Record string `json:"record"`
	Note   string `json:"note"`
}

type foreignNetwork struct {
	id, name string
	// The network's own macros, for the command that prints its new postback URL.
	subidMacro, amountMacro string
	// clickParam is the query parameter the tracker adds its click id in, on links that carry none.
	clickParam string
	gone       bool // deleted there: made only when a live offer is still its
}

type foreignVariable struct{ name, parameter, placeholder string }

type foreignSource struct {
	id, name    string
	clickID     foreignVariable
	cost        foreignVariable
	variables   map[int]foreignVariable // by the tracker's own number, from 1
	postbackURL string
	gone        bool // deleted there: made only when a live campaign still uses it
}

type foreignOffer struct {
	id, name, url, networkID string
	payout                   json.Number
	currency                 string
	paused                   bool
}

type foreignLander struct {
	id, name, url string
	exits         int
}

// foreignShare is one destination of a split.
type foreignShare struct {
	id, url string
	weight  *big.Rat
}

type foreignPath struct {
	weight  *big.Rat
	landers []foreignShare
	offers  []foreignShare
}

type foreignCriterion struct {
	kind   string // country or device
	not    bool
	values []string
}

type foreignRule struct {
	name     string
	criteria []foreignCriterion
	paths    []foreignPath
}

type foreignCampaign struct {
	id, name, sourceID string
	costKind           string // cpc, cpa, link (the source sends it) or "" (none)
	cost               json.Number
	rules              []foreignRule // the first one that matches takes the visitor
	paths              []foreignPath // where the others go
	// needsFallback: only filtered paths, so the rest go to a page the files do not name.
	needsFallback bool
	refused       string // why it cannot be carried over at all
}

// dropUnused takes out the deleted networks and sources nothing live names.
func (s *foreignSetup) dropUnused() {
	used := map[string]bool{}
	for _, o := range s.offers {
		used["network:"+o.networkID] = true
	}
	for _, c := range s.campaigns {
		used["source:"+c.sourceID] = true
	}
	var networks []foreignNetwork
	for _, n := range s.networks {
		if !n.gone || used["network:"+n.id] {
			networks = append(networks, n)
		}
	}
	var sources []foreignSource
	for _, src := range s.sources {
		if !src.gone || used["source:"+src.id] {
			sources = append(sources, src)
		}
	}
	s.networks, s.sources = networks, sources
}

func (s *foreignSetup) note(kind, record, format string, args ...interface{}) {
	s.notes = append(s.notes, migrateNote{kind, record, fmt.Sprintf(format, args...)})
}

// foreignTokens are the {tokens} a tracker fills in an offer's link: what each is here, "" when
// nothing here fills it. A name not in the list may be the network's own, so it is left as it is.
type foreignTokens struct {
	known   map[string]string
	clickID string
}

var trackerToken = regexp.MustCompile(`\{([A-Za-z0-9_.:-]+)\}`)

// migrateLink is a link with the other tracker's tokens written as this one's.
type migrateLink struct {
	url            string
	hasClickID     bool
	empty, unknown []string
}

func (t foreignTokens) translate(link string) migrateLink {
	out := migrateLink{}
	seen := map[string]bool{}
	out.url = trackerToken.ReplaceAllStringFunc(link, func(tok string) string {
		name := strings.ToLower(tok[1 : len(tok)-1])
		ours, known := t.known[name]
		if name == t.clickID {
			out.hasClickID = true
		}
		if ours != "" {
			return "[[" + ours + "]]"
		}
		if !seen[name] {
			seen[name] = true
			if known {
				out.empty = append(out.empty, tok)
			} else {
				out.unknown = append(out.unknown, tok)
			}
		}
		if known {
			return ""
		}
		return tok
	})
	return out
}

// landerLink drops the query parameters a tracker's tokens filled: a visitor arrives on the page
// from the ad's link, and nothing here writes into that link.
func (t foreignTokens) landerLink(link string) (string, []string) {
	base, frag, hasFrag := strings.Cut(link, "#")
	path, query, hasQuery := strings.Cut(base, "?")
	if !hasQuery {
		return link, nil
	}
	var kept, dropped []string
	for _, part := range strings.Split(query, "&") {
		fills := false
		for _, m := range trackerToken.FindAllStringSubmatch(part, -1) {
			if _, ok := t.known[strings.ToLower(m[1])]; ok {
				fills = true
			}
		}
		if fills {
			name, _, _ := strings.Cut(part, "=")
			dropped = append(dropped, name)
		} else {
			kept = append(kept, part)
		}
	}
	if len(dropped) == 0 {
		return link, nil
	}
	if len(kept) > 0 {
		path += "?" + strings.Join(kept, "&")
	}
	if hasFrag {
		path += "#" + frag
	}
	return path, dropped
}

// landerProblem is why a lander's link, as landerLink left it, cannot be a landing page's address.
func (t foreignTokens) landerProblem(link string) string {
	if why := webLinkProblem(link, migratePageMax); why != "" {
		return why
	}
	for _, m := range trackerToken.FindAllStringSubmatch(link, -1) {
		if _, ok := t.known[strings.ToLower(m[1])]; ok {
			return "its address has " + m[0] + " outside its parameters, which nothing here fills"
		}
	}
	return ""
}

// addQueryParam adds name=value before the fragment. The value is a [[token]], which stays readable.
func addQueryParam(link, name, value string) string {
	base, frag, hasFrag := strings.Cut(link, "#")
	switch {
	case !strings.Contains(base, "?"):
		base += "?"
	case !strings.HasSuffix(base, "?") && !strings.HasSuffix(base, "&"):
		base += "&"
	}
	base += url.QueryEscape(name) + "=" + value
	if hasFrag {
		base += "#" + frag
	}
	return base
}

// webLinkProblem is why a link cannot be stored, "" when it can.
func webLinkProblem(link string, max int) string {
	if link == "" {
		return "it has no link"
	}
	if n := len([]rune(link)); n > max {
		return fmt.Sprintf("its link is %d characters long and this holds %d", n, max)
	}
	// The tokens' braces are not URL characters; what they stand for is.
	u, err := url.Parse(strings.NewReplacer("[", "", "]", "", "{", "", "}", "").Replace(link))
	if err != nil || u.Host == "" || (!strings.EqualFold(u.Scheme, "http") && !strings.EqualFold(u.Scheme, "https")) {
		return "its link is not an http or https address: " + link
	}
	return ""
}

// wholeWeights turns shares into the whole numbers from 0 to 100 a redirector takes. exact is false
// when the split could not be kept to the last visitor.
func wholeWeights(shares []*big.Rat) (weights []int, exact bool) {
	lcm := big.NewInt(1)
	for _, s := range shares {
		g := new(big.Int).GCD(nil, nil, lcm, s.Denom())
		lcm.Mul(lcm, new(big.Int).Div(s.Denom(), g))
	}
	whole, gcd, max := make([]*big.Int, len(shares)), new(big.Int), new(big.Int)
	for i, s := range shares {
		whole[i] = new(big.Int).Div(new(big.Int).Mul(s.Num(), lcm), s.Denom())
		gcd.GCD(nil, nil, gcd, whole[i])
		if whole[i].Cmp(max) > 0 {
			max.Set(whole[i])
		}
	}
	weights = make([]int, len(shares))
	if gcd.Sign() == 0 {
		return weights, true
	}
	max.Div(max, gcd)
	exact = max.Cmp(big.NewInt(100)) <= 0
	for i, w := range whole {
		w.Div(w, gcd)
		if exact {
			weights[i] = int(w.Int64())
			continue
		}
		// Rounded to the nearest, and never to nobody.
		n := new(big.Int).Mul(w, big.NewInt(200))
		n.Add(n, max).Div(n, new(big.Int).Mul(max, big.NewInt(2)))
		weights[i] = int(n.Int64())
		if weights[i] == 0 && w.Sign() > 0 {
			weights[i] = 1
		}
	}
	return weights, exact
}

func sumShares(list []foreignShare) *big.Rat {
	sum := new(big.Rat)
	for _, s := range list {
		sum.Add(sum, s.weight)
	}
	return sum
}

// countryCode reads a two-letter country code. Anything else is not guessed at.
func countryCode(v string) (string, bool) {
	v = strings.ToUpper(strings.TrimSpace(v))
	if v == "UK" {
		v = "GB"
	}
	return v, len(v) == 2 && v[0] >= 'A' && v[0] <= 'Z' && v[1] >= 'A' && v[1] <= 'Z'
}

// matchingCriterion reads a country or device condition, or says why it has none here.
func matchingCriterion(kind string, not bool, values []string) (foreignCriterion, string) {
	c := foreignCriterion{kind: kind, not: not}
	for _, v := range values {
		if kind == "country" {
			code, ok := countryCode(v)
			if !ok {
				return c, fmt.Sprintf("the country %q is not a two-letter code", v)
			}
			c.values = append(c.values, code)
			continue
		}
		switch d := strings.ToLower(strings.TrimSpace(v)); d {
		case "desktop", "mobile", "tablet":
			c.values = append(c.values, d)
		default:
			return c, fmt.Sprintf("the device %q is not one a redirector knows (desktop, mobile, tablet)", v)
		}
	}
	if len(values) == 0 {
		return c, "its " + kind + " condition names nothing"
	}
	return c, ""
}

// combineFiltered turns paths that compete by weight, some only for the visitors they match, into
// rules read in order: one for each set of filtered paths that can match together, the largest set
// first, so a visitor meets the rule of exactly the paths they match.
func combineFiltered(filtered []foreignRule, open []foreignPath) []foreignRule {
	n := len(filtered)
	bySize := make([][]foreignRule, n+1)
	for set := 1; set < 1<<n; set++ {
		size := 0
		r := foreignRule{paths: append([]foreignPath(nil), open...)}
		var names []string
		possible := true
		for i := 0; i < n; i++ {
			if set&(1<<i) == 0 {
				continue
			}
			size++
			names = append(names, filtered[i].name)
			r.paths = append(r.paths, filtered[i].paths...)
			for _, c := range filtered[i].criteria {
				if r.criteria, possible = narrowCriteria(r.criteria, c); !possible {
					break
				}
			}
			if !possible {
				break
			}
		}
		if possible {
			r.name = strings.Join(names, " + ")
			bySize[size] = append(bySize[size], r)
		}
	}
	var out []foreignRule
	for size := n; size > 0; size-- {
		for _, r := range bySize[size] {
			met := false
			for _, before := range out {
				met = met || meetsAll(r.criteria, before.criteria)
			}
			if !met {
				out = append(out, r)
			}
		}
	}
	return out
}

// meetsAll: every visitor who meets list meets wide too, so a rule on list after one on wide
// never gets anyone.
func meetsAll(list, wide []foreignCriterion) bool {
	for _, w := range wide {
		held := false
		for _, c := range list {
			if c.kind != w.kind {
				continue
			}
			switch {
			case !c.not && !w.not:
				held = held || holdsAll(w.values, c.values)
			case !c.not && w.not:
				held = held || holdsNone(w.values, c.values)
			case c.not && w.not:
				held = held || holdsAll(c.values, w.values)
			}
		}
		if !held {
			return false
		}
	}
	return true
}

func holdsAll(list, values []string) bool {
	for _, v := range values {
		if !contains(list, v) {
			return false
		}
	}
	return true
}

func holdsNone(list, values []string) bool {
	for _, v := range values {
		if contains(list, v) {
			return false
		}
	}
	return true
}

// narrowCriteria adds c to the conditions that must all hold, one for each kind; false when no
// visitor can meet them.
func narrowCriteria(list []foreignCriterion, c foreignCriterion) ([]foreignCriterion, bool) {
	out := append([]foreignCriterion(nil), list...)
	for i, have := range out {
		if have.kind != c.kind {
			continue
		}
		if have.not && !c.not {
			have, c = c, have
		}
		both := foreignCriterion{kind: c.kind, not: have.not}
		if have.not {
			both.values = append(both.values, have.values...)
			for _, v := range c.values {
				if !contains(both.values, v) {
					both.values = append(both.values, v)
				}
			}
		} else {
			for _, v := range have.values {
				if contains(c.values, v) != c.not {
					both.values = append(both.values, v)
				}
			}
		}
		out[i] = both
		return out, len(both.values) > 0
	}
	return append(out, c), true
}

// maxFilteredPaths bounds combineFiltered: each one more doubles the rules.
const maxFilteredPaths = 6

// jsonText reads a value an export may write as text or as a number.
type jsonText string

func (t *jsonText) UnmarshalJSON(b []byte) error {
	if string(b) == "null" {
		*t = ""
		return nil
	}
	var s string
	if err := json.Unmarshal(b, &s); err == nil {
		*t = jsonText(strings.TrimSpace(s))
		return nil
	}
	var n json.Number
	if err := json.Unmarshal(b, &n); err != nil {
		return fmt.Errorf("%s is neither text nor a number", b)
	}
	*t = jsonText(n.String())
	return nil
}

func (t jsonText) weight() (*big.Rat, bool) {
	if len(t) > 24 || strings.ContainsAny(string(t), "eE/_") {
		return nil, false
	}
	r, ok := new(big.Rat).SetString(string(t))
	if !ok || r.Sign() < 0 {
		return nil, false
	}
	return r, true
}

// moneyText is an amount as a campaign stores it, with two decimals; rounded says that lost some.
func moneyText(v string) (amount json.Number, rounded, ok bool) {
	units, _, ok := parseImportAmount(v)
	if !ok || units < 0 {
		return "", false, false
	}
	cents := (units + 500) / 1000
	return json.Number(fmt.Sprintf("%d.%02d", cents/100, cents%100)), units%1000 != 0, true
}

func ratOne() *big.Rat { return big.NewRat(1, 1) }

func shareOf(id string, weight jsonText, what, where string) (foreignShare, string) {
	w, ok := weight.weight()
	if !ok {
		return foreignShare{}, fmt.Sprintf("%s of %s has no weight that reads (%q)", what, where, weight)
	}
	return foreignShare{id: id, weight: w}, ""
}
