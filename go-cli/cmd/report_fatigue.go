package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"regexp"
	"strconv"
	"strings"

	"github.com/spf13/cobra"

	"p202/internal/api"
	"p202/internal/output"
)

// fatigueBy is FatigueController::BY: ad reads the spend ledger's ads, the
// rest name an ad by what the click carried.
var fatigueBy = []string{"ad", "utm_content", "c1", "c2", "c3", "c4", "text_ad"}

// fatigueMaxLead is FatigueModel::MAX_LEAD.
const fatigueMaxLead = 60

// fatigueTarget is the server's own spelling of a money amount for target.
var fatigueTarget = regexp.MustCompile(`^[0-9]{1,12}(\.[0-9]{1,6})?$`)

// fatigueLead accepts only a plain whole number, as QueryInt does.
var fatigueLead = regexp.MustCompile(`^[0-9]+$`)

var reportFatigueColumns = []string{"name", "status", "change_per_week", "chance_falling", "rate_at_launch", "rate_7d", "cost_per_sale_now", "new_ad_live_by", "spend_7d"}

var reportFatigueCmd = &cobra.Command{
	Use:   "fatigue",
	Short: "Which ads are wearing out and when to replace each one",
	Long: "Analyze › Ad Fatigue: each ad's rate (clicks per impression from the spend ledger, or\n" +
		"sales per click when an ad is named by utm_content, c1-c4 or a text ad) over its last 28\n" +
		"days, the latest counting most, against its launch and against every other ad. Each ad gets a status (worn, wearing,\n" +
		"holding, rising, thin: too little data, off: stopped), its own change per week beyond the\n" +
		"account's with how sure that is (wearing takes two days running), the day its cost per sale\n" +
		"crosses the target, and the day to have a new ad live\n" +
		"(--lead days before). Today is left out while its sales come in; the window is the 30 days\n" +
		"before today unless --period or --time-from says otherwise.\n\n" +
		"--by ad (the default when the spend ledger has impressions and no filter is given) reads the\n" +
		"spend ledger and takes no click filter. The target is what a sale brings in (the account's\n" +
		"revenue per sale), or with no revenue recorded the average cost per sale plus 20%, unless\n" +
		"--target says otherwise. Nothing is changed on any platform.\n\n" +
		"With --by ad the report reads with what this account's own ledger taught it: the model\n" +
		"replayed on up to 180 past days and graded by what happened next. The note under the table\n" +
		"gives that track record; the server learns weekly, and --learn learns now (up to about 90\n" +
		"seconds on a large account).\n\n" +
		"  p202 report fatigue\n" +
		"  p202 report fatigue --learn\n" +
		"  p202 report fatigue --by utm_content --target 40 --lead 7 --period last90 --json",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params, err := fatigueParams(cmd)
		if err != nil {
			return err
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if learn, _ := cmd.Flags().GetBool("learn"); learn {
			// A learning replays up to 180 days, so it gets the slow client's wait.
			if _, err := c.PostUpdate("reports/fatigue/learn", nil, map[string]interface{}{}); err != nil {
				var apiErr *api.APIError
				if errors.As(err, &apiErr) && apiErr.Status == 404 {
					return withHint(err, "This server has no POST /reports/fatigue/learn; upgrade it, or run the report without --learn.")
				}
				if errors.As(err, &apiErr) && apiErr.Status == 409 {
					return withHint(fmt.Errorf("learning the fatigue settings: %w", err),
						"A learning for this account is already running; run p202 report fatigue without --learn to read the last one, or --learn again once it ends.")
				}
				return fmt.Errorf("learning the fatigue settings: %w", err)
			}
		}
		data, err := c.Get("reports/fatigue", params)
		if err != nil {
			// The only 404 here is a server that predates the report.
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 {
				return withHint(err, "This server has no GET /reports/fatigue (Prosper202 1.9.81 and later serve it); upgrade it.")
			}
			return err
		}
		opts := renderOpts()
		if opts.JSON && !opts.NDJSON {
			return render(data)
		}
		var resp struct {
			Data    []map[string]interface{} `json:"data"`
			Summary struct {
				Worn     int `json:"worn"`
				Statuses struct {
					Wearing int `json:"wearing"`
				} `json:"statuses"`
				WearCost7d *float64 `json:"wear_cost_7d"`
			} `json:"summary"`
			Currency     string           `json:"currency"`
			Truncated    bool             `json:"truncated"`
			TodayLeftOut bool             `json:"today_left_out"`
			SalesNote    string           `json:"sales_note"`
			UntiedNote   string           `json:"ads_without_sales_note"`
			SettledNote  string           `json:"sales_settled_note"`
			Learning     *fatigueLearning `json:"learning"`
		}
		if err := json.Unmarshal(data, &resp); err != nil {
			return fmt.Errorf("parsing the fatigue report: %w", err)
		}
		rows, err := json.Marshal(map[string]interface{}{"data": resp.Data})
		if err != nil {
			return fmt.Errorf("encoding %d ads: %w", len(resp.Data), err)
		}
		if len(opts.Fields) == 0 && !opts.NDJSON {
			opts.Fields = reportFatigueColumns
		}
		output.RenderWith(rows, opts)
		note := fatigueNote(resp.Summary.Worn, resp.Summary.Statuses.Wearing, resp.Summary.WearCost7d, resp.Currency, resp.Truncated, strings.TrimSpace(resp.SalesNote+" "+resp.UntiedNote+" "+resp.SettledNote))
		if l := fatigueLearningNote(resp.Learning); l != "" {
			note += " " + l
		}
		noteForPeople(cmd, note)
		return nil
	},
}

// fatigueParams reads and checks the flags before any request: a value the
// server would refuse is refused here, naming the flag (CLAUDE.md #4).
func fatigueParams(cmd *cobra.Command) (map[string]string, error) {
	params := collectReportParams(cmd)
	if by, _ := cmd.Flags().GetString("by"); by != "" {
		if !containsString(fatigueBy, by) {
			return nil, validationError("--by: %q is not one of %s", by, strings.Join(fatigueBy, ", "))
		}
		params["by"] = by
		if by == "ad" {
			for _, f := range reportFilterFlags {
				if _, ok := params[f]; ok && f != "show" {
					return nil, validationError("--by ad reads the spend ledger's ads and takes no click filter; --%s was given", f).
						WithHint("Name ads by what the click carried (--by utm_content, c1-c4 or text_ad) to filter by --%s.", f)
				}
			}
		}
	}
	if v, _ := cmd.Flags().GetString("target"); v != "" {
		v = strings.TrimSpace(v)
		f, err := strconv.ParseFloat(v, 64)
		if !fatigueTarget.MatchString(v) || err != nil || f <= 0 {
			return nil, validationError("--target must be a cost per sale above 0 in the account's currency, like 40 or 12.50; got %q", v)
		}
		params["target"] = v
	}
	if v, _ := cmd.Flags().GetString("lead"); v != "" {
		v = strings.TrimSpace(v)
		n, err := strconv.Atoi(v)
		if !fatigueLead.MatchString(v) || err != nil || n > fatigueMaxLead {
			return nil, validationError("--lead must be a whole number of days from 0 to %d; got %q", fatigueMaxLead, v).
				WithHint("It is how many days a new ad takes to get live; the default is 5.")
		}
		params["lead"] = strconv.Itoa(n)
	}
	return params, nil
}

// fatigueNote is the line under the table: what is worn, what the wear cost,
// and what the table cannot show.
func fatigueNote(worn, wearing int, wearCost *float64, currency string, truncated bool, salesNote string) string {
	parts := []string{fmt.Sprintf("%d worn out, %d wearing.", worn, wearing)}
	if wearCost != nil && *wearCost > 0 {
		parts = append(parts, fmt.Sprintf("Lost to wear in the last 7 days: %.2f %s.", *wearCost, currency))
	}
	if truncated {
		parts = append(parts, "Only the 500 ads with the most exposures were read.")
	}
	if salesNote != "" {
		parts = append(parts, salesNote)
	}
	parts = append(parts, "Today is left out while its sales come in.")
	return strings.Join(parts, " ")
}

// fatigueLearning is the answer's `learning` block, as far as the note reads it.
type fatigueLearning struct {
	Status  string `json:"status"`
	Basis   string `json:"basis"`
	History *struct {
		DaysReplayed int `json:"days_replayed"`
	} `json:"history"`
	Record *struct {
		Flags        int `json:"flags"`
		FlagsRight   int `json:"flags_right"`
		SteadyUnits  int `json:"steady_units"`
		FalseAlarms  int `json:"false_alarms"`
		WearingUnits int `json:"wearing_units"`
		Caught       int `json:"caught"`
	} `json:"record"`
	Bar *struct {
		Held            bool     `json:"held"`
		FalseAlarmUpper *float64 `json:"false_alarm_upper"`
	} `json:"bar"`
	Prior *struct {
		Used bool `json:"used"`
	} `json:"prior"`
	Warnings *struct {
		Graded         int     `json:"graded"`
		Calibrated     bool    `json:"calibrated"`
		Checked        int     `json:"checked"`
		CheckedCovered int     `json:"checked_covered"`
		RangeFrom      *string `json:"range_from"`
		Install        *struct {
			Accounts       int `json:"accounts"`
			Checked        int `json:"checked"`
			CheckedCovered int `json:"checked_covered"`
		} `json:"install"`
	} `json:"warnings"`
}

// fatigueLearningNote says in a line what the account's history taught the
// report: its track record on the days replayed, and whether the report now
// reads with the account's own settings or the model's.
func fatigueLearningNote(l *fatigueLearning) string {
	if l == nil {
		return ""
	}
	switch l.Status {
	case "not_learned":
		return "Not yet learned from this account's history (--learn learns now)."
	case "learned":
	default:
		return ""
	}
	if l.Record == nil || l.History == nil || l.Bar == nil || l.Prior == nil || l.Warnings == nil {
		return ""
	}
	r := l.Record
	parts := []string{fmt.Sprintf("Replayed on %d past days: %d of %d flags were right, %d of %d steady ads were flagged, %d of %d wearing ads were caught within a week.",
		l.History.DaysReplayed, r.FlagsRight, r.Flags, r.FalseAlarms, r.SteadyUnits, r.Caught, r.WearingUnits)}
	switch {
	case l.Basis == "account" && l.Bar.Held && l.Bar.FalseAlarmUpper != nil:
		parts = append(parts, fmt.Sprintf("The bar for a flag is this account's own, with false alarms at most %.0f%% (90%% sure).", 100**l.Bar.FalseAlarmUpper))
	case l.Basis == "account":
		parts = append(parts, "Read with this account's own noise and weekly cycle, which on its replay did better than the model's own by more than twice their paired error and worse on nothing.")
	default:
		parts = append(parts, "Too few to change the model's settings yet.")
	}
	switch {
	case l.Warnings.Calibrated:
		parts = append(parts, fmt.Sprintf("Crossing ranges are set from %d past forecasts (%d of %d came true inside the range their earlier forecasts gave).",
			l.Warnings.Graded, l.Warnings.CheckedCovered, l.Warnings.Checked))
	case l.Warnings.RangeFrom != nil && *l.Warnings.RangeFrom == "install" && l.Warnings.Install != nil:
		in := l.Warnings.Install
		parts = append(parts, fmt.Sprintf("Crossing ranges are the model's own, widened by the past forecasts of this server's %d accounts (%d of %d came true inside the range the other accounts gave).",
			in.Accounts, in.CheckedCovered, in.Checked))
	}
	return strings.Join(parts, " ")
}

func init() {
	reportFatigueCmd.Flags().Bool("learn", false, "Learn the report's settings from this account's ledger history before reading (the server does so weekly)")
	// Not an enumFlag: search would fill in --by ad for every "ad" in a query.
	reportFatigueCmd.Flags().String("by", "", "What names an ad: "+strings.Join(fatigueBy, ", ")+" (default ad when the spend ledger has impressions, else utm_content)")
	reportFatigueCmd.Flags().String("target", "", "Target cost per sale in the account's currency (default: the revenue per sale, or with no revenue the average cost per sale plus 20%)")
	reportFatigueCmd.Flags().String("lead", "", "Days a new ad takes to get live, 0 to 60 (default 5)")
	addReportFilters(reportFatigueCmd)
	reportCmd.AddCommand(reportFatigueCmd)
}
