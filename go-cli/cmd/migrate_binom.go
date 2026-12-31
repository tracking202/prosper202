package cmd

import (
	"encoding/json"
	"fmt"
	"math/big"
	"sort"
	"strings"
)

// Binom: the lists the tracker's own API answers. Binom documents what its API takes and not what
// it answers, so the fields are looked for under the names it takes them by, a list that lacks one
// is refused with the names it does have, and --field says which one to read.

func binomTokens() foreignTokens {
	t := foreignTokens{clickID: "clickid", known: map[string]string{
		"clickid": "subid", "externalid": "c1", "country": "country_code", "city": "city", "t1": "c2", "t2": "c3", "t3": "c4", "device_name": "",
	}}
	for i := 4; i <= 30; i++ {
		t.known[fmt.Sprintf("t%d", i)] = ""
	}
	return t
}

// binomFields are the fields read of each list, and whether one has to be there.
var binomFields = map[string][]struct {
	name     string
	required bool
}{
	"networks":  {{"id", true}, {"name", true}, {"status", false}},
	"sources":   {{"id", true}, {"name", true}, {"postback_url", false}, {"tokens_list", false}, {"e_value", false}, {"c_value", false}, {"status", false}},
	"offers":    {{"id", true}, {"name", true}, {"url", true}, {"network", true}, {"payout", true}, {"auto_payout", false}, {"status", false}},
	"landings":  {{"id", true}, {"name", true}, {"url", true}, {"status", false}},
	"campaigns": {{"id", true}, {"name", true}, {"sources_id", true}, {"routing", true}, {"cpc", false}, {"is_cpm", false}, {"is_cpa", false}, {"auto_cpc", false}, {"status", false}},
}

type binomRow struct {
	file string
	n    int
	base string
	raw  map[string]json.RawMessage
	as   map[string]string // the file's name for a field
	gone bool
}

func (r binomRow) text(field string) (string, error) {
	raw, ok := r.raw[r.as[field]]
	if !ok {
		return "", nil
	}
	var t jsonText
	if err := json.Unmarshal(raw, &t); err != nil {
		return "", validationError("%s: record %d: %s is neither text nor a number", r.file, r.n, r.as[field]).
			WithHint("Name another field with --field %s.%s=<name>.", r.base, field)
	}
	return string(t), nil
}

// texts reads several fields, the first one that does not read deciding.
func (r binomRow) texts(fields ...string) (map[string]string, error) {
	out := map[string]string{}
	for _, f := range fields {
		v, err := r.text(f)
		if err != nil {
			return nil, err
		}
		out[f] = v
	}
	return out, nil
}

// binomRows is an answer's records: a list, one record, or records under their ids.
func binomRows(d *migrateFiles, f migrateFile, one string) ([]map[string]json.RawMessage, error) {
	var list []map[string]json.RawMessage
	if f.data[0] == '[' {
		if err := decodeOneJSON(f.data, &list); err != nil {
			return nil, d.notAnswer(f, "a list of records", err)
		}
		return list, nil
	}
	var object map[string]json.RawMessage
	if err := decodeOneJSON(f.data, &object); err != nil {
		return nil, d.notAnswer(f, "an answer of Binom's API", err)
	}
	if _, ok := object[one]; ok {
		return []map[string]json.RawMessage{object}, nil
	}
	keys := make([]string, 0, len(object))
	for k := range object {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		var row map[string]json.RawMessage
		if err := json.Unmarshal(object[k], &row); err != nil || row == nil {
			return nil, d.notAnswer(f, "a list of records; it is an object with: "+strings.Join(keys, ", "), nil)
		}
		list = append(list, row)
	}
	return list, nil
}

func readBinomList(d *migrateFiles, base string, given map[string]string) ([]binomRow, bool, error) {
	files, err := d.read(base, "json")
	if err != nil || len(files) == 0 {
		return nil, false, err
	}
	as := map[string]string{}
	for _, f := range binomFields[base] {
		as[f.name] = f.name
		if v, ok := given[base+"."+f.name]; ok {
			as[f.name] = v
		}
	}
	var out []binomRow
	for _, f := range files {
		rows, err := binomRows(d, f, as["name"])
		if err != nil {
			return nil, false, err
		}
		for i, raw := range rows {
			for _, field := range binomFields[base] {
				_, there := raw[as[field.name]]
				_, named := given[base+"."+field.name]
				if there || (!field.required && !named) || as[field.name] == "none" {
					continue
				}
				have := make([]string, 0, len(raw))
				for k := range raw {
					have = append(have, k)
				}
				sort.Strings(have)
				return nil, false, validationError("%s: record %d has no %q; it has: %s", f.name, i+1, as[field.name], strings.Join(have, ", ")).
					WithHint("Binom does not document its answers. Say which field holds it with --field %s.%s=<name>, or --field %s.%s=none to go without.",
						base, field.name, base, field.name)
			}
			out = append(out, binomRow{file: f.name, n: i + 1, base: base, raw: raw, as: as})
		}
	}
	return out, true, nil
}

func readBinom(d *migrateFiles, given map[string]string) (*foreignSetup, error) {
	s := &foreignSetup{tool: "Binom", tokens: binomTokens()}
	lists := map[string][]binomRow{}
	any := false
	for _, base := range []string{"networks", "sources", "offers", "landings", "campaigns"} {
		rows, there, err := readBinomList(d, base, given)
		if err != nil {
			return nil, err
		}
		any = any || there
		for _, r := range rows {
			status, err := r.text("status")
			if err != nil {
				return nil, err
			}
			// 0 is deleted: "status: 0 | 1" of its API's edit calls.
			r.gone = status == "0"
			if !r.gone || base == "networks" || base == "sources" {
				lists[base] = append(lists[base], r)
			}
		}
	}
	if !any {
		return nil, d.missing("offers.json", "landings.json", "networks.json", "sources.json", "campaigns.json")
	}
	for _, r := range lists["networks"] {
		v, err := r.texts("id", "name")
		if err != nil {
			return nil, err
		}
		s.networks = append(s.networks, foreignNetwork{id: v["id"], name: v["name"], gone: r.gone})
	}
	for _, r := range lists["sources"] {
		src, err := binomSource(r)
		if err != nil {
			return nil, err
		}
		s.sources = append(s.sources, src)
	}
	for _, r := range lists["offers"] {
		v, err := r.texts("id", "name", "url", "network", "payout", "auto_payout")
		if err != nil {
			return nil, err
		}
		o := foreignOffer{id: v["id"], name: v["name"], url: v["url"], networkID: binomID(v["network"])}
		if v["auto_payout"] != "1" {
			o.payout = json.Number(v["payout"])
		}
		s.offers = append(s.offers, o)
	}
	for _, r := range lists["landings"] {
		v, err := r.texts("id", "name", "url")
		if err != nil {
			return nil, err
		}
		s.landers = append(s.landers, foreignLander{id: v["id"], name: v["name"], url: v["url"]})
	}
	for _, r := range lists["campaigns"] {
		c, err := s.binomCampaign(r)
		if err != nil {
			return nil, err
		}
		s.campaigns = append(s.campaigns, c)
	}
	return s, nil
}

// binomID is an id Binom writes as 0 when there is none.
func binomID(v string) string {
	if v == "0" || v == "-1" {
		return ""
	}
	return v
}

func binomSource(r binomRow) (foreignSource, error) {
	v, err := r.texts("id", "name", "postback_url", "e_value", "c_value")
	if err != nil {
		return foreignSource{}, err
	}
	src := foreignSource{id: v["id"], name: v["name"], postbackURL: v["postback_url"], gone: r.gone, variables: map[int]foreignVariable{},
		clickID: foreignVariable{"Click ID", "external_id", v["e_value"]}, cost: foreignVariable{"Cost", "cost", v["c_value"]}}
	raw, ok := r.raw[r.as["tokens_list"]]
	if !ok || string(raw) == "null" {
		return src, nil
	}
	var tokens []struct {
		Name  jsonText `json:"name"`
		Field jsonText `json:"field"`
		Val   jsonText `json:"val"`
	}
	if err := json.Unmarshal(raw, &tokens); err != nil {
		return src, validationError("%s: record %d: its tokens do not read: %v", r.file, r.n, err).
			WithHint("Each needs a name, a field and a val. --field sources.tokens_list=none goes without them.")
	}
	for i, t := range tokens {
		src.variables[i+1] = foreignVariable{firstText(string(t.Name), string(t.Field)), string(t.Field), string(t.Val)}
	}
	return src, nil
}

type binomPath struct {
	Name     jsonText     `json:"name"`
	Split    jsonText     `json:"split"`
	Status   jsonText     `json:"status"`
	Landings []binomShare `json:"landings"`
	Offers   []binomShare `json:"offers"`
}

type binomShare struct {
	Type   string   `json:"type"`
	Split  jsonText `json:"split"`
	Status jsonText `json:"status"`
	ID     jsonText `json:"id_t"`
	URL    string   `json:"url"`
}

// binomOff: a path and what is on it are 1 when on, 0 when paused and 3 when deleted.
func binomOff(status jsonText) bool { return status == "0" || status == "3" }

func (s *foreignSetup) binomCampaign(r binomRow) (foreignCampaign, error) {
	v, err := r.texts("id", "name", "sources_id", "cpc", "is_cpm", "is_cpa", "auto_cpc")
	if err != nil {
		return foreignCampaign{}, err
	}
	out := foreignCampaign{id: v["id"], name: v["name"], sourceID: binomID(v["sources_id"])}
	switch {
	case v["is_cpm"] == "1" || v["is_cpa"] == "1":
		s.note("campaign", out.name, "It costs per thousand views or per conversion in Binom, which was not carried over: no cost was set. Import the spend with `p202 spend import`, or set a cost on the tracking link.")
	case v["auto_cpc"] == "1":
		out.costKind = "link"
	case v["cpc"] != "":
		out.costKind, out.cost = "cpc", json.Number(v["cpc"])
	}
	raw, ok := r.raw[r.as["routing"]]
	if !ok {
		out.refused = "the file does not say where it sends visitors"
		return out, nil
	}
	routing, why := readBinomRouting(raw)
	if why != "" {
		out.refused = why
		return out, nil
	}
	for i, p := range *routing.Paths {
		name := "the path " + firstText(string(p.Name), fmt.Sprintf("Path %d", i+1))
		weight, ok := p.Split.weight()
		if !ok {
			out.refused = fmt.Sprintf("%s has no weight that reads (%q)", name, p.Split)
			return out, nil
		}
		if weight.Sign() == 0 || binomOff(p.Status) {
			continue
		}
		path, why := binomPathOf(p, name, weight)
		if why != "" {
			out.refused = why
			return out, nil
		}
		out.paths = append(out.paths, path...)
	}
	if len(out.paths) == 0 {
		out.refused = "it has no path that gets visitors"
	}
	for i, rule := range routing.Rules {
		s.note("campaign", out.name, "The rule %q was left out: Binom numbers its conditions and does not document the numbers. Its visitors go where the rest go until you add it with `p202 rotator set-rules`.",
			firstText(string(rule.Name), fmt.Sprintf("Rule %d", i+1)))
	}
	return out, nil
}

type binomRouting struct {
	Paths *[]binomPath `json:"paths"`
	Rules []struct {
		Name jsonText `json:"name"`
	} `json:"rules"`
}

func readBinomRouting(raw json.RawMessage) (binomRouting, string) {
	const form = "its routing is not in the form Binom's API takes it (paths, each with landings and offers)"
	var routing binomRouting
	if err := json.Unmarshal(raw, &routing); err != nil {
		return routing, form + ": " + err.Error()
	}
	if routing.Paths == nil {
		return routing, form
	}
	return routing, ""
}

// binomPathOf reads a path. Its landings may name DIRECT, visitors who skip the page: that share
// becomes a path of its own, without a page.
func binomPathOf(p binomPath, name string, weight *big.Rat) ([]foreignPath, string) {
	page := foreignPath{weight: weight}
	direct := new(big.Rat)
	for _, l := range p.Landings {
		share, why := shareOf(string(l.ID), l.Split, "a landing page", name)
		switch {
		case why != "":
			return nil, why
		case share.weight.Sign() == 0 || binomOff(l.Status):
		case l.Type == "DIRECT":
			direct.Add(direct, share.weight)
		case l.Type == "LANDING":
			page.landers = append(page.landers, share)
		default:
			return nil, fmt.Sprintf("%s has a landing page of the kind %q, which this does not know", name, l.Type)
		}
	}
	for _, o := range p.Offers {
		share, why := shareOf(string(o.ID), o.Split, "an offer", name)
		switch {
		case why != "":
			return nil, why
		case share.weight.Sign() == 0 || binomOff(o.Status):
			continue
		case o.Type == "OFFER_DIRECT_URL":
			share.id, share.url = "", o.URL
		case o.Type != "OFFER":
			return nil, fmt.Sprintf("%s has an offer of the kind %q, which this does not know", name, o.Type)
		}
		page.offers = append(page.offers, share)
	}
	if len(page.offers) == 0 {
		return nil, name + " has no offer that gets visitors"
	}
	if len(page.landers) == 0 || direct.Sign() == 0 {
		if len(p.Landings) > 0 && len(page.landers) == 0 && direct.Sign() == 0 {
			return nil, "every landing page of " + name + " is paused or has the weight 0"
		}
		return []foreignPath{page}, ""
	}
	paged := sumShares(page.landers)
	all := new(big.Rat).Add(paged, direct)
	straight := foreignPath{weight: new(big.Rat).Mul(weight, new(big.Rat).Quo(direct, all)), offers: page.offers}
	page.weight = new(big.Rat).Mul(weight, new(big.Rat).Quo(paged, all))
	return []foreignPath{page, straight}, ""
}
