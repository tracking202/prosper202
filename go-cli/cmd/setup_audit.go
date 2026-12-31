package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"sort"
	"strings"
	"time"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// What an audit finds, worst first.
const (
	auditBreaks = "break" // visitors, clicks or conversions are lost
	auditWarns  = "warn"  // something is not passed or not proven
)

// What became of one check.
const (
	auditChecked = "checked"
	auditPartial = "partial" // some of it was not looked at; reason says what
	auditUnread  = "unread"  // it could not be read; reason says why
	auditSkipped = "skipped" // a flag left it out
)

// auditPageLimit is how many landing pages one run has fetched: the server's limit a minute for a key.
const auditPageLimit = 10

const auditTrackerWorkers = 4

var auditColumns = []string{"severity", "check", "about", "problem", "fix", "clicks_7d"}

// auditFinding is one problem. Clicks are its campaign's or page's of the last
// 7 days: null when they are not known or it belongs to neither.
type auditFinding struct {
	Severity string   `json:"severity"`
	Check    string   `json:"check"`
	Kind     string   `json:"kind"`
	ID       string   `json:"id"`
	IDs      []string `json:"ids,omitempty"` // every record with the problem, when there are several
	About    string   `json:"about"`
	Problem  string   `json:"problem"`
	Fix      string   `json:"fix"`
	Clicks   *int64   `json:"clicks_7d"`
}

type auditCheck struct {
	Status   string `json:"status"`
	LookedAt int    `json:"looked_at"`
	Findings int    `json:"findings"`
	Reason   string `json:"reason,omitempty"`
}

type auditReport struct {
	Data     []auditFinding         `json:"data"`
	Counts   map[string]int         `json:"counts"`
	Checks   map[string]*auditCheck `json:"checks"`
	Complete bool                   `json:"complete"`
}

// auditChecks are the checks in the order a click meets them.
var auditChecks = []string{"traffic", "links", "tokens", "redirectors", "landing_pages", "offers", "offer_hosts", "tracking"}

// auditTraffic is the last 7 days' clicks and conversions by id; nil maps when they could not be read.
type auditTraffic struct {
	clicks, leads map[string]int64
}

func (t auditTraffic) of(id string) *int64 {
	if t.clicks == nil || id == "" || id == "0" {
		return nil
	}
	n := t.clicks[id]
	return &n
}

type setupAudit struct {
	c         *api.Client
	report    auditReport
	campaigns auditTraffic
	pages     auditTraffic
}

func newSetupAudit(c *api.Client) *setupAudit {
	a := &setupAudit{c: c, report: auditReport{Data: []auditFinding{}, Counts: map[string]int{auditBreaks: 0, auditWarns: 0}, Checks: map[string]*auditCheck{}}}
	for _, name := range auditChecks {
		a.report.Checks[name] = &auditCheck{Status: auditChecked}
	}
	return a
}

func (a *setupAudit) find(f auditFinding) {
	a.report.Data = append(a.report.Data, f)
	a.report.Counts[f.Severity]++
	a.report.Checks[f.Check].Findings++
}

// leave says that a check, or part of it, was not made. The first reason stays, unless the check then fails altogether.
func (a *setupAudit) leave(check, status, format string, args ...interface{}) {
	c := a.report.Checks[check]
	if c.Status == auditChecked || (c.Status == auditPartial && status == auditUnread) {
		c.Status, c.Reason = status, fmt.Sprintf(format, args...)
	}
}

// auditGoesOn reports whether err leaves the rest of the audit worth running. A key or server that
// answers nothing fails the command; one refused part is named in the report.
func auditGoesOn(err error) bool {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) || licenceRefusal(err) != nil {
		return false
	}
	return apiErr.Status != http.StatusUnauthorized
}

// unread notes that checks could not be read, or returns the error that ends the command.
func (a *setupAudit) unread(err error, checks ...string) error {
	if !auditGoesOn(err) {
		return err
	}
	for _, check := range checks {
		a.leave(check, auditUnread, "%v", err)
	}
	return nil
}

func (a *setupAudit) traffic(dimension string) (auditTraffic, error) {
	rows, truncated, err := fetchBreakdownRows(a.c, map[string]string{"breakdown": dimension, "period": "last7"}, breakdownReadRows)
	if err != nil {
		var refused *CLIError
		if errors.As(err, &refused) || auditGoesOn(err) {
			a.leave("traffic", auditUnread, "the last 7 days' clicks by %s could not be read (%v), so problems are not ordered by them", dimension, err)
			return auditTraffic{}, nil
		}
		return auditTraffic{}, err
	}
	if truncated {
		a.leave("traffic", auditPartial, "more than %d rows by %s had clicks in the last 7 days, so problems are not ordered by them", breakdownReadRows, dimension)
		return auditTraffic{}, nil
	}
	a.report.Checks["traffic"].LookedAt += len(rows)
	t := auditTraffic{clicks: map[string]int64{}, leads: map[string]int64{}}
	for _, r := range rows {
		id := scalarString(r["id"])
		t.clicks[id] = int64(toFloat(r["total_clicks"]))
		t.leads[id] = int64(toFloat(r["total_leads"]))
	}
	return t, nil
}

func (a *setupAudit) run(timeout time.Duration, network, fetchPages bool) error {
	var err error
	if a.campaigns, err = a.traffic("campaign"); err != nil {
		return err
	}
	if a.pages, err = a.traffic("landing_page"); err != nil {
		return err
	}
	steps := []func() error{
		a.links,
		a.redirectors,
		func() error { return a.landingPages(fetchPages) },
		func() error { return a.offers(timeout, network) },
		a.tracking,
	}
	for _, step := range steps {
		if err := step(); err != nil {
			return err
		}
	}
	rank := map[string]int{auditBreaks: 0, auditWarns: 1}
	clicks := func(f auditFinding) int64 {
		if f.Clicks == nil {
			return -1
		}
		return *f.Clicks
	}
	sort.SliceStable(a.report.Data, func(i, j int) bool {
		x, y := a.report.Data[i], a.report.Data[j]
		if rank[x.Severity] != rank[y.Severity] {
			return rank[x.Severity] < rank[y.Severity]
		}
		return clicks(x) > clicks(y)
	})
	a.report.Complete = true
	for _, c := range a.report.Checks {
		if c.Status != auditChecked {
			a.report.Complete = false
		}
	}
	return nil
}

type auditLink struct {
	id, campaign, account string
	url, params           string
	err                   error
}

// links reads the link each tracker hands an ad platform and has the server check it.
func (a *setupAudit) links() error {
	rows, err := fetchAllRowsWithParams(a.c, "trackers", nil)
	if err != nil {
		return a.unread(err, "links", "tokens")
	}
	links := make([]auditLink, 0, len(rows))
	for _, r := range rows {
		id := scalarString(r["tracker_id"])
		if id == "" {
			return malformedRecord("tracker", "?", errors.New("it has no tracker_id"))
		}
		links = append(links, auditLink{id: id, campaign: scalarString(r["aff_campaign_id"]), account: scalarString(r["ppc_account_id"])})
		if l := &links[len(links)-1]; l.account == "" {
			l.account = "0"
		}
	}
	forEachBounded(len(links), auditTrackerWorkers, func(i int) {
		data, err := a.c.Get("trackers/"+links[i].id+"/url", nil)
		if err != nil {
			links[i].err = err
			return
		}
		var resp struct {
			Data struct {
				DirectURL string `json:"direct_url"`
				Params    string `json:"tracking_params"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &resp); err != nil {
			links[i].err = malformedRecord("tracker", links[i].id, err)
			return
		}
		links[i].url, links[i].params = resp.Data.DirectURL, resp.Data.Params
	})
	var ready []auditLink
	unread := 0
	var why error
	for _, l := range links {
		if l.err != nil {
			if !auditGoesOn(l.err) {
				return fmt.Errorf("reading tracker %s's link: %w", l.id, l.err)
			}
			unread, why = unread+1, l.err
			continue
		}
		if strings.TrimSpace(l.url) == "" {
			a.find(auditFinding{Severity: auditBreaks, Check: "links", Kind: "tracker", ID: l.id, About: "tracker " + l.id,
				Problem: "It has no link: it names no campaign, landing page or redirector that gives one.",
				Fix:     "p202 tracker get " + l.id, Clicks: a.campaigns.of(l.campaign)})
			a.report.Checks["links"].LookedAt++
			continue
		}
		ready = append(ready, l)
	}
	if unread > 0 {
		for _, check := range []string{"links", "tokens"} {
			a.leave(check, auditPartial, "%d of %d trackers' links could not be read (%v)", unread, len(links), why)
		}
	}
	names, err := a.checkLinks(ready)
	if err != nil {
		return a.unread(err, "links", "tokens")
	}
	return a.tokens(ready, names)
}

// auditLinkBatches cuts links so that each request stays under the server's count and size limits.
func auditLinkBatches(links []auditLink) [][]auditLink {
	var batches [][]auditLink
	size := 0
	for _, l := range links {
		// JSON writes a byte as at most six.
		cost := 6*len(l.url) + 3
		if n := len(batches); n == 0 || len(batches[n-1]) == trackingLinkMax || size+cost > trackingLinkRequestMaxBytes-1024 {
			batches, size = append(batches, nil), 0
		}
		batches[len(batches)-1] = append(batches[len(batches)-1], l)
		size += cost
	}
	return batches
}

// checkLinks reports each link's issues, and answers what each tracker's traffic source is called.
func (a *setupAudit) checkLinks(links []auditLink) (map[string]string, error) {
	names := map[string]string{}
	found := map[string]int{} // a problem many links share is one finding
	for _, batch := range auditLinkBatches(links) {
		urls := make([]string, len(batch))
		for i, l := range batch {
			urls[i] = l.url
		}
		data, err := a.c.Post("trackers/check-links", map[string]interface{}{"links": urls})
		if err != nil {
			return nil, err
		}
		var check trackingLinkCheck
		if err := json.Unmarshal(data, &check); err != nil || !trackingLinkCheckAnswers(check, urls) {
			return nil, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: "the server's answer is not a check of the links sent",
				Hint:    "Check the server with `p202 system health`; `p202 tracker check-links <link> --json` shows what it sends."}
		}
		for i, got := range check.Data.Links {
			l := batch[i]
			about := "tracker " + l.id
			if t := got.Tracker; t != nil {
				if t.Campaign != nil && *t.Campaign != "" {
					about += " (" + *t.Campaign + ")"
				}
				if t.TrafficSource != nil {
					names[l.account] = *t.TrafficSource
				}
			}
			clicks := a.campaigns.of(l.campaign)
			a.report.Checks["links"].LookedAt++
			for _, issue := range got.Issues {
				if issue.Severity != auditBreaks && issue.Severity != auditWarns {
					continue
				}
				same := issue.Severity + " " + issue.Text
				if at, ok := found[same]; ok {
					f := &a.report.Data[at]
					f.IDs = append(f.IDs, l.id)
					f.Clicks = moreClicks(f.Clicks, clicks)
					continue
				}
				found[same] = len(a.report.Data)
				a.find(auditFinding{Severity: issue.Severity, Check: "links", Kind: "tracker", ID: l.id, IDs: []string{l.id}, About: about,
					Problem: issue.Text, Fix: "p202 tracker get-url " + l.id, Clicks: clicks})
			}
		}
	}
	for _, at := range found {
		f := &a.report.Data[at]
		if len(f.IDs) == 1 {
			f.IDs = nil
			continue
		}
		f.About = fmt.Sprintf("%d trackers (%s)", len(f.IDs), shortIDs(f.IDs))
	}
	return names, nil
}

// moreClicks is the larger of two counts, where an unknown one is the smaller.
func moreClicks(a, b *int64) *int64 {
	if a == nil || (b != nil && *b > *a) {
		return b
	}
	return a
}

// carriesToken reports whether tracking parameters pass anything of the ad platform's: a value besides the tracker's id.
func carriesToken(params string) (bool, error) {
	values, err := url.ParseQuery(strings.TrimPrefix(params, "?"))
	if err != nil {
		return false, err
	}
	for name, list := range values {
		if name == "t202id" {
			continue
		}
		for _, v := range list {
			if strings.TrimSpace(v) != "" {
				return true, nil
			}
		}
	}
	return false, nil
}

// tokens names the traffic source accounts whose links tell a click's ad, keyword and placement from nothing.
func (a *setupAudit) tokens(links []auditLink, names map[string]string) error {
	type bare struct {
		trackers  []string
		campaigns map[string]bool
	}
	accounts := map[string]*bare{}
	var order []string
	for _, l := range links {
		a.report.Checks["tokens"].LookedAt++
		has, err := carriesToken(l.params)
		if err != nil {
			a.leave("tokens", auditPartial, "tracker %s's parameters could not be read (%v)", l.id, err)
			continue
		}
		if has {
			continue
		}
		if accounts[l.account] == nil {
			accounts[l.account] = &bare{campaigns: map[string]bool{}}
			order = append(order, l.account)
		}
		accounts[l.account].trackers = append(accounts[l.account].trackers, l.id)
		accounts[l.account].campaigns[l.campaign] = true
	}
	for _, id := range order {
		b := accounts[id]
		about, kind := "traffic source account "+id, "ppc_account"
		if id == "0" {
			about, kind, id = "trackers with no traffic source", "tracker", b.trackers[0]
		} else if names[id] != "" {
			about += " (" + names[id] + ")"
		}
		var clicks *int64
		for campaign := range b.campaigns {
			clicks = moreClicks(clicks, a.campaigns.of(campaign))
		}
		var ids []string
		if len(b.trackers) > 1 && kind == "tracker" {
			ids = b.trackers
		}
		which := "Tracker " + b.trackers[0] + "'s link passes"
		if n := len(b.trackers); n > 1 {
			which = fmt.Sprintf("The links of %d trackers (%s) pass", n, shortIDs(b.trackers))
		}
		a.find(auditFinding{Severity: auditWarns, Check: "tokens", Kind: kind, ID: id, IDs: ids, About: about,
			Problem: which + " nothing from the ad platform, so its clicks don't say which ad, keyword or placement they came from.",
			Fix:     "p202 tracker get-url " + b.trackers[0] + " --t202kw '<keyword macro>' --c1 '<ad or placement macro>'", Clicks: clicks})
	}
	return nil
}

func shortIDs(ids []string) string {
	const most = 5
	if len(ids) <= most {
		return strings.Join(ids, ", ")
	}
	return strings.Join(ids[:most], ", ") + ", …"
}

// redirectors names the rules and redirectors that send a visitor nowhere.
func (a *setupAudit) redirectors() error {
	rows, err := fetchAllRowsWithParams(a.c, "rotators", nil)
	if err != nil {
		return a.unread(err, "redirectors")
	}
	for _, r := range rows {
		id := scalarString(r["id"])
		data, err := a.c.Get("rotators/"+id, nil)
		if err != nil {
			if !auditGoesOn(err) {
				return fmt.Errorf("reading redirector %s: %w", id, err)
			}
			a.leave("redirectors", auditPartial, "redirector %s could not be read (%v)", id, err)
			continue
		}
		var full struct {
			Data map[string]interface{} `json:"data"`
		}
		if err := json.Unmarshal(data, &full); err != nil || full.Data == nil {
			return malformedRecord("rotator", id, errors.Join(err, errors.New("it has no data")))
		}
		a.report.Checks["redirectors"].LookedAt++
		for _, f := range redirectorFindings(full.Data) {
			f.Check, f.Kind, f.ID, f.About = "redirectors", "rotator", id, fmt.Sprintf("redirector %s (%v)", id, full.Data["name"])
			f.Fix = "p202 rotator get " + id
			a.find(f)
		}
	}
	return nil
}

// redirectorFindings follows rtr.php: the first active rule a visitor meets, else the default.
func redirectorFindings(d map[string]interface{}) []auditFinding {
	var found []auditFinding
	hasDefault := defaultDest(d) != "(none)"
	rules, _ := d["rules"].([]interface{})
	active, everyone := 0, false
	for _, item := range rules {
		r, _ := item.(map[string]interface{})
		if toFloat(r["status"]) != 1 {
			continue
		}
		active++
		if everyone {
			found = append(found, auditFinding{Severity: auditWarns,
				Problem: fmt.Sprintf("Rule %q is never reached: a rule before it takes every visitor.", r["rule_name"])})
			continue
		}
		if to, _ := r["redirects"].([]interface{}); len(to) == 0 {
			found = append(found, auditFinding{Severity: auditWarns,
				Problem: fmt.Sprintf("Rule %q has nowhere to send the visitors it matches, so they go on to the next rule or the default.", r["rule_name"])})
			continue
		}
		everyone = ruleTakesEveryone(r)
	}
	switch {
	case hasDefault || everyone:
	case active == 0:
		found = append(found, auditFinding{Severity: auditBreaks, Problem: "It has no active rule and no default, so every visitor is dropped."})
	default:
		found = append(found, auditFinding{Severity: auditBreaks, Problem: "It has no default, so a visitor no rule matches is dropped."})
	}
	return found
}

// ruleTakesEveryone reports whether each criterion of the rule matches any visitor; a rule with none does.
func ruleTakesEveryone(rule map[string]interface{}) bool {
	criteria, _ := rule["criteria"].([]interface{})
	for _, item := range criteria {
		c, _ := item.(map[string]interface{})
		value, _ := c["value"].(string)
		if !criterionMatchesEveryone(criterionValues(value)) {
			return false
		}
	}
	return true
}

type auditLander struct{ id, name string }

// landingPages has the server look for the tracking code on the pages no click was recorded on: a recorded click is the proof on the others.
func (a *setupAudit) landingPages(fetch bool) error {
	const check = "landing_pages"
	if !fetch {
		a.leave(check, auditSkipped, "--skip-pages left it out")
		return nil
	}
	rows, err := fetchAllRowsWithParams(a.c, "landing-pages", nil)
	if err != nil {
		return a.unread(err, check)
	}
	var quiet []auditLander
	for _, r := range rows {
		id := scalarString(r["landing_page_id"])
		if n := a.pages.of(id); n != nil && *n > 0 {
			a.report.Checks[check].LookedAt++
			continue
		}
		name, _ := r["landing_page_nickname"].(string)
		quiet = append(quiet, auditLander{id, name})
	}
	// The newest page is the one about to be sent traffic.
	sort.SliceStable(quiet, func(i, j int) bool { return toFloat(quiet[i].id) > toFloat(quiet[j].id) })
	for i, p := range quiet {
		if i == auditPageLimit {
			a.leavePages(quiet[i:], fmt.Sprintf("the server fetches %d pages a minute for a key", auditPageLimit))
			return nil
		}
		data, err := a.c.Post("landing-pages/"+p.id+"/check", nil)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == http.StatusTooManyRequests {
				a.leavePages(quiet[i:], "this key's pages for the minute are used up")
				return nil
			}
			if err := a.unread(err, check); err != nil {
				return err
			}
			continue
		}
		var got struct {
			Data struct {
				Status  string `json:"status"`
				Message string `json:"message"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &got); err != nil || got.Data.Status == "" {
			return malformedRecord("landing-page", p.id, errors.Join(err, errors.New("it has no status")))
		}
		a.report.Checks[check].LookedAt++
		severity, fix := auditBreaks, "p202 landing-page code "+p.id
		switch got.Data.Status {
		case "present", "legacy":
			continue
		case "mixed":
			severity = auditWarns
		case "error":
			severity, fix = auditWarns, "p202 landing-page check "+p.id
		}
		a.find(auditFinding{Severity: severity, Check: check, Kind: "landing_page", ID: p.id,
			About: fmt.Sprintf("landing page %s (%s)", p.id, p.name), Problem: got.Data.Message,
			Fix: fix, Clicks: a.pages.of(p.id)})
	}
	return nil
}

func (a *setupAudit) leavePages(left []auditLander, why string) {
	ids := make([]string, len(left))
	for i, p := range left {
		ids[i] = p.id
	}
	a.leave("landing_pages", auditPartial, "%d landing pages with no click in 7 days were not fetched (%s), since %s: run `p202 landing-page check <id>` for each",
		len(left), shortIDs(ids), why)
}

// sendsClickID reports whether a URL carries the click's id: [[subid]], or [[t202ref]], filled with the same number.
func sendsClickID(offer string) bool {
	return containsFold(offer, "[[subid]]") || containsFold(offer, "[[t202ref]]")
}

// offers names the live campaigns whose offer URL cannot bring a conversion back, and the offer hosts that are down.
func (a *setupAudit) offers(timeout time.Duration, network bool) error {
	rows, err := fetchAllRowsWithParams(a.c, "campaigns", nil)
	if err != nil {
		return a.unread(err, "offers", "offer_hosts")
	}
	var live []urlCheck
	for _, r := range rows {
		slots := campaignURLFields[:1]
		if toFloat(r["aff_campaign_rotate"]) != 0 {
			slots = campaignURLFields
		}
		checks := planURLChecks([]map[string]interface{}{r}, slots, "", nil)
		live = append(live, checks...)
		id := scalarString(r["aff_campaign_id"])
		a.report.Checks["offers"].LookedAt++
		about := fmt.Sprintf("campaign %s (%v)", id, r["aff_campaign_name"])
		if len(checks) == 0 {
			a.find(auditFinding{Severity: auditBreaks, Check: "offers", Kind: "campaign", ID: id, About: about,
				Problem: "It has no offer URL, so its visitors have nowhere to go.",
				Fix:     "p202 campaign update " + id + " --aff-campaign-url '<offer link with [[subid]]>'", Clicks: a.campaigns.of(id)})
			continue
		}
		// Its conversions already find their clicks some other way, such as a pixel.
		if a.campaigns.leads[id] > 0 {
			continue
		}
		for _, ch := range checks {
			if sendsClickID(ch.URL) {
				continue
			}
			flag := "--" + strings.ReplaceAll(ch.Field, "_", "-")
			a.find(auditFinding{Severity: auditWarns, Check: "offers", Kind: "campaign", ID: id, About: about,
				Problem: fmt.Sprintf("%s sends no click id, so a postback can't say which click converted. Only a pixel on the thank-you page would count its sales.", flag),
				Fix:     "p202 campaign update " + id + " " + flag + " '<the same link with [[subid]] in the field your network sends back>'", Clicks: a.campaigns.of(id)})
		}
	}
	if !network {
		a.leave("offer_hosts", auditSkipped, "--skip-hosts left it out")
		return nil
	}
	hosts := checkURLHosts(checkURLsNet, live, timeout)
	if why := noWayOut(live); why != "" {
		a.leave("offer_hosts", auditUnread, "none of the %d offer hosts could be reached from this computer (%s), so the trouble may be its own connection", hosts, why)
	}
	for _, ch := range live {
		a.report.Checks["offer_hosts"].LookedAt++
		if ch.Status == urlCheckOK || (ch.Status != urlCheckInvalid && a.report.Checks["offer_hosts"].Status == auditUnread) {
			continue
		}
		flag := "--" + strings.ReplaceAll(ch.Field, "_", "-")
		a.find(auditFinding{Severity: auditBreaks, Check: "offer_hosts", Kind: "campaign", ID: ch.CampaignID,
			About:   fmt.Sprintf("campaign %s (%s)", ch.CampaignID, ch.CampaignName),
			Problem: fmt.Sprintf("%s can't be opened from this computer: %s (%s).", flag, ch.Detail, ch.Status),
			Fix:     "p202 campaign update " + ch.CampaignID + " " + flag + " '<a link that opens>'", Clicks: a.campaigns.of(ch.CampaignID)})
	}
	return nil
}

// noWayOut says why nothing was reached when no answer came back from any host, not even that its name does not exist.
func noWayOut(checks []urlCheck) string {
	why := ""
	for _, ch := range checks {
		switch ch.Status {
		case urlCheckInvalid:
		case urlCheckDNSFailed, urlCheckConnectFailed, urlCheckTimeout:
			if strings.HasPrefix(ch.Detail, noSuchHost) {
				return ""
			}
			why = ch.Detail
		default:
			return ""
		}
	}
	return why
}

// tracking reports what `p202 setup health` says is late, refused or broken.
func (a *setupAudit) tracking() error {
	data, err := a.c.Get(trackingCheckEndpoint, nil)
	if err != nil {
		return a.unread(err, "tracking")
	}
	var health struct {
		Data struct {
			Status string              `json:"status"`
			Checks []trackingCheckStep `json:"checks"`
		} `json:"data"`
	}
	if err := json.Unmarshal(data, &health); err != nil || health.Data.Status == "" {
		return trackingAnswerError(err)
	}
	for _, c := range health.Data.Checks {
		a.report.Checks["tracking"].LookedAt++
		severity := ""
		switch c.Status {
		case "failed":
			severity = auditBreaks
		case "warning":
			severity = auditWarns
		default:
			continue
		}
		fix := "p202 setup check"
		if c.ID == "postback" {
			fix = "p202 conversion inbound-log --outcome refused"
		} else if c.ID == "queue" || c.ID == "cron" {
			fix = "p202 setup health"
		}
		a.find(auditFinding{Severity: severity, Check: "tracking", Kind: "install", ID: c.ID, About: c.ID, Problem: c.Message, Fix: fix})
	}
	return nil
}

func printAudit(w io.Writer, r auditReport) {
	for _, f := range r.Data {
		seen := ""
		if f.Clicks != nil && *f.Clicks > 0 {
			seen = fmt.Sprintf(" [%d clicks in 7 days]", *f.Clicks)
		}
		fmt.Fprintf(w, "%-5s %s%s\n      %s\n      Next: %s\n", strings.ToUpper(f.Severity), f.About, seen, f.Problem, f.Fix)
	}
	if len(r.Data) > 0 {
		fmt.Fprintln(w)
	}
	for _, name := range auditChecks {
		c := r.Checks[name]
		line := fmt.Sprintf("%-13s %-8s looked at %d, found %d", name, c.Status, c.LookedAt, c.Findings)
		if c.Reason != "" {
			line += ". " + c.Reason
		}
		fmt.Fprintln(w, line)
	}
	fmt.Fprintf(w, "\n%d break, %d warn.\n", r.Counts[auditBreaks], r.Counts[auditWarns])
}

var setupAuditCmd = &cobra.Command{
	Use:   "audit",
	Short: "Check the whole tracking setup and list what loses money, worst first",
	Long: "Looks over the account once and lists each problem with the command that shows or fixes it:\n" +
		"  traffic        the last 7 days' clicks, which the order below goes by\n" +
		"  links          each tracker's link, as `p202 tracker check-links` reads it\n" +
		"  tokens         traffic source accounts whose links pass nothing from the ad platform\n" +
		"  redirectors    rules and redirectors that send a visitor nowhere\n" +
		"  landing_pages  tracking code missing from a page no click was recorded on in 7 days\n" +
		"  offers         offer URLs that don't send the click id, on campaigns with no sale in 7 days\n" +
		"  offer_hosts    offer hosts that don't answer, as `p202 campaign check-urls` finds them\n" +
		"  tracking       what `p202 setup health` says is late, refused or broken\n\n" +
		"break means visitors, clicks or sales are lost; warn means something isn't passed on or isn't\n" +
		"proven. The worst come first, and among those the ones with the most clicks in the last 7 days.\n\n" +
		"Nothing in the setup is changed, no offer is opened and no click is recorded. The server fetches\n" +
		"up to " + fmt.Sprint(auditPageLimit) + " landing pages, and this computer connects to each offer's host; --skip-pages and --skip-hosts\n" +
		"leave those out. complete is false when a check was left out or could not be read, and checks\n" +
		"says which and why: no findings means nothing is wrong only when complete is true.\n" +
		"Exits 0 whatever is found; 5 (partial_failure) when a check could not be read.",
	Example: "  p202 setup audit\n  p202 setup audit --json | jq '.data[] | select(.severity == \"break\")'",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		timeout, _ := cmd.Flags().GetDuration("timeout")
		if timeout <= 0 {
			return validationError("--timeout must be greater than 0, got %s", timeout).
				WithHint("Pass the time allowed per offer host as a duration, e.g. --timeout 5s.")
		}
		skipHosts, _ := cmd.Flags().GetBool("skip-hosts")
		skipPages, _ := cmd.Flags().GetBool("skip-pages")
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		audit := newSetupAudit(c)
		if err := audit.run(timeout, !skipHosts, !skipPages); err != nil {
			return err
		}
		if err := renderAudit(cmd.OutOrStdout(), audit.report); err != nil {
			return err
		}
		var unread []string
		for _, name := range auditChecks {
			if audit.report.Checks[name].Status == auditUnread {
				unread = append(unread, name)
			}
		}
		if len(unread) > 0 {
			return partialFailureError("%d of %d checks could not be read: %s", len(unread), len(auditChecks), strings.Join(unread, ", ")).
				WithHint("`p202 setup audit --json` gives each one's reason under checks. The API key has to read trackers, campaigns, rotators, landing pages, reports and setup; offer_hosts needs a computer that reaches the internet, and --skip-hosts leaves it out.")
		}
		return nil
	},
}

func renderAudit(w io.Writer, report auditReport) error {
	if !setupMachineOutput() && !quietOutput && !wideOutput && !tableOutput && strings.TrimSpace(fieldsFlag) == "" {
		printAudit(w, report)
		return nil
	}
	data, err := json.Marshal(report)
	if err != nil {
		return fmt.Errorf("encoding the audit: %w", err)
	}
	opts := renderOpts()
	if len(opts.Fields) == 0 {
		opts.Fields = auditColumns
	}
	if err := output.RenderWith(data, opts); err != nil {
		return err
	}
	if !jsonOutput && !report.Complete {
		for _, name := range auditChecks {
			if c := report.Checks[name]; c.Status != auditChecked {
				fmt.Fprintf(os.Stderr, "Not wholly checked: %s (%s). %s\n", name, c.Status, c.Reason)
			}
		}
	}
	return nil
}

func init() {
	setupAuditCmd.Flags().Bool("skip-hosts", false, "Don't connect to the offers' hosts")
	setupAuditCmd.Flags().Bool("skip-pages", false, "Don't have the server fetch landing pages")
	setupAuditCmd.Flags().Duration("timeout", 5*time.Second, "Time allowed per offer host")
	setupCmd.AddCommand(setupAuditCmd)
}
