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
	"github.com/spf13/pflag"

	"p202/internal/api"
	"p202/internal/output"
)

// channelMixMeasures are ChannelMix::MEASURES: what counts as a sale.
var channelMixMeasures = []string{"revenue", "conversions"}

// channelMixPercent is ChannelMixController::PERCENT: what the server reads as a margin.
var channelMixPercent = regexp.MustCompile(`^[0-9]{1,3}(\.[0-9]{1,2})?$`)

// channelMixWeeks are MixModel::MIN_WEEKS and MAX_WEEKS.
const channelMixMinWeeks, channelMixMaxWeeks = 20, 156

var reportChannelMixCmd = &cobra.Command{
	Use:   "channel-mix",
	Short: "What each traffic source's spend adds to total sales, and the budget move that pays",
	Long: "Fits a weekly channel-mix model to the account's own weeks: total sales each week against\n" +
		"each traffic source's spend, with spend carrying over into later weeks and levelling off as it\n" +
		"grows, plus a trend and (from a year of weeks) a yearly season. For each traffic source it gives\n" +
		"the sales its spend adds, through whichever clicks, beside the sales its own clicks\n" +
		"are credited with; what $1 returns on average and what the next $1 returns; and an 80% range\n" +
		"from reruns of the model (on test weeks with a known answer, it held the true return about 8\n" +
		"times in 10). Then the one budget move the model can stand behind, if any: with --margin, a\n" +
		"source whose next $1 clearly falls short of break-even or clearly clears it. A source whose\n" +
		"spend rises and falls with demand is given no budget: the weeks cannot tell its return from\n" +
		"demand's. Nothing is read from an ad platform.\n\n" +
		"The weeks are whole weeks (Monday to Sunday, in the account's timezone) back from this one, so\n" +
		"it takes the report filters but no window and no --ppc-network-id: it splits sales across\n" +
		"every traffic source. The table gives each source; --weekly lists each week's sales split into\n" +
		"base and paid traffic. --json answers everything the server serves.\n\n" +
		"  p202 report channel-mix\n" +
		"  p202 report channel-mix --margin 40 --weeks 156\n" +
		"  p202 report channel-mix --sales conversions --aff-campaign-id 12 --weekly",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		params := map[string]string{}
		for _, f := range reportFilterFlags {
			if f == "ppc_network_id" {
				continue
			}
			if v := getStringFlagOrDefault(cmd, "report", f); v != "" {
				params[f] = v
			}
		}
		if cmd.Flags().Changed("weeks") {
			v, _ := cmd.Flags().GetString("weeks")
			n, err := strconv.Atoi(v)
			if err != nil || n < channelMixMinWeeks || n > channelMixMaxWeeks || strconv.Itoa(n) != v {
				return validationError("invalid --weeks %q; whole weeks to read back from this one, %d to %d", v, channelMixMinWeeks, channelMixMaxWeeks).
					WithHint("Two years (104, the default) lets the model tell a busy season apart from spend: `p202 report channel-mix --weeks 104`.")
			}
			params["weeks"] = v
		}
		if v := enumValue(cmd, "sales"); v != "" {
			params["sales"] = v
		}
		if cmd.Flags().Changed("margin") {
			v, _ := cmd.Flags().GetString("margin")
			if err := channelMixMarginError(v); err != nil {
				return err
			}
			params["margin"] = v
		}
		weekly, _ := cmd.Flags().GetBool("weekly")

		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/channel-mix", params)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "report_channel_mix") {
				return withHint(err, "This server has no GET /reports/channel-mix (capabilities features.report_channel_mix, 1.9.81 and later): upgrade Prosper202, or read the weeks by traffic source with `p202 report timeseries --interval week --group-by ppc_network`.")
			}
			return err
		}
		opts := renderOpts()
		if opts.JSON && !opts.NDJSON {
			return render(data)
		}
		answer, err := parseChannelMix(data)
		if err != nil {
			return err
		}
		rows, columns := answer.channelRows(), answer.channelColumns()
		if weekly {
			rows, columns = answer.weeklyRows(), []string{"week", "start", "sales", "fitted", "base", "paid_traffic"}
		}
		flat := map[string]interface{}{"data": rows}
		if answer.ledger != nil {
			flat["spend_ledger"] = answer.ledger
		}
		encoded, err := json.Marshal(flat)
		if err != nil {
			return fmt.Errorf("encoding %d channel mix rows: %w", len(rows), err)
		}
		if len(opts.Fields) == 0 && !opts.NDJSON {
			opts.Fields = columns
		}
		if err := output.RenderWith(encoded, opts); err != nil {
			return err
		}
		if !opts.NDJSON && !opts.Quiet {
			for _, line := range answer.lines() {
				fmt.Fprintln(os.Stderr, line)
			}
			// The sales the model reads add revenue in other currencies unconverted; render() says so, and so does this view.
			if note := otherCurrenciesNote(data); note != "" {
				fmt.Fprintln(os.Stderr, "Note: "+note)
			}
		}
		return nil
	},
}

// channelMixMarginError refuses a margin the server would refuse, before a request is sent.
func channelMixMarginError(value string) error {
	if channelMixPercent.MatchString(value) {
		if n, err := strconv.ParseFloat(value, 64); err == nil && n > 0 && n <= 100 {
			return nil
		}
	}
	return validationError("invalid --margin %q; gross margin as a percentage above 0 and at most 100, with up to 2 decimals and no %% sign (40 or 42.5)", value)
}

// channelMixAnswer is GET /reports/channel-mix's answer, read for the human views.
type channelMixAnswer struct {
	d      map[string]interface{}
	ledger interface{}
}

func parseChannelMix(data []byte) (channelMixAnswer, error) {
	var top map[string]interface{}
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.UseNumber()
	if err := dec.Decode(&top); err != nil {
		return channelMixAnswer{}, fmt.Errorf("parsing the channel mix report: %w", err)
	}
	d, ok := top["data"].(map[string]interface{})
	if !ok {
		return channelMixAnswer{}, errors.New("parsing the channel mix report: the answer has no data object")
	}
	return channelMixAnswer{d: d, ledger: top["spend_ledger"]}, nil
}

// mixAt walks a decoded object by keys; nil where a step is missing or not an object.
func mixAt(v interface{}, keys ...string) interface{} {
	for _, k := range keys {
		m, ok := v.(map[string]interface{})
		if !ok {
			return nil
		}
		v = m[k]
	}
	return v
}

func mixNum(v interface{}, keys ...string) (float64, bool) {
	n, ok := mixAt(v, keys...).(json.Number)
	if !ok {
		return 0, false
	}
	f, err := n.Float64()
	return f, err == nil
}

func mixStr(v interface{}, keys ...string) string {
	s, _ := mixAt(v, keys...).(string)
	return s
}

func (a channelMixAnswer) money(v interface{}, keys ...string) string {
	n, ok := mixNum(v, keys...)
	if !ok {
		return "-"
	}
	s := strconv.FormatFloat(math.Abs(n), 'f', 2, 64)
	if n < 0 {
		s = "-" + s
	}
	if c := mixStr(a.d, "currency"); c != "" {
		s += " " + c
	}
	return s
}

// sales: money when sales are revenue, a count when they are conversions.
func (a channelMixAnswer) sales(v interface{}, keys ...string) string {
	if a.revenue() {
		return a.money(v, keys...)
	}
	n, ok := mixNum(v, keys...)
	if !ok {
		return "-"
	}
	if math.Abs(n) >= 100 {
		return strconv.FormatFloat(math.Round(n), 'f', 0, 64)
	}
	return strconv.FormatFloat(n, 'f', 1, 64)
}

func mixPercent(v interface{}, keys ...string) string {
	n, ok := mixNum(v, keys...)
	if !ok {
		return "-"
	}
	return strconv.FormatFloat(math.Round(n*100), 'f', 0, 64) + "%"
}

func (a channelMixAnswer) revenue() bool { return mixStr(a.d, "sales", "measure") == "revenue" }

func (a channelMixAnswer) modelled() bool { return mixStr(a.d, "state") == "modelled" }

func (a channelMixAnswer) channels() []interface{} {
	list, _ := mixAt(a.d, "channels").([]interface{})
	return list
}

// mixVerdicts are ChannelMix::verdict()'s words.
var mixVerdicts = map[string]string{
	"no_effect":        "no effect found",
	"unclear":          "can't tell",
	"clear":            "clear effect",
	"pays_back":        "pays back",
	"below_break_even": "below break-even",
	"near_break_even":  "near break-even",
	"follows_demand":   "follows your sales",
	"moves_with_sales": "moves with sales",
}

func (a channelMixAnswer) channelColumns() []string {
	if a.revenue() {
		return []string{"source", "spend", "credited", "added", "return", "next_return", "verdict", "weekly_now", "weekly_suggested"}
	}
	return []string{"source", "spend", "credited", "added", "cost_per_sale", "next_sale_cost", "verdict", "weekly_now", "weekly_suggested"}
}

// channelRows: each traffic source's spend, the sales its clicks are credited with, what its spend adds, and the mix to move to.
func (a channelMixAnswer) channelRows() []map[string]interface{} {
	rows := make([]map[string]interface{}, 0, len(a.channels()))
	for _, c := range a.channels() {
		row := map[string]interface{}{
			"source":           mixStr(c, "name"),
			"ppc_network_id":   mixAt(c, "ppc_network_id"),
			"spend":            a.money(c, "spend"),
			"credited":         a.sales(c, "tracked_sales") + " (" + mixPercent(c, "tracked_share") + ")",
			"added":            a.sales(c, "contribution", "mid") + " (" + mixPercent(c, "estimated_share") + ")",
			"verdict":          mixVerdicts[mixStr(c, "verdict")],
			"weekly_now":       a.money(c, "weekly_spend"),
			"weekly_suggested": a.money(c, "suggested_weekly_spend"),
		}
		if a.revenue() {
			row["return"] = a.money(c, "return", "mid") + " (" + a.money(c, "return", "low") + " to " + a.money(c, "return", "high") + ")"
			row["next_return"] = a.money(c, "next_return", "mid")
		} else {
			row["cost_per_sale"] = a.money(c, "cost_per_extra_sale", "mid")
			row["next_sale_cost"] = a.money(c, "next_sale_cost")
		}
		rows = append(rows, row)
	}
	return rows
}

// weeklyRows: each week's sales, the model's fit, and its split into base and paid traffic.
func (a channelMixAnswer) weeklyRows() []map[string]interface{} {
	weeks, _ := mixAt(a.d, "weekly").([]interface{})
	rows := make([]map[string]interface{}, 0, len(weeks))
	for _, w := range weeks {
		rows = append(rows, map[string]interface{}{
			"week": mixStr(w, "week"), "start": mixStr(w, "start"), "sales": a.sales(w, "sales"),
			"fitted": a.sales(w, "fitted"), "base": a.sales(w, "base"), "paid_traffic": a.sales(w, "media"),
		})
	}
	return rows
}

// nextReturn: a source's next dollar, in words.
func (a channelMixAnswer) nextReturn(name string) string {
	for _, c := range a.channels() {
		if mixStr(c, "name") != name {
			continue
		}
		if a.revenue() {
			return a.money(c, "next_return", "mid") + " in sales"
		}
		return "a sale for " + a.money(c, "next_sale_cost")
	}
	return "-"
}

// lines: the answer in words, for stderr under the table; what the table cannot show.
func (a channelMixAnswer) lines() []string {
	var out []string
	if !a.modelled() {
		out = append(out, mixStr(a.d, "reason"))
		return append(out, a.noteLines()...)
	}
	word := "sales"
	if !a.revenue() {
		word = "conversions"
	}
	out = append(out, fmt.Sprintf("%s weeks, %s to %s, in %s: paid traffic drove about %s of %s %s; the rest is base demand.",
		mixNumText(a.d, "weeks", "used"), mixStr(a.d, "weeks", "from"), mixStr(a.d, "weeks", "to"), mixStr(a.d, "timezone"),
		mixPercent(a.d, "sales", "media_share"), a.sales(a.d, "sales", "total"), word))
	from, to := mixStr(a.d, "plan", "from", "name"), mixStr(a.d, "plan", "to", "name")
	switch mixStr(a.d, "plan", "kind") {
	case "move":
		out = append(out, fmt.Sprintf("Move about %s a week from %s to %s: the next $1 brings %s on %s and %s on %s. Move it in steps and check the next few weeks.",
			a.money(a.d, "plan", "weekly_amount"), from, to, a.nextReturn(to), to, a.nextReturn(from), from))
	case "cut":
		out = append(out, fmt.Sprintf("Cut about %s a week from %s: its next $1 brings %s, under the %s break-even, and no source has clear room to grow.",
			a.money(a.d, "plan", "weekly_amount"), from, a.nextReturn(from), a.money(a.d, "break_even")))
	case "grow":
		out = append(out, fmt.Sprintf("%s can take more: its next $1 brings %s, above the %s break-even. Raise it about 15%% for four weeks and check the return held.",
			to, a.nextReturn(to), a.money(a.d, "break_even")))
	default:
		if mixAt(a.d, "plan", "ranking") != nil {
			p, _ := mixNum(a.d, "plan", "ranking", "agreement")
			out = append(out, fmt.Sprintf("No move to stand behind: the reruns rank %s's next $1 above %s's %.0f times in 10.",
				mixStr(a.d, "plan", "ranking", "to", "name"), mixStr(a.d, "plan", "ranking", "from", "name"), math.Round(p*10)))
		}
	}
	if _, ok := mixNum(a.d, "break_even"); ok {
		out = append(out, fmt.Sprintf("Break-even at a %s margin is %s in sales per $1.", mixPercent(a.d, "margin"), a.money(a.d, "break_even")))
	}
	if _, ok := mixNum(a.d, "fit", "holdout_error"); ok {
		out = append(out, fmt.Sprintf("The model misses the last %s weeks, held out, by %s on average (R² %s).",
			mixNumText(a.d, "fit", "holdout_weeks"), mixPercent(a.d, "fit", "holdout_error"), mixNumText(a.d, "fit", "r2")))
	} else {
		out = append(out, "R² "+mixNumText(a.d, "fit", "r2")+"; too few weeks to hold some out and test the model on them.")
	}
	warnings, _ := mixAt(a.d, "warnings").([]interface{})
	for _, w := range warnings {
		level := "Caution"
		if mixStr(w, "level") == "serious" {
			level = "Serious"
		}
		out = append(out, fmt.Sprintf("%s: %s. %s", level, mixStr(w, "title"), mixStr(w, "detail")))
	}
	return append(out, a.noteLines()...)
}

func (a channelMixAnswer) noteLines() []string {
	var out []string
	notes, _ := mixAt(a.d, "notes").([]interface{})
	for _, n := range notes {
		if s, ok := n.(string); ok {
			out = append(out, "Note: "+s)
		}
	}
	return out
}

// mixNumText prints a number as the server wrote it; "-" when absent.
func mixNumText(v interface{}, keys ...string) string {
	n, ok := mixAt(v, keys...).(json.Number)
	if !ok {
		return "-"
	}
	return n.String()
}

func init() {
	filters := &cobra.Command{Use: "filters"}
	addReportFilterFlags(filters)
	filters.Flags().VisitAll(func(f *pflag.Flag) {
		if f.Name != "ppc_network_id" {
			reportChannelMixCmd.Flags().AddFlag(f)
		}
	})
	reportChannelMixCmd.Flags().String("weeks", "", "Whole weeks to read back from this one, 20 to 156 (default 104)")
	reportChannelMixCmd.Flags().String("sales", "", "What counts as a sale (default revenue when there is any): {values}")
	enumFlag(reportChannelMixCmd, "sales", newEnum(channelMixMeasures))
	reportChannelMixCmd.Flags().String("margin", "", "Gross margin as a percentage (40): sets break-even, and which source's next $1 clearly pays")
	reportChannelMixCmd.Flags().Bool("weekly", false, "List each week's sales split into base and paid traffic, in place of the sources")
	reportCmd.AddCommand(reportChannelMixCmd)
}
