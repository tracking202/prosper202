package cmd

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"os"
	"regexp"
	"strconv"

	"github.com/spf13/cobra"

	"p202/internal/api"
	"p202/internal/output"
)

// pacingPlatforms are Pacing::PLATFORMS: whose budget rules cap a day and the month.
var pacingPlatforms = []string{"none", "google", "microsoft", "meta"}

// pacingMoney is PacingController::MONEY: what the server reads as a money figure.
var pacingMoney = regexp.MustCompile(`^[0-9]{1,12}(\.[0-9]{1,2})?$`)

// pacingMoneyFlags are the figures the caller gives, flag and parameter.
var pacingMoneyFlags = []struct{ flag, param, what string }{
	{"budget", "budget", "the month's budget"},
	{"target_cpa", "target_cpa", "the most a sale should cost on average this month"},
	{"daily_budget", "daily_budget", "the average daily budget set now on the ad platform"},
}

var reportPacingCmd = &cobra.Command{
	Use:   "pacing",
	Short: "Month-end spend at today's pace, and the daily budget that meets a monthly budget or target cost per sale",
	Long: "Forecasts this month's spend, conversions and cost per sale from the account's own days\n" +
		"(the last 63 days through yesterday, in the account's timezone), with its 10th to 90th\n" +
		"percentile range (about 8 months in 10 land in it). Sales still to come on recent clicks count\n" +
		"in the conversions and the cost per sale, and days the spend data has not finished importing\n" +
		"are forecast rather than read. With --budget it gives the chance the month passes it, and the average daily\n" +
		"budget for the days left (today included) that lands on it; with --target-cpa as well, the\n" +
		"daily spend that keeps the month at that cost per sale, which sets the daily budget where it\n" +
		"binds first. --platform applies that ad platform's budget rules (how far a day may run over,\n" +
		"and whether the month is capped), and --daily-budget, the one set now, lets the forecast hold\n" +
		"spend to it. Nothing is read from an ad platform.\n\n" +
		"The month is the current one, so it takes the report filters but no window. The table gives\n" +
		"the figures; --schedule lists the spend to expect each day left at the daily budget.\n" +
		"--json answers everything the server serves.\n\n" +
		"  p202 report pacing --budget 45000\n" +
		"  p202 report pacing --budget 45000 --target-cpa 30 --platform google --daily-budget 1500\n" +
		"  p202 report pacing --budget 8000 --ppc-network-id 3 --schedule",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		params := map[string]string{}
		for _, f := range reportFilterFlags {
			if v := getStringFlagOrDefault(cmd, "report", f); v != "" {
				params[f] = v
			}
		}
		for _, m := range pacingMoneyFlags {
			if !cmd.Flags().Changed(m.flag) {
				continue
			}
			v, _ := cmd.Flags().GetString(m.flag)
			if err := pacingMoneyError(m.flag, v, m.what); err != nil {
				return err
			}
			params[m.param] = v
		}
		if v := enumValue(cmd, "platform"); v != "" {
			params["platform"] = v
		}
		schedule, _ := cmd.Flags().GetBool("schedule")
		if schedule && params["budget"] == "" {
			return validationError("--schedule lists the days of the plan, which is worked out from a monthly budget").
				WithHint("Add --budget with the month's budget: `p202 report pacing --budget 45000 --schedule`.")
		}

		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/pacing", params)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "report_pacing") {
				return withHint(err, "This server has no GET /reports/pacing (capabilities features.report_pacing, 1.9.81 and later): upgrade Prosper202, or read the month's days with `p202 report timeseries --period thismonth --interval day`.")
			}
			return err
		}
		opts := renderOpts()
		if opts.JSON && !opts.NDJSON {
			return render(data)
		}
		answer, err := parsePacing(data)
		if err != nil {
			return err
		}
		rows, columns := answer.figureRows(), []string{"figure", "so_far", "month_end", "range"}
		if schedule {
			rows, columns = answer.scheduleRows(), []string{"date", "weekday", "spend", "month_so_far"}
		}
		flat := map[string]interface{}{"data": rows}
		if answer.ledger != nil {
			flat["spend_ledger"] = answer.ledger
		}
		encoded, err := json.Marshal(flat)
		if err != nil {
			return fmt.Errorf("encoding %d pacing rows: %w", len(rows), err)
		}
		if len(opts.Fields) == 0 && !opts.NDJSON {
			opts.Fields = columns
		}
		if err := output.RenderWith(encoded, opts); err != nil {
			return err
		}
		if !opts.NDJSON && !opts.Quiet {
			for _, line := range answer.lines(schedule) {
				fmt.Fprintln(os.Stderr, line)
			}
			noteTableMoney(cmd, data, encoded)
		}
		return nil
	},
}

// pacingMoneyError refuses a money figure the server would refuse, naming the flag, before a request is sent.
func pacingMoneyError(flag, value, what string) error {
	if pacingMoney.MatchString(value) {
		if n, err := strconv.ParseFloat(value, 64); err == nil && n > 0 {
			return nil
		}
	}
	return validationError("invalid --%s %q; %s: a number above zero with up to 2 decimals and no currency sign or thousands separators (45000 or 52.5)",
		flag, value, what)
}

// pacingAnswer is GET /reports/pacing's answer, read for the human views.
type pacingAnswer struct {
	d      map[string]interface{}
	ledger interface{}
}

func parsePacing(data []byte) (pacingAnswer, error) {
	var top map[string]interface{}
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.UseNumber()
	if err := dec.Decode(&top); err != nil {
		return pacingAnswer{}, fmt.Errorf("parsing the pacing report: %w", err)
	}
	d, ok := top["data"].(map[string]interface{})
	if !ok {
		return pacingAnswer{}, errors.New("parsing the pacing report: the answer has no data object")
	}
	return pacingAnswer{d: d, ledger: top["spend_ledger"]}, nil
}

// at walks the answer by keys; nil where a step is missing or not an object.
func (a pacingAnswer) at(keys ...string) interface{} {
	var v interface{} = a.d
	for _, k := range keys {
		m, ok := v.(map[string]interface{})
		if !ok {
			return nil
		}
		v = m[k]
	}
	return v
}

func (a pacingAnswer) num(keys ...string) (float64, bool) {
	n, ok := a.at(keys...).(json.Number)
	if !ok {
		return 0, false
	}
	f, err := n.Float64()
	return f, err == nil
}

func (a pacingAnswer) str(keys ...string) string {
	s, _ := a.at(keys...).(string)
	return s
}

func (a pacingAnswer) money(keys ...string) string {
	n, ok := a.num(keys...)
	if !ok {
		return "-"
	}
	return formatPacingMoney(n, a.str("currency"))
}

func formatPacingMoney(n float64, currency string) string {
	s := strconv.FormatFloat(math.Abs(n), 'f', 2, 64)
	if n < 0 {
		s = "-" + s
	}
	if currency == "" {
		return s
	}
	return s + " " + currency
}

// plain: a money figure as a flag takes it, 2 decimals and no currency.
func (a pacingAnswer) plain(keys ...string) string {
	n, ok := a.num(keys...)
	if !ok {
		return "-"
	}
	return strconv.FormatFloat(n, 'f', 2, 64)
}

func (a pacingAnswer) count(keys ...string) string {
	n, ok := a.num(keys...)
	if !ok {
		return "-"
	}
	return strconv.FormatFloat(math.Round(n), 'f', 0, 64)
}

func (a pacingAnswer) percent(keys ...string) string {
	n, ok := a.num(keys...)
	if !ok {
		return "-"
	}
	return strconv.FormatFloat(math.Round(n*100), 'f', 0, 64) + "%"
}

func (a pacingAnswer) flagged(name string) bool {
	flags, _ := a.at("plan", "flags").([]interface{})
	for _, f := range flags {
		if f == name {
			return true
		}
	}
	return false
}

// soFar names the month-so-far figure the server expects (spend with unfinished days at their expected
// spend, sales with those still to come), falling back to the recorded one from a server that has none.
func (a pacingAnswer) soFar(expected, recorded string) []string {
	if a.at("so_far", expected) != nil {
		return []string{"so_far", expected}
	}
	return []string{"so_far", recorded}
}

// figureRows: the month so far, where it ends if nothing changes, and its 10th to 90th percentile range.
func (a pacingAnswer) figureRows() []map[string]interface{} {
	if tracked, _ := a.at("tracked").(bool); !tracked {
		return []map[string]interface{}{}
	}
	rows := []map[string]interface{}{
		{"figure": "Spend", "so_far": a.money(a.soFar("spend_expected", "spend")...), "month_end": a.money("forecast", "spend", "mid"),
			"range": a.money("forecast", "spend", "low") + " to " + a.money("forecast", "spend", "high")},
		{"figure": "Conversions", "so_far": a.count(a.soFar("conversions_expected", "conversions")...), "month_end": a.count("forecast", "conversions", "mid"),
			"range": a.count("forecast", "conversions", "low") + " to " + a.count("forecast", "conversions", "high")},
		{"figure": "Cost per sale", "so_far": a.money("so_far", "cpa"), "month_end": a.money("forecast", "cpa"), "range": ""},
	}
	_, observedRevenue := a.num("so_far", "revenue")
	_, forecastRevenue := a.num("forecast", "revenue")
	if observedRevenue || forecastRevenue {
		rows = append(rows, map[string]interface{}{"figure": "Revenue", "so_far": a.money("so_far", "revenue"), "month_end": a.money("forecast", "revenue"), "range": ""})
	}
	if _, ok := a.num("budget"); ok {
		rows = append(rows, map[string]interface{}{"figure": "Budget", "so_far": "", "month_end": a.money("budget"),
			"range": a.percent("forecast", "chance_over_budget") + " chance over"})
	}
	if _, ok := a.num("plan", "daily_budget"); ok {
		rows = append(rows, map[string]interface{}{"figure": "Daily budget to set", "so_far": a.money("pace", "last_7_days") + " a day (last 7)",
			"month_end": a.money("plan", "daily_budget") + " a day", "range": ""})
	}
	return rows
}

// scheduleRows: each day left at the daily budget to set, and the month's spend through it.
func (a pacingAnswer) scheduleRows() []map[string]interface{} {
	days, _ := a.at("plan", "schedule").([]interface{})
	rows := make([]map[string]interface{}, 0, len(days))
	for _, d := range days {
		day, _ := d.(map[string]interface{})
		rows = append(rows, map[string]interface{}{
			"date": day["date"], "weekday": day["weekday"], "spend": day["spend"], "month_so_far": day["month_so_far"],
		})
	}
	return rows
}

// lines: the answer in words, for stderr under the table; what the table cannot show.
func (a pacingAnswer) lines(schedule bool) []string {
	var out []string
	month := a.str("month", "month")
	if tracked, _ := a.at("tracked").(bool); tracked {
		done, _ := a.num("month", "days_done")
		left, _ := a.num("month", "days_left")
		out = append(out, fmt.Sprintf("%s: %s read through yesterday, %s left with today, in %s.", month, pacingDays(done), pacingDays(left), a.str("timezone")))
		if toCome, ok := a.num("so_far", "conversions_to_come"); ok && toCome >= 0.5 {
			out = append(out, fmt.Sprintf("Conversions so far: %s in, about %s still to come on this month's clicks.", a.count("so_far", "conversions"), a.count("so_far", "conversions_to_come")))
		}
		if usable, _ := a.at("last_month", "usable").(bool); usable && a.at("budget") == nil {
			out = append(out, fmt.Sprintf("No --budget given. Last month (%s) spent %s: `--budget %s` plans against that.",
				a.str("last_month", "month"), a.money("last_month", "spend"), a.plain("last_month", "spend")))
		}
		switch a.str("verdict") {
		case "over":
			out = append(out, fmt.Sprintf("At this pace the month spends about %s, over the %s budget (%s chance).", a.money("forecast", "spend", "mid"), a.money("budget"), a.percent("forecast", "chance_over_budget")))
		case "under":
			out = append(out, fmt.Sprintf("At this pace the month spends about %s, under the %s budget (%s chance of passing it).", a.money("forecast", "spend", "mid"), a.money("budget"), a.percent("forecast", "chance_over_budget")))
		case "on_budget":
			out = append(out, fmt.Sprintf("At this pace the month lands on the %s budget.", a.money("budget")))
		}
	}
	out = append(out, a.planLines()...)
	out = append(out, a.targetLines()...)
	if schedule && a.at("plan", "schedule") != nil {
		if days, _ := a.at("plan", "schedule").([]interface{}); len(days) > 0 {
			out = append(out, "The days follow the weekday pattern at the daily budget to set; platforms move spend between days on their own, and the average is what you set.")
		}
	}
	notes, _ := a.at("notes").([]interface{})
	for _, n := range notes {
		if s, ok := n.(string); ok {
			out = append(out, "Note: "+s)
		}
	}
	return out
}

func (a pacingAnswer) planLines() []string {
	if a.at("plan") == nil {
		return nil
	}
	label := a.str("platform", "label")
	var out []string
	switch a.str("plan", "set_by") {
	case "budget_spent":
		over := ""
		if remaining, ok := a.num("plan", "remaining"); ok && remaining < -0.005 {
			over = ", " + formatPacingMoney(-remaining, a.str("currency")) + " over"
		}
		out = append(out, fmt.Sprintf("The budget is already spent: %s of %s%s. Pause or cut to the minimum for the days left, or agree the overage now.", a.money(a.soFar("spend_expected", "spend")...), a.money("budget"), over))
	case "target":
		out = append(out, fmt.Sprintf("Set the average daily budget to %s: that keeps the month at the %s cost per sale. The full budget's pace would be %s a day.", a.money("plan", "daily_budget"), a.money("target_cpa"), a.money("plan", "even_pace")))
	default:
		left, _ := a.num("plan", "days_left")
		out = append(out, fmt.Sprintf("Set the average daily budget to %s: that spends the %s left over %s, today included.", a.money("plan", "daily_budget"), a.money("plan", "remaining"), pacingDays(left)))
	}
	if change, ok := a.num("plan", "change_vs_last_7_days"); ok && math.Abs(change) >= 0.03 {
		way := "more"
		if change < 0 {
			way = "less"
		}
		out = append(out, fmt.Sprintf("That is %.0f%% %s than the last 7 days' %s a day.", math.Abs(change)*100, way, a.money("pace", "last_7_days")))
	}
	if a.flagged("platform_caps_month") {
		out = append(out, fmt.Sprintf("%s caps the rest of the month at the new daily budget times the days left, so the month can't pass %s; one day can still spend up to %s.", label, a.money("plan", "month_cap"), a.money("plan", "day_cap")))
	}
	if a.flagged("day_can_run_over") {
		out = append(out, fmt.Sprintf("%s can run a day over, up to about %s, and states no monthly cap for daily budgets: check the pace again in a week.", label, a.money("plan", "day_cap")))
	}
	if a.flagged("not_budget_limited") {
		out = append(out, fmt.Sprintf("Spend has been %s of the %s daily budget, so the budget is not what holds spend back: a higher one may not spend.", a.percent("share_of_daily_budget"), a.money("daily_budget")))
	}
	if a.flagged("big_jump") {
		out = append(out, "That is more than double the recent pace, and doubling spend in a few days usually costs more per sale.")
	}
	if a.flagged("daily_budget_holds_forecast") {
		out = append(out, fmt.Sprintf("Under the rules of %s, the %s daily budget held spend down in %s of the simulated months, so the forecast already allows for it.", label, a.money("daily_budget"), a.percent("forecast", "capped_share")))
	}
	return out
}

func (a pacingAnswer) targetLines() []string {
	if a.at("target") == nil {
		return nil
	}
	target := a.money("target_cpa")
	var out []string
	switch a.str("target", "state") {
	case "no_conversions":
		out = append(out, "No conversions in the last 42 days, so there is nothing to judge the "+target+" target by.")
	case "no_recent_spend":
		out = append(out, "Nothing was spent in the last 7 days, so there is no pace to judge the "+target+" target by.")
	case "out_of_reach":
		where, reach := "back to", "No daily spend up to three times the recent pace gets it there"
		if a.at("plan") != nil {
			where, reach = "within the budget to", "No daily spend within the budget gets it there, only a better rate does"
		}
		soFar := fmt.Sprintf("it is at %s per sale so far", a.money("so_far", "cpa"))
		if _, ok := a.num("so_far", "cpa"); !ok {
			soFar = fmt.Sprintf("no sales yet this month on %s spent", a.money("so_far", "spend"))
		}
		out = append(out, fmt.Sprintf("The month can't get %s the %s target (%s): the lowest it can land is near %s per sale, at about %s a day. %s.", where, target, soFar, a.money("target", "best_month_cpa"), a.money("target", "best_daily_spend"), reach))
	case "budget_spent":
		out = append(out, "The "+target+" target has nothing left to limit: the month's budget is already spent.")
	case "not_limiting":
		out = append(out, fmt.Sprintf("The %s target is not what limits spend: even %s a day keeps the month under it.", target, a.money("target", "daily_spend")))
	case "on_target":
		out = append(out, fmt.Sprintf("Spending the budget keeps the month under %s per sale (about %s); up to about %s a day still would.", target, a.money("target", "month_cpa_at_budget"), a.money("target", "daily_spend")))
	case "binds":
		line := fmt.Sprintf("Hold at %s a day to land on %s per sale", a.money("target", "daily_spend"), target)
		lo, okLo := a.num("target", "daily_spend_low")
		hi, okHi := a.num("target", "daily_spend_high")
		if okLo && okHi {
			line += fmt.Sprintf(" (likely %s to %s)", formatPacingMoney(math.Min(lo, hi), a.str("currency")), formatPacingMoney(math.Max(lo, hi), a.str("currency")))
		} else {
			line += " (a rough figure: check again in a week)"
		}
		if _, ok := a.num("target", "month_cpa_at_budget"); ok {
			line += fmt.Sprintf("; the full budget would take the month to about %s", a.money("target", "month_cpa_at_budget"))
		}
		out = append(out, line+".")
	}
	if _, ok := a.num("target", "next_sale_cost"); ok {
		out = append(out, fmt.Sprintf("The next sale costs about %s, against %s on average at today's pace.", a.money("target", "next_sale_cost"), a.money("pace", "cost_per_sale")))
	}
	if rough, _ := a.at("target", "rough").(bool); rough {
		out = append(out, "The budget's pace is far from recent spend, so treat the target's figures as rough.")
	}
	return out
}

func pacingDays(n float64) string {
	if n == 1 {
		return "1 day"
	}
	return fmt.Sprintf("%.0f days", n)
}

func init() {
	addReportFilterFlags(reportPacingCmd)
	reportPacingCmd.Flags().String("budget", "", "The month's budget (45000): the forecast's chance of passing it, and the daily budget that lands on it")
	reportPacingCmd.Flags().String("target_cpa", "", "The most a sale should cost on average this month: the daily spend that keeps the month there")
	reportPacingCmd.Flags().String("daily_budget", "", "The average daily budget set now on the ad platform, which caps the forecast under --platform's rules")
	reportPacingCmd.Flags().String("platform", "", "Whose budget rules cap a day and the month (default none): {values}")
	enumFlag(reportPacingCmd, "platform", newEnum(pacingPlatforms))
	reportPacingCmd.Flags().Bool("schedule", false, "List the spend to expect each day left at the daily budget to set (needs --budget)")
	reportCmd.AddCommand(reportPacingCmd)
}
