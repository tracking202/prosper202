package cmd

import (
	"encoding/json"
	"fmt"
	"io"
	"math"
	"os"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/spf13/cobra"

	"p202/internal/api"
	"p202/internal/output"
)

// reportNow is the clock report windows resolve "now" against; tests pin it.
var reportNow = time.Now

// analyticsFilterFlags are the filters analytics passes to reports/breakdown:
// every report filter (reportFilterFlags).
var analyticsFilterFlags = reportFilterFlags

// splitDefaultDays is the window --split-at compares when none is given: the
// last 90×24 hours ending now, as --days 90.
const splitDefaultDays = 90

// splitPerDaySorts are the --sort keys that rank --split-at rows by per-day change.
var splitPerDaySorts = []string{"clicks_per_day", "conversions_per_day", "revenue_per_day"}

// splitMetrics are the breakdown fields --split-at compares, by output name.
var splitMetrics = []struct{ name, field string }{
	{"clicks", "total_clicks"},
	{"conversions", "total_leads"},
	{"revenue", "total_income"},
}

// splitSpan is an inclusive range of unix seconds, as the server applies
// time_from (>=) and time_to (<=).
type splitSpan struct{ from, to int64 }

func (s splitSpan) seconds() int64 { return s.to - s.from + 1 }
func (s splitSpan) days() float64  { return float64(s.seconds()) / 86400 }

type splitPlan struct {
	at            int64
	window        splitSpan
	windowSource  string
	before, after splitSpan
	sortMetric    string // clicks, conversions or revenue
	sortPerDay    bool   // rank by the change in the per-day rate, not the total
	sortDir       string
	limit, offset int // limit 0 = every row
}

func (p *splitPlan) sortField() string {
	if p.sortPerDay {
		return p.sortMetric + "_per_day_change"
	}
	return p.sortMetric + "_change"
}

// splitPlanFromFlags validates --split-at and everything it depends on,
// before any client is built. It returns nil without --split-at.
func splitPlanFromFlags(cmd *cobra.Command) (*splitPlan, error) {
	if !cmd.Flags().Changed("split-at") {
		return nil, nil
	}
	raw, _ := cmd.Flags().GetString("split-at")
	at, err := parseSplitAt(raw)
	if err != nil {
		return nil, err
	}
	window, source, err := splitWindowFromFlags(cmd)
	if err != nil {
		return nil, err
	}
	if at <= window.from {
		return nil, validationError("--split-at %s is not after the window start %s (%s), so the before side would be empty", utcStamp(at), utcStamp(window.from), source).
			WithHint("Start the window earlier (--days N or --time-from <unix>) or pick a later --split-at.")
	}
	if at > window.to {
		return nil, validationError("--split-at %s is after the window end %s (%s), so the after side would be empty", utcStamp(at), utcStamp(window.to), source).
			WithHint("Pick a --split-at inside the window, or end the window later with --time-to <unix> (the default end is now).")
	}
	plan := &splitPlan{
		at:           at,
		window:       window,
		windowSource: source,
		before:       splitSpan{window.from, at - 1},
		after:        splitSpan{at, window.to},
		sortMetric:   "clicks",
	}
	if err := plan.readSortFlags(cmd); err != nil {
		return nil, err
	}
	return plan, nil
}

// parseSplitAt reads YYYY-MM-DD as 00:00 UTC, or unix seconds.
func parseSplitAt(raw string) (int64, error) {
	raw = strings.TrimSpace(raw)
	if t, err := time.Parse("2006-01-02", raw); err == nil {
		return t.Unix(), nil
	}
	if n, err := strconv.ParseInt(raw, 10, 64); err == nil && n > 0 {
		if n > 99999999999 {
			return 0, validationError("--split-at %s looks like milliseconds; it takes unix seconds or a date", raw).
				WithHint("Drop the last three digits (--split-at %d), or pass a date: --split-at %s.", n/1000, time.Unix(n/1000, 0).UTC().Format("2006-01-02"))
		}
		return n, nil
	}
	return 0, validationError("invalid --split-at %q: pass a date YYYY-MM-DD (read as 00:00 UTC) or unix seconds", raw).
		WithHint("Use --split-at YYYY-MM-DD (00:00 UTC) or --split-at <unix-seconds>; choose a point inside the window (default --days 90).")
}

// splitWindowFromFlags resolves the analytics window flags (via
// applyReportWindow, so --period still wins over --days) to explicit bounds.
func splitWindowFromFlags(cmd *cobra.Command) (splitSpan, string, error) {
	period, _ := cmd.Flags().GetString("period")
	days, _ := cmd.Flags().GetInt("days")
	timeFrom, _ := cmd.Flags().GetString("time_from")
	timeTo, _ := cmd.Flags().GetString("time_to")
	params := map[string]string{}
	if err := applyReportWindow(params, strings.TrimSpace(period), days, strings.TrimSpace(timeFrom), strings.TrimSpace(timeTo)); err != nil {
		return splitSpan{}, "", err
	}
	now := reportNow().Unix()
	if p := params["period"]; p != "" {
		if p == "alltime" {
			return splitSpan{}, "", validationError("--period alltime cannot be split: it has no start, so the before side would be unbounded").
				WithHint("Start the window with --time-from <unix> (the end defaults to now), or use --days N.")
		}
		// Every other period starts at a midnight in the account's timezone
		// (TimeBound::period()), lastN included: today so far and the N whole
		// days before it, as the pages count Last N Days. The split computed
		// lastN as now minus N×24 hours, so its window started up to a day
		// after the one the same --period reads without --split-at (at 11:11
		// UTC, --period last7 split from 11:11 seven days back, not from a
		// midnight), its earliest clicks left out with nothing said. The CLI
		// cannot see that midnight; --days N is the window it can compute.
		hint := "Use --days N (the last N×24 hours, ending now), or pass the window as unix seconds (--time-from <unix> --time-to <unix>)."
		if rest, ok := strings.CutPrefix(p, "last"); ok {
			if n, err := strconv.Atoi(rest); err == nil {
				hint = fmt.Sprintf("Use --days %d for the last %d×24 hours ending now, or pass the account's midnight %d days ago as --time-from <unix> for the window --period %s reads.", n, n, n, p)
			}
		}
		return splitSpan{}, "", validationError("--period %s cannot be split: its bounds follow the account's midnight, which the CLI cannot see", p).
			WithHint("%s", hint)
	}
	if params["time_from"] == "" && params["time_to"] == "" {
		return splitSpan{now - splitDefaultDays*86400, now}, fmt.Sprintf("default --days %d", splitDefaultDays), nil
	}
	if params["time_from"] == "" {
		return splitSpan{}, "", validationError("--time-to without --time-from leaves the before side of --split-at unbounded").
			WithHint("Add --time-from <unix>, or use --days N instead.")
	}
	from, err := parseUnixFlag("--time-from", params["time_from"])
	if err != nil {
		return splitSpan{}, "", err
	}
	to := now
	if params["time_to"] != "" {
		if to, err = parseUnixFlag("--time-to", params["time_to"]); err != nil {
			return splitSpan{}, "", err
		}
	}
	source := "--time-from/--time-to"
	switch {
	case timeFrom == "" && timeTo == "":
		source = fmt.Sprintf("--days %d", days)
	case params["time_to"] == "":
		source = "--time-from to now"
	}
	if to < from {
		return splitSpan{}, "", validationError("the window is empty: --time-to %s is before --time-from %s", utcStamp(to), utcStamp(from)).
			WithHint("Swap the two values; both are unix seconds and --time-to is the later one.")
	}
	return splitSpan{from, to}, source, nil
}

func parseUnixFlag(flag, raw string) (int64, error) {
	n, err := strconv.ParseInt(strings.TrimSpace(raw), 10, 64)
	if err != nil || n < 0 {
		return 0, validationError("%s must be unix seconds with --split-at, got %q", flag, raw).
			WithHint("Pass --time-from/--time-to as unix seconds, or choose a relative window with --days N.")
	}
	return n, nil
}

// readSortFlags maps --sort/--sort-dir/--limit/--offset onto the merged rows.
func (p *splitPlan) readSortFlags(cmd *cobra.Command) error {
	sortBy, _ := cmd.Flags().GetString("sort")
	if sortBy = strings.ToLower(strings.TrimSpace(sortBy)); sortBy != "" {
		base := strings.TrimSuffix(sortBy, "_per_day")
		p.sortPerDay = base != sortBy
		if mapped, ok := analyticsSortAliases[base]; ok {
			base = mapped
		}
		switch base {
		case "total_clicks":
			p.sortMetric = "clicks"
		case "total_leads":
			p.sortMetric = "conversions"
		case "total_income":
			p.sortMetric = "revenue"
		default:
			return validationError("--sort %s is not available with --split-at; valid: clicks, conversions, revenue (absolute change in the total) or clicks_per_day, conversions_per_day, revenue_per_day (absolute change in the per-day rate)", sortBy).
				WithHint("The default ranks by the absolute change in clicks; pass --sort clicks_per_day when the two sides differ in length.")
		}
	}
	sortDir, _ := cmd.Flags().GetString("sort-dir")
	switch sortDir = strings.ToUpper(strings.TrimSpace(sortDir)); sortDir {
	case "":
		p.sortDir = "DESC"
	case "ASC", "DESC":
		p.sortDir = sortDir
	default:
		return validationError("--sort-dir must be ASC or DESC")
	}
	for _, f := range []struct {
		name string
		dst  *int
		min  int
	}{{"limit", &p.limit, 1}, {"offset", &p.offset, 0}} {
		raw, _ := cmd.Flags().GetString(f.name)
		if raw = strings.TrimSpace(raw); raw == "" {
			continue
		}
		n, err := strconv.Atoi(raw)
		if err != nil || n < f.min {
			return validationError("--%s must be a whole number of at least %d, got %q", f.name, f.min, raw).
				WithHint("With --split-at, --limit and --offset apply to the merged, ranked rows.")
		}
		*f.dst = n
	}
	return nil
}

// splitAgg is one dimension value's totals on each side.
type splitAgg struct {
	key           string
	id, name      interface{}
	before, after [3]float64 // in splitMetrics order
	others        [2]otherSums
}

// otherSums is revenue in other currencies than the account's, by code ("" where none was recorded): amount and
// conversions. The revenue beside it leaves it out, and nothing converts it.
type otherSums map[string][2]float64

func (o *otherSums) add(row map[string]interface{}) {
	list, _ := row[summaryOtherCurrenciesField].([]interface{})
	for _, item := range list {
		entry, _ := item.(map[string]interface{})
		if !hasOtherMoney([]interface{}{item}) {
			continue
		}
		amount := toFloat(entry["amount"])
		if *o == nil {
			*o = otherSums{}
		}
		code, _ := entry[summaryCurrencyField].(string)
		sum := (*o)[code]
		(*o)[code] = [2]float64{sum[0] + amount, sum[1] + toFloat(entry["conversions"])}
	}
}

// list is the sums as the server's other_currencies lists them.
func (o otherSums) list() []map[string]interface{} {
	codes := make([]string, 0, len(o))
	for code := range o {
		codes = append(codes, code)
	}
	sort.Strings(codes)
	out := make([]map[string]interface{}, 0, len(o))
	for _, code := range codes {
		entry := map[string]interface{}{summaryCurrencyField: code, "conversions": o[code][1], "amount": roundTo(o[code][0], 5)}
		if code == "" {
			entry[summaryCurrencyField] = nil
		}
		out = append(out, entry)
	}
	return out
}

// revenueChangeKnown: a row that also earned in another currency has no change in revenue. A sale that moved from one
// currency to the other would read as one lost or won.
func (a *splitAgg) revenueChangeKnown() bool { return len(a.others[0])+len(a.others[1]) == 0 }

func perDay(v float64, s splitSpan) float64 { return v / s.days() }

// splitLateSalesDays is how recent a side's end must be for its sales to be
// still arriving: Prosper202 counts a sale on its click's day, and
// `report late-sales` looks 30 days past a click by default.
const splitLateSalesDays = 30

// splitLateSalesNote says why conversions and revenue on a recent side read
// low. A count, not a guess: the account's delay is not read here.
const splitLateSalesNote = "Sales are counted on the click's day, so a side ending in the last 30 days may still be collecting sales: " +
	"its conversions and revenue read low until they arrive. Compare clicks, or read each day's expected final count with `p202 report late-sales`."

// splitCurrencyNote is said when part of the revenue compared is in another currency than the account's.
const splitCurrencyNote = "%d value(s) also earned in another currency than the account's. Nothing converts it, so revenue leaves it out " +
	"and their revenue change is empty; --json lists it in other_currencies_before and other_currencies_after. Compare conversions, which count every currency."

// salesStillComing reports whether a side ends recently enough that sales
// on its clicks may still be arriving.
func salesStillComing(s splitSpan, now time.Time) bool {
	return s.to > now.Unix()-splitLateSalesDays*86400
}

// runAnalyticsSplit fetches the breakdown for both sides, every page, and
// renders one row per dimension value.
func runAnalyticsSplit(cmd *cobra.Command, c *api.Client, groupBy string, plan *splitPlan) error {
	base := map[string]string{"breakdown": groupBy}
	for _, filter := range analyticsFilterFlags {
		if v, _ := cmd.Flags().GetString(filter); v != "" {
			base[filter] = v
		}
	}
	sides := []struct {
		name string
		span splitSpan
		rows []map[string]interface{}
	}{{name: "before", span: plan.before}, {name: "after", span: plan.after}}
	for i := range sides {
		params := make(map[string]string, len(base)+2)
		for k, v := range base {
			params[k] = v
		}
		params["time_from"] = strconv.FormatInt(sides[i].span.from, 10)
		params["time_to"] = strconv.FormatInt(sides[i].span.to, 10)
		rows, err := fetchAllRowsPaged(c, "reports/breakdown", params, breakdownPageSize)
		if err != nil {
			return fmt.Errorf("fetching the %s side (%s .. %s): %w", sides[i].name, utcStamp(sides[i].span.from), utcStamp(sides[i].span.to), err)
		}
		sides[i].rows = rows
	}

	aggs := mergeSplitSides(sides[0].rows, sides[1].rows)
	sortSplitAggs(aggs, plan)
	var totals [2][3]float64
	mixed := 0
	for _, a := range aggs {
		if !a.revenueChangeKnown() {
			mixed++
		}
		for i := range splitMetrics {
			totals[0][i] += a.before[i]
			totals[1][i] += a.after[i]
		}
	}
	page := aggs
	if plan.offset >= len(page) {
		page = nil
	} else {
		page = page[plan.offset:]
	}
	if plan.limit > 0 && len(page) > plan.limit {
		page = page[:plan.limit]
	}
	rows := make([]map[string]interface{}, 0, len(page))
	for _, a := range page {
		rows = append(rows, splitRow(a, plan))
	}

	now := reportNow()
	meta := map[string]interface{}{
		"group_by":     groupBy,
		"split_at":     plan.at,
		"split_at_utc": utcStamp(plan.at),
		"window": map[string]interface{}{
			"source":    plan.windowSource,
			"time_from": plan.window.from,
			"time_to":   plan.window.to,
		},
		"before":   splitSideMeta(plan.before, totals[0], len(sides[0].rows), now),
		"after":    splitSideMeta(plan.after, totals[1], len(sides[1].rows), now),
		"sort":     plan.sortField(),
		"sort_by":  "absolute value",
		"sort_dir": plan.sortDir,
		"rows":     len(aggs),
		"returned": len(rows),
	}
	if salesStillComing(plan.after, now) {
		meta["note"] = splitLateSalesNote
	}
	if mixed > 0 {
		var others [2]otherSums
		for i := range sides {
			for _, r := range sides[i].rows {
				others[i].add(r)
			}
			meta[sides[i].name].(map[string]interface{})[summaryOtherCurrenciesField] = others[i].list()
		}
		meta["currency_note"] = fmt.Sprintf(splitCurrencyNote, mixed)
	}
	payload, err := json.Marshal(map[string]interface{}{"data": rows, "meta": meta})
	if err != nil {
		return fmt.Errorf("encoding the comparison: %w", err)
	}
	if !jsonOutput {
		// Before the totals, whose revenue is the account's currency's alone.
		if mixed > 0 {
			fmt.Fprintf(os.Stderr, "Note: "+splitCurrencyNote+"\n", mixed)
		}
		printSplitSummary(os.Stderr, plan, totals, len(aggs), len(rows), now)
	}
	return renderWithColumns(payload, splitTableColumns(), splitAllColumns())
}

// mergeSplitSides joins both sides by the breakdown's id; a value seen on
// one side only gets zeros on the other.
func mergeSplitSides(before, after []map[string]interface{}) []*splitAgg {
	byKey := map[string]*splitAgg{}
	var aggs []*splitAgg
	for side, rows := range [][]map[string]interface{}{before, after} {
		for _, r := range rows {
			key := scalarString(r["id"])
			if key == "" {
				key = "name:" + scalarString(r["name"])
			}
			a := byKey[key]
			if a == nil {
				a = &splitAgg{key: key, id: normalizeID(r["id"]), name: r["name"]}
				byKey[key] = a
				aggs = append(aggs, a)
			}
			if scalarString(a.name) == "" {
				a.name = r["name"]
			}
			a.others[side].add(r)
			for i, m := range splitMetrics {
				if side == 0 {
					a.before[i] += toFloat(r[m.field])
				} else {
					a.after[i] += toFloat(r[m.field])
				}
			}
		}
	}
	return aggs
}

// sortSplitAggs ranks by the absolute change of the sort metric (total, or
// per-day rate), ties broken by id so the order is stable across runs.
func sortSplitAggs(aggs []*splitAgg, plan *splitPlan) {
	idx := 0
	for i, m := range splitMetrics {
		if m.name == plan.sortMetric {
			idx = i
		}
	}
	key := func(a *splitAgg) float64 {
		if plan.sortMetric == "revenue" && !a.revenueChangeKnown() {
			// No change to rank by: after every row with one, in either direction.
			if plan.sortDir == "ASC" {
				return math.Inf(1)
			}
			return -1
		}
		if plan.sortPerDay {
			return math.Abs(perDay(a.after[idx], plan.after) - perDay(a.before[idx], plan.before))
		}
		return math.Abs(a.after[idx] - a.before[idx])
	}
	sort.SliceStable(aggs, func(i, j int) bool {
		ki, kj := key(aggs[i]), key(aggs[j])
		if ki != kj {
			if plan.sortDir == "ASC" {
				return ki < kj
			}
			return ki > kj
		}
		return lessID(aggs[i].key, aggs[j].key)
	})
}

// lessID orders numeric ids numerically and anything else as text.
func lessID(a, b string) bool {
	ai, errA := strconv.ParseInt(a, 10, 64)
	bi, errB := strconv.ParseInt(b, 10, 64)
	if errA == nil && errB == nil {
		return ai < bi
	}
	return a < b
}

func splitRow(a *splitAgg, plan *splitPlan) map[string]interface{} {
	row := map[string]interface{}{"id": a.id, "name": a.name}
	for i, m := range splitMetrics {
		b, af := a.before[i], a.after[i]
		pb, pa := perDay(b, plan.before), perDay(af, plan.after)
		row[m.name+"_before"] = roundTo(b, 4)
		row[m.name+"_after"] = roundTo(af, 4)
		row[m.name+"_change"] = roundTo(af-b, 4)
		row[m.name+"_change_pct"] = pctChange(b, af)
		row[m.name+"_per_day_before"] = roundTo(pb, 4)
		row[m.name+"_per_day_after"] = roundTo(pa, 4)
		row[m.name+"_per_day_change"] = roundTo(pa-pb, 4)
		row[m.name+"_per_day_change_pct"] = pctChange(pb, pa)
	}
	if !a.revenueChangeKnown() {
		for _, f := range []string{"revenue_change", "revenue_change_pct", "revenue_per_day_change", "revenue_per_day_change_pct"} {
			row[f] = nil
		}
		row["other_currencies_before"], row["other_currencies_after"] = a.others[0].list(), a.others[1].list()
	}
	return row
}

// pctChange is the percent change from before to after; nil (JSON null)
// when before is 0, where no percentage exists.
func pctChange(before, after float64) interface{} {
	if before == 0 {
		return nil
	}
	return roundTo((after-before)/before*100, 2)
}

func splitSideMeta(s splitSpan, totals [3]float64, rows int, now time.Time) map[string]interface{} {
	m := map[string]interface{}{
		"sales_still_coming": salesStillComing(s, now),
		"time_from":          s.from,
		"time_to":            s.to,
		"time_from_utc":      utcStamp(s.from),
		"time_to_utc":        utcStamp(s.to),
		"seconds":            s.seconds(),
		"days":               roundTo(s.days(), 4),
		"rows":               rows,
	}
	for i, metric := range splitMetrics {
		m[metric.name] = roundTo(totals[i], 4)
		m[metric.name+"_per_day"] = roundTo(perDay(totals[i], s), 4)
	}
	return m
}

func printSplitSummary(w io.Writer, plan *splitPlan, totals [2][3]float64, rows, shown int, now time.Time) {
	fmt.Fprintf(w, "Split at %s (%d); window: %s\n", utcStamp(plan.at), plan.at, plan.windowSource)
	for i, side := range []struct {
		name string
		span splitSpan
	}{{"before", plan.before}, {"after", plan.after}} {
		fmt.Fprintf(w, "  %-6s %s .. %s  %.2f days", side.name, utcStamp(side.span.from), utcStamp(side.span.to), side.span.days())
		for j, m := range splitMetrics {
			fmt.Fprintf(w, "  %s %s (%s/day)", m.name, strconv.FormatFloat(roundTo(totals[i][j], 2), 'f', -1, 64),
				strconv.FormatFloat(roundTo(perDay(totals[i][j], side.span), 2), 'f', -1, 64))
		}
		fmt.Fprintln(w)
	}
	fmt.Fprintf(w, "%d value(s), %d shown, ranked by |%s| %s.", rows, shown, plan.sortField(), plan.sortDir)
	if plan.before.seconds() != plan.after.seconds() {
		fmt.Fprint(w, " The sides differ in length: compare the *_per_day columns, not the totals.")
	}
	fmt.Fprintln(w)
	if salesStillComing(plan.after, now) {
		fmt.Fprintln(w, splitLateSalesNote)
	}
}

func splitAllColumns() []string {
	cols := []string{"id", "name"}
	for _, m := range splitMetrics {
		for _, s := range []string{"_before", "_after", "_change", "_change_pct", "_per_day_before", "_per_day_after", "_per_day_change", "_per_day_change_pct"} {
			cols = append(cols, m.name+s)
		}
	}
	return cols
}

// splitTableColumns is the human table's default: every clicks column, the
// totals and percent change for the rest (--json and --csv carry all).
func splitTableColumns() []string {
	return []string{"id", "name",
		"clicks_before", "clicks_after", "clicks_change", "clicks_change_pct",
		"clicks_per_day_before", "clicks_per_day_after", "clicks_per_day_change_pct",
		"conversions_before", "conversions_after", "conversions_change_pct",
		"revenue_before", "revenue_after", "revenue_change_pct"}
}

// renderWithColumns renders data in the given column order unless --fields
// chose the columns; JSON and NDJSON output are unaffected.
func renderWithColumns(data []byte, table, csv []string) error {
	opts := renderOpts()
	if len(opts.Fields) == 0 {
		if opts.CSV {
			opts.Fields = csv
		} else {
			opts.Fields = table
		}
	}
	return output.RenderWith(data, opts)
}

func utcStamp(unix int64) string {
	return time.Unix(unix, 0).UTC().Format(time.RFC3339)
}

func init() {
	analyticsCmd.Flags().String("split-at", "", "Compare before/after this moment: YYYY-MM-DD (00:00 UTC) or unix seconds. Splits the window "+
		"(--days N, or --time-from/--time-to in unix seconds; default --days "+strconv.Itoa(splitDefaultDays)+") into [start, split) and [split, end] "+
		"and returns one row per value: clicks/conversions/revenue before, after, change, change %, and per-day rates. "+
		"--sort clicks|conversions|revenue[_per_day] ranks by absolute change (default clicks)")
}
