package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// hourByDayMetrics are HourByDayMetric's cases; hourByDayPastes the platforms the answer's paste texts are for,
// each with the answer's key.
var (
	hourByDayMetrics = []string{"cpa", "roas", "conv_rate", "epc"}
	hourByDayPastes  = []string{"google", "microsoft", "meta"}
	hourByDayPasteOf = map[string]string{"google": "google_ads", "microsoft": "microsoft_ads", "meta": "meta_tiktok"}
)

// hourByDayTarget is what HourByDayAnswer::options() reads as a target: up to 12 digits, up to 6 decimals.
var hourByDayTarget = regexp.MustCompile(`^[0-9]{1,12}(\.[0-9]{1,6})?$`)

// hourByDayMaxIncrease is HourByDayAnswer's ceiling on --max-increase, in percent.
const hourByDayMaxIncrease = 900

var reportHourByDayCmd = &cobra.Command{
	Use:   "hour-by-day",
	Short: "Bids and ad schedules for each hour of each weekday, judged against a target",
	Long: "Judges every hour of every weekday (7 x 24, in the account's timezone, a sale counted in the hour of its click)\n" +
		"on this install's own conversions and revenue: its estimated figure, how likely it is to miss the target\n" +
		"(chance_worse) or beat it (chance_better), a verdict (losing at 80% or more, winning, unsure), a bid\n" +
		"adjustment in percent, and whether to switch the hour off. A thin hour leans on its hour and day pattern, as\n" +
		"far as the window shows hours and days to differ, until its own traffic says otherwise, so a quiet hour is not\n" +
		"cut on noise. A bid moves only where an hour is 9 in 10 likely to be at least 10% better (a raise, by at most\n" +
		"--max-increase percent) or worse (a cut) than the average; an hour is switched off at 90% sure and twice as bad\n" +
		"as the target; each day keeps at most six running blocks, the most Google Ads takes, and an hour takes its\n" +
		"block's adjustment.\n\n" +
		"Recent hours have sales still to come: each hour's spend (or clicks) counts at the share of its sales in\n" +
		"(share_arrived), from the delay between click and sale that report late-sales measures, so the last days are\n" +
		"not cut for sales on their way. Without --period or a window it reads the last 28 whole days.\n\n" +
		"An hour with no exposure (no cost for cpa and roas, no click-throughs for conv_rate) is not judged: verdict\n" +
		"no_traffic, or not_judged when it had clicks, no bid, and its sales count toward no other hour. The schedule\n" +
		"leaves it out of every paste, so pasting never turns on an hour nothing was spent in (unless a day needs it\n" +
		"run with the blocks either side to keep to six; it then shows their adjustment).\n\n" +
		"A pasted schedule is the whole week, and an hour it leaves out does not run, so a window that does not reach\n" +
		"every hour of the week gives no schedule: not_scheduled_reason names the hours it missed, and --paste fails.\n" +
		"A campaign that began inside the window (no exposure in the 7 days before it) is counted from its first click,\n" +
		"and one that stopped inside it (none after its last click, where it ran a week earlier) to its last.\n" +
		"A week of window reaches every hour, two weeks across a spring-forward change.\n\n" +
		"--metric picks what is judged: cpa (cost per conversion; the default when there is cost), roas, conv_rate\n" +
		"(conversions per click-through, in percent; the default without cost) or epc. The target is the account's\n" +
		"average unless --target is given, in the metric's unit, so --target needs --metric. --same-every-day reads the\n" +
		"hours across the week together, for a thin account.\n\n" +
		"The table is the bid adjustment per day and hour (off for an hour to switch off, blank for no change, - for an\n" +
		"hour not judged), and a note\n" +
		"sums it up; --wide or --fields lists the 168 hours with every figure. --paste prints the schedule to paste into\n" +
		"Google Ads, Microsoft Advertising, or Meta and TikTok (the hours to run). Nothing is changed on any platform.",
	Example: "  p202 report hour-by-day --period last30\n" +
		"  p202 report hour-by-day --metric cpa --target 25 --max-increase 30\n" +
		"  p202 report hour-by-day --same-every-day --paste google",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params, err := hourByDayParams(cmd)
		if err != nil {
			return err
		}
		paste := enumValue(cmd, "paste")
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		client, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := client.Get("reports/hour-by-day", params)
		if err != nil {
			return hourByDayRequestError(client, err)
		}
		if (jsonOutput || ndjsonOutput) && paste == "" {
			return render(data)
		}
		var answer hourByDayAnswer
		dec := json.NewDecoder(strings.NewReader(string(data)))
		dec.UseNumber()
		if err := dec.Decode(&answer); err != nil || len(answer.Data) == 0 {
			if err == nil {
				err = errors.New("no hours")
			}
			return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: fmt.Sprintf("the hour-by-day report could not be read (%v)", err),
				Hint:    "The server answered something other than an hour-by-day report. Check it with `p202 system health`, or read the answer with --json."}
		}
		if !answer.Fitted {
			reason := "nothing to judge"
			if answer.NotFittedReason != nil {
				reason = *answer.NotFittedReason
			}
			if paste != "" {
				// A script writing --paste to a file must not get a sentence as its schedule.
				return validationError("no schedule to paste for this window: %s", strings.TrimRight(reason, ".")).
					WithHint("Widen the window (--period last90) or change --metric; run without --paste to see the report.")
			}
			_, err := fmt.Fprintf(cmd.OutOrStdout(), "Nothing to judge in this window: %s.\n", strings.TrimRight(reason, "."))
			return err
		}
		if paste != "" {
			if answer.NotScheduledReason != nil {
				return validationError("%s", strings.TrimRight(*answer.NotScheduledReason, ".")).
					WithHint("Widen the window to a week or more (--period last30); run without --paste to see the report.")
			}
			return printHourByDayPaste(cmd.OutOrStdout(), answer, paste)
		}
		if wideOutput || strings.TrimSpace(fieldsFlag) != "" || csvOutput {
			if err := renderWithKinds(data, inMetricUnit(answer.Metric, "estimate", "estimate_low", "estimate_high", "raw")); err != nil {
				return err
			}
		} else {
			grid, err := hourByDayGrid(answer)
			if err != nil {
				return err
			}
			opts := renderOpts()
			opts.Fields = hourByDayGridFields()
			if err := output.RenderWith(grid, opts); err != nil {
				return err
			}
			noteTableMoney(cmd, data, grid)
		}
		noteForPeople(cmd, hourByDayNote(answer))
		return nil
	},
}

// hourByDayParams reads the window, the filters and the command's own flags, refusing before any request what the
// server would refuse.
func hourByDayParams(cmd *cobra.Command) (map[string]string, error) {
	params := collectReportParams(cmd)
	if v := enumValue(cmd, "metric"); v != "" {
		params["metric"] = v
	}
	if cmd.Flags().Changed("target") {
		v, _ := cmd.Flags().GetString("target")
		v = strings.TrimSpace(v)
		if !hourByDayTarget.MatchString(v) || strings.Trim(strings.ReplaceAll(v, ".", ""), "0") == "" {
			return nil, validationError("invalid --target %q: a number above 0, with up to 6 decimals, in the metric's unit", v).
				WithHint("Pass a plain number with no currency or %% sign: --metric cpa --target 25 (money per conversion), conv_rate 2.5 (percent), roas 3 (a multiple), epc 0.8 (money per click).")
		}
		if params["metric"] == "" {
			return nil, validationError("--target needs --metric: 25 is a cost per conversion, a 25%% conversion rate or a 25x ROAS depending on it").
				WithHint("Add --metric cpa, roas, conv_rate or epc, the unit --target is in.")
		}
		params["target"] = v
	}
	if cmd.Flags().Changed("max-increase") {
		v, _ := cmd.Flags().GetString("max-increase")
		v = strings.TrimSpace(v)
		n, err := strconv.Atoi(v)
		if !isAllDigits(v) || err != nil || n > hourByDayMaxIncrease {
			return nil, validationError("invalid --max-increase %q: a whole percent from 0 to %d", v, hourByDayMaxIncrease).
				WithHint("The largest bid increase an hour may get, in percent (default 50); 0 only lowers bids.")
		}
		params["max_increase"] = v
	}
	if same, _ := cmd.Flags().GetBool("same-every-day"); same {
		params["same_every_day"] = "1"
	}
	return params, nil
}

// hourByDayRequestError names the upgrade when the server has no hour-by-day report.
func hourByDayRequestError(c *api.Client, err error) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "report_hour_by_day") && c.CapabilitiesError() == nil {
		return withHint(err, "This server has no hour-by-day report (capabilities features.report_hour_by_day): upgrade Prosper202 to 1.9.81 or later. `p202 report daypart` and `report weekpart` give the hours and days on their own, without odds.")
	}
	return err
}

// hourByDayAnswer is the part of GET /reports/hour-by-day the command reads for people; --json passes the whole
// answer on.
type hourByDayAnswer struct {
	Data []struct {
		DayName    string       `json:"day_name"`
		HourOfDay  int          `json:"hour_of_day"`
		Off        *bool        `json:"off"`
		BidAdjust  *json.Number `json:"bid_adjust"`
		TotalCost  json.Number  `json:"total_cost"`
		TotalLeads json.Number  `json:"total_leads"`
	} `json:"data"`
	Metric          string  `json:"metric"`
	Currency        string  `json:"currency"`
	Exposure        string  `json:"exposure"`
	SameEveryDay    bool    `json:"same_every_day"`
	MaxIncrease     int     `json:"max_increase"`
	Fitted          bool    `json:"fitted"`
	NotFittedReason *string `json:"not_fitted_reason"`
	// NotScheduledReason says why a fitted answer has no schedule or paste.
	NotScheduledReason *string      `json:"not_scheduled_reason"`
	Target             *json.Number `json:"target"`
	TargetSet          bool         `json:"target_set"`
	Average            *json.Number `json:"average"`
	Summary            *struct {
		LosingHours    int          `json:"losing_hours"`
		LosingExposure json.Number  `json:"losing_exposure"`
		Lost           *json.Number `json:"lost"`
		WinningHours   int          `json:"winning_hours"`
		ThinHours      int          `json:"thin_hours"`
		HoursOff       int          `json:"hours_off"`
		HoursNotJudged int          `json:"hours_not_judged"`
		ExposureOff    json.Number  `json:"exposure_off"`
	} `json:"summary"`
	Paste  map[string]string `json:"paste"`
	Window *struct {
		Defaulted bool `json:"defaulted"`
	} `json:"window"`
	LateSales *struct {
		Curve         *string `json:"curve"`
		HoursAdjusted int     `json:"hours_adjusted"`
	} `json:"late_sales"`
	Timezone string `json:"timezone"`
}

// hourByDayGridFields are the grid's columns: the day, then the hours 0 to 23.
func hourByDayGridFields() []string {
	fields := []string{"day"}
	for h := 0; h < 24; h++ {
		fields = append(fields, strconv.Itoa(h))
	}
	return fields
}

// hourByDayGrid is one row per day (or one for every day), each hour's cell its bid adjustment: off, a signed
// percent, or blank for no change.
func hourByDayGrid(a hourByDayAnswer) ([]byte, error) {
	var rows []map[string]interface{}
	at := map[string]int{}
	for _, c := range a.Data {
		i, ok := at[c.DayName]
		if !ok {
			i = len(rows)
			at[c.DayName] = i
			rows = append(rows, map[string]interface{}{"day": c.DayName})
		}
		if c.HourOfDay < 0 || c.HourOfDay > 23 {
			return nil, &CLIError{Category: "server", ExitCode: ExitServer,
				Message: fmt.Sprintf("the hour-by-day report has an hour %d on %s, outside 0 to 23", c.HourOfDay, c.DayName),
				Hint:    "Read the answer with --json and check the server with `p202 system health`."}
		}
		rows[i][strconv.Itoa(c.HourOfDay)] = hourByDayCell(c.Off, c.BidAdjust)
	}
	b, err := json.Marshal(map[string]interface{}{"data": rows})
	if err != nil {
		return nil, fmt.Errorf("encoding the hour-by-day grid: %w", err)
	}
	return b, nil
}

func hourByDayCell(off *bool, adj *json.Number) string {
	if off != nil && *off {
		return "off"
	}
	if adj == nil {
		return "-"
	}
	if adj.String() == "0" {
		return ""
	}
	if strings.HasPrefix(adj.String(), "-") {
		return adj.String()
	}
	return "+" + adj.String()
}

// hourByDayMoney is an amount in the account's currency: $12.50 for USD, 12.50 EUR for another.
func hourByDayMoney(currency string, f float64) string {
	if currency == "" || currency == "USD" {
		return "$" + reasonDollars(f)
	}
	return reasonDollars(f) + " " + currency
}

// hourByDayFigure is a figure in the metric's unit, as the note shows it.
func hourByDayFigure(n *json.Number, metric, currency string) string {
	if n == nil {
		return "?"
	}
	f, err := n.Float64()
	if err != nil {
		return n.String()
	}
	switch metric {
	case "cpa", "epc":
		return hourByDayMoney(currency, f)
	case "roas":
		return strconv.FormatFloat(f, 'f', 2, 64) + "x"
	default:
		return strconv.FormatFloat(f, 'f', 2, 64) + "%"
	}
}

// hourByDayNote is the line under the grid: the target, what misses it, what is switched off, and how to paste it.
func hourByDayNote(a hourByDayAnswer) string {
	if a.Summary == nil {
		return ""
	}
	s := a.Summary
	target := "the average"
	if a.TargetSet {
		target = "the target"
	}
	note := fmt.Sprintf("Judged on %s against %s, %s (average %s), in %s.", a.Metric, target,
		hourByDayFigure(a.Target, a.Metric, a.Currency), hourByDayFigure(a.Average, a.Metric, a.Currency), a.Timezone)
	note += fmt.Sprintf(" %d hour(s) 80%% sure or more to miss it", s.LosingHours)
	if a.Exposure == "cost" {
		note += fmt.Sprintf(" (%s spent", a.moneyOf(s.LosingExposure))
		if s.Lost != nil {
			note += fmt.Sprintf(", %s over target", a.moneyOf(*s.Lost))
		}
		note += ")"
	}
	note += fmt.Sprintf("; %d to switch off", s.HoursOff)
	if a.Exposure == "cost" {
		note += fmt.Sprintf(" (%s spent in them)", a.moneyOf(s.ExposureOff))
	}
	note += fmt.Sprintf("; %d beating it; %d thin.", s.WinningHours, s.ThinHours)
	if a.NotScheduledReason != nil {
		if s.HoursNotJudged > 0 {
			note += fmt.Sprintf(" %d hour(s) with no %s are not judged.", s.HoursNotJudged, strings.ReplaceAll(a.Exposure, "_", "-"))
		}
		return note + " " + strings.TrimRight(*a.NotScheduledReason, ".") + "."
	}
	if s.HoursNotJudged > 0 {
		note += fmt.Sprintf(" %d hour(s) with no %s are not judged and are left out of the schedule.", s.HoursNotJudged,
			strings.ReplaceAll(a.Exposure, "_", "-"))
	}
	if a.LateSales != nil && a.LateSales.HoursAdjusted == 0 && a.LateSales.Curve != nil && *a.LateSales.Curve == "preset" {
		note += " No delay from click to sale is measured yet, so the last days are read as recorded and may look worse than they will be."
	}
	if a.LateSales != nil && a.LateSales.HoursAdjusted > 0 {
		basis := "measured"
		if a.LateSales.Curve != nil {
			basis = *a.LateSales.Curve
		}
		note += fmt.Sprintf(" %d hour(s) have sales still to come and are counted at the share already in (delay curve: %s).",
			a.LateSales.HoursAdjusted, basis)
	}
	if a.Window != nil && a.Window.Defaulted {
		note += " Read the last 28 whole days; pass --period for another window."
	}
	note += " Schedules to paste: add --paste google, microsoft or meta."
	return note
}

func (a hourByDayAnswer) moneyOf(n json.Number) string {
	f, err := n.Float64()
	if err != nil {
		return n.String()
	}
	return hourByDayMoney(a.Currency, f)
}

// printHourByDayPaste prints one platform's schedule as the text to paste.
func printHourByDayPaste(w io.Writer, a hourByDayAnswer, platform string) error {
	text, ok := a.Paste[hourByDayPasteOf[platform]]
	if !ok {
		return &CLIError{Category: "server", ExitCode: ExitServer,
			Message: fmt.Sprintf("the hour-by-day report has no %s schedule", platform),
			Hint:    "Read the answer's paste object with --json and check the server with `p202 system health`."}
	}
	_, err := io.WriteString(w, strings.TrimRight(text, "\n")+"\n")
	return err
}

func init() {
	addReportFilters(reportHourByDayCmd)
	reportHourByDayCmd.Flags().String("metric", "", "What each hour is judged on: {values} (default cpa with cost, conv_rate without)")
	enumFlag(reportHourByDayCmd, "metric", newEnum(hourByDayMetrics, enumFoldCase()))
	reportHourByDayCmd.Flags().String("target", "", "The target in the metric's unit (needs --metric); default the account's average")
	reportHourByDayCmd.Flags().String("max-increase", "", "The largest bid increase, in percent, 0 to 900 (default 50)")
	reportHourByDayCmd.Flags().Bool("same-every-day", false, "Read the hours across the week together, one row for every day")
	reportHourByDayCmd.Flags().String("paste", "", "Print the schedule to paste into one platform instead of the grid: {values}")
	enumFlag(reportHourByDayCmd, "paste", newEnum(hourByDayPastes, enumFoldCase()))
	reportCmd.AddCommand(reportHourByDayCmd)
}
