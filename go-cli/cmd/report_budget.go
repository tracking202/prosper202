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

// budgetCSVFields are the columns --csv keeps: what to do with each source first, then what it rests on.
var budgetCSVFields = []string{"name", "state", "action", "action_to", "today", "new", "change", "break_even_spend", "break_even_seen",
	"average", "marginal", "chance_pays", "range_low", "range_high", "falls_off", "note"}

// budgetNotes are the row notes as a table says them, short enough not to be cut.
var budgetNotes = map[string]string{
	"no_recent_spend":    "No spend in the last 7 days",
	"few_spend_days":     "Under 7 days with spend",
	"no_outcome":         "Nothing came back yet",
	"no_fit":             "Its days gave no curve",
	"spend_barely_moved": "Spend barely moved: no curve to read",
	"few_sales":          "Too few sales to say much",
	"outside_seen":       "Past the spend its days have shown",
}

var reportBudgetCmd = &cobra.Command{
	Use:   "budget",
	Short: "Budget curves: where each source's next dollar earns more",
	Long: "Fits a curve per traffic source account (or --group-by campaign or ppc_network) to its own days: what a day's\n" +
		"spend brings back in revenue (or conversions with --goal conversions, or when nothing has revenue or it is in more than one currency), each sale\n" +
		"counted on the day its click was bought, late ones included. It then moves today's total budget (the last 7\n" +
		"days' average, or --budget) to where the next dollar brings most, at most --step (default 0.2, 20%) of a\n" +
		"source's budget per step, and says how much more a day one step is likely to bring (gain, gain_low to\n" +
		"gain_high) and the chance it does better than today's split (chance_better).\n\n" +
		"Each source is also held to a break-even: --break-even, the revenue a dollar has to bring back (default 1; 2.5\n" +
		"at a 40% margin), or with --goal conversions --max-cpa, the most a conversion may cost (no default: without it\n" +
		"no source is raised or cut). break_even_spend is the spend a day where its next dollar stops paying for itself,\n" +
		"and action is scale, hold or cut, to action_to (at most half of today's spend either way): cut when, even if\n" +
		"its returns stay flat, its next dollar very likely brings less than 90% of the break-even; scale when, even\n" +
		"if they fall off fast, it very likely brings more than 110%; hold otherwise (chance_pays is how sure its\n" +
		"fitted curve alone is). advice is the one thing to do first: spend_less, move, adjust, vary_spend (its days\n" +
		"cannot yet show where returns fall off, so change vary_spend_of's budget by about 20% for a week), wait\n" +
		"(ready_in_days more days of spend), needs_max_cpa, not_enough, keep or no_spend.\n\n" +
		"verdict is move, keep (the gain is too small or too unsure), not_enough (fewer than two sources with 7 days of\n" +
		"spend and something back) or no_spend. A source without enough days keeps its budget (state held or paused,\n" +
		"and a note saying why); one with spend and nothing back (no_outcome) can give budget but takes none. The 20\n" +
		"costliest sources are planned; left_out counts the rest (at least that many when\n" +
		"left_out.more is true, as only the 500 costliest are read).\n\n" +
		"The window is whole days ending yesterday: the last 42 by default, or 14 to 90 with --period or\n" +
		"--time-from/--time-to. Nothing is changed on any ad platform.",
	Example: "  p202 report budget\n" +
		"  p202 report budget --break-even 2.5\n" +
		"  p202 report budget --group-by campaign --goal conversions --max-cpa 40 --period last30\n" +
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
		if !wideOutput && strings.TrimSpace(fieldsFlag) == "" {
			if csvOutput {
				table, err := budgetCSVRows(data)
				if err != nil {
					return err
				}
				if err := renderWithColumns(table, budgetCSVFields, budgetCSVFields); err != nil {
					return err
				}
			} else {
				table, columns, err := budgetDisplayRows(answer)
				if err != nil {
					return err
				}
				if err := renderWithColumns(table, columns, columns); err != nil {
					return err
				}
			}
		} else if err := render(data); err != nil {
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
	goal := enumValue(cmd, "goal")
	for _, f := range []struct {
		flag, goal, says, other string
		upper                   float64
	}{
		{"break-even", "revenue", "the revenue a dollar of spend has to bring back to pay for itself, 0.01 to 1000", "--max-cpa", 1000},
		{"max-cpa", "conversions", "the most a conversion may cost, 0.01 to 1000000000", "--break-even", 1e9},
	} {
		if !cmd.Flags().Changed(f.flag) {
			continue
		}
		v, _ := cmd.Flags().GetString(f.flag)
		v = strings.TrimSpace(v)
		n, err := strconv.ParseFloat(v, 64)
		if !budgetNumberPattern.MatchString(v) || err != nil || n < 0.01 || n > f.upper {
			return nil, validationError("invalid --%s %q: %s", f.flag, v, f.says).
				WithHint("Pass a plain number such as 2.5, with no currency sign or thousands separator.")
		}
		// The goal defaults to revenue, so --max-cpa needs --goal conversions named.
		if (goal == "" && f.goal != "revenue") || (goal != "" && goal != f.goal) {
			return nil, validationError("--%s is for --goal %s", f.flag, f.goal).
				WithHint("Pass --goal %s with it, or %s for the other goal.", f.goal, f.other)
		}
		params[strings.ReplaceAll(f.flag, "-", "_")] = v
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
	Verdict          string            `json:"verdict"`
	Goal             string            `json:"goal"`
	GoalAsked        string            `json:"goal_asked"`
	Moved            *json.Number      `json:"moved"`
	MoveFrom         []string          `json:"move_from"`
	MoveTo           []string          `json:"move_to"`
	CurrentBudget    *json.Number      `json:"current_budget"`
	Budget           *json.Number      `json:"budget"`
	BudgetAsked      *json.Number      `json:"budget_asked"`
	Gain             *json.Number      `json:"gain"`
	GainLow          *json.Number      `json:"gain_low"`
	GainHigh         *json.Number      `json:"gain_high"`
	ChanceBetter     *json.Number      `json:"chance_better"`
	StepsToBestSplit int               `json:"steps_to_best_split"`
	Currency         string            `json:"currency"`
	OtherCurrencies  []json.RawMessage `json:"other_currencies"`
	Advice           string            `json:"advice"`
	ReadyInDays      *int              `json:"ready_in_days"`
	VarySpendOf      *string           `json:"vary_spend_of"`
	BreakEven        struct {
		Basis  string       `json:"basis"`
		Value  *json.Number `json:"value"`
		Source string       `json:"source"`
	} `json:"break_even"`
	Data   []budgetRow `json:"data"`
	Window struct {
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

// budgetRow is one source as the table reads it.
type budgetRow struct {
	Name           string       `json:"name"`
	State          string       `json:"state"`
	Note           *string      `json:"note"`
	Today          *json.Number `json:"today"`
	New            *json.Number `json:"new"`
	Change         *json.Number `json:"change"`
	Average        *json.Number `json:"average"`
	Marginal       *json.Number `json:"marginal"`
	Action         *string      `json:"action"`
	ActionTo       *json.Number `json:"action_to"`
	BreakEvenSpend *json.Number `json:"break_even_spend"`
	BreakEvenSeen  *string      `json:"break_even_seen"`
	ReadyInDays    *int         `json:"ready_in_days"`
}

// budgetCSVRows keeps --csv to the columns of what to do; --wide or --fields shows the rest.
func budgetCSVRows(data []byte) ([]byte, error) {
	var answer map[string]interface{}
	if err := json.Unmarshal(data, &answer); err != nil {
		return nil, err
	}
	rows, _ := answer["data"].([]interface{})
	trimmed := make([]map[string]interface{}, 0, len(rows))
	for _, r := range rows {
		row, _ := r.(map[string]interface{})
		out := make(map[string]interface{}, len(budgetCSVFields))
		for _, f := range budgetCSVFields {
			out[f] = row[f]
		}
		trimmed = append(trimmed, out)
	}
	answer["data"] = trimmed
	return json.Marshal(answer)
}

// budgetDisplayRows is the table as a person reads it: what to do with each source, in money, under plain headers.
// The columns come back in order; the next step shows only when there is a move to make.
func budgetDisplayRows(a budgetAnswer) ([]byte, []string, error) {
	revenue := a.Goal == "revenue"
	hundred := strings.Replace(budgetMoney(100, a.Currency), ".00", "", 1)
	soFar, next := "Each "+hundred+" so far brought", "Next "+hundred+" brings"
	if !revenue {
		soFar, next = "Each conversion so far cost", "Next conversion costs"
	}
	showMove := a.Advice == "move" || (a.Advice == "" && a.Verdict == "move") || budgetRescaled(a)
	columns := []string{"Source", "Do", "Now a day"}
	if showMove {
		columns = append(columns, "Next step")
	}
	columns = append(columns, "Pays for itself up to", soFar, next, "Note")
	perDollar := func(n *json.Number) string {
		f, ok := budgetFloat(n)
		if !ok || f <= 0 {
			return ""
		}
		if revenue {
			return budgetMoney(f*100, a.Currency)
		}
		return budgetMoney(1/f, a.Currency)
	}
	amount := func(n *json.Number) string {
		f, ok := budgetFloat(n)
		if !ok {
			return ""
		}
		return budgetMoney(f, a.Currency)
	}
	rows := make([]map[string]string, 0, len(a.Data))
	for _, r := range a.Data {
		row := map[string]string{"Source": r.Name, "Do": "", "Now a day": amount(r.Today), "Pays for itself up to": "",
			soFar: perDollar(r.Average), next: "", "Note": ""}
		if r.Note == nil || *r.Note != "spend_barely_moved" {
			row[next] = perDollar(r.Marginal)
		}
		if r.Action != nil {
			switch *r.Action {
			case "scale":
				row["Do"] = "Raise to " + amount(r.ActionTo)
			case "cut":
				row["Do"] = "Cut to " + amount(r.ActionTo)
			default:
				row["Do"] = "Hold"
			}
		}
		if showMove {
			row["Next step"] = amount(r.New)
			if c, ok := budgetFloat(r.Change); ok {
				row["Next step"] += fmt.Sprintf(" (%+d%%)", int(math.Round(c*100)))
			}
		}
		if r.BreakEvenSeen != nil {
			switch *r.BreakEvenSeen {
			case "within":
				row["Pays for itself up to"] = amount(r.BreakEvenSpend) + " a day"
			case "above":
				row["Pays for itself up to"] = "More than it has spent"
			case "below":
				row["Pays for itself up to"] = "Less than it has spent"
			}
		}
		if r.Note != nil {
			note, ok := budgetNotes[*r.Note]
			if !ok {
				note = *r.Note
			}
			if *r.Note == "few_spend_days" && r.ReadyInDays != nil {
				note = "Ready after " + budgetDays(*r.ReadyInDays) + " of spend"
			}
			row["Note"] = note
		}
		rows = append(rows, row)
	}
	table, err := json.Marshal(map[string]interface{}{"data": rows})
	return table, columns, err
}

// budgetFloat reads a number the server sent; false when it sent none.
func budgetFloat(n *json.Number) (float64, bool) {
	if n == nil {
		return 0, false
	}
	f, err := n.Float64()
	return f, err == nil
}

// budgetMoney is an amount as a person reads it: $1,234.50 in dollars, 1,234.50 EUR in any other currency.
func budgetMoney(f float64, currency string) string {
	s := strconv.FormatFloat(math.Abs(f), 'f', 2, 64)
	whole, cents := s[:len(s)-3], s[len(s)-3:]
	for i := len(whole) - 3; i > 0; i -= 3 {
		whole = whole[:i] + "," + whole[i:]
	}
	sign := ""
	if f < 0 {
		sign = "-"
	}
	if currency == "" || currency == "USD" {
		return sign + "$" + whole + cents
	}
	return sign + whole + cents + " " + currency
}

// budgetRescaled is whether the answer plans a budget other than today's total.
func budgetRescaled(a budgetAnswer) bool {
	b, okB := budgetFloat(a.Budget)
	c, okC := budgetFloat(a.CurrentBudget)
	return okB && okC && math.Abs(b-c) > c*0.005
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
	return budgetMoney(f, currency)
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

// budgetSummaryNote is the line under the table: the one thing to do first, why, and what was left out.
func budgetSummaryNote(a budgetAnswer) string {
	var note string
	// A budget other than today's total is split in today's shares first, and a move is measured from that split.
	rescaled := budgetRescaled(a)
	even := ""
	if f, ok := budgetFloat(a.BreakEven.Value); ok {
		even = budgetMoney(f, a.Currency)
	}
	byReturn := a.BreakEven.Basis != "cost_per_conversion"
	advice := a.Advice
	if advice == "" {
		// A server from before advice: the verdict alone.
		advice = a.Verdict
	}
	switch advice {
	case "no_spend":
		if len(a.Data) > 0 {
			return "None of these sources spent in the last 7 days, so there is no budget today to move."
		}
		return fmt.Sprintf("No spend from %s to %s, so there is no budget to move. Set what past clicks cost with "+
			"`p202 click update-cpc`, or import ad spend with `p202 spend import`.", a.Window.From, a.Window.To)
	case "spend_less":
		if byReturn {
			note = fmt.Sprintf("Spend less: at today's spend no source's next dollar brings back %s, your break-even. Cut each to the amount under Do, a step at a time, and look again after a week.", even)
		} else {
			note = fmt.Sprintf("Spend less: at today's spend every source's next conversion costs more than %s. Cut each to the amount under Do, a step at a time, and look again after a week.", even)
		}
	case "adjust":
		var raise, cut []string
		for _, r := range a.Data {
			if r.Action != nil && *r.Action == "scale" {
				raise = append(raise, r.Name)
			} else if r.Action != nil && *r.Action == "cut" {
				cut = append(cut, r.Name)
			}
		}
		parts := []string{}
		if len(raise) > 0 {
			parts = append(parts, "raise "+budgetNames(raise))
		}
		if len(cut) > 0 {
			parts = append(parts, "cut "+budgetNames(cut))
		}
		test := "the next dollar very likely brings back at least " + even
		if !byReturn {
			test = "the next conversion very likely costs at most " + even
		}
		what := strings.Join(parts, "; ")
		note = fmt.Sprintf("%s%s to the amounts under Do: raise where %s, cut where it very likely does not, and hold the rest.",
			strings.ToUpper(what[:1]), what[1:], test)
	case "vary_spend":
		name := "one source"
		if a.VarySpendOf != nil {
			name = *a.VarySpendOf
		}
		note = fmt.Sprintf("Change %s's budget by about 20%% for a week: its own days cannot yet show where its returns fall off.", name)
	case "wait":
		days := 1
		if a.ReadyInDays != nil {
			days = *a.ReadyInDays
		}
		note = "Ready after " + budgetDays(days) + " of spend: a curve needs 7 days with spend for each source."
	case "needs_max_cpa":
		note = "Pass " + budgetMaxCPAFlags(a) + ", the most a conversion may cost, to see what to raise or cut: the next conversion always costs more than the average one, so there is no safe limit to assume."
	case "not_enough":
		note = "Not enough to read a curve yet: each source needs 7 or more days with spend and something back."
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
		steps := "1 step reaches"
		if a.StepsToBestSplit != 1 {
			steps = strconv.Itoa(a.StepsToBestSplit) + " steps reach"
		}
		note = fmt.Sprintf(move+": likely %s more a day after one step (%s to %s), %s%% chance it beats today's split; %s the best split.",
			budgetAmount(a.Moved, a.Currency), budgetNames(a.MoveFrom), budgetNames(a.MoveTo),
			budgetOutcome(a.Gain, a.Goal, a.Currency), budgetOutcome(a.GainLow, a.Goal, a.Currency), budgetOutcome(a.GainHigh, a.Goal, a.Currency),
			budgetPercent(a.ChanceBetter), steps)
		var cut []string
		for _, r := range a.Data {
			if r.Action != nil && *r.Action == "cut" {
				cut = append(cut, r.Name)
			}
		}
		if len(cut) > 0 {
			verb := "spend"
			if len(cut) == 1 {
				verb = "spends"
			}
			note += fmt.Sprintf(" Even so, %s %s past where the next dollar pays for itself: cut to the amount under Do.", budgetNames(cut), verb)
		}
	}
	if even == "" && !byReturn && (advice == "move" || advice == "keep") {
		note += " Pass " + budgetMaxCPAFlags(a) + ", the most a conversion may cost, to see which sources to raise or cut."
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
		if len(a.OtherCurrencies) > 0 {
			note += " Revenue is in more than one currency and nothing converts it, so it plans conversions."
		} else {
			note += " Nothing had revenue, so it plans conversions."
		}
	}
	if a.LeftOut.Groups > 0 {
		atLeast := ""
		if a.LeftOut.More {
			atLeast = "at least "
		}
		sources, are := "smaller sources", "are"
		if a.LeftOut.Groups == 1 && !a.LeftOut.More {
			sources, are = "smaller source", "is"
		}
		note += fmt.Sprintf(" %s%d %s, %s%s of spend, %s not planned.",
			atLeast, a.LeftOut.Groups, sources, atLeast, budgetAmount(a.LeftOut.Spend, a.Currency), are)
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
	reportBudgetCmd.Flags().String("break-even", "", "For --goal revenue: the revenue a dollar of spend has to bring back to pay for itself (default 1; 2.5 at a 40% margin)")
	reportBudgetCmd.Flags().String("max-cpa", "", "For --goal conversions: the most a conversion may cost; without it no source is raised or cut")
	reportCmd.AddCommand(reportBudgetCmd)
}

// budgetDays is "1 more day" or "N more days".
func budgetDays(n int) string {
	if n == 1 {
		return "1 more day"
	}
	return strconv.Itoa(n) + " more days"
}

// budgetMaxCPAFlags is how to ask again with a most-per-conversion: --max-cpa is refused
// without --goal conversions, so a plan that fell back to conversions names both.
func budgetMaxCPAFlags(a budgetAnswer) string {
	if a.GoalAsked == "conversions" {
		return "--max-cpa"
	}
	return "--goal conversions --max-cpa"
}
