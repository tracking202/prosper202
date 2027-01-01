package cmd

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"math/big"
	"sort"
	"strings"
)

// The plan of `p202 migrate`: the records to make here, each after the ones it names.

// migrateRef is a record made earlier, by its key; its id takes its place when the record is made.
type migrateRef string

type migrateStep struct {
	key  string
	kind string
	path string // the API's path; {} is the id of parent
	id   string // the field its answer carries the id in
	name string
	// theirs is the name it has in the other tracker, "" for a record that has no counterpart.
	theirs string
	parent migrateRef
	body   map[string]interface{}
	reuse  string // the id of a record of the account that serves as it is
}

type migratePlan struct {
	tool      string
	steps     []*migrateStep
	byKey     map[string]*migrateStep
	notes     []migrateNote
	left      []migrateNote // what was not made, and why
	names     map[string]map[string]bool
	given     map[string]string // the name of each record, by key
	links     []migrateLinkPlan
	pages     map[string]*migratePagePlan
	postbacks []migratePostback
}

// migratePostback is how to get the address a network reports sales to from now on.
type migratePostback struct {
	Network string `json:"network"`
	Command string `json:"command"`
}

type migrateLinkPlan struct {
	campaign string
	tracker  string
}

// migratePagePlan is a landing page: the ways out its code needs.
type migratePagePlan struct {
	key    string
	name   string
	link   string
	simple string // the one offer it leads to, by key
	outs   []string
	usedBy []string
	mixed  bool
}

// migrateAccount is what the plan needs to know of the account it is made for.
type migrateAccount struct {
	userID     int
	currency   string
	rates      map[string]*big.Rat
	categories map[string]string          // name, lower case => id
	taken      map[string]map[string]bool // names in use by kind, lower case
	fallback   string
	given      map[string]string
}

const (
	kindCategory = "category"
	kindSource   = "traffic source"
	kindVariable = "variable"
	kindAccount  = "traffic source account"
	kindOffer    = "campaign"
	kindPage     = "landing page"
	kindRotator  = "redirector"
	kindTracker  = "tracking link"
)

const (
	migrateNameMax    = 50
	migrateOfferMax   = 2048
	migratePageMax    = 255
	migrateRotatorMax = 255
	maxMigrateRules   = 200
	maxMigrateSplit   = 100
	migrateMaxPayout  = 999999.99
)

func (p *migratePlan) note(kind, record, format string, args ...interface{}) {
	p.notes = append(p.notes, migrateNote{kind, record, fmt.Sprintf(format, args...)})
}

func (p *migratePlan) leave(kind, record, format string, args ...interface{}) {
	p.left = append(p.left, migrateNote{kind, record, fmt.Sprintf(format, args...)})
}

func (p *migratePlan) add(s *migrateStep) {
	p.steps = append(p.steps, s)
	p.byKey[s.key] = s
}

// nameFor cuts a name to what the column holds and keeps it apart from the others of its kind.
func (p *migratePlan) nameFor(key, kind, name, fallback string, max int, taken map[string]bool) string {
	name = firstText(strings.Join(strings.Fields(name), " "), fallback)
	used := p.names[kind]
	if used == nil {
		used = map[string]bool{}
		p.names[kind] = used
	}
	// The name of an earlier run, whose create may have landed unseen: the same body is answered
	// with the record it made.
	if had := p.given[key]; had != "" && !used[strings.ToLower(had)] {
		used[strings.ToLower(had)] = true
		return had
	}
	cut := func(suffix string) string {
		r := []rune(name)
		if room := max - len([]rune(suffix)); len(r) > room {
			r = r[:room]
		}
		return strings.TrimSpace(string(r)) + suffix
	}
	out := cut("")
	for n := 1; used[strings.ToLower(out)] || taken[strings.ToLower(out)]; n++ {
		if n == 1 {
			out = cut(" (" + p.tool + ")")
		} else {
			out = cut(fmt.Sprintf(" (%s %d)", p.tool, n))
		}
	}
	used[strings.ToLower(out)] = true
	p.given[key] = out
	return out
}

func planMigration(s *foreignSetup, acc migrateAccount) (*migratePlan, error) {
	p := &migratePlan{tool: s.tool, byKey: map[string]*migrateStep{}, names: map[string]map[string]bool{}, given: acc.given, pages: map[string]*migratePagePlan{},
		notes: append([]migrateNote(nil), s.notes...)}
	if p.given == nil {
		p.given = map[string]string{}
	}
	if err := p.refuseRepeats(s); err != nil {
		return nil, err
	}
	s.dropUnused()
	p.planNetworks(s, acc)
	p.planSources(s, acc)
	if err := p.planOffers(s, acc); err != nil {
		return nil, err
	}
	p.planPages(s, acc)
	for i := range s.campaigns {
		p.planCampaign(s, &s.campaigns[i], acc)
	}
	// What a campaign that was left out would have lost is nobody's concern.
	gone := map[string]bool{}
	for _, l := range p.left {
		gone[l.Kind+"\x00"+l.Record] = true
	}
	kept := p.notes[:0]
	for _, n := range p.notes {
		if !gone[n.Kind+"\x00"+n.Record] {
			kept = append(kept, n)
		}
	}
	p.notes = kept
	return p, nil
}

// refuseRepeats: an id twice is two pages of one list saved over a change, or a file saved twice.
func (p *migratePlan) refuseRepeats(s *foreignSetup) error {
	seen := map[string]bool{}
	check := func(kind, id string) error {
		if id == "" {
			return validationError("a %s in the files has no id", kind).WithHint("Save the list again as %s answers it.", s.tool)
		}
		if key := kind + ":" + id; seen[key] {
			return validationError("the files hold the %s %s twice", kind, id).
				WithHint("Two of the files overlap. Empty the directory and save each list once.")
		} else {
			seen[key] = true
		}
		return nil
	}
	for _, v := range s.networks {
		if err := check("network", v.id); err != nil {
			return err
		}
	}
	for _, v := range s.sources {
		if err := check("traffic source", v.id); err != nil {
			return err
		}
	}
	for _, v := range s.offers {
		if err := check("offer", v.id); err != nil {
			return err
		}
	}
	for _, v := range s.landers {
		if err := check("landing page", v.id); err != nil {
			return err
		}
	}
	for _, v := range s.campaigns {
		if err := check("campaign", v.id); err != nil {
			return err
		}
	}
	return nil
}

func (p *migratePlan) category(key, name, theirs string, acc migrateAccount) {
	name = p.nameFor(key, kindCategory, name, p.tool+" offers", migrateNameMax, nil)
	step := &migrateStep{key: key, kind: kindCategory, path: "aff-networks", id: "aff_network_id", name: name, theirs: theirs,
		body: map[string]interface{}{"aff_network_name": name}}
	// A category only groups campaigns, so one of the account's with that name serves.
	step.reuse = acc.categories[strings.ToLower(name)]
	p.add(step)
}

func (p *migratePlan) planNetworks(s *foreignSetup, acc migrateAccount) {
	known := map[string]bool{}
	for _, n := range s.networks {
		known[n.id] = true
		p.category("network:"+n.id, n.name, n.name, acc)
		command := "p202 conversion postback-url"
		command += " --subid " + shellQuote(firstText(n.subidMacro, "<the network's click id macro>"))
		if n.amountMacro != "" {
			command += " --amount " + shellQuote(n.amountMacro)
		}
		p.postbacks = append(p.postbacks, migratePostback{n.name, command})
	}
	missing := map[string]bool{}
	none := false
	for _, o := range s.offers {
		switch {
		case o.networkID == "":
			none = true
		case !known[o.networkID] && !missing[o.networkID]:
			missing[o.networkID] = true
			name := p.tool + " network " + shortID(o.networkID)
			p.category("network:"+o.networkID, name, "", acc)
			p.note("network", o.networkID, "The files do not name this network, so its category is called %q. Rename it with `p202 aff-network update`, or save the networks as well before you run this.", name)
		}
	}
	if none {
		p.category("network:", p.tool+" offers", "", acc)
	}
}

func shortID(id string) string {
	if len(id) > 8 {
		return id[:8]
	}
	return id
}

// shellQuote is a value as a shell reads it back.
func shellQuote(v string) string {
	return "'" + strings.ReplaceAll(v, "'", `'\''`) + "'"
}

// clickIDParameters are the ad platforms' click ids this reads under their own names.
var clickIDParameters = map[string]bool{"gclid": true, "gbraid": true, "wbraid": true, "ttclid": true, "msclkid": true, "fbclid": true}

func (p *migratePlan) planSources(s *foreignSetup, acc migrateAccount) {
	for _, src := range s.sources {
		key := "source:" + src.id
		name := p.nameFor(key, kindSource, src.name, p.tool+" source "+shortID(src.id), migrateNameMax, acc.taken[kindSource])
		p.add(&migrateStep{key: key, kind: kindSource, path: "ppc-networks", id: "ppc_network_id", name: name, theirs: src.name,
			body: map[string]interface{}{"ppc_network_name": name}})
		used := map[string]bool{"t202id": true}
		variable := func(v foreignVariable, parameter string) {
			if v.placeholder == "" || used[strings.ToLower(parameter)] {
				return
			}
			label := cutRunes(firstText(v.name, v.parameter, parameter), 255)
			if why := linkValueProblem(parameter, v.placeholder); why != "" {
				p.note("traffic source", src.name, "Its variable %s=%s was left out: %s.", parameter, v.placeholder, why)
				return
			}
			used[strings.ToLower(parameter)] = true
			p.add(&migrateStep{key: key + ":" + parameter, kind: kindVariable, path: "ppc-networks/{}/variables", id: "ppc_variable_id",
				name: parameter + "=" + v.placeholder, theirs: v.name, parent: migrateRef(key),
				body: map[string]interface{}{"name": label, "parameter": parameter, "placeholder": v.placeholder}})
		}
		// c1 to c4 are fixed places, the same on every source: an offer's link names them, and
		// visitors of any source may follow it.
		variable(src.clickID, "c1")
		if own := strings.ToLower(src.clickID.parameter); clickIDParameters[own] {
			variable(src.clickID, own)
		}
		variable(src.cost, "t202b")
		if src.cost.placeholder != "" {
			p.note("traffic source", src.name, "It sends the cost of each click. The links carry it as t202b, which counts once `p202 user prefs update %d --user-pref-dynamic-bid 1` turns that on.", acc.userID)
		}
		places := make([]int, 0, len(src.variables))
		for at := range src.variables {
			places = append(places, at)
		}
		sort.Ints(places)
		for _, at := range places {
			v := src.variables[at]
			own := strings.ToLower(v.parameter)
			switch {
			case at <= 3:
				variable(v, fmt.Sprintf("c%d", at+1))
				if own == "keyword" || own == "utm_term" || strings.EqualFold(strings.TrimSpace(v.name), "keyword") {
					variable(v, "t202kw")
				}
				if strings.HasPrefix(own, "utm_") {
					variable(v, own)
				}
			default:
				if own == "" || used[own] || (len(own) == 2 && own[0] == 'c') {
					own = fmt.Sprintf("var%d", at)
				}
				variable(v, own)
			}
		}
		account := p.nameFor("account:"+src.id, kindAccount, src.name, name, migrateNameMax, acc.taken[kindAccount])
		p.add(&migrateStep{key: "account:" + src.id, kind: kindAccount, path: "ppc-accounts", id: "ppc_account_id", name: account, theirs: src.name,
			body: map[string]interface{}{"ppc_account_name": account, "ppc_network_id": migrateRef(key)}})
		if src.postbackURL != "" {
			t := s.tokens.translate(src.postbackURL)
			extra := ""
			if left := append(append([]string{}, t.empty...), t.unknown...); len(left) > 0 {
				extra = " Nothing here fills " + strings.Join(left, ", ") + "."
			}
			p.note("traffic source", src.name, "%s reports conversions to it at %s. To keep that, add it to the account %q with `p202 ppc-account pixel`, written for this: %s%s", p.tool, src.postbackURL, account, t.url, extra)
		}
	}
}

func cutRunes(v string, max int) string {
	if r := []rune(v); len(r) > max {
		return string(r[:max])
	}
	return v
}

// linkValueProblem is why a parameter and what fills it cannot stand in a link as they are.
func linkValueProblem(parameter, placeholder string) string {
	bad := func(r rune) bool { return r <= ' ' || r == 0x7f || strings.ContainsRune("&#?", r) }
	switch {
	case strings.IndexFunc(parameter, bad) >= 0 || strings.Contains(parameter, "="):
		return "its name has a character that would end it in the link"
	case strings.IndexFunc(placeholder, bad) >= 0:
		return "what fills it has a space, &, # or ?, which would end it in the link"
	case len([]rune(parameter)) > 255 || len([]rune(placeholder)) > 255:
		return "it is longer than 255 characters"
	}
	return ""
}

func (p *migratePlan) planOffers(s *foreignSetup, acc migrateAccount) error {
	clickParam := map[string]string{}
	for _, n := range s.networks {
		clickParam[n.id] = n.clickParam
	}
	needRate := map[string]string{}
	for _, o := range s.offers {
		t := s.tokens.translate(strings.TrimSpace(o.url))
		if !t.hasClickID && clickParam[o.networkID] != "" && t.url != "" {
			t.url = addQueryParam(t.url, clickParam[o.networkID], "[[subid]]")
			t.hasClickID = true
		}
		shown := firstText(o.name, o.id)
		if why := webLinkProblem(t.url, migrateOfferMax); why != "" {
			p.leave("offer", shown, "%s", why)
			continue
		}
		body := map[string]interface{}{"aff_campaign_url": t.url, "aff_network_id": migrateRef("network:" + o.networkID)}
		paid, rounded, ok := json.Number("0.00"), false, true
		if o.payout != "" {
			paid, rounded, ok = moneyText(string(o.payout))
		}
		if f, err := paid.Float64(); !ok || err != nil || f > migrateMaxPayout {
			p.leave("offer", shown, "its payout is not an amount a campaign can have: %s", o.payout)
			continue
		}
		if rounded {
			p.note("offer", shown, "Its payout is %s, and a campaign's has two decimals: %s was stored.", o.payout, paid)
		}
		if o.payout == "" {
			p.note("offer", shown, "%s takes its payout from the postback. The campaign's payout is 0, so its network's postback has to carry the amount.", p.tool)
		}
		body["aff_campaign_payout"] = paid
		if o.currency != "" && !reconcileCurrencyPattern.MatchString(o.currency) {
			p.leave("offer", shown, "its currency is not a three-letter code: %s", o.currency)
			continue
		}
		if o.currency != "" && o.currency != acc.currency {
			body["aff_campaign_currency"] = o.currency
			if paid != "0.00" {
				rate := acc.rates[o.currency]
				if rate == nil {
					needRate[o.currency] = ""
					continue
				}
				amount, _ := new(big.Rat).SetString(string(paid))
				body["aff_campaign_foreign_payout"] = paid
				body["aff_campaign_payout"] = json.Number(amount.Mul(amount, rate).FloatString(2))
			}
		}
		if !t.hasClickID {
			p.note("offer", shown, "Its link carries no click id, so its network cannot say which click a sale came from. Add [[subid]] in the parameter the network takes it in: `p202 campaign update`.")
		}
		if len(t.empty) > 0 {
			p.note("offer", shown, "Nothing here fills %s in its link. What that filled is sent empty.", strings.Join(t.empty, ", "))
		}
		if len(t.unknown) > 0 {
			p.note("offer", shown, "%s in its link is no token of %s, so it was left as it is.", strings.Join(t.unknown, ", "), p.tool)
		}
		name := p.nameFor("offer:"+o.id, kindOffer, o.name, p.tool+" offer "+shortID(o.id), migrateNameMax, acc.taken[kindOffer])
		body["aff_campaign_name"] = name
		p.add(&migrateStep{key: "offer:" + o.id, kind: kindOffer, path: "campaigns", id: "aff_campaign_id", name: name, theirs: o.name, body: body})
	}
	if len(needRate) > 0 {
		list, flags := sortedKeys(needRate), []string{}
		for _, c := range list {
			flags = append(flags, "--rate "+c+"=<rate>")
		}
		return validationError("offers are paid in %s and your account counts in %s", strings.Join(list, ", "), acc.currency).
			WithHint("A campaign's payout is kept in both. Say what one unit is worth in %s: %s, e.g. --rate %s=1.08.", acc.currency, strings.Join(flags, " "), list[0])
	}
	return nil
}

// usable drops the offers a split cannot send anyone to, and says why a destination cannot be had.
func (p *migratePlan) usable(s *foreignSetup, c *foreignCampaign, list []foreignShare) ([]foreignShare, string) {
	var out []foreignShare
	for _, share := range list {
		if share.id == "" {
			out = append(out, share)
			continue
		}
		var found *foreignOffer
		for i := range s.offers {
			if s.offers[i].id == share.id {
				found = &s.offers[i]
			}
		}
		switch {
		case found == nil:
			return nil, "it sends visitors to the offer " + share.id + ", which is not in the files or is deleted"
		case p.byKey["offer:"+share.id] == nil:
			return nil, "it sends visitors to the offer " + firstText(found.name, share.id) + ", which was not made"
		case found.paused:
			p.note("campaign", c.name, "The offer %q is paused in %s. It was made, and gets no visitors of this campaign.", found.name, p.tool)
		default:
			out = append(out, share)
		}
	}
	if len(out) == 0 {
		return nil, "every offer of one of its paths is paused"
	}
	return out, ""
}

// planPages works out what each landing page leads to over every campaign that uses it, since a
// page has one code whoever sends the visitor.
func (p *migratePlan) planPages(s *foreignSetup, acc migrateAccount) {
	for i := range s.campaigns {
		c := &s.campaigns[i]
		if c.refused != "" {
			continue
		}
		if c.needsFallback && acc.fallback == "" {
			c.refused = "each of its funnels is only for some visitors, and the others go to RedTrack's fallback page, which the files do not name. Give it with --fallback-url"
			continue
		}
		c.refused = p.settleCampaign(s, c)
	}
	used := map[string][]string{}
	names := map[string][]string{}
	for i := range s.campaigns {
		c := &s.campaigns[i]
		if c.refused != "" {
			continue
		}
		seen := map[string]bool{}
		for _, path := range allPaths(c) {
			for _, l := range path.landers {
				if out := splitKey(path.offers); !contains(used[l.id], out) {
					used[l.id] = append(used[l.id], out)
				}
				if !seen[l.id] {
					seen[l.id] = true
					names[l.id] = append(names[l.id], c.name)
				}
			}
		}
	}
	for _, l := range s.landers {
		link, dropped := s.tokens.landerLink(strings.TrimSpace(l.url))
		shown := firstText(l.name, l.id)
		if why := s.tokens.landerProblem(link); why != "" {
			p.leave("landing page", shown, "%s", why)
			continue
		}
		if len(dropped) > 0 {
			p.note("landing page", shown, "%s filled %s in its address. Nothing here does, so that was taken out, and the page has to do without it.", p.tool, strings.Join(dropped, ", "))
		}
		page := &migratePagePlan{key: "page:" + l.id, link: link, usedBy: names[l.id], outs: used[l.id]}
		body := map[string]interface{}{"landing_page_url": link, "landing_page_type": 1, "aff_campaign_id": 0}
		if len(page.outs) == 1 && !strings.HasPrefix(page.outs[0], "split:") && l.exits <= 1 {
			page.simple = page.outs[0]
			body["landing_page_type"] = 0
			body["aff_campaign_id"] = migrateRef(page.simple)
		}
		page.mixed = len(page.outs) > 1
		page.name = p.nameFor(page.key, kindPage, l.name, p.tool+" page "+shortID(l.id), migrateNameMax, nil)
		body["landing_page_nickname"] = page.name
		if page.mixed {
			p.note("landing page", shown, "The campaigns %s send visitors through this page to different offers, and a page's code leads to the same place whoever sent them. Give each its own copy of the page.", quoteList(names[l.id]))
		}
		if l.exits > 1 {
			p.note("landing page", shown, "It has %d ways out in %s. Give each button the link of its own offer: `p202 landing-page code` prints them.", l.exits, p.tool)
		}
		if len(page.outs) == 0 {
			p.note("landing page", shown, "No campaign that was carried over uses it, so nothing says which offer it leads to. It was made as a page for several offers.")
		}
		p.pages[l.id] = page
		p.add(&migrateStep{key: page.key, kind: kindPage, path: "landing-pages", id: "landing_page_id", name: page.name, theirs: l.name, body: body})
	}
}

func contains(list []string, v string) bool {
	for _, w := range list {
		if w == v {
			return true
		}
	}
	return false
}

func quoteList(list []string) string {
	out := make([]string, len(list))
	for i, v := range list {
		out[i] = fmt.Sprintf("%q", v)
	}
	return strings.Join(out, ", ")
}

func allPaths(c *foreignCampaign) []foreignPath {
	out := append([]foreignPath(nil), c.paths...)
	for _, r := range c.rules {
		out = append(out, r.paths...)
	}
	return out
}

// settleCampaign drops what gets no visitors from a campaign's paths, or says why it cannot be made.
func (p *migratePlan) settleCampaign(s *foreignSetup, c *foreignCampaign) string {
	pages := map[string]string{}
	for _, l := range s.landers {
		link, _ := s.tokens.landerLink(strings.TrimSpace(l.url))
		pages[l.id] = s.tokens.landerProblem(link)
		if pages[l.id] == "" {
			pages[l.id] = "ok"
		}
	}
	settle := func(paths []foreignPath) ([]foreignPath, string) {
		var out []foreignPath
		for _, path := range paths {
			for _, l := range path.landers {
				switch pages[l.id] {
				case "ok":
				case "":
					return nil, "it sends visitors to the landing page " + l.id + ", which is not in the files or is deleted"
				default:
					return nil, "its landing page " + l.id + " cannot be made: " + pages[l.id]
				}
			}
			offers, why := p.usable(s, c, path.offers)
			if why != "" {
				return nil, why
			}
			for _, o := range offers {
				if o.id == "" {
					if t := s.tokens.translate(o.url); webLinkProblem(t.url, migrateOfferMax) != "" {
						return nil, webLinkProblem(t.url, migrateOfferMax)
					}
				}
			}
			out = append(out, foreignPath{path.weight, path.landers, offers})
		}
		return out, ""
	}
	var why string
	if c.paths, why = settle(c.paths); why != "" {
		return why
	}
	for i := range c.rules {
		if c.rules[i].paths, why = settle(c.rules[i].paths); why != "" {
			return why
		}
	}
	return ""
}

// splitKey names where a page's visitors go next: the one offer, or the split between several.
func splitKey(offers []foreignShare) string {
	if len(offers) == 1 && offers[0].id != "" {
		return "offer:" + offers[0].id
	}
	parts := make([]string, len(offers))
	shares := make([]*big.Rat, len(offers))
	for i := range offers {
		shares[i] = offers[i].weight
	}
	weights, _ := wholeWeights(shares)
	for i, o := range offers {
		to := "offer:" + o.id
		if o.id == "" {
			to = "url:" + o.url
		}
		parts[i] = fmt.Sprintf("%d %d:%s", weights[i], len(to), to)
	}
	sort.Strings(parts)
	sum := sha256.Sum256([]byte(strings.Join(parts, "\n")))
	return "split:" + hex.EncodeToString(sum[:8])
}

// migrateDestination is one way a redirector sends a visitor.
type migrateDestination struct {
	field string
	value interface{}
	name  string
	share *big.Rat
}

func (p *migratePlan) offerDestination(s *foreignSetup, o foreignShare, share *big.Rat) migrateDestination {
	if o.id == "" {
		url := s.tokens.translate(o.url).url
		return migrateDestination{"redirect_url", url, cutRunes(url, 100), share}
	}
	return migrateDestination{"redirect_campaign", migrateRef("offer:" + o.id), p.byKey["offer:"+o.id].name, share}
}

// destinations is where a set of paths sends visitors, and how many of them to each.
func (p *migratePlan) destinations(s *foreignSetup, paths []foreignPath) []migrateDestination {
	total := new(big.Rat)
	for _, path := range paths {
		total.Add(total, path.weight)
	}
	var out []migrateDestination
	add := func(d migrateDestination) {
		for i := range out {
			if out[i].field == d.field && out[i].value == d.value {
				out[i].share = new(big.Rat).Add(out[i].share, d.share)
				return
			}
		}
		out = append(out, d)
	}
	for _, path := range paths {
		part := new(big.Rat).Quo(path.weight, total)
		list, pages := path.landers, true
		if len(list) == 0 {
			list, pages = path.offers, false
		}
		sum := sumShares(list)
		for _, d := range list {
			share := new(big.Rat).Mul(part, new(big.Rat).Quo(d.weight, sum))
			if pages {
				add(migrateDestination{"redirect_lp", migrateRef("page:" + d.id), p.byKey["page:"+d.id].name, share})
			} else {
				add(p.offerDestination(s, d, share))
			}
		}
	}
	return out
}

func rotatorRedirects(list []migrateDestination) (redirects []interface{}, exact bool) {
	shares := make([]*big.Rat, len(list))
	for i := range list {
		shares[i] = list[i].share
	}
	weights, exact := wholeWeights(shares)
	for i, d := range list {
		redirects = append(redirects, map[string]interface{}{d.field: d.value, "weight": weights[i], "name": d.name})
	}
	return redirects, exact
}

func rotatorRule(name string, criteria []interface{}, redirects []interface{}) map[string]interface{} {
	split := 0
	if len(redirects) > 1 {
		split = 1
	}
	return map[string]interface{}{"rule_name": cutRunes(name, 255), "splittest": split, "status": 1, "criteria": criteria, "redirects": redirects}
}

var everyVisitor = []interface{}{map[string]interface{}{"type": "country", "statement": "is", "value": criterionEveryone}}

// defaultOf is where a redirector sends the visitors no rule takes.
func defaultOf(d migrateDestination) (string, interface{}) {
	return map[string]string{"redirect_url": "default_url", "redirect_campaign": "default_campaign", "redirect_lp": "default_lp"}[d.field], d.value
}

func (p *migratePlan) planCampaign(s *foreignSetup, c *foreignCampaign, acc migrateAccount) {
	name := firstText(c.name, c.id)
	if c.refused != "" {
		p.leave("campaign", name, "%s", c.refused)
		return
	}
	tracker := map[string]interface{}{"aff_campaign_id": 0}
	if c.sourceID != "" {
		if p.byKey["account:"+c.sourceID] == nil {
			p.note("campaign", name, "The files do not have its traffic source (%s), so its link belongs to no account and carries none of its variables. Save the sources as well before you run this.", c.sourceID)
		} else {
			tracker["ppc_account_id"] = migrateRef("account:" + c.sourceID)
		}
	}
	p.planCost(name, c, tracker)
	open := p.destinations(s, c.paths)
	switch {
	case len(c.rules) == 0 && len(open) == 1 && open[0].field == "redirect_campaign":
		tracker["aff_campaign_id"] = open[0].value
	case len(c.rules) == 0 && len(open) == 1 && open[0].field == "redirect_lp":
		tracker["landing_page_id"] = open[0].value
		if page := p.pages[strings.TrimPrefix(string(open[0].value.(migrateRef)), "page:")]; page.simple != "" {
			tracker["aff_campaign_id"] = migrateRef(page.simple)
		}
	default:
		key, why := p.planRotator(s, c, name, open, acc)
		if why != "" {
			p.leave("campaign", name, "%s", why)
			return
		}
		tracker["rotator_id"] = migrateRef(key)
	}
	for _, path := range allPaths(c) {
		if len(path.landers) > 0 && strings.HasPrefix(splitKey(path.offers), "split:") {
			p.planSplit(s, path.offers, name)
		}
	}
	key := "tracker:" + c.id
	p.add(&migrateStep{key: key, kind: kindTracker, path: "trackers", id: "tracker_id", name: name, theirs: name, body: tracker})
	p.links = append(p.links, migrateLinkPlan{name, key})
}

// planCost gives the link the cost the campaign had, when a link can have it.
func (p *migratePlan) planCost(name string, c *foreignCampaign, tracker map[string]interface{}) {
	if c.costKind != "cpc" && c.costKind != "cpa" {
		return
	}
	units, _, ok := parseImportAmount(string(c.cost))
	switch {
	case c.cost == "":
		p.note("campaign", name, "The files name its cost model and no amount, so no cost was set.")
	case !ok || units < 0 || units > 9999999:
		p.note("campaign", name, "Its cost of %s is not one a link can have (0 to 99.99999), so no cost was set.", c.cost)
	case units > 0:
		tracker["click_"+c.costKind] = json.Number(formatImportUnits(units))
	}
}

// planRotator makes the redirector of a campaign with rules or more than one destination.
func (p *migratePlan) planRotator(s *foreignSetup, c *foreignCampaign, name string, open []migrateDestination, acc migrateAccount) (string, string) {
	body := map[string]interface{}{}
	var rules []interface{}
	rounded := false
	for _, r := range c.rules {
		to := p.destinations(s, r.paths)
		if len(to) > maxMigrateSplit {
			return "", fmt.Sprintf("its rule %q has %d destinations, and a redirector's holds %d", r.name, len(to), maxMigrateSplit)
		}
		var criteria []interface{}
		for _, cr := range r.criteria {
			statement := "is"
			if cr.not {
				statement = "is_not"
			}
			criteria = append(criteria, map[string]interface{}{"type": cr.kind, "statement": statement, "value": strings.Join(cr.values, ",")})
		}
		redirects, exact := rotatorRedirects(to)
		rounded = rounded || !exact
		rules = append(rules, rotatorRule(r.name, criteria, redirects))
	}
	switch {
	case len(open) == 0:
		body["default_url"] = acc.fallback
	case len(open) > maxMigrateSplit:
		return "", fmt.Sprintf("it has %d destinations, and a redirector's rule holds %d", len(open), maxMigrateSplit)
	default:
		field, value := defaultOf(largest(open))
		body[field] = value
		if len(open) > 1 {
			redirects, exact := rotatorRedirects(open)
			rounded = rounded || !exact
			rules = append(rules, rotatorRule("Everyone else", everyVisitor, redirects))
		}
	}
	if len(rules) > maxMigrateRules {
		return "", fmt.Sprintf("it needs %d rules, and a redirector holds %d", len(rules), maxMigrateRules)
	}
	if rounded {
		p.note("campaign", name, "A redirector's weights are whole numbers up to 100, so its split was rounded to them.")
	}
	if len(rules) > 0 {
		body["rules"] = rules
	}
	key := "rotator:" + c.id
	title := p.nameFor(key, kindRotator, name, name, migrateRotatorMax, nil)
	body["name"] = title
	p.add(&migrateStep{key: key, kind: kindRotator, path: "rotators", id: "id", name: title, theirs: name, body: body})
	return key, ""
}

func largest(list []migrateDestination) migrateDestination {
	best := list[0]
	for _, d := range list[1:] {
		if d.share.Cmp(best.share) > 0 {
			best = d
		}
	}
	return best
}

// planSplit makes the redirector a page's button leads to when the path splits its offers.
func (p *migratePlan) planSplit(s *foreignSetup, offers []foreignShare, campaign string) {
	key := splitKey(offers)
	if p.byKey[key] != nil {
		return
	}
	sum := sumShares(offers)
	var to []migrateDestination
	for _, o := range offers {
		to = append(to, p.offerDestination(s, o, new(big.Rat).Quo(o.weight, sum)))
	}
	redirects, _ := rotatorRedirects(to)
	field, value := defaultOf(largest(to))
	title := p.nameFor(key, kindRotator, campaign+" offers", campaign+" offers", migrateRotatorMax, nil)
	body := map[string]interface{}{"name": title, field: value}
	if len(to) > 1 {
		body["rules"] = []interface{}{rotatorRule("Offers", everyVisitor, redirects)}
	}
	p.add(&migrateStep{key: key, kind: kindRotator, path: "rotators", id: "id", name: title, body: body})
}
