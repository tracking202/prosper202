package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// budgetGroups and budgetGoals are BudgetCurvesController::GROUPS and GOALS.
var (
	budgetGroups = []string{"ppc_account", "campaign", "ppc_network"}
	budgetGoals  = []string{"revenue", "conversions"}
)

// budgetNumberPattern is what the server's decimal() reads: up to 10 digits, up to 6 decimals.
var budgetNumberPattern = regexp.MustCompile(`^[0-9]{1,10}(\.[0-9]{1,6})?$`)

// budgetTableFields are the columns a table shows: the move first, then what it rests on.
var budgetTableFields = []string{"name", "state", "today", "new", "change", "range_low", "range_high", "marginal", "falls_off", "note"}

var reportBudgetCmd = &cobra.Command{
	Use:   "budget",
	Short: "Budget returns curves: what each source's spend brings back, and where today's budget earns more",
	Long: "Fits a curve per traffic source account (or --group-by campaign or ppc_network) to its own days: what a day's\n" +
		"spend brings back in revenue (or conversions with --goal conversions, or when nothing has revenue), each sale\n" +
		"counted on the day its click was bought, late ones included. It then moves today's total budget (the last 7\n" +
		"days' average, or --budget) to where the next dollar brings most, at most --step (default 0.2, 20%) of a\n" +
		"source's budget per step, and says how much more a day one step is likely to bring (gain, gain_low to\n" +
		"gain_high) and the chance it does better than today's split (chance_better).\n\n" +
		"verdict is move, keep (the gain is too small or too unsure), not_enough (fewer than two sources with 7 days of\n" +
		"spend and something back) or no_spend. A source without enough days keeps its budget (state held or paused,\n" +
		"and a note saying why); one with spend and nothing back (no_outcome) can give budget but takes none. The 20\n" +
		"costliest sources are planned; left_out counts the rest (at least that many when\n" +
		"left_out.more is true, as only the 500 costliest are read).\n\n" +
		"The window is whole days ending yesterday: the last 42 by default, or 14 to 90 with --period or\n" +
		"--time-from/--time-to. Nothing is changed on any ad platform.",
	Example: "  p202 report budget\n" +
		"  p202 report budget --group-by campaign --goal conversions --period last30\n" +
		"  p202 report budget --step 0.1 --budget 2500",
	RunE: func(cmd *cobra.Command, args []string) error {
		params, err := budgetParams(cmd)
		if err != nil {
			return err
		}
		client, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		data, err := client.Get("reports/budget-curves", params)
		if err != nil {
			return budgetRequestError(client, err)
		}
		if jsonOutput || ndjsonOutput {
			return render(data)
		}
		var answer budgetAnswer
		if err := json.Unmarshal(data, &answer); err != nil || answer.Verdict == "" {
			if err == nil {
				err = errors.New("no verdict")
			}
			return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: fmt.Sprintf("the budget curves could not be read (%v)", err),
				Hint:    "The server answered something other than budget curves. Check it with `p202 system health`, or read the answer with --json."}
		}
		table := data
		if !wideOutput && strings.TrimSpace(fieldsFlag) == "" {
			if table, err = budgetTableRows(data); err != nil {
				return err
			}
		}
		if err := render(table); err != nil {
			return err
		}
		noteForPeople(cmd, budgetSummaryNote(answer))
		return nil
	},
}

// budgetParams reads the window, the filters and the command's own flags into the request, refusing what the
// server would refuse before any request is made.
func budgetParams(cmd *cobra.Command) (map[string]string, error) {
	params := collectReportParams(cmd)
	for _, name := range []string{"group-by", "goal"} {
		if v := enumValue(cmd, name); v != "" {
			params[strings.ReplaceAll(name, "-", "_")] = v
		}
	}
	if cmd.Flags().Changed("step") {
		v, _ := cmd.Flags().GetString("step")
		v = strings.TrimSpace(v)
		f, err := strconv.ParseFloat(v, 64)
		if !budgetNumberPattern.MatchString(v) || err != nil || f < 0.05 || f > 1 {
			return nil, validationError("invalid --step %q: a share from 0.05 to 1, the most one source's budget changes in one step", v).
				WithHint("Pass a plain number such as 0.2 for 20%%, with no %% sign.")
		}
		params["step"] = v
	}
	if cmd.Flags().Changed("budget") {
		v, _ := cmd.Flags().GetString("budget")
		v = strings.TrimSpace(v)
		f, err := strconv.ParseFloat(v, 64)
		if !budgetNumberPattern.MatchString(v) || err != nil || f < 0.01 || f > 1e9 {
			return nil, validationError("invalid --budget %q: the total to spend a day across the sources, 0.01 to 1000000000", v).
				WithHint("Pass a plain amount such as 2500, with no currency sign or thousands separator; leave it out for today's total.")
		}
		params["budget"] = v
	}
	return params, nil
}

// budgetRequestError names the upgrade when the server has no budget curves.
func budgetRequestError(c *api.Client, err error) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) || apiErr.Status != 404 {
		return err
	}
	// The server describes the curves with an object, so presence is the capability.
	if _, has := c.Capability("features", "report_budget_curves"); !has && c.CapabilitiesError() == nil {
		return withHint(err, "This server has no budget curves (capabilities features.report_budget_curves): upgrade Prosper202 to 1.9.81 or later. `p202 report timeseries --group-by ppc_account` lists each source's spend and revenue a day.")
	}
	return err
}

// budgetAnswer is the part of GET /reports/budget-curves the note reads; --json passes the whole answer on.
type budgetAnswer struct {
	Verdict          string       `json:"verdict"`
	Goal             string       `json:"goal"`
	GoalAsked        string       `json:"goal_asked"`
	Moved            *json.Number `json:"moved"`
	MoveFrom         []string     `json:"move_from"`
	MoveTo           []string     `json:"move_to"`
	CurrentBudget    *json.Number `json:"current_budget"`
	Budget           *json.Number `json:"budget"`
	BudgetAsked      *json.Number `json:"budget_asked"`
	Gain             *json.Number `json:"gain"`
	GainLow          *json.Number `json:"gain_low"`
	GainHigh         *json.Number `json:"gain_high"`
	ChanceBetter     *json.Number `json:"chance_better"`
	StepsToBestSplit int          `json:"steps_to_best_split"`
	Currency         string       `json:"currency"`
	Window           struct {
		From string `json:"from"`
		To   string `json:"to"`
		Days int    `json:"days"`
	} `json:"window"`
	LeftOut struct {
		Groups int          `json:"groups"`
		Spend  *json.Number `json:"spend"`
		More   bool         `json:"more"`
	} `json:"left_out"`
}

// budgetTableRows keeps a table to the columns of the move; --wide or --fields shows the rest.
func budgetTableRows(data []byte) ([]byte, error) {
	var answer map[string]interface{}
	if err := json.Unmarshal(data, &answer); err != nil {
		return nil, err
	}
	rows, _ := answer["data"].([]interface{})
	trimmed := make([]map[string]interface{}, 0, len(rows))
	for _, r := range rows {
		row, _ := r.(map[string]interface{})
		out := make(map[string]interface{}, len(budgetTableFields))
		for _, f := range budgetTableFields {
			out[f] = row[f]
		}
		trimmed = append(trimmed, out)
	}
	answer["data"] = trimmed
	return json.Marshal(answer)
}

// budgetAmount is an amount the server sent with its currency, or "?" when it sent none.
func budgetAmount(n *json.Number, currency string) string {
	if n == nil {
		return "?"
	}
	f, err := n.Float64()
	if err != nil {
		return n.String()
	}
	return reasonDollars(f) + " " + currency
}

// budgetOutcome is a gain in the goal's unit: money for revenue, a count for conversions.
func budgetOutcome(n *json.Number, goal, currency string) string {
	if goal == "revenue" {
		return budgetAmount(n, currency)
	}
	if n == nil {
		return "?"
	}
	f, err := n.Float64()
	if err != nil {
		return n.String()
	}
	return strconv.FormatFloat(f, 'f', 1, 64) + " conversions"
}

// budgetNames lists two sources by name and more by their count.
func budgetNames(names []string) string {
	if len(names) <= 2 {
		return strings.Join(names, " and ")
	}
	return fmt.Sprintf("%d sources", len(names))
}

// budgetSummaryNote is the line under the table: the move, what it is likely to bring, and what was left out.
func budgetSummaryNote(a budgetAnswer) string {
	var note string
	// A budget other than today's total is split in today's shares first, and a move is measured from that split.
	rescaled := false
	if a.Budget != nil && a.CurrentBudget != nil {
		b, errB := a.Budget.Float64()
		c, errC := a.CurrentBudget.Float64()
		rescaled = errB == nil && errC == nil && math.Abs(b-c) > c*0.005
	}
	switch a.Verdict {
	case "no_spend":
		return fmt.Sprintf("No spend from %s to %s, so there is no budget to move.", a.Window.From, a.Window.To)
	case "not_enough":
		note = "Not enough to compare yet: it takes curves for two sources, each with 7 or more days of spend and something back."
	case "keep":
		if rescaled {
			note = fmt.Sprintf("Split %s a day in today's shares: moving it is not likely enough to bring more (%s%% chance).", budgetAmount(a.Budget, a.Currency), budgetPercent(a.ChanceBetter))
		} else {
			note = fmt.Sprintf("Keep your budget where it is: moving it is not likely enough to bring more (%s%% chance).", budgetPercent(a.ChanceBetter))
		}
	default:
		move := "Move %s a day from %s to %s"
		if rescaled {
			move = "At " + budgetAmount(a.Budget, a.Currency) + " a day, move %s a day of it from %s to %s, against today's shares"
		}
		note = fmt.Sprintf(move+": likely %s more a day after one step (%s to %s), %s%% chance it beats today's split; %d step(s) reach the best split.",
			budgetAmount(a.Moved, a.Currency), budgetNames(a.MoveFrom), budgetNames(a.MoveTo),
			budgetOutcome(a.Gain, a.Goal, a.Currency), budgetOutcome(a.GainLow, a.Goal, a.Currency), budgetOutcome(a.GainHigh, a.Goal, a.Currency),
			budgetPercent(a.ChanceBetter), a.StepsToBestSplit)
	}
	if a.BudgetAsked != nil && a.Budget != nil {
		asked, errA := a.BudgetAsked.Float64()
		planned, errP := a.Budget.Float64()
		if errA == nil && errP == nil && asked < planned-0.005 {
			note += fmt.Sprintf(" The %s asked for is less than the sources left as they are spend, so it plans %s.",
				budgetAmount(a.BudgetAsked, a.Currency), budgetAmount(a.Budget, a.Currency))
		}
	}
	note += fmt.Sprintf(" From %s to %s (%d days).", a.Window.From, a.Window.To, a.Window.Days)
	if a.Goal != a.GoalAsked {
		note += " Nothing had revenue, so it plans conversions."
	}
	if a.LeftOut.Groups > 0 {
		atLeast := ""
		if a.LeftOut.More {
			atLeast = "at least "
		}
		note += fmt.Sprintf(" %s%d smaller source(s), %s%s of spend, are not planned.",
			atLeast, a.LeftOut.Groups, atLeast, budgetAmount(a.LeftOut.Spend, a.Currency))
	}
	return note
}

// budgetPercent is a share the server sent as a whole percentage, or "?".
func budgetPercent(n *json.Number) string {
	if n == nil {
		return "?"
	}
	f, err := n.Float64()
	if err != nil {
		return n.String()
	}
	return strconv.Itoa(int(f*100 + 0.5))
}

func init() {
	addReportFilters(reportBudgetCmd)
	reportBudgetCmd.Flags().String("group-by", "", "What to compare (default ppc_account): {values}")
	enumFlag(reportBudgetCmd, "group-by", newEnum(budgetGroups, enumFoldCase()))
	reportBudgetCmd.Flags().String("goal", "", "What to aim for (default revenue): {values}")
	enumFlag(reportBudgetCmd, "goal", newEnum(budgetGoals, enumFoldCase()))
	reportBudgetCmd.Flags().String("step", "", "The most one source's budget changes in one step, as a share from 0.05 to 1 (default 0.2)")
	reportBudgetCmd.Flags().String("budget", "", "The total to spend a day across the sources (default: today's total, the last 7 days' average)")
	reportCmd.AddCommand(reportBudgetCmd)
}
