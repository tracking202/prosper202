package cmd

import (
	"encoding/json"
	"fmt"
	"sort"
	"strings"
)

// Voluum: the lists its API answers (GET /offer, /lander, /campaign, /flow, /affiliate-network,
// /traffic-source), or the CSV files its bulk edit exports for offers, landers and campaigns.

func voluumTokens() foreignTokens {
	t := foreignTokens{clickID: "clickid", known: map[string]string{
		"clickid": "subid", "externalid": "c1", "country": "country_code", "countryname": "country",
		"region": "region", "city": "city", "payout": "payout", "cost": "cpc2",
		"var1": "c2", "var2": "c3", "var3": "c4",
	}}
	for _, name := range strings.Fields("campaign.id campaign.name trafficsource.id trafficsource.name affiliatenetwork.id " +
		"affiliatenetwork.name offer.id offer.name lander.id lander.name flow.id flow.name path.id path.name device devicename " +
		"brand model browser browserversion os osversion isp connection.type carrier ip referrer referrerdomain language " +
		"transaction.id useragent trackingdomain var4 var5 var6 var7 var8 var9 var10") {
		t.known[name] = ""
	}
	return t
}

type voluumRef struct {
	ID string `json:"id"`
}

type voluumVariable struct {
	Index       int    `json:"index"`
	Name        string `json:"name"`
	Parameter   string `json:"parameter"`
	Placeholder string `json:"placeholder"`
}

type voluumNetwork struct {
	ID           string `json:"id"`
	Name         string `json:"name"`
	Deleted      bool   `json:"deleted"`
	CurrencyCode string `json:"currencyCode"`
	Append       bool   `json:"appendClickIdToOfferUrl"`
	ClickParam   string `json:"offerUrlClickIdParameter"`
	ClickMacro   string `json:"postbackClickIdToken"`
	PayoutMacro  string `json:"postbackPayoutToken"`
}

type voluumSource struct {
	ID          string           `json:"id"`
	Name        string           `json:"name"`
	Deleted     bool             `json:"deleted"`
	ClickID     *voluumVariable  `json:"clickIdVariable"`
	Cost        *voluumVariable  `json:"costVariable"`
	Variables   []voluumVariable `json:"customVariables"`
	PostbackURL string           `json:"postbackUrl"`
}

type voluumOffer struct {
	ID           string    `json:"id"`
	Name         string    `json:"name"`
	NamePostfix  string    `json:"namePostfix"`
	URL          string    `json:"url"`
	Deleted      bool      `json:"deleted"`
	Network      voluumRef `json:"affiliateNetwork"`
	CurrencyCode string    `json:"currencyCode"`
	Payout       struct {
		Type       string            `json:"type"`
		Value      jsonText          `json:"value"`
		GeoPayouts []json.RawMessage `json:"geoPayouts"`
	} `json:"payout"`
	Cap map[string]json.RawMessage `json:"capConfiguration"`
}

type voluumLander struct {
	ID             string `json:"id"`
	Name           string `json:"name"`
	NamePostfix    string `json:"namePostfix"`
	URL            string `json:"url"`
	Deleted        bool   `json:"deleted"`
	NumberOfOffers int    `json:"numberOfOffers"`
}

type voluumPath struct {
	Name      string   `json:"name"`
	Active    *bool    `json:"active"`
	Weight    jsonText `json:"weight"`
	Listicle  bool     `json:"listicle"`
	Optimized bool     `json:"autoOptimized"`
	Smart     bool     `json:"smartRotation"`
	Landers   []struct {
		Lander     voluumRef         `json:"lander"`
		Weight     jsonText          `json:"weight"`
		Sublanders []json.RawMessage `json:"sublanders"`
	} `json:"landers"`
	Offers []struct {
		Offer  voluumRef `json:"offer"`
		Weight jsonText  `json:"weight"`
	} `json:"offers"`
}

type voluumFlow struct {
	ID       string       `json:"id"`
	Name     string       `json:"name"`
	Deleted  bool         `json:"deleted"`
	Defaults []voluumPath `json:"defaultPaths"`
	Smart    bool         `json:"defaultPathsSmartRotation"`
	Groups   []struct {
		Name       string                     `json:"name"`
		Active     bool                       `json:"active"`
		Smart      bool                       `json:"smartRotation"`
		Conditions map[string]json.RawMessage `json:"conditions"`
		Paths      []voluumPath               `json:"paths"`
	} `json:"conditionalPathsGroups"`
}

type voluumCampaign struct {
	ID          string    `json:"id"`
	Name        string    `json:"name"`
	NamePostfix string    `json:"namePostfix"`
	Deleted     bool      `json:"deleted"`
	Source      voluumRef `json:"trafficSource"`
	CostModel   struct {
		Type  string   `json:"type"`
		Value jsonText `json:"value"`
	} `json:"costModel"`
	Target struct {
		Flow        *voluumRef      `json:"flow"`
		InlineFlow  *voluumFlow     `json:"inlineFlow"`
		Listicle    json.RawMessage `json:"listicle"`
		RedirectURL *struct {
			URL string `json:"url"`
		} `json:"redirectUrl"`
	} `json:"redirectTarget"`
	flowUnknown bool
}

// readVoluumList reads a list's pages: {"offers": [...], "nextId": "..."}.
func readVoluumList[T any](d *migrateFiles, base, key string) ([]T, bool, error) {
	files, err := d.read(base, "json")
	if err != nil || len(files) == 0 {
		return nil, false, err
	}
	var out []T
	next := ""
	for _, f := range files {
		var answer map[string]json.RawMessage
		if err := decodeOneJSON(f.data, &answer); err != nil {
			return nil, false, d.notAnswer(f, "Voluum's answer to GET /"+strings.TrimSuffix(base, "s"), err)
		}
		var rows []json.RawMessage
		if raw, ok := answer[key]; !ok {
			return nil, false, d.notAnswer(f, fmt.Sprintf("Voluum's answer: it has no %q list", key), nil)
		} else if err := json.Unmarshal(raw, &rows); err != nil {
			return nil, false, d.notAnswer(f, fmt.Sprintf("Voluum's answer: its %q is not a list", key), err)
		}
		next = ""
		if raw, ok := answer["nextId"]; ok {
			var id *string
			if err := json.Unmarshal(raw, &id); err != nil {
				return nil, false, d.notAnswer(f, "Voluum's answer: its nextId does not read", err)
			}
			if id != nil {
				next = *id
			}
		}
		page, err := decodeMigrateRows[T](f, rows)
		if err != nil {
			return nil, false, err
		}
		out = append(out, page...)
	}
	if next != "" {
		last := files[len(files)-1].name
		return nil, false, validationError("%s says there is another page (nextId %s) and it is not in the directory", last, next).
			WithHint("Ask Voluum without `limit`, which answers the whole list, or save the page after it as %s-%d.json.", base, len(files)+1)
	}
	return out, true, nil
}

func readVoluum(d *migrateFiles, _ map[string]string) (*foreignSetup, error) {
	s := &foreignSetup{tool: "Voluum", tokens: voluumTokens()}
	networks, haveNetworks, err := readVoluumList[voluumNetwork](d, "affiliate-networks", "affiliateNetworks")
	if err != nil {
		return nil, err
	}
	sources, haveSources, err := readVoluumList[voluumSource](d, "traffic-sources", "trafficSources")
	if err != nil {
		return nil, err
	}
	offers, haveOffers, err := readVoluumList[voluumOffer](d, "offers", "offers")
	if err != nil {
		return nil, err
	}
	landers, haveLanders, err := readVoluumList[voluumLander](d, "landers", "landers")
	if err != nil {
		return nil, err
	}
	campaigns, haveCampaigns, err := readVoluumList[voluumCampaign](d, "campaigns", "campaigns")
	if err != nil {
		return nil, err
	}
	flows, haveFlows, err := readVoluumList[voluumFlow](d, "flows", "flows")
	if err != nil {
		return nil, err
	}
	for _, c := range []struct {
		base string
		json *bool
		read func(migrateFile) error
	}{
		{"offers", &haveOffers, func(f migrateFile) error { return voluumOffersCSV(f, &offers) }},
		{"landers", &haveLanders, func(f migrateFile) error { return voluumLandersCSV(f, &landers) }},
		{"campaigns", &haveCampaigns, func(f migrateFile) error { return voluumCampaignsCSV(f, &campaigns) }},
	} {
		files, err := d.read(c.base, "csv")
		if err != nil {
			return nil, err
		}
		if len(files) > 0 && *c.json {
			return nil, validationError("%s has both %s.json and %s", d.dir, c.base, files[0].name).
				WithHint("Keep one: the JSON says more (names, networks and paths), so move the CSV file away.")
		}
		for _, f := range files {
			if err := c.read(f); err != nil {
				return nil, err
			}
			*c.json = true
		}
	}
	if !haveOffers && !haveLanders && !haveCampaigns && !haveNetworks && !haveSources {
		return nil, d.missing("offers", "landers", "campaigns", "flows", "affiliate-networks", "traffic-sources")
	}

	for _, n := range networks {
		fn := foreignNetwork{id: n.ID, name: n.Name, subidMacro: n.ClickMacro, amountMacro: n.PayoutMacro, gone: n.Deleted}
		if n.Append {
			fn.clickParam = n.ClickParam
		}
		s.networks = append(s.networks, fn)
	}
	for _, src := range sources {
		fs := foreignSource{id: src.ID, name: src.Name, postbackURL: src.PostbackURL, gone: src.Deleted, variables: map[int]foreignVariable{}}
		if v := src.ClickID; v != nil {
			fs.clickID = foreignVariable{"Click ID", v.Parameter, v.Placeholder}
		}
		if v := src.Cost; v != nil {
			fs.cost = foreignVariable{"Cost", v.Parameter, v.Placeholder}
		}
		for i, v := range src.Variables {
			at := v.Index
			if at <= 0 {
				at = i + 1
			}
			fs.variables[at] = foreignVariable{v.Name, v.Parameter, v.Placeholder}
		}
		s.sources = append(s.sources, fs)
	}
	for _, o := range offers {
		if o.Deleted {
			continue
		}
		name := firstText(o.NamePostfix, o.Name)
		fo := foreignOffer{id: o.ID, name: name, url: o.URL, networkID: o.Network.ID, currency: strings.ToUpper(o.CurrencyCode)}
		if fo.currency == "" {
			for _, n := range networks {
				if n.ID == o.Network.ID {
					fo.currency = strings.ToUpper(n.CurrencyCode)
				}
			}
		}
		if o.Payout.Value != "" && o.Payout.Type != "AUTO" {
			fo.payout = json.Number(o.Payout.Value)
		}
		if len(o.Payout.GeoPayouts) > 0 {
			s.note("offer", name, "It pays differently by country. A campaign has one payout: %s. A postback that carries the amount records what the network really paid.", firstText(string(fo.payout), "0"))
		}
		if voluumCapped(o.Cap) {
			s.note("offer", name, "It has a conversion cap in Voluum. Caps are not carried over: nothing here moves visitors away when it is reached.")
		}
		s.offers = append(s.offers, fo)
	}
	for _, l := range landers {
		if !l.Deleted {
			s.landers = append(s.landers, foreignLander{l.ID, firstText(l.NamePostfix, l.Name), l.URL, l.NumberOfOffers})
		}
	}
	byID := map[string]*voluumFlow{}
	for i := range flows {
		byID[flows[i].ID] = &flows[i]
	}
	for _, c := range campaigns {
		if !c.Deleted {
			s.campaigns = append(s.campaigns, s.voluumCampaign(c, byID, haveFlows))
		}
	}
	return s, nil
}

func voluumCapped(conf map[string]json.RawMessage) bool {
	var on bool
	return json.Unmarshal(conf["enabled"], &on) == nil && on
}

func firstText(list ...string) string {
	for _, v := range list {
		if v = strings.TrimSpace(v); v != "" {
			return v
		}
	}
	return ""
}

func (s *foreignSetup) voluumCampaign(c voluumCampaign, flows map[string]*voluumFlow, haveFlows bool) foreignCampaign {
	out := foreignCampaign{id: c.ID, name: firstText(c.NamePostfix, c.Name), sourceID: c.Source.ID}
	switch c.CostModel.Type {
	case "CPC":
		out.costKind, out.cost = "cpc", json.Number(c.CostModel.Value)
	case "CPA":
		out.costKind, out.cost = "cpa", json.Number(c.CostModel.Value)
	case "AUTO":
		out.costKind = "link"
	case "", "NOT_TRACKED":
	default:
		s.note("campaign", out.name, "Its cost in Voluum is %s %s, which a tracking link cannot hold, so no cost was set. Import the spend with `p202 spend import`.", c.CostModel.Type, c.CostModel.Value)
	}
	flow := c.Target.InlineFlow
	switch {
	case flow != nil:
	case c.Target.RedirectURL != nil:
		out.paths = []foreignPath{{weight: ratOne(), offers: []foreignShare{{url: c.Target.RedirectURL.URL, weight: ratOne()}}}}
		return out
	case c.Target.Flow != nil && c.Target.Flow.ID != "":
		if flow = flows[c.Target.Flow.ID]; flow == nil {
			out.refused = "it uses the flow " + c.Target.Flow.ID + ", which flows.json does not have"
			if !haveFlows {
				out.refused = "it uses a flow and there is no flows.json: save GET /flow as well"
			}
			return out
		}
	case len(c.Target.Listicle) > 0 && string(c.Target.Listicle) != "null":
		out.refused = "it is a listicle, which has no counterpart here"
		return out
	default:
		out.refused = "the file does not say where it sends visitors"
		if c.flowUnknown {
			out.refused = "the CSV file gives it no flow (it has its own paths, which only the API's campaigns.json holds)"
		}
		return out
	}
	if flow.Smart {
		s.note("campaign", out.name, "Voluum moves its weights by itself. The weights in the file were carried over, and they stay as they are here.")
	}
	out.paths, out.refused = s.voluumPaths(out.name, flow.Defaults)
	if out.refused != "" {
		return out
	}
	if len(out.paths) == 0 {
		out.refused = "it has no active default path"
		return out
	}
	for i, g := range flow.Groups {
		name := firstText(g.Name, fmt.Sprintf("Rule %d", i+1))
		if !g.Active {
			s.note("campaign", out.name, "The rule %q is off in Voluum and was left out.", name)
			continue
		}
		criteria, why := voluumCriteria(g.Conditions)
		if why != "" {
			s.note("campaign", out.name, "The rule %q was left out: %s. Its visitors go where the rest go until you add it with `p202 rotator set-rules`.", name, why)
			continue
		}
		paths, why := s.voluumPaths(out.name, g.Paths)
		if why != "" {
			out.refused = "the rule " + name + ": " + why
			return out
		}
		if len(paths) == 0 {
			s.note("campaign", out.name, "The rule %q has no active path and was left out.", name)
			continue
		}
		if g.Smart {
			s.note("campaign", out.name, "Voluum moves the weights of the rule %q by itself. They stay as they are here.", name)
		}
		out.rules = append(out.rules, foreignRule{name, criteria, paths})
	}
	return out
}

// voluumCriteria reads a rule's conditions, all of which have to hold.
func voluumCriteria(conditions map[string]json.RawMessage) ([]foreignCriterion, string) {
	keys := make([]string, 0, len(conditions))
	for k, raw := range conditions {
		if string(raw) != "null" {
			keys = append(keys, k)
		}
	}
	sort.Strings(keys)
	if len(keys) == 0 {
		return nil, "the file gives it no conditions"
	}
	var out []foreignCriterion
	var other []string
	for _, k := range keys {
		var c struct {
			Countries []struct {
				Code string `json:"code"`
			} `json:"countries"`
			DeviceTypes []string `json:"deviceTypes"`
			Predicate   string   `json:"predicate"`
		}
		if k != "country" && k != "deviceType" {
			other = append(other, k)
			continue
		}
		if err := json.Unmarshal(conditions[k], &c); err != nil {
			return nil, fmt.Sprintf("its %s condition does not read (%v)", k, err)
		}
		if c.Predicate != "MUST_BE" && c.Predicate != "MUST_NOT_BE" {
			return nil, fmt.Sprintf("its %s condition says %q, not MUST_BE or MUST_NOT_BE", k, c.Predicate)
		}
		kind, values := "device", c.DeviceTypes
		if k == "country" {
			kind, values = "country", nil
			for _, cc := range c.Countries {
				values = append(values, cc.Code)
			}
		}
		one, why := matchingCriterion(kind, c.Predicate == "MUST_NOT_BE", values)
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

func (s *foreignSetup) voluumPaths(campaign string, paths []voluumPath) ([]foreignPath, string) {
	var out []foreignPath
	for i, p := range paths {
		name := firstText(p.Name, fmt.Sprintf("Path %d", i+1))
		weight, ok := p.Weight.weight()
		if !ok {
			return nil, fmt.Sprintf("the path %s has no weight that reads (%q)", name, p.Weight)
		}
		if (p.Active != nil && !*p.Active) || weight.Sign() == 0 {
			continue
		}
		if p.Listicle {
			return nil, "the path " + name + " is a listicle, which has no counterpart here"
		}
		if p.Optimized || p.Smart {
			s.note("campaign", campaign, "Voluum moves the weights of the path %q by itself. They stay as they are here.", name)
		}
		fp := foreignPath{weight: weight}
		for _, l := range p.Landers {
			if len(l.Sublanders) > 0 {
				return nil, "the path " + name + " leads through more than one page before the offer"
			}
			share, why := shareOf(l.Lander.ID, l.Weight, "a lander", "the path "+name)
			if why != "" {
				return nil, why
			}
			if share.weight.Sign() > 0 {
				fp.landers = append(fp.landers, share)
			}
		}
		if len(p.Landers) > 0 && len(fp.landers) == 0 {
			return nil, "every lander of the path " + name + " has the weight 0"
		}
		for _, o := range p.Offers {
			share, why := shareOf(o.Offer.ID, o.Weight, "an offer", "the path "+name)
			if why != "" {
				return nil, why
			}
			if share.weight.Sign() > 0 {
				fp.offers = append(fp.offers, share)
			}
		}
		if len(fp.offers) == 0 {
			return nil, "the path " + name + " has no offer that gets visitors"
		}
		out = append(out, fp)
	}
	return out, ""
}

func voluumOffersCSV(f migrateFile, out *[]voluumOffer) error {
	rows, err := readMigrateCSV(f, []string{"offer's id", "offer's name", "offer's url", "affiliate network id", "payout"})
	if err != nil {
		return err
	}
	for _, r := range rows {
		o := voluumOffer{ID: r["offer's id"], Name: r["offer's name"], URL: r["offer's url"], CurrencyCode: r["currency code"]}
		o.Network.ID = r["affiliate network id"]
		o.Payout.Value = jsonText(r["payout"])
		if strings.EqualFold(r["conversion cap enabled"], "true") || strings.EqualFold(r["conversion cap enabled"], "yes") {
			o.Cap = map[string]json.RawMessage{"enabled": json.RawMessage("true")}
		}
		*out = append(*out, o)
	}
	return nil
}

func voluumLandersCSV(f migrateFile, out *[]voluumLander) error {
	rows, err := readMigrateCSV(f, []string{"lander id", "lander's name", "lander's url"})
	if err != nil {
		return err
	}
	for _, r := range rows {
		*out = append(*out, voluumLander{ID: r["lander id"], Name: r["lander's name"], URL: r["lander's url"]})
	}
	return nil
}

func voluumCampaignsCSV(f migrateFile, out *[]voluumCampaign) error {
	rows, err := readMigrateCSV(f, []string{"campaign id", "campaign's name", "traffic source id", "cost model", "cost value", "flow id"})
	if err != nil {
		return err
	}
	for _, r := range rows {
		c := voluumCampaign{ID: r["campaign id"], Name: r["campaign's name"], flowUnknown: true}
		c.Source.ID = r["traffic source id"]
		c.CostModel.Type, c.CostModel.Value = strings.ToUpper(r["cost model"]), jsonText(r["cost value"])
		if id := r["flow id"]; id != "" {
			c.Target.Flow = &voluumRef{ID: id}
		}
		*out = append(*out, c)
	}
	return nil
}
