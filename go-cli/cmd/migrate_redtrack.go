package cmd

import (
	"encoding/json"
	"fmt"
	"sort"
	"strings"
)

// RedTrack: the lists its API answers (GET /offers, /landings, /networks, /sources, /campaigns),
// a bare list or {"items": [...], "total": n}.

func redtrackTokens() foreignTokens {
	t := foreignTokens{clickID: "clickid", known: map[string]string{
		"clickid": "subid", "ref_id": "c1", "country": "country_code", "countryname": "country",
		"region": "region", "city": "city", "offer_payout": "payout", "cost": "cpc2",
		"sub1": "c2", "sub2": "c3", "sub3": "c4",
	}}
	for _, name := range strings.Fields("os browser sourceid lpkeyua campaignid isp ip useragent brand model prelanderid prelandername " +
		"landerid landername offerid offername browserversion osversion connectiontype referrerdomain clicktime campaignname " +
		"trafficsourcename postbackid domain imp_id impcost") {
		t.known[name] = ""
	}
	for i := 4; i <= 20; i++ {
		t.known[fmt.Sprintf("sub%d", i)] = ""
	}
	return t
}

type redtrackSub struct {
	Alias string `json:"alias"`
	Hint  string `json:"hint"`
	Value string `json:"value"`
}

type redtrackNetwork struct {
	ID       string `json:"id"`
	Title    string `json:"title"`
	Currency string `json:"currency"`
	ClickID  string `json:"clickid"`
	Sum      string `json:"sum"`
	Status   string `json:"status"`
}

type redtrackSource struct {
	ID          string        `json:"id"`
	Title       string        `json:"title"`
	RefID       string        `json:"ref_id"`
	CostID      string        `json:"cost_id"`
	Subs        []redtrackSub `json:"subs"`
	PostbackURL string        `json:"postback_url"`
	Status      string        `json:"status"`
}

type redtrackOffer struct {
	ID        string `json:"id"`
	Title     string `json:"title"`
	URL       string `json:"url"`
	ProgramID string `json:"program_id"`
	Status    int    `json:"status"`
	Payment   struct {
		Amount jsonText `json:"amount"`
	} `json:"payment"`
	Cap      int64 `json:"cap"`
	ClickCap int64 `json:"clcap"`
	PerUser  int64 `json:"click_cap"`
}

type redtrackLanding struct {
	ID    string `json:"id"`
	Title string `json:"title"`
	URL   string `json:"url"`
}

type redtrackFilter struct {
	Active     bool     `json:"active"`
	Comparison string   `json:"comparison_type"`
	Exclude    bool     `json:"exclude"`
	Values     []string `json:"values"`
}

type redtrackShare struct {
	ID      string                     `json:"id"`
	Name    string                     `json:"name"`
	Weight  jsonText                   `json:"weight"`
	Filters map[string]json.RawMessage `json:"filters"`
}

type redtrackStream struct {
	Weight       jsonText `json:"weight"`
	Optimization struct {
		Enabled bool `json:"is_enabled"`
	} `json:"optimization"`
	Stream struct {
		Title       string                     `json:"title"`
		Filters     map[string]json.RawMessage `json:"filters"`
		Prelandings []redtrackShare            `json:"prelandings"`
		Landings    []redtrackShare            `json:"landings"`
		Offers      []redtrackShare            `json:"offers"`
	} `json:"stream"`
}

type redtrackCampaign struct {
	ID        string            `json:"id"`
	Title     string            `json:"title"`
	SourceID  string            `json:"source_id"`
	Status    int               `json:"status"`
	CostModel string            `json:"cost_model"`
	CPC       jsonText          `json:"cpc"`
	Streams   *[]redtrackStream `json:"streams"`
}

const (
	redtrackPaused  = 2
	redtrackDeleted = 3
	redtrackBanned  = 4
)

func readRedtrackList[T any](d *migrateFiles, base string) ([]T, bool, error) {
	files, err := d.read(base, "json")
	if err != nil || len(files) == 0 {
		return nil, false, err
	}
	what := "RedTrack's answer to GET /" + base
	var out []T
	total := -1
	for _, f := range files {
		var rows []json.RawMessage
		if f.data[0] == '[' {
			if err := decodeOneJSON(f.data, &rows); err != nil {
				return nil, false, d.notAnswer(f, what, err)
			}
			if base == "networks" && len(rows) == 100 && len(files) == 1 {
				return nil, false, validationError("%s holds exactly 100 networks, and without a page RedTrack answers only the first 100", f.name).
					WithHint("Save the list with total=true and per=1000, which says how many there are.")
			}
		} else {
			var answer struct {
				Items *[]json.RawMessage `json:"items"`
				Total *int               `json:"total"`
			}
			if err := decodeOneJSON(f.data, &answer); err != nil {
				return nil, false, d.notAnswer(f, what, err)
			}
			if answer.Items == nil || answer.Total == nil {
				return nil, false, d.notAnswer(f, what+": it is no list and has no items and total", nil)
			}
			rows, total = *answer.Items, *answer.Total
		}
		page, err := decodeMigrateRows[T](f, rows)
		if err != nil {
			return nil, false, err
		}
		out = append(out, page...)
	}
	if total >= 0 && total != len(out) {
		return nil, false, validationError("RedTrack has %d %s and the files hold %d", total, base, len(out)).
			WithHint("Save every page: %s-1.json for page=1, %s-2.json for page=2 and on, with total=true and per=1000. If the account changed in between, save them all again.", base, base)
	}
	return out, true, nil
}

func readRedtrack(d *migrateFiles, given map[string]string) (*foreignSetup, error) {
	s := &foreignSetup{tool: "RedTrack", tokens: redtrackTokens()}
	networks, a, err := readRedtrackList[redtrackNetwork](d, "networks")
	if err != nil {
		return nil, err
	}
	sources, b, err := readRedtrackList[redtrackSource](d, "sources")
	if err != nil {
		return nil, err
	}
	offers, c, err := readRedtrackList[redtrackOffer](d, "offers")
	if err != nil {
		return nil, err
	}
	landings, e, err := readRedtrackList[redtrackLanding](d, "landings")
	if err != nil {
		return nil, err
	}
	campaigns, g, err := readRedtrackList[redtrackCampaign](d, "campaigns")
	if err != nil {
		return nil, err
	}
	if !a && !b && !c && !e && !g {
		return nil, d.missing("offers.json", "landings.json", "networks.json", "sources.json", "campaigns.json")
	}
	currency := map[string]string{}
	for _, n := range networks {
		currency[n.ID] = strings.ToUpper(n.Currency)
		s.networks = append(s.networks, foreignNetwork{id: n.ID, name: n.Title, subidMacro: n.ClickID, amountMacro: n.Sum, gone: n.Status == "inactive"})
	}
	for _, src := range sources {
		fs := foreignSource{id: src.ID, name: src.Title, postbackURL: src.PostbackURL, gone: src.Status == "inactive", variables: map[int]foreignVariable{},
			clickID: foreignVariable{"Click ID", "ref_id", src.RefID}, cost: foreignVariable{"Cost", "cost", src.CostID}}
		for i, sub := range src.Subs {
			key := fmt.Sprintf("sub%d", i+1)
			fs.variables[i+1] = foreignVariable{firstText(sub.Hint, sub.Alias, key), firstText(sub.Alias, key), sub.Value}
		}
		s.sources = append(s.sources, fs)
	}
	for _, o := range offers {
		if o.Status == redtrackDeleted {
			continue
		}
		s.offers = append(s.offers, foreignOffer{id: o.ID, name: o.Title, url: o.URL, networkID: o.ProgramID,
			payout: json.Number(o.Payment.Amount), currency: currency[o.ProgramID], paused: o.Status == redtrackPaused})
		if o.Cap > 0 || o.ClickCap > 0 || o.PerUser > 0 {
			s.note("offer", o.Title, "It has a cap in RedTrack. Caps are not carried over: nothing here moves visitors away when it is reached.")
		}
	}
	for _, l := range landings {
		s.landers = append(s.landers, foreignLander{id: l.ID, name: l.Title, url: l.URL})
	}
	for _, c := range campaigns {
		switch c.Status {
		case redtrackDeleted:
			continue
		case redtrackPaused:
			s.note("campaign", c.Title, "It is paused in RedTrack. Its tracking link was made and works as soon as something sends visitors to it.")
		case redtrackBanned:
			s.campaigns = append(s.campaigns, foreignCampaign{id: c.ID, name: c.Title, refused: "RedTrack has banned it"})
			continue
		}
		s.campaigns = append(s.campaigns, s.redtrackCampaign(c))
	}
	return s, nil
}

func (s *foreignSetup) redtrackCampaign(c redtrackCampaign) foreignCampaign {
	out := foreignCampaign{id: c.ID, name: c.Title, sourceID: c.SourceID}
	switch c.CostModel {
	case "CPC":
		out.costKind, out.cost = "cpc", json.Number(c.CPC)
	case "", "-", "DoNotTrack":
	default:
		s.note("campaign", c.Title, "Its cost model in RedTrack is %s, which was not carried over: no cost was set. Import the spend with `p202 spend import`, or set a cost on the tracking link.", c.CostModel)
	}
	if c.Streams == nil || len(*c.Streams) == 0 {
		out.refused = "the file does not say where it sends visitors: it has no funnels"
		return out
	}
	var filtered []foreignRule
	for i, st := range *c.Streams {
		name := firstText(st.Stream.Title, fmt.Sprintf("Funnel %d", i+1))
		weight, ok := st.Weight.weight()
		if !ok {
			out.refused = fmt.Sprintf("the funnel %s has no weight that reads (%q)", name, st.Weight)
			return out
		}
		if weight.Sign() == 0 {
			continue
		}
		if len(st.Stream.Prelandings) > 0 {
			out.refused = "the funnel " + name + " leads through more than one page before the offer"
			return out
		}
		path := foreignPath{weight: weight}
		var why string
		if path.landers, why = redtrackShares(st.Stream.Landings, "a landing page", "the funnel "+name); why == "" {
			path.offers, why = redtrackShares(st.Stream.Offers, "an offer", "the funnel "+name)
		}
		if why == "" && len(path.offers) == 0 {
			why = "the funnel " + name + " has no offer that gets visitors"
		}
		if why == "" && len(st.Stream.Landings) > 0 && len(path.landers) == 0 {
			why = "every landing page of the funnel " + name + " has the weight 0"
		}
		if why != "" {
			out.refused = why
			return out
		}
		if st.Optimization.Enabled {
			s.note("campaign", c.Title, "RedTrack moves the weights of the funnel %q by itself. They stay as they are here.", name)
		}
		criteria, why := redtrackCriteria(st.Stream.Filters)
		switch {
		case why != "":
			s.note("campaign", c.Title, "The funnel %q was left out: %s. Its visitors go where the rest go until you add it with `p202 rotator set-rules`.", name, why)
		case len(criteria) == 0:
			out.paths = append(out.paths, path)
		default:
			filtered = append(filtered, foreignRule{name, criteria, []foreignPath{path}})
		}
	}
	if len(filtered) > maxFilteredPaths {
		out.refused = fmt.Sprintf("it has %d funnels with filters, and up to %d can be carried over", len(filtered), maxFilteredPaths)
		return out
	}
	out.rules = combineFiltered(filtered, out.paths)
	if len(out.paths) == 0 {
		if len(out.rules) == 0 {
			out.refused = "none of its funnels could be carried over"
			return out
		}
		out.needsFallback = true
	}
	return out
}

func redtrackShares(list []redtrackShare, what, where string) ([]foreignShare, string) {
	var out []foreignShare
	for _, m := range list {
		share, why := shareOf(m.ID, m.Weight, what, where)
		if why != "" {
			return nil, why
		}
		if share.weight.Sign() == 0 {
			continue
		}
		if criteria, why := redtrackCriteria(m.Filters); why != "" || len(criteria) > 0 {
			return nil, fmt.Sprintf("%s of %s (%s) has filters of its own", what, where, firstText(m.Name, m.ID))
		}
		out = append(out, share)
	}
	return out, ""
}

// redtrackCriteria reads the filters that are on. Every kind is in the answer whether it is or not.
func redtrackCriteria(filters map[string]json.RawMessage) ([]foreignCriterion, string) {
	kinds := make([]string, 0, len(filters))
	for k := range filters {
		kinds = append(kinds, k)
	}
	sort.Strings(kinds)
	var out []foreignCriterion
	var other []string
	for _, k := range kinds {
		var on struct {
			Active bool `json:"active"`
		}
		if string(filters[k]) == "null" {
			continue
		}
		if err := json.Unmarshal(filters[k], &on); err != nil {
			return nil, fmt.Sprintf("its %s filter does not read (%v)", k, err)
		}
		if !on.Active {
			continue
		}
		if k != "country" && k != "device_type" {
			other = append(other, strings.ReplaceAll(k, "_", " "))
			continue
		}
		var f redtrackFilter
		if err := json.Unmarshal(filters[k], &f); err != nil {
			return nil, fmt.Sprintf("its %s filter does not read (%v)", k, err)
		}
		kind := "device"
		if k == "country" {
			kind = "country"
			if f.Comparison == "CONTAINS" {
				return nil, "its country filter matches parts of names"
			}
		}
		one, why := matchingCriterion(kind, f.Exclude, f.Values)
		if why != "" {
			return nil, why
		}
		out = append(out, one)
	}
	if len(other) > 0 {
		return nil, "it goes by " + strings.Join(other, ", ") + ", and only country and device are carried over"
	}
	return out, ""
}
