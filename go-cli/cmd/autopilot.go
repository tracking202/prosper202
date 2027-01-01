package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"os"
	"sort"
	"strconv"
	"strings"
	"time"

	// The window is whole days in the account's zone, and the hosted
	// engine has no zone files of its own.
	_ "time/tzdata"

	"p202/internal/api"
	"p202/internal/autopilot"

	"github.com/spf13/cobra"
)

// autopilotDims are the dimensions --dims takes: a breakdown, or the
// daypart and weekpart reports as hour and weekday.
var autopilotDims = []string{"country", "region", "device_type", "browser", "platform", "isp", "keyword",
	"c1", "c2", "c3", "c4", "referer", "text_ad", "publisher", "utm_source", "utm_medium", "utm_campaign",
	"utm_term", "utm_content", "hour", "weekday"}

var autopilotDefaultDims = []string{"country", "device_type", "browser", "hour", "weekday"}

const (
	autopilotSegmentRows = 15  // rows read per dimension; the rest are summed as one "other" row
	autopilotPageRows    = 10  // landing pages read per source
	autopilotLagRows     = 500 // sales read for the sale-lag curve (one page of GET conversions)
	autopilotMaxSources  = 15
	autopilotSourceRows  = 200 // traffic source accounts read to choose from
)

// autopilotMinBudget is the smallest weekly budget the model runs a source on.
var autopilotMinBudget = autopilot.Defaults().MinLive

var autopilotCmd = &cobra.Command{
	Use:   "autopilot",
	Short: "Suggest next week's budget, targeting and landing-page moves per traffic source account (reads only)",
}

var autopilotSuggestCmd = &cobra.Command{
	Use:   "suggest",
	Short: "Suggest next week's budget, targeting and landing-page moves per traffic source account, each with its chance of gain",
	Long: "Reads the last --weeks whole weeks of the reports (and the spend ledger, where it costs clicks)\n" +
		"per traffic source account, of any ad network, and suggests next week's moves: raise, cut, keep,\n" +
		"pause or restart a weekly budget; exclude or bid up a segment (--dims); pick a landing page or\n" +
		"keep splitting two. Each move carries its amount (from, to), the chance it gains, the expected\n" +
		"weekly gain, the ROI the model expects, and its evidence (clicks, sales, cost, revenue, bot share).\n" +
		"`learned` is the model: how late sales come (from the conversion ledger's click and sale times),\n" +
		"how a source's price per click rises with its spend, and the value of a sale.\n\n" +
		"It changes nothing and calls no AI: it is the Beat the AI autopilot's model (autopilot-1.0) on your\n" +
		"data, for you or your own Claude to review. The same data, window and --seed give the same answer.\n" +
		"Guardrails: at most 2x a source's budget a week (one under $50 may go to $100),\n" +
		"a paused source restarts at $300 a week at most,\n" +
		"no budget under $100, at most 2 exclusions and 2 bid-ups per source a week. `from` is last week's\n" +
		"spend: Prosper202 does not see the ad platform's budgets, bids or targeting, so segment moves assume\n" +
		"nothing is excluded or bid up now. Budget and segment moves are made on the ad platform; a page\n" +
		"pick is a rotator's weights when a Prosper202 rotator splits the pages (`p202 rotator set-rules`),\n" +
		"otherwise the ads' landing pages.",
	Example: "  p202 autopilot suggest\n" +
		"  p202 autopilot suggest --ppc-network-id 3 --weeks 6\n" +
		"  p202 autopilot suggest --dims country,device_type,keyword --weekly-budget 2500 --json",
	Args: cobra.NoArgs,
	RunE: runAutopilotSuggest,
}

type autopilotOptions struct {
	weeks      int
	end        string
	dims       []string
	pool, step float64
	payout     float64
	seed       string
	maxSources int
	filters    map[string]string
}

func autopilotFlags(cmd *cobra.Command) (autopilotOptions, error) {
	o := autopilotOptions{filters: map[string]string{}}
	var err error
	if o.weeks, err = cmd.Flags().GetInt("weeks"); err != nil || o.weeks < 2 || o.weeks > 12 {
		return o, validationError("--weeks must be a whole number from 2 to 12").
			WithHint("Omit --weeks for the last 4 whole weeks; the model needs two weeks to see a price change.")
	}
	if o.maxSources, err = cmd.Flags().GetInt("max-sources"); err != nil || o.maxSources < 1 || o.maxSources > autopilotMaxSources {
		return o, validationError("--max-sources must be a whole number from 1 to %d", autopilotMaxSources).
			WithHint("Omit it for the 10 accounts with the most cost, or narrow them with --ppc-network-id.")
	}
	o.end, _ = cmd.Flags().GetString("end")
	o.end = strings.TrimSpace(o.end)
	if o.end != "" {
		if _, err := time.Parse("2006-01-02", o.end); err != nil {
			return o, validationError("--end must be a date, YYYY-MM-DD, got %q", o.end).
				WithHint("Omit --end for the window ending yesterday in the account's timezone.")
		}
	}
	dims, _ := cmd.Flags().GetString("dims")
	if strings.TrimSpace(dims) == "" {
		o.dims = append(o.dims, autopilotDefaultDims...)
	} else {
		seen := map[string]bool{}
		for _, d := range strings.Split(dims, ",") {
			d = strings.TrimSpace(d)
			if d == "none" && len(strings.Split(dims, ",")) == 1 {
				break
			}
			if !containsString(autopilotDims, d) {
				return o, validationError("--dims: %q is not a dimension autopilot reads; valid: %s, or none", d, strings.Join(autopilotDims, ", ")).
					WithHint("Pass a comma-separated list, e.g. --dims country,device_type,hour.")
			}
			if !seen[d] {
				seen[d] = true
				o.dims = append(o.dims, d)
			}
		}
		if len(o.dims) > 6 {
			return o, validationError("--dims takes at most 6 dimensions, got %d", len(o.dims)).
				WithHint("Each dimension is two reads per source; keep the ones you can act on, e.g. --dims country,device_type,hour.")
		}
	}
	for _, f := range []struct {
		flag string
		dst  *float64
	}{{"weekly-budget", &o.pool}, {"step", &o.step}, {"payout", &o.payout}} {
		flag, dst := f.flag, f.dst
		v, _ := cmd.Flags().GetString(flag)
		if strings.TrimSpace(v) == "" {
			continue
		}
		f, err := strconv.ParseFloat(strings.TrimSpace(v), 64)
		if err != nil || math.IsNaN(f) || math.IsInf(f, 0) || f <= 0 {
			return o, validationError("--%s must be a positive amount, got %q", flag, v).
				WithHint("Write it in the account's currency without a symbol, e.g. --%s 25.", flag)
		}
		*dst = f
	}
	if o.pool > 0 && o.pool < autopilotMinBudget {
		return o, validationError("--weekly-budget must be at least %v, the smallest weekly budget a source runs on, got %v", autopilotMinBudget, o.pool).
			WithHint("Omit --weekly-budget to share last week's spend, or give %v or more; under it every source would be paused.", autopilotMinBudget)
	}
	if o.step == 0 {
		o.step = 25
	}
	if o.step > autopilotMinBudget {
		return o, validationError("--step must be at most %v, the smallest weekly budget a source runs on, got %v", autopilotMinBudget, o.step).
			WithHint("Omit --step for $25 moves; a larger step can only reach a budget a source runs on by skipping it.")
	}
	o.seed, _ = cmd.Flags().GetString("seed")
	for _, f := range [][2]string{{"ppc-network-id", "ppc_network_id"}, {"aff-campaign-id", "aff_campaign_id"}} {
		flag, param := f[0], f[1]
		v, _ := cmd.Flags().GetString(flag)
		v = strings.TrimSpace(v)
		if v == "" {
			continue
		}
		if n, err := strconv.ParseInt(v, 10, 64); err != nil || n < 1 || strconv.FormatInt(n, 10) != v {
			return o, validationError("--%s must be a positive whole-number id, got %q", flag, v).
				WithHint("Find it with `p202 %s list`.", map[string]string{"ppc-network-id": "ppc-network", "aff-campaign-id": "campaign"}[flag])
		}
		o.filters[param] = v
	}
	return o, nil
}

// figure reads a report figure that must be there: a missing or unreadable
// one is the server's error, never a zero.
func figure(row map[string]interface{}, key, what string) (float64, error) {
	f, err := parseFiniteFloat(row[key])
	if err != nil {
		return 0, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: fmt.Sprintf("%s: %s is %v", what, key, err),
			Hint:    "Check the server with `p202 system health`; the report it answered has no figure autopilot can read."}
	}
	return f, nil
}

// rowFigures reads a row's clicks, sales, revenue and cost.
var rowFigures = []string{"total_clicks", "total_leads", "total_income", "total_cost"}

func figures(row map[string]interface{}, what string) (clicks, sales, revenue, cost float64, err error) {
	var v [4]float64
	for i, key := range rowFigures {
		if v[i], err = figure(row, key, what); err != nil {
			return
		}
	}
	return v[0], v[1], v[2], v[3], nil
}

// errTwoCurrencies says a row's revenue is not all in total_income.
var errTwoCurrencies = errors.New("part of the revenue is in another currency")

// earnedInTwo is whether a report row earned in two currencies: its
// total_income is the account's currency's alone, and total_net is null.
func earnedInTwo(row map[string]interface{}) bool {
	net, sent := row["total_net"]
	return sent && net == nil && row["total_income"] != nil
}

const twoCurrenciesWhy = "part of its revenue is in another currency than the account's and nothing converts it, so its profit is not known and no move is suggested; " +
	"its spend is outside the pool (--payout values each sale instead, in any currency)"

type autopilotReader struct {
	c           *api.Client
	salesValued bool              // --payout: a sale's value is stated, so revenue decides nothing
	window      map[string]string // time_from, time_to and the filters
	notes       []string
	ledgerNote  string
}

func (r *autopilotReader) params(extra map[string]string) map[string]string {
	p := map[string]string{}
	for k, v := range r.window {
		p[k] = v
	}
	for k, v := range extra {
		p[k] = v
	}
	return p
}

func (r *autopilotReader) get(endpoint string, params map[string]string) ([]byte, error) {
	data, err := r.c.Get(endpoint, params)
	if err != nil {
		return nil, err
	}
	if err := refuseMaskedFigures(data, "autopilot suggest"); err != nil {
		return nil, err
	}
	return data, nil
}

// accountZone is the account's timezone, from the smallest report that names it.
func (r *autopilotReader) accountZone() (*time.Location, string, error) {
	data, err := r.get("reports/timeseries", map[string]string{"period": "yesterday", "interval": "day"})
	if err != nil {
		return nil, "", err
	}
	var resp struct {
		Timezone string `json:"timezone"`
	}
	if json.Unmarshal(data, &resp) != nil || resp.Timezone == "" {
		return nil, "", &CLIError{Category: "server", ExitCode: ExitServer,
			Message: "the server's timeseries answer names no timezone, so autopilot cannot tell where the account's days start",
			Hint:    "Check the server with `p202 system version`; autopilot needs the account's timezone for every window, --end included."}
	}
	loc, err := time.LoadLocation(resp.Timezone)
	if err != nil {
		return nil, "", &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: fmt.Sprintf("the account's timezone %q is not one autopilot knows", resp.Timezone),
			Hint:    "Set the account's timezone to an IANA name (Setup › Account)."}
	}
	return loc, resp.Timezone, nil
}

type tsDay struct{ clicks, sales, revenue, cost float64 }

// days reads one source's days: every figure by click day, and its bot clicks.
func (r *autopilotReader) days(id string, start time.Time, n int, show string) ([]tsDay, error) {
	p := r.params(map[string]string{"interval": "day", "ppc_account_id": id})
	if show != "" {
		p["show"] = show
	}
	data, err := r.get("reports/timeseries", p)
	if err != nil {
		return nil, err
	}
	var resp struct {
		Data      []map[string]interface{} `json:"data"`
		Truncated bool                     `json:"truncated"`
		Ledger    *struct {
			Note string `json:"note"`
		} `json:"spend_ledger"`
	}
	if err := json.Unmarshal(data, &resp); err != nil || resp.Data == nil {
		return nil, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: "the server's answer to GET reports/timeseries is not a timeseries",
			Hint:    "Check the server with `p202 system health`; `p202 report timeseries --json` shows what it sent."}
	}
	if resp.Truncated {
		// Buckets run oldest first, so a cut series is missing its latest
		// days, which would read as a source that stopped spending. At most
		// 84 daily buckets against the server's 2,000 today: a guard for a
		// smaller limit, tested with a fake server.
		return nil, &CLIError{Category: "server", ExitCode: ExitServer,
			Message: fmt.Sprintf("the server cut the daily timeseries of traffic source account %s short, so the window's last days are missing", id),
			Hint:    "Ask for fewer weeks with --weeks; `p202 report timeseries --json` shows the server's limit."}
	}
	if resp.Ledger != nil && resp.Ledger.Note != "" && show == "" {
		r.ledgerNote = resp.Ledger.Note
	}
	out := make([]tsDay, n)
	for _, row := range resp.Data {
		label, _ := row["period"].(string)
		d, err := time.Parse("2006-01-02", label)
		if err != nil {
			return nil, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: fmt.Sprintf("a timeseries day is %q, not a date", label), Hint: "Check the server with `p202 system version`."}
		}
		i := int(math.Round(d.Sub(start).Hours() / 24))
		if i < 0 || i >= n {
			return nil, &CLIError{Category: "server", ExitCode: ExitServer,
				Message: fmt.Sprintf("the timeseries answered a day, %s, outside the window it was asked for", label),
				Hint:    "Check the server with `p202 system version`."}
		}
		var day tsDay
		if day.clicks, day.sales, day.revenue, day.cost, err = figures(row, "the timeseries of traffic source account "+id); err != nil {
			return nil, err
		}
		if show == "" && !r.salesValued && earnedInTwo(row) {
			return nil, errTwoCurrencies
		}
		out[i] = day
	}
	return out, nil
}

type segRow struct {
	id, name                           string
	clicks, sales, revenue, cost, bots float64
	// botsCeil is set when the row was past the bot rows read: the bot
	// breakdown is ranked by clicks, so its bots are at most the fewest read.
	botsCeil float64
	botsOver bool
}

// segments reads one dimension of one source, with its bot clicks, as rows
// and the rest summed as one row.
func (r *autopilotReader) segments(id, dim string, want int) ([]segRow, bool, error) {
	read := func(show string, want int) ([]segRow, bool, error) {
		p := r.params(map[string]string{"ppc_account_id": id})
		if show != "" {
			p["show"] = show
		}
		var rows []map[string]interface{}
		more := false
		switch dim {
		case "hour", "weekday":
			endpoint := map[string]string{"hour": "reports/daypart", "weekday": "reports/weekpart"}[dim]
			data, err := r.get(endpoint, p)
			if err != nil {
				return nil, false, err
			}
			var resp struct {
				Data []map[string]interface{} `json:"data"`
			}
			if err := json.Unmarshal(data, &resp); err != nil || resp.Data == nil {
				return nil, false, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
					Message: "the server's answer to GET " + endpoint + " has no rows", Hint: "Check the server with `p202 system health`."}
			}
			rows = resp.Data
		default:
			p["breakdown"] = dim
			var err error
			if rows, more, err = fetchBreakdownRows(r.c, p, want); err != nil {
				return nil, false, err
			}
		}
		var out []segRow
		what := fmt.Sprintf("the %s breakdown of traffic source account %s", dim, id)
		for _, row := range rows {
			s := segRow{}
			switch dim {
			case "hour":
				h, err := figure(row, "hour_of_day", what)
				if err != nil {
					return nil, false, err
				}
				s.id, s.name = strconv.Itoa(int(h)), fmt.Sprintf("%02d:00", int(h))
			case "weekday":
				d, err := figure(row, "day_of_week", what)
				if err != nil {
					return nil, false, err
				}
				s.id = strconv.Itoa(int(d))
				s.name, _ = row["day_name"].(string)
			default:
				s.id, s.name = scalarString(row["id"]), scalarString(row["name"])
			}
			if s.name == "" {
				s.name = "(none)"
			}
			var err error
			if s.clicks, s.sales, s.revenue, s.cost, err = figures(row, what); err != nil {
				return nil, false, err
			}
			if show == "" && !r.salesValued && earnedInTwo(row) {
				return nil, false, errTwoCurrencies
			}
			out = append(out, s)
		}
		return out, more, nil
	}
	rows, more, err := read("", want)
	if err != nil {
		return nil, false, err
	}
	bots, botsMore, err := read("filtered_bot", 2*want)
	if err != nil {
		return nil, false, err
	}
	byID := map[string]float64{}
	fewest := math.Inf(1)
	for _, b := range bots {
		byID[b.id] = b.clicks
		fewest = math.Min(fewest, b.clicks)
	}
	for i := range rows {
		b, ok := byID[rows[i].id]
		switch {
		case ok:
			rows[i].bots = math.Min(b, rows[i].clicks)
		case botsMore:
			rows[i].botsOver, rows[i].botsCeil = true, math.Min(fewest, rows[i].clicks)
		}
	}
	return rows, more, nil
}

// estimateBots gives each row past the bot rows read the source's bot share
// of its clicks, held to what the bot breakdown allows it, and says whether
// any row needed it.
func estimateBots(rows []segRow, total autopilot.Row) bool {
	share := 0.0
	if total.Clicks > 0 {
		share = total.Bots / total.Clicks
	}
	found := false
	for i := range rows {
		if rows[i].botsOver {
			rows[i].bots = math.Min(rows[i].botsCeil, rows[i].clicks*share)
			found = true
		}
	}
	return found
}

// calendarDay is t's day in loc, as a day number.
func calendarDay(t time.Time, loc *time.Location) int64 {
	y, m, d := t.In(loc).Date()
	return time.Date(y, m, d, 0, 0, 0, 0, time.UTC).Unix() / 86400
}

// lag reads the window's payable sales of the window's clicks: how many of
// the account's calendar days before the window's last day each click's day
// was, and how many days after the click's day the sale's day was. Every sale
// read is in by the end of the last day, so each cohort's row is whole.
func (r *autopilotReader) lag(startDay, endDay time.Time, loc *time.Location) ([]autopilot.LagPair, int, string, error) {
	p := map[string]string{"time_from": r.window["time_from"], "time_to": r.window["time_to"], "limit": strconv.Itoa(autopilotLagRows)}
	if v := r.window["aff_campaign_id"]; v != "" {
		p["campaign_id"] = v
	}
	data, err := r.c.Get("conversions", p)
	if err != nil {
		var apiErr *api.APIError
		if asAPIError(err, &apiErr) && apiErr.Status == 403 {
			return nil, 0, "the key cannot read conversions (conversions scope), so how late sales come is the generic prior", nil
		}
		return nil, 0, "", err
	}
	if err := refuseMaskedFigures(data, "autopilot suggest"); err != nil {
		return nil, 0, "", err
	}
	var resp struct {
		Data       []map[string]interface{} `json:"data"`
		Pagination struct {
			Total int `json:"total"`
		} `json:"pagination"`
	}
	if err := json.Unmarshal(data, &resp); err != nil || resp.Data == nil {
		return nil, 0, "", &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: "the server's answer to GET conversions is not a list", Hint: "Check the server with `p202 system health`."}
	}
	first := startDay.Unix() / 86400
	last := endDay.Unix() / 86400
	// Newest sale first: when more remain, every sale after the oldest one
	// read is here, so only click days after that sale's day are whole.
	if resp.Pagination.Total > len(resp.Data) && len(resp.Data) > 0 {
		oldest, err := figure(resp.Data[len(resp.Data)-1], "conv_time", "a conversion")
		if err != nil {
			return nil, 0, "", err
		}
		if d := calendarDay(time.Unix(int64(oldest), 0), loc) + 1; d > first {
			first = d
		}
	}
	cohorts := int(last - first + 1)
	if cohorts < 0 {
		cohorts = 0
	}
	var pairs []autopilot.LagPair
	for _, row := range resp.Data {
		// A reversal, a superseded row or one that pays nothing is not a sale
		// the reports count.
		if scalarString(row["reverses_conv_id"]) != "" || scalarString(row["superseded_by"]) != "" ||
			scalarString(row["superseded_reason"]) != "" || row["payable"] == false {
			continue
		}
		click, err := figure(row, "click_time", "a conversion")
		if err != nil {
			return nil, 0, "", err
		}
		conv, err := figure(row, "conv_time", "a conversion")
		if err != nil {
			return nil, 0, "", err
		}
		cd := calendarDay(time.Unix(int64(click), 0), loc)
		if cd < first || cd > last {
			continue
		}
		pairs = append(pairs, autopilot.LagPair{Cohort: int(last - cd), Lag: int(calendarDay(time.Unix(int64(conv), 0), loc) - cd)})
	}
	note := fmt.Sprintf("how late sales come is learned from %d payable sales of the window's clicks in the conversion ledger, by the account's calendar days, every traffic source together (it does not say which account a sale's click came from)", len(pairs))
	return pairs, cohorts, note, nil
}

// readAge is how many days after the end of the window's last day its
// figures are read: the reports count a click day's sales up to now.
func readAge(endDay, now time.Time, loc *time.Location) float64 {
	n := now.In(loc)
	midnight := time.Date(n.Year(), n.Month(), n.Day(), 0, 0, 0, 0, loc)
	today := calendarDay(n, loc)
	age := float64(today-endDay.Unix()/86400-1) + math.Min(1, n.Sub(midnight).Seconds()/86400)
	return math.Max(0, age)
}

func runAutopilotSuggest(cmd *cobra.Command, args []string) error {
	o, err := autopilotFlags(cmd)
	if err != nil {
		return err
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	r := &autopilotReader{c: c, salesValued: o.payout > 0, window: map[string]string{}}
	loc, zone, err := r.accountZone()
	if err != nil {
		return err
	}
	yesterday := reportNow().In(loc).AddDate(0, 0, -1)
	endDay := time.Date(yesterday.Year(), yesterday.Month(), yesterday.Day(), 0, 0, 0, 0, time.UTC)
	if o.end != "" {
		endDay, _ = time.Parse("2006-01-02", o.end)
		if endDay.After(time.Date(yesterday.Year(), yesterday.Month(), yesterday.Day(), 0, 0, 0, 0, time.UTC)) {
			return validationError("--end %s is not a whole day yet in the account's timezone (%s)", o.end, zone).
				WithHint("Pass yesterday or earlier, or omit --end.")
		}
	}
	n := o.weeks * 7
	startDay := endDay.AddDate(0, 0, -(n - 1))
	r.window["time_from"], r.window["time_to"] = startDay.Format("2006-01-02"), endDay.Format("2006-01-02")
	for k, v := range o.filters {
		r.window[k] = v
	}
	if o.seed == "" {
		o.seed = r.window["time_from"] + ".." + r.window["time_to"]
	}

	accounts, more, err := fetchBreakdownRows(c, r.params(map[string]string{"breakdown": "ppc_account", "sort": "total_cost"}), autopilotSourceRows)
	if err != nil {
		return err
	}
	if more {
		r.notes = append(r.notes, fmt.Sprintf("only the %d traffic source accounts with the most cost were read; narrow them with --ppc-network-id", autopilotSourceRows))
	}
	type account struct {
		id, name    string
		cost, click float64
	}
	var chosen, rest []account
	var unplanned []map[string]interface{}
	twoCurrencies := func(a account) map[string]interface{} {
		return map[string]interface{}{"source_id": a.id, "source": a.name, "cost": a.cost, "clicks": a.click, "why": twoCurrenciesWhy}
	}
	var valued []string
	for _, row := range accounts {
		id := scalarString(row["id"])
		a := account{id: id, name: scalarString(row["name"])}
		if a.cost, err = figure(row, "total_cost", "the traffic source accounts"); err != nil {
			return err
		}
		if a.click, err = figure(row, "total_clicks", "the traffic source accounts"); err != nil {
			return err
		}
		switch {
		case id == "" || id == "0":
			if a.click > 0 || a.cost > 0 {
				unplanned = append(unplanned, map[string]interface{}{"source_id": nil, "source": "(no traffic source account)", "cost": a.cost, "clicks": a.click,
					"why": "these clicks name no traffic source account, so there is no source to plan a budget for; their spend is outside the pool"})
			}
			continue
		case a.click <= 0:
			if a.cost > 0 {
				unplanned = append(unplanned, map[string]interface{}{"source_id": a.id, "source": a.name, "cost": a.cost, "clicks": a.click,
					"why": "cost but no clicks in the window, so there is nothing to plan from; its spend is outside the pool"})
			}
			continue
		case earnedInTwo(row) && !r.salesValued:
			unplanned = append(unplanned, twoCurrencies(a))
			continue
		case earnedInTwo(row):
			valued = append(valued, fmt.Sprintf("%s (#%s)", a.name, a.id))
		}
		if len(chosen) < o.maxSources {
			chosen = append(chosen, a)
		} else {
			rest = append(rest, a)
		}
	}
	sort.SliceStable(chosen, func(i, j int) bool { return idLess(chosen[i].id, chosen[j].id) })

	in := autopilot.Input{Days: n, Step: o.step, Pool: o.pool, Payout: o.payout, Seed: o.seed, ReadAge: readAge(endDay, reportNow(), loc)}
	partial, guessedBots := map[string]bool{}, map[string]bool{}
	// source reads one account's days, segments and pages.
	source := func(a account) (autopilot.Source, error) {
		all, err := r.days(a.id, startDay, n, "")
		if err != nil {
			return autopilot.Source{}, err
		}
		bots, err := r.days(a.id, startDay, n, "filtered_bot")
		if err != nil {
			return autopilot.Source{}, err
		}
		src := autopilot.Source{ID: a.id, Name: a.name, Days: make([]autopilot.Day, n)}
		total := autopilot.Row{}
		for d := range all {
			src.Days[d] = autopilot.Day{Clicks: all[d].clicks, Bots: math.Min(bots[d].clicks, all[d].clicks),
				Sales: all[d].sales, Revenue: all[d].revenue, Cost: all[d].cost}
			total.Clicks += all[d].clicks
			total.Bots += src.Days[d].Bots
			total.Sales += all[d].sales
			total.Revenue += all[d].revenue
			total.Cost += all[d].cost
		}
		for _, dim := range o.dims {
			rows, cut, err := r.segments(a.id, dim, autopilotSegmentRows)
			if err != nil {
				return autopilot.Source{}, err
			}
			if cut {
				partial[dim] = true
			}
			if estimateBots(rows, total) {
				guessedBots[dim] = true
			}
			src.Dims = append(src.Dims, autopilot.Dimension{Name: dim, Rows: withOther(rows, total)})
		}
		pages, _, err := r.segments(a.id, "landing_page", autopilotPageRows)
		if err != nil {
			return autopilot.Source{}, err
		}
		if estimateBots(pages, total) {
			guessedBots["landing_page"] = true
		}
		for _, p := range pages {
			src.Pages = append(src.Pages, autopilot.Row{ID: p.id, Name: p.name, Clicks: p.clicks, Bots: p.bots, Sales: p.sales, Revenue: p.revenue, Cost: p.cost})
		}
		return src, nil
	}
	for _, a := range chosen {
		src, err := source(a)
		if errors.Is(err, errTwoCurrencies) {
			// Its days or segments cancel out over the window, so the account's own row did not say.
			unplanned = append(unplanned, twoCurrencies(a))
			continue
		}
		if err != nil {
			return err
		}
		in.Sources = append(in.Sources, src)
	}
	lagNote := "how late sales come is the generic prior: there was no traffic source account to plan"
	if len(in.Sources) > 0 {
		pairs, cohorts, note, err := r.lag(startDay, endDay, loc)
		if err != nil {
			return err
		}
		in.Lag, in.LagCohorts, lagNote = pairs, cohorts, note
	}

	C := autopilot.Defaults()
	out, err := autopilot.Suggest(in, C)
	if err != nil {
		e := validationError("planning the window: %v", err).WithHint("check --weeks and --step (`p202 autopilot suggest --help`); if they are valid, report this with the command line")
		e.Cause = err
		return e
	}
	notes := []string{lagNote}
	if r.ledgerNote != "" {
		notes = append(notes, "spend ledger: "+r.ledgerNote)
	}
	if len(partial) > 0 {
		var ds []string
		for _, d := range o.dims {
			if partial[d] {
				ds = append(ds, d)
			}
		}
		notes = append(notes, fmt.Sprintf("%s: the first %d rows of each were read, the rest summed as one row that is never moved", strings.Join(ds, ", "), autopilotSegmentRows))
	}
	if len(guessedBots) > 0 {
		var ds []string
		for _, d := range append(append([]string{}, o.dims...), "landing_page") {
			if guessedBots[d] {
				ds = append(ds, d)
			}
		}
		notes = append(notes, fmt.Sprintf("%s: some rows were past the bot clicks read, so their bots are the source's bot share of their clicks, at most the fewest bot clicks read", strings.Join(ds, ", ")))
	}
	if len(valued) > 0 {
		notes = append(notes, fmt.Sprintf("%s: part of the revenue is in another currency, so `revenue` in the evidence is the account's currency's alone; the plan values each sale at --payout", strings.Join(valued, ", ")))
	}
	notes = append(notes, r.notes...)
	notModelled := unplanned
	for _, a := range rest {
		notModelled = append(notModelled, map[string]interface{}{"source_id": a.id, "source": a.name, "cost": a.cost, "clicks": a.click,
			"why": fmt.Sprintf("past --max-sources: only the %d accounts with the most cost were planned", o.maxSources)})
	}
	if len(rest) > 0 {
		notes = append(notes, fmt.Sprintf("%d more traffic source account(s) had clicks; only the %d with the most cost were planned (--max-sources, up to %d), and the others' spend is outside the pool", len(rest), o.maxSources, autopilotMaxSources))
	}
	doc := map[string]interface{}{
		"data":        out.Moves,
		"skipped":     out.Skipped,
		"learned":     out.Learned,
		"window":      map[string]interface{}{"time_from": r.window["time_from"], "time_to": r.window["time_to"], "timezone": zone, "weeks": o.weeks},
		"weekly_pool": out.Pool, "weekly_planned": out.Planned,
		"guardrails":   map[string]interface{}{"max_up": C.MaxUp, "restart_at_most": C.Restart, "min_budget": C.MinLive, "step": o.step, "max_blocks": C.MaxBlocks, "max_bid_ups": C.MaxBoosts},
		"seed":         out.Seed,
		"model":        autopilot.Version,
		"notes":        notes,
		"not_modelled": notModelled,
	}
	if notModelled == nil {
		doc["not_modelled"] = []interface{}{}
	}
	data, err := json.Marshal(doc)
	if err != nil {
		return fmt.Errorf("encoding the suggestions: %w", err)
	}
	if jsonOutput || ndjsonOutput || quietOutput || csvOutput {
		return render(data)
	}
	printAutopilot(cmd, out, doc, notes, unplanned)
	return nil
}

// withOther adds the rows a breakdown did not list, summed, so each row's
// share is of the whole source.
func withOther(rows []segRow, total autopilot.Row) []autopilot.Row {
	out := make([]autopilot.Row, 0, len(rows)+1)
	other := total
	for _, s := range rows {
		out = append(out, autopilot.Row{ID: s.id, Name: s.name, Clicks: s.clicks, Bots: s.bots, Sales: s.sales, Revenue: s.revenue, Cost: s.cost})
		other.Clicks -= s.clicks
		other.Bots -= s.bots
		other.Sales -= s.sales
		other.Revenue -= s.revenue
		other.Cost -= s.cost
	}
	if other.Clicks >= 1 {
		other.Name, other.Other = "(everything else)", true
		other.Bots = math.Max(0, math.Min(other.Bots, other.Clicks))
		other.Sales, other.Revenue, other.Cost = math.Max(0, other.Sales), math.Max(0, other.Revenue), math.Max(0, other.Cost)
		out = append(out, other)
	}
	return out
}

func idLess(a, b string) bool {
	x, ex := strconv.ParseInt(a, 10, 64)
	y, ey := strconv.ParseInt(b, 10, 64)
	if ex == nil && ey == nil {
		return x < y
	}
	return a < b
}

func printAutopilot(cmd *cobra.Command, out autopilot.Output, doc map[string]interface{}, notes []string, unplanned []map[string]interface{}) {
	w := os.Stdout
	win := doc["window"].(map[string]interface{})
	fmt.Fprintf(w, "Autopilot suggestions for %s to %s (%s), from %d weeks of reports. Weekly pool %s, planned %s. Nothing was changed.\n\n",
		win["time_from"], win["time_to"], win["timezone"], win["weeks"], dollars(out.Pool), dollars(out.Planned))
	if len(out.Moves) == 0 {
		fmt.Fprintln(w, "No moves: nothing the model is confident would gain.")
	}
	for i, m := range out.Moves {
		where := map[string]string{"ad_platform": "on the ad platform", "prosper202_or_ad_platform": "a Prosper202 rotator's weights, or the ads' landing pages"}[m.Where]
		head := fmt.Sprintf("%d. %s (#%s), %s", i+1, m.SourceName, m.Source, m.Kind)
		switch m.Kind {
		case "raise", "cut", "keep", "pause", "restart":
			head += fmt.Sprintf(" %s → %s a week", dollars(m.From), dollars(m.To))
		case "block", "bid_up":
			head += fmt.Sprintf(" %s: %s", m.Dimension, m.Segment)
		default:
			head += ": " + m.Segment
		}
		if m.Kind == "split_test" {
			// Nothing changes, so there is no gain to give: the reason says how sure the lead is.
			fmt.Fprintf(w, "%s [%s]\n   %s.\n", head, where, upperFirst(m.Reason))
		} else if m.PairChanceOfGain != nil && m.PairExpectedGain != nil {
			fmt.Fprintf(w, "%s [%s]\n   %s. On its own: chance of gain %.0f%%, expected %s a week; with its raise: %.0f%%, %s a week.\n", head, where, upperFirst(m.Reason),
				m.ChanceOfGain*100, signedDollars(m.ExpectedGain), *m.PairChanceOfGain*100, signedDollars(*m.PairExpectedGain))
		} else {
			fmt.Fprintf(w, "%s [%s]\n   %s. Chance of gain %.0f%%, expected %s a week.\n", head, where, upperFirst(m.Reason), m.ChanceOfGain*100, signedDollars(m.ExpectedGain))
		}
		e := m.Evidence
		fmt.Fprintf(w, "   Evidence: %.0f clicks, %.0f sales, cost %s, revenue %s, %.0f%% bots.", e.Clicks, e.Sales, dollars(e.Cost), dollars(e.Revenue), e.BotShare*100)
		if m.Guardrail != "" {
			fmt.Fprintf(w, " Guardrail: %s.", m.Guardrail)
		}
		fmt.Fprintln(w)
	}
	for _, s := range out.Skipped {
		fmt.Fprintf(w, "Not planned: %s (#%s): %s.\n", s.SourceName, s.Source, s.Why)
	}
	for _, u := range unplanned {
		name := fmt.Sprint(u["source"])
		if id, ok := u["source_id"].(string); ok {
			name += " (#" + id + ")"
		}
		fmt.Fprintf(w, "Not planned: %s, %s, %.0f clicks: %s.\n", name, dollars(u["cost"].(float64)), u["clicks"].(float64), u["why"])
	}
	l := out.Learned
	guess := ""
	if l.LagMostlyPrior {
		guess = " (still mostly the starting guess)"
	}
	fmt.Fprintf(w, "\nLearned: about %.0f%% of sales land on the click day%s; a source's price per click rises about %.0f%% each time its spend doubles; a sale is worth about %s.\n",
		l.SameDayShare*100, guess, l.PriceRisePerDoubling*100, dollars(l.Payout))
	for _, n := range notes {
		fmt.Fprintln(os.Stderr, "Note: "+upperFirst(n)+".")
	}
}

func dollars(x float64) string { return "$" + strconv.FormatFloat(math.Round(x), 'f', 0, 64) }

func signedDollars(x float64) string {
	if x < 0 {
		return "−" + dollars(-x)
	}
	return "+" + dollars(x)
}

func upperFirst(s string) string {
	if s == "" {
		return s
	}
	return strings.ToUpper(s[:1]) + s[1:]
}

func init() {
	f := autopilotSuggestCmd.Flags()
	f.Int("weeks", 4, "Weeks to learn from, 2 to 12")
	f.String("end", "", "Last day, YYYY-MM-DD (default yesterday)")
	f.String("ppc-network-id", "", "Only this traffic source's accounts (from `p202 ppc-network list`)")
	f.String("aff-campaign-id", "", "Only this campaign's clicks and sales (from `p202 campaign list`)")
	f.String("dims", "", "Segments, comma-separated, at most 6, or none (default country,device_type,browser,hour,weekday); also region, platform, isp, keyword, c1-c4, referer, text_ad, publisher, utm_*")
	f.String("weekly-budget", "", "Weekly budget to share (default: last week's spend)")
	f.String("step", "", "Budget step, at most the $100 minimum budget (default 25)")
	f.String("payout", "", "Value of a sale (default: revenue per sale)")
	f.String("seed", "", "Seed for the model's samples (default: the window)")
	f.Int("max-sources", 10, fmt.Sprintf("Accounts to plan, most cost first, 1 to %d", autopilotMaxSources))
	autopilotCmd.AddCommand(autopilotSuggestCmd)
	rootCmd.AddCommand(autopilotCmd)
}
