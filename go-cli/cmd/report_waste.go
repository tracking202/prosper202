package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// wasteVerdicts and wastePlatforms are WasteScorer::VERDICTS and WasteFixes::PLATFORMS.
var (
	wasteVerdicts  = []string{"waste", "watch", "winner", "ok"}
	wastePlatforms = []string{"google", "meta", "tiktok", "microsoft"}
)

// wasteAmountPattern is what the server's positiveAmount() reads: up to 12 digits, up to 6 decimals.
var wasteAmountPattern = regexp.MustCompile(`^[0-9]{1,12}(\.[0-9]{1,6})?$`)

// wasteTargetFlags are the targets a row is judged against, flag to request parameter.
var wasteTargetFlags = []struct{ flag, param, what string }{
	{"target-cpa", "target_cpa", "the most a conversion may cost, like 25"},
	{"target-roas", "target_roas", "revenue per unit of cost a row must earn, like 1.5; 1 is break-even"},
	{"payout", "payout", "what one conversion is worth, like 160, in place of the recorded revenue"},
}

// wasteTableFields are the columns a table shows: the judgement first, then the figures it rests on.
var wasteTableFields = []string{"name", "verdict", "sure", "action", "bid_adjust", "overspend", "total_cost", "matured_cost", "total_leads", "est_cpa", "target_cpa"}

var reportWasteCmd = &cobra.Command{
	Use:   "waste",
	Short: "Wasted ad spend: how sure each row is over its target, and fix lists to paste",
	Long: "Judges each row of a breakdown on this install's own conversions and revenue, late sales too: the odds\n" +
		"its true cost per conversion is above the target (sure_over_target, at the cautious end of what the breakdown's\n" +
		"other rows allow), what to do about it (cut, or bid down by bid_adjust percent, sized at the 75th percentile of\n" +
		"the row's conversion rate), how sure the model is of that (sure), and a verdict: waste, watch (70% sure or more\n" +
		"and not called waste), winner, or ok. A row with little spend starts out as the breakdown's typical row and its\n" +
		"own traffic moves it, so a small row is not called a loser on noise. Rows are called waste together: the largest\n" +
		"set, surest first, expected to hold at most one row in ten within its target (totals.false_share), each with\n" +
		"matured spend (matured_cost: clicks whose sales are in, by the account's click-to-sale delay) of at least its\n" +
		"target cost per conversion. A row that made a sale is bid down, never cut, so it is on no list that stops its\n" +
		"traffic.\n\n" +
		"Only real clicks are judged unless --show says otherwise: the owner's own clicks, filtered addresses, crawlers\n" +
		"and repeat visits carry cost but are left out, and a row whose left-out clicks converted is not cut.\n\n" +
		"The target is break-even on recorded revenue by default; --target-roas, --payout (a fixed value per conversion)\n" +
		"or --target-cpa change it. overspend is what a row is expected to waste, not its spend beyond its sales, and\n" +
		"totals.wasted adds it for the waste rows only.\n\n" +
		"--fixes prints the lists to paste into Google Ads, Meta, TikTok and Microsoft Advertising (exclusions,\n" +
		"negative keywords, pauses and bid changes), one platform per --platform. Nothing is changed on any platform.\n\n" +
		"It judges the 5000 costliest rows; truncated: true says there were more. The totals and lists cover every row\n" +
		"judged, whatever --limit, --offset and --verdict list. Advance offset by listed until offset + listed reaches\n" +
		"matching or listed is zero. No negative keyword is offered that would also block a\n" +
		"row past that cut, and past 100000 rows no exact negatives are.",
	Example: "  p202 report waste --period last30\n" +
		"  p202 report waste --breakdown c1 --target-roas 2 --verdict waste,watch\n" +
		"  p202 report waste --fixes --platform google",
	RunE: func(cmd *cobra.Command, args []string) error {
		params, err := wasteParams(cmd)
		if err != nil {
			return err
		}
		fixesOnly, _ := cmd.Flags().GetBool("fixes")
		client, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		data, err := client.Get("reports/waste", params)
		if err != nil {
			return wasteRequestError(client, err)
		}
		if jsonOutput || ndjsonOutput {
			return render(data)
		}
		var answer wasteAnswer
		if err := json.Unmarshal(data, &answer); err != nil || answer.Totals.Spend == "" && answer.Model != nil {
			if err == nil {
				err = errors.New("no totals")
			}
			return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: fmt.Sprintf("the waste report could not be read (%v)", err),
				Hint:    "The server answered something other than a waste report. Check it with `p202 system health`, or read the answer with --json."}
		}
		if fixesOnly {
			return printWasteFixes(cmd.OutOrStdout(), answer)
		}
		table := data
		if !wideOutput && strings.TrimSpace(fieldsFlag) == "" {
			if table, err = wasteTableRows(data); err != nil {
				return err
			}
		}
		if err := render(table); err != nil {
			return err
		}
		noteForPeople(cmd, wasteSummaryNote(answer, params))
		return nil
	},
}

// wasteParams reads the window, the filters and the command's own flags into the request, refusing what the server
// would refuse before any request is made.
func wasteParams(cmd *cobra.Command) (map[string]string, error) {
	params := collectReportParams(cmd)
	breakdown, _ := cmd.Flags().GetString("breakdown")
	if breakdown == "" {
		breakdown = "keyword"
	}
	params["breakdown"] = resolveDimension(breakdown)
	for _, t := range wasteTargetFlags {
		v, _ := cmd.Flags().GetString(t.flag)
		if !cmd.Flags().Changed(t.flag) {
			continue
		}
		v = strings.TrimSpace(v)
		if !wasteAmountPattern.MatchString(v) || strings.Trim(strings.ReplaceAll(v, ".", ""), "0") == "" {
			return nil, validationError("invalid --%s %q: a number above 0, with up to 6 decimals: %s", t.flag, v, t.what).
				WithHint("Pass a plain number such as 25 or 1.5, with no currency sign or %% sign.")
		}
		params[t.param] = v
	}
	if params["target_cpa"] != "" && (params["target_roas"] != "" || params["payout"] != "") {
		return nil, validationError("--target-cpa judges rows by cost per conversion alone, so it takes neither --target-roas nor --payout").
			WithHint("Pass --target-cpa alone, or --target-roas and/or --payout without it.")
	}
	for _, name := range []string{"verdict", "platform"} {
		if v := enumValue(cmd, name); v != "" {
			params[name] = v
		}
	}
	for _, name := range []string{"limit", "offset"} {
		if v, _ := cmd.Flags().GetString(name); v != "" {
			if !isAllDigits(v) {
				return nil, validationError("invalid --%s %q: a whole number", name, v).
					WithHint("--limit takes 1 to 500 rows (default 50); --offset skips that many listed rows.")
			}
			params[name] = v
		}
	}
	return params, nil
}

// wasteRequestError names the upgrade when the server has no waste report.
func wasteRequestError(c *api.Client, err error) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "report_waste") && c.CapabilitiesError() == nil {
		return withHint(err, "This server has no waste report (capabilities features.report_waste): upgrade Prosper202 to 1.9.81 or later. `p202 report losers` lists zero-conversion and over-break-even rows without the odds.")
	}
	return err
}

// wasteAnswer is the part of GET /reports/waste the command reads for people; --json passes the whole answer on.
type wasteAnswer struct {
	Currency  string `json:"currency"`
	Breakdown string `json:"breakdown"`
	Totals    struct {
		Wasted     json.Number `json:"wasted"`
		WastedRows int         `json:"wasted_rows"`
		Cut        json.Number `json:"cut"`
		BidDown    json.Number `json:"bid_down"`
		Watch      json.Number `json:"watch"`
		WatchRows  int         `json:"watch_rows"`
		Spend      json.Number `json:"spend"`
		Rows       int         `json:"rows"`
		FalseShare *float64    `json:"false_share"`
	} `json:"totals"`
	Model *struct {
		Mode string `json:"mode"`
	} `json:"model"`
	Fixes map[string]struct {
		Name  string `json:"name"`
		Lists []struct {
			Title    string      `json:"title"`
			Where    string      `json:"where"`
			Text     string      `json:"text"`
			Count    int         `json:"count"`
			Saves    json.Number `json:"saves"`
			Overlaps bool        `json:"overlaps"`
		} `json:"lists"`
		Note *string `json:"note"`
	} `json:"fixes"`
	Listed    int  `json:"listed"`
	Matching  int  `json:"matching"`
	Offset    int  `json:"offset"`
	Truncated bool `json:"truncated"`
}

// wasteTableRows keeps a table to the columns that judge a row; --wide or --fields shows the rest.
func wasteTableRows(data []byte) ([]byte, error) {
	var answer map[string]interface{}
	if err := json.Unmarshal(data, &answer); err != nil {
		return nil, err
	}
	rows, _ := answer["data"].([]interface{})
	trimmed := make([]map[string]interface{}, 0, len(rows))
	for _, r := range rows {
		row, _ := r.(map[string]interface{})
		out := make(map[string]interface{}, len(wasteTableFields))
		for _, f := range wasteTableFields {
			out[f] = row[f]
		}
		trimmed = append(trimmed, out)
	}
	answer["data"] = trimmed
	b, err := json.Marshal(answer)
	if err != nil {
		return nil, err
	}
	return b, nil
}

// wasteSummaryNote is the line under the table: the money wasted, and where the rest is.
func wasteSummaryNote(a wasteAnswer, params map[string]string) string {
	if a.Model == nil {
		return "No spend in this window, so nothing was judged."
	}
	note := fmt.Sprintf("Wasted: %s of %s spend, on %d row(s) (cuts %s, lower bids %s). Watching %s on %d row(s).",
		botClickMoney(a.Totals.Wasted, a.Currency), botClickMoney(a.Totals.Spend, a.Currency), a.Totals.WastedRows,
		botClickMoney(a.Totals.Cut, a.Currency), botClickMoney(a.Totals.BidDown, a.Currency), botClickMoney(a.Totals.Watch, a.Currency), a.Totals.WatchRows)
	if a.Totals.FalseShare != nil && a.Totals.WastedRows > 0 {
		note += fmt.Sprintf(" About %.0f%% of the rows called waste are expected to be within the target after all.", 100*(*a.Totals.FalseShare))
	}
	if a.Listed > 0 && a.Matching > a.Offset+a.Listed {
		note += fmt.Sprintf(" %d of %d listed: --offset %d reads on.", a.Listed, a.Matching, a.Offset+a.Listed)
	}
	if a.Truncated {
		note += " Only the 5000 costliest rows were judged."
	}
	if a.Totals.WastedRows > 0 {
		note += " Lists to paste: add --fixes (--platform google, meta, tiktok or microsoft for one)."
	}
	return note
}

// printWasteFixes prints each platform's lists as text to paste, in the order the platforms were asked for.
func printWasteFixes(w io.Writer, a wasteAnswer) error {
	if a.Model == nil {
		_, err := fmt.Fprintln(w, "No spend in this window, so nothing was judged.")
		return err
	}
	var b strings.Builder
	for _, p := range wastePlatforms {
		fix, ok := a.Fixes[p]
		if !ok {
			continue
		}
		fmt.Fprintf(&b, "== %s\n", fix.Name)
		if fix.Note != nil && *fix.Note != "" {
			fmt.Fprintf(&b, "%s\n", *fix.Note)
		}
		for _, l := range fix.Lists {
			saves := "saves " + botClickMoney(l.Saves, a.Currency)
			if l.Overlaps {
				saves += ", overlapping the lists above"
			}
			fmt.Fprintf(&b, "\n-- %s (%d, %s)\n%s\n\n%s\n", l.Title, l.Count, saves, l.Where, l.Text)
		}
		b.WriteString("\n")
	}
	_, err := io.WriteString(w, strings.TrimRight(b.String(), "\n")+"\n")
	return err
}

func init() {
	addReportFilters(reportWasteCmd)
	// The waste report judges real clicks unless told otherwise (ReportsController::waste()).
	reportWasteCmd.Flags().Lookup("show").Usage = strings.Replace(reportWasteCmd.Flags().Lookup("show").Usage, "(default all)", "(default real)", 1)
	reportWasteCmd.Flags().StringP("breakdown", "b", "keyword", "Dimension to judge (keyword: search terms; c1 to c4 or referer: placements)")
	enumFlag(reportWasteCmd, "breakdown", rankedDimensionEnum())
	for _, t := range wasteTargetFlags {
		reportWasteCmd.Flags().String(t.flag, "", "Judge rows against "+t.what)
	}
	reportWasteCmd.Flags().String("verdict", "", "List only these verdicts: {values}")
	enumFlag(reportWasteCmd, "verdict", newEnum(wasteVerdicts, enumList(), enumFoldCase()))
	reportWasteCmd.Flags().String("platform", "", "Fix lists for these platforms only: {values}")
	enumFlag(reportWasteCmd, "platform", newEnum(wastePlatforms, enumList(), enumFoldCase()))
	reportWasteCmd.Flags().Bool("fixes", false, "Print the lists to paste into each ad platform instead of the rows")
	reportWasteCmd.Flags().StringP("limit", "l", "", "Rows to list, 1 to 500 (default 50); the totals and lists cover every row judged")
	reportWasteCmd.Flags().StringP("offset", "o", "", "Listed rows to skip")
	reportCmd.AddCommand(reportWasteCmd)
}

const noWasteReportNote = "this server has no waste report (Prosper202 1.9.81 adds it), so the rows are listed without their odds and --min-sure holds none back"

// wasteOddsPage is the rows a losers run reads from the waste report per request, the most it serves.
const wasteOddsPage = 500

// wasteOdds reads each row's sure_over_target, by id, from the waste report over the same window, filters and
// breakdown, judged at payout per conversion when it is above 0 (else on recorded revenue, as losers' total_net is).
// It pages until every wanted id is found or the listed rows end. note says why there are no odds, when the server
// does not say it has the waste report or the key's role may not read it; any other failure is an error.
func wasteOdds(c *api.Client, params map[string]string, payout float64, want map[string]bool) (map[string]int, string, error) {
	// Only a server that says it serves the waste report is asked for it (1.9.81 and later all do).
	if !c.SupportsCapability("features", "report_waste") {
		if c.CapabilitiesError() != nil {
			return nil, "the server didn't say what it serves (GET /capabilities failed), so the rows are listed without the waste model's odds and --min-sure holds none back", nil //nolint:nilerr // probe-and-fall-back: the rows are listed without odds, and this note says so
		}
		return nil, noWasteReportNote, nil
	}
	q := map[string]string{}
	for k, v := range params {
		q[k] = v
	}
	if payout > 0 {
		q["payout"] = strings.TrimRight(strings.TrimRight(fmt.Sprintf("%.6f", payout), "0"), ".")
	}
	// The odds describe the same clicks as the rows they are put beside: the
	// breakdown counts every click unless --show says otherwise, and the
	// waste report counts only real ones.
	if q["show"] == "" {
		q["show"] = "all"
	}
	q["limit"] = fmt.Sprint(wasteOddsPage)
	odds := map[string]int{}
	for offset := 0; ; offset += wasteOddsPage {
		q["offset"] = fmt.Sprint(offset)
		data, err := c.Get("reports/waste", q)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 403 {
				return nil, "this key's role may not read the waste report (it needs access_to_campaign_data), so the rows are listed without their odds and --min-sure holds none back", nil
			}
			if apiErr != nil && apiErr.Status == 422 {
				return nil, wasteUnjudgedNote(apiErr, payout), nil
			}
			return nil, "", withHint(err, "The odds come from the waste report: run `p202 report waste` with the same flags to see the failure, and check the server with `p202 system health`.")
		}
		var page struct {
			Data []struct {
				ID   json.RawMessage `json:"id"`
				Sure *int            `json:"sure_over_target"`
			} `json:"data"`
			Matching int `json:"matching"`
		}
		dec := json.NewDecoder(strings.NewReader(string(data)))
		dec.UseNumber()
		if err := dec.Decode(&page); err != nil {
			return nil, "", &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: fmt.Sprintf("the waste report's odds could not be read (%v)", err),
				Hint:    "Read the answer with `p202 report waste --json` and the same flags, and check the server with `p202 system health`."}
		}
		for _, r := range page.Data {
			var id interface{}
			if r.Sure != nil && json.Unmarshal(r.ID, &id) == nil {
				if k, ok := wasteRowKey(id); ok {
					odds[k] = *r.Sure
				}
			}
		}
		found := 0
		for id := range want {
			if _, ok := odds[id]; ok {
				found++
			}
		}
		if found == len(want) || len(page.Data) < wasteOddsPage || offset+wasteOddsPage >= page.Matching {
			return odds, "", nil
		}
	}
}

// wasteUnjudgedNote says why the waste model could not judge the period (a 422 from the odds' request), so the rows
// are listed without odds, and what supplies the value it lacked.
func wasteUnjudgedNote(apiErr *api.APIError, payout float64) string {
	var why []string
	fields := make([]string, 0, len(apiErr.FieldErrors))
	for f := range apiErr.FieldErrors {
		fields = append(fields, f)
	}
	sort.Strings(fields)
	for _, f := range fields {
		// Both refusals below are of a request sent without a payout; one sent with it is the server's words.
		switch {
		case payout <= 0 && f == "target_cpa":
			why = append(why, "the period's clicks have no recorded revenue to value a conversion by")
		case payout <= 0 && f == "payout":
			why = append(why, "some of the period's revenue was recorded in another currency, so the recorded revenue can't value a conversion")
		default:
			why = append(why, f+" "+apiErr.FieldErrors[f])
		}
	}
	if len(why) == 0 {
		why = append(why, apiErr.Message)
	}
	note := "the waste model can't judge these rows (" + strings.Join(why, "; ") + "), so the rows are listed without their odds and --min-sure holds none back"
	if payout <= 0 {
		note += "; pass --payout (your revenue per conversion) to get them"
	}
	return note
}

// wasteRowKey is a row id as one string whichever way it was decoded: fmt.Sprint(1e6) is "1e+06", which no
// waste row's id would match.
func wasteRowKey(id interface{}) (string, bool) {
	switch v := id.(type) {
	case float64:
		return strconv.FormatFloat(v, 'f', -1, 64), true
	case json.Number:
		return wasteRowKey(json.RawMessage(v))
	case json.RawMessage:
		var f float64
		if err := json.Unmarshal(v, &f); err == nil {
			return wasteRowKey(f)
		}
		// A custom variable's rows have a text id.
		var s string
		if err := json.Unmarshal(v, &s); err != nil {
			return "", false
		}
		return wasteRowKey(s)
	case string:
		if f, err := strconv.ParseFloat(v, 64); err == nil {
			return wasteRowKey(f)
		}
		return v, v != ""
	case int:
		return strconv.Itoa(v), true
	case int64:
		return strconv.FormatInt(v, 10), true
	}
	return "", false
}

// applyWasteOdds marks each loser with how sure the waste model is that it loses money, and holds back the rows
// below minSure, and the rows it did not judge. It answers the rows kept and the note on what it held back.
func applyWasteOdds(rows []*triageRow, odds map[string]int, minSure int) ([]*triageRow, string) {
	kept := make([]*triageRow, 0, len(rows))
	unsure, unjudged := 0, 0
	for _, t := range rows {
		k, known := wasteRowKey(t.row["id"])
		sure, ok := odds[k]
		if !known || !ok {
			t.row["sure_over_target"] = nil
			if minSure > 0 {
				unjudged++
				continue
			}
			kept = append(kept, t)
			continue
		}
		t.row["sure_over_target"] = sure
		t.row["reason"] = fmt.Sprintf("%v; %d%% sure it loses money", t.row["reason"], sure)
		if sure < minSure {
			unsure++
			continue
		}
		kept = append(kept, t)
	}
	var parts []string
	if unsure > 0 {
		parts = append(parts, fmt.Sprintf("%d row(s) the waste model is less than %d%% sure lose money aren't listed (--min-sure 0 lists them with their odds)", unsure, minSure))
	}
	if unjudged > 0 {
		parts = append(parts, fmt.Sprintf("%d row(s) the waste model didn't judge (past its 5000 costliest rows) aren't listed", unjudged))
	}
	return kept, strings.Join(parts, "; ")
}
