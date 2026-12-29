package cmd

import (
	"encoding/json"
	"fmt"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

var reportCmd = &cobra.Command{
	Use:   "report",
	Short: "Generate performance reports — summary, breakdown by dimension, time series, and day/week parting",
}

// timeFromHelp and timeToHelp describe the forms the server reads
// (Api\V3\Support\TimeBound): a bare 2026-10-01 used to be read as 2026
// seconds, so the answer was every row.
const (
	timeFromHelp = "Start: unix seconds, a date (2026-10-01, from its first second in the account's timezone) or a time with its offset (2026-10-01T09:30:00Z)"
	timeToHelp   = "End, inclusive: unix seconds, a date (2026-10-01, through its last second in the account's timezone) or a time with its offset"
)

// reportWindowFlags are the window every report takes.
var reportWindowFlags = []string{"period", "time_from", "time_to"}

// reportFilterFlags are the filters every report endpoint takes besides the
// window (Api\V3\Support\ReportFilter), in its order: the Analyze pages'
// filters. A server refuses one it does not know with a 422 naming it.
var reportFilterFlags = []string{
	"aff_campaign_id", "aff_network_id", "ppc_account_id", "ppc_network_id", "landing_page_id", "country_id",
	"text_ad_id", "region_id", "isp_id", "browser_id", "platform_id", "device_type",
	"method_of_promotion", "show", "keyword", "ip", "referer", "publisher_id", "agent_id", "agent_kind", "chatgpt",
}

// reportShowValues are the Analyze pages' "show" menu (ReportFilter::SHOW).
var reportShowValues = []string{"all", "real", "filtered", "filtered_bot", "leads"}

// chatGPTVisits are ReportFilter::CHATGPT_VISITS.
var chatGPTVisits = []string{"paid", "unpaid"}

// agentKinds are ReportFilter::AGENT_KINDS.
var agentKinds = []string{"person", "crawler", "unknown"}

// promotionMethods are ReportFilter::METHODS_OF_PROMOTION.
var promotionMethods = []string{"directlink", "landingpage"}

// collectReportParams gathers the shared window and filter flags used across
// report subcommands; a flag the command does not have reads its configured
// default, if any.
func collectReportParams(cmd *cobra.Command) map[string]string {
	params := map[string]string{}
	for _, f := range append(append([]string{}, reportWindowFlags...), reportFilterFlags...) {
		if v := getStringFlagOrDefault(cmd, "report", f); v != "" {
			params[f] = v
		}
	}
	return params
}

func addReportFilters(cmd *cobra.Command) {
	cmd.Flags().StringP("period", "p", "", "Period")
	enumFlag(cmd, "period", newEnum(reportPeriods))
	cmd.Flags().String("time_from", "", timeFromHelp)
	cmd.Flags().String("time_to", "", timeToHelp)
	addReportFilterFlags(cmd)
}

// addReportFilterFlags registers reportFilterFlags on a report command.
func addReportFilterFlags(cmd *cobra.Command) {
	cmd.Flags().String("aff_campaign_id", "", "Filter by INTERNAL campaign id (from `p202 campaign list`), not the public id in tracking URLs")
	cmd.Flags().String("ppc_account_id", "", withIDSource("ppc_account_id", "Filter by traffic source account ID"))
	cmd.Flags().String("aff_network_id", "", withIDSource("aff_network_id", "Filter by category ID"))
	cmd.Flags().String("ppc_network_id", "", "Filter by traffic source ID (from `p202 ppc-network list`), or none (no traffic source)")
	cmd.Flags().String("landing_page_id", "", withIDSource("landing_page_id", "Filter by landing page ID"))
	cmd.Flags().String("country_id", "", "Filter by country ID (the id of a `--breakdown country` row)")
	cmd.Flags().String("text_ad_id", "", withIDSource("text_ad_id", "Filter by text ad ID"))
	cmd.Flags().String("region_id", "", "Filter by region ID (the id of a `--breakdown region` row)")
	cmd.Flags().String("isp_id", "", "Filter by ISP/carrier ID (the id of a `--breakdown isp` row)")
	cmd.Flags().String("browser_id", "", "Filter by browser ID (the id of a `--breakdown browser` row)")
	cmd.Flags().String("platform_id", "", "Filter by platform (OS) ID (the id of a `--breakdown platform` row)")
	cmd.Flags().String("device_type", "", "Filter by device type ID: 1 Desktop, 2 Mobile, 3 Tablet, 4 Bot (the ids of `--breakdown device_type` rows)")
	cmd.Flags().String("method_of_promotion", "", "Only direct-link clicks or only landing-page clicks: {values}")
	enumFlag(cmd, "method_of_promotion", newEnum(promotionMethods))
	cmd.Flags().String("show", "", "Which clicks count (default all): {values}; real = not filtered, filtered_bot = filtered as bots, leads = converted")
	enumFlag(cmd, "show", newEnum(reportShowValues))
	cmd.Flags().String("keyword", "", "Only clicks whose keyword contains this text (case-insensitive)")
	cmd.Flags().String("ip", "", "Only clicks from this one IP address, IPv4 or IPv6")
	cmd.Flags().String("referer", "", "Only clicks whose referring URL contains this text (case-insensitive)")
	cmd.Flags().String("publisher_id", "", "Only clicks credited to this publisher (a `--breakdown publisher` row's id), or none")
	cmd.Flags().String("agent_id", "", "Only clicks from this AI agent (a `--breakdown agent` row's id), or none")
	cmd.Flags().String("agent_kind", "", "Only clicks from AI agents of this kind (person: acting for a person): {values}")
	enumFlag(cmd, "agent_kind", newEnum(agentKinds, enumList()))
	cmd.Flags().String("chatgpt", "", "Only visits from ChatGPT: {values} (unpaid = links in its ordinary answers)")
	enumFlag(cmd, "chatgpt", newEnum(chatGPTVisits, enumList()))
}

var reportSummaryCmd = &cobra.Command{
	Use:   "summary",
	Short: "Get aggregate totals — clicks, conversions, revenue, cost, profit, ROI for a period",
	RunE: func(cmd *cobra.Command, args []string) error {
		compare := enumValue(cmd, "compare")
		if compare != "" {
			allProfiles, _ := cmd.Flags().GetBool("all-profiles")
			profilesRaw, _ := cmd.Flags().GetString("profiles")
			groupTag, _ := cmd.Flags().GetString("group")
			if allProfiles || strings.TrimSpace(profilesRaw) != "" || strings.TrimSpace(groupTag) != "" {
				return validationError("--compare reads one profile's two windows; it does not combine with --all-profiles, --profiles or --group").
					WithHint("Run `p202 report summary --compare previous --profile NAME` once per profile.")
			}
		}
		profiles, err := resolveMultiProfiles(cmd)
		if err != nil {
			return err
		}
		params := collectReportParams(cmd)
		if len(profiles) > 0 {
			return runMultiProfileSummary(params, profiles)
		}
		if compare != "" {
			params["compare"] = compare
		}

		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/summary", params)
		if err != nil {
			return err
		}
		if compare != "" && !jsonOutput && !ndjsonOutput {
			rows, err := comparedSummaryRows(data)
			if err != nil {
				return err
			}
			data = rows
		}
		return render(data)
	},
}

var reportBreakdownCmd = &cobra.Command{
	Use:   "breakdown",
	Short: "Get stats broken down by a dimension (campaign, traffic source, traffic source account, country, landing page, etc.)",
	RunE: func(cmd *cobra.Command, args []string) error {
		// A --having the filter cannot read is refused before any request.
		having, _ := cmd.Flags().GetString("having")
		if _, _, _, _, err := havingFilter(having); err != nil {
			return err
		}
		goals, err := goalsParam(cmd)
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		params := collectReportParams(cmd)

		// Accept the analytics shorthand's friendly flags for consistency:
		// --group-by aliases --breakdown, --sort-dir aliases --sort_dir, and
		// dimension aliases (e.g. lp -> landing_page) are honored. An explicitly
		// passed flag (canonical or alias) must win over a configured default,
		// so the aliases are read before falling back to getConfigDefault.
		breakdown, _ := cmd.Flags().GetString("breakdown")
		if breakdown == "" {
			breakdown, _ = cmd.Flags().GetString("group-by")
		}
		if breakdown == "" {
			breakdown = getConfigDefault("report", "breakdown")
		}
		breakdown = resolveDimension(breakdown)
		if breakdown != "" {
			params["breakdown"] = breakdown
		}

		// --sort-dir is accepted via the global flag normalizer (- == _).
		sortDir, _ := cmd.Flags().GetString("sort_dir")
		if sortDir == "" {
			sortDir = getConfigDefault("report", "sort_dir")
		}
		if sortDir != "" {
			params["sort_dir"] = sortDir
		}

		if v := getStringFlagOrDefault(cmd, "report", "sort"); v != "" {
			params["sort"] = resolveMetric(v)
		}
		for _, f := range []string{"limit", "offset"} {
			if v := getStringFlagOrDefault(cmd, "report", f); v != "" {
				params[f] = v
			}
		}
		if goals != "" {
			params["goals"] = goals
		}
		data, err := c.Get("reports/breakdown", params)
		if err != nil {
			return err
		}
		filtered, err := applyBreakdownFilters(cmd, data)
		if err != nil {
			return err
		}
		funnelNote := ""
		if !jsonOutput && !ndjsonOutput {
			if filtered, funnelNote, err = flattenGoalFunnel(filtered); err != nil {
				return err
			}
		}
		filtered, note, err := filteredPageNote(cmd, filtered, breakdownMoreRowsNote(data, params, ""))
		if err != nil {
			return err
		}
		if err := render(filtered); err != nil {
			return err
		}
		noteForPeople(cmd, funnelNote)
		noteForPeople(cmd, note)
		return nil
	},
}

// breakdownDefaultLimit is the rows a breakdown page holds when the request names no limit.
const breakdownDefaultLimit = 50

// noteForPeople prints note on stderr under a table, CSV or --quiet. --json and --ndjson carry the flag the note
// explains (`truncated`), and keep stderr for errors, as they do `masked`.
func noteForPeople(cmd *cobra.Command, note string) {
	if note == "" || jsonOutput || ndjsonOutput {
		return
	}
	fmt.Fprintln(cmd.ErrOrStderr(), note)
}

// breakdownMoreRowsNote is the note under one page of a breakdown with rows after it, naming the flags that read
// them; "" for the last page. A server from before `truncated` cannot say, so a page it filled to the limit may have
// rows after it. ranked names how the command ordered the page's rows, if not as the server did.
func breakdownMoreRowsNote(data []byte, params map[string]string, ranked string) string {
	var resp struct {
		Data      []json.RawMessage `json:"data"`
		Truncated *bool             `json:"truncated"`
		Limit     *int              `json:"limit"`
		Offset    *int              `json:"offset"`
	}
	if json.Unmarshal(data, &resp) != nil {
		return ""
	}
	limit, offset := breakdownDefaultLimit, 0
	if n, err := strconv.Atoi(params["limit"]); err == nil {
		limit = n
	}
	if n, err := strconv.Atoi(params["offset"]); err == nil {
		offset = n
	}
	if resp.Limit != nil {
		limit = *resp.Limit
	}
	if resp.Offset != nil {
		offset = *resp.Offset
	}
	var lead string
	switch {
	case resp.Truncated != nil && *resp.Truncated:
		lead = "Note: more rows remain after rows %d-%d%s;"
	case resp.Truncated == nil && len(resp.Data) > 0 && len(resp.Data) >= limit:
		lead = "Note: this server does not say whether rows remain after rows %d-%d%s;"
	default:
		return ""
	}
	note := fmt.Sprintf(lead, offset+1, offset+len(resp.Data), ranked) + fmt.Sprintf(" --offset %d reads the next page", offset+len(resp.Data))
	if limit < breakdownPageSize {
		note += fmt.Sprintf(" (--limit takes up to %d)", breakdownPageSize)
	}
	return note + "."
}

// answerWithNote adds note to an answer as `note`, unless the answer already has one.
func answerWithNote(data []byte, note string) ([]byte, error) {
	var top map[string]json.RawMessage
	if err := json.Unmarshal(data, &top); err != nil {
		return nil, fmt.Errorf("adding the note to the answer: %w", err)
	}
	if _, ok := top["note"]; ok {
		return data, nil
	}
	text, err := json.Marshal(note)
	if err != nil {
		return nil, fmt.Errorf("encoding the note: %w", err)
	}
	top["note"] = text
	out, err := json.Marshal(top)
	if err != nil {
		return nil, fmt.Errorf("encoding output: %w", err)
	}
	return out, nil
}

// filteredPageNote adds to the note under a page with rows after it that the
// client-side filters saw that page only. --json has no stderr note, so there
// the answer carries it as `note`.
func filteredPageNote(cmd *cobra.Command, rows []byte, note string) ([]byte, string, error) {
	if note == "" || !breakdownFiltersSet(cmd) {
		return rows, note, nil
	}
	note += " --min-clicks, --min-cost, --zero-leads and --having filter only the rows read."
	if jsonOutput && !ndjsonOutput {
		noted, err := answerWithNote(rows, note)
		return noted, note, err
	}
	return rows, note, nil
}

// addBreakdownFilterFlags adds the filters applyBreakdownFilters reads.
func addBreakdownFilterFlags(cmd *cobra.Command) {
	cmd.Flags().Float64("min-clicks", 0, "Only rows read with at least N clicks")
	cmd.Flags().Float64("min-cost", 0, "Only rows read with at least $N cost")
	cmd.Flags().Bool("zero-leads", false, "Only rows read with cost > 0 and zero conversions (pure waste)")
	cmd.Flags().String("having", "", "Filter the rows read: FIELD OP NUMBER, FIELD a metric column or its alias, OP one of >= <= != = > < (e.g. 'total_leads=0', 'roi<0')")
}

// breakdownFiltersSet says whether a client-side breakdown filter (applyBreakdownFilters) is set.
func breakdownFiltersSet(cmd *cobra.Command) bool {
	minClicks, _ := cmd.Flags().GetFloat64("min-clicks")
	minCost, _ := cmd.Flags().GetFloat64("min-cost")
	zeroLeads, _ := cmd.Flags().GetBool("zero-leads")
	having, _ := cmd.Flags().GetString("having")
	return minClicks != 0 || minCost != 0 || zeroLeads || strings.TrimSpace(having) != ""
}

var reportTimeseriesCmd = &cobra.Command{
	Use:   "timeseries",
	Short: "Get stats over time — daily/hourly buckets of clicks, conversions, revenue, etc.",
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		params := collectReportParams(cmd)
		if v := getStringFlagOrDefault(cmd, "report", "interval"); v != "" {
			params["interval"] = v
		}
		if v := enumValue(cmd, "group-by"); v != "" {
			params["group_by"] = v
		}
		data, err := c.Get("reports/timeseries", params)
		if err != nil {
			return err
		}
		if err := render(data); err != nil {
			return err
		}
		if w := timeseriesTruncationWarning(data, params["interval"]); w != "" {
			if params["group_by"] != "" {
				w = strings.TrimSuffix(w, ".") + ", or filter to fewer groups: --group-by takes a row per group and period."
			}
			fmt.Fprintln(cmd.ErrOrStderr(), w)
		}
		return nil
	},
}

// timeseriesMaxRows is the bucket cap of servers that predate the
// `truncated` flag: from one of those, exactly this many buckets may be a cut.
const timeseriesMaxRows = 2000

// timeseriesTruncationWarning returns a stderr warning when a timeseries
// response was cut at the server's bucket cap (or, from a server too old to
// say, may have been), else "". Buckets run oldest first, so a cut drops the
// most recent ones.
func timeseriesTruncationWarning(data []byte, interval string) string {
	resp, ok := timeseriesTailOf(data)
	if !ok || resp.Buckets == 0 {
		return ""
	}
	limit := timeseriesMaxRows
	if resp.Limit != nil && *resp.Limit > 0 {
		limit = *resp.Limit
	}
	last := "the last bucket returned"
	if p, ok := resp.Last["period"].(string); ok && p != "" {
		last = p
	}

	var lead string
	switch {
	case resp.Truncated != nil && *resp.Truncated:
		lead = fmt.Sprintf("Warning: the series was cut at the server's %d-bucket limit; buckets after %s are missing.", limit, last)
	case resp.Truncated == nil && resp.Buckets >= timeseriesMaxRows:
		lead = fmt.Sprintf("Warning: %d buckets is this server's limit and it does not report truncation; buckets after %s may be missing.", resp.Buckets, last)
	default:
		return ""
	}

	hint := "Narrow --time-from/--time-to (or use a shorter --period)"
	if coarser := coarserIntervals(interval); coarser != "" {
		hint += ", or use --interval " + coarser + ", which the server buckets into fewer rows"
	}
	return lead + "\nHint: " + hint + "."
}

// coarserIntervals lists the intervals above interval (the server default is
// day), joined for a hint; "" for month.
func coarserIntervals(interval string) string {
	order := []string{"hour", "day", "week", "month"}
	if interval == "" {
		interval = "day"
	}
	for i, name := range order {
		if name == interval {
			return strings.Join(order[i+1:], "|")
		}
	}
	return "week|month"
}

var reportWeekpartCmd = &cobra.Command{
	Use:   "weekpart",
	Short: "Get stats grouped by day of week (Mon-Sun) to find best-performing days",
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		params := collectReportParams(cmd)
		applyReportSort(cmd, params)
		data, err := c.Get("reports/weekpart", params)
		if err != nil {
			return err
		}
		return render(data)
	},
}

var reportDaypartCmd = &cobra.Command{
	Use:   "daypart",
	Short: "Get stats grouped by hour of day (0-23), in hour order unless --sort ranks them",
	Long: "One row for each hour of the day, 0 to 23, in the account's timezone, over the days in the range.\n\n" +
		"Rows come in hour order (hour_of_day, 0 first). The report does not pick the best hours: name what best means\n" +
		"with --sort, highest first: total_net for profit, roi for return on spend, conv_rate for conversions per click.\n" +
		"An hour with few clicks can top a rate by luck, so read total_clicks beside it.",
	Example: "  p202 report daypart --period last30\n" +
		"  p202 report daypart --period last30 --sort total_net --sort-dir DESC",
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		params := collectReportParams(cmd)
		applyReportSort(cmd, params)
		data, err := c.Get("reports/daypart", params)
		if err != nil {
			return err
		}
		return render(data)
	},
}

func init() {
	addReportFilters(reportSummaryCmd)
	addMultiProfileFlags(reportSummaryCmd)
	reportSummaryCmd.Flags().String("compare", "", "Also answer the window before it (today: yesterday so far)")
	enumFlag(reportSummaryCmd, "compare", newEnum(summaryCompare, enumFoldCase()))

	addReportFilters(reportBreakdownCmd)
	reportBreakdownCmd.Flags().StringP("breakdown", "b", "", "Dimension (rows are one per stored value; clicks without one, e.g. no referer, are in `report summary` only; var:<parameter> is a traffic source's custom variable)")
	enumFlag(reportBreakdownCmd, "breakdown", dimensionEnum(breakdownDimensions))
	reportBreakdownCmd.Flags().String("group-by", "", "Alias for --breakdown, as `analytics` names it")
	enumFlag(reportBreakdownCmd, "group-by", dimensionEnum(breakdownDimensions))
	reportBreakdownCmd.Flags().StringP("sort", "s", "", "Sort by")
	enumFlag(reportBreakdownCmd, "sort", metricEnum(breakdownSorts))
	reportBreakdownCmd.Flags().String("sort_dir", "", "Sort direction")
	enumFlag(reportBreakdownCmd, "sort_dir", sortDirEnum())
	reportBreakdownCmd.Flags().StringP("limit", "l", "", "Max results")
	reportBreakdownCmd.Flags().StringP("offset", "o", "", "Pagination offset")
	addBreakdownFilterFlags(reportBreakdownCmd)
	reportBreakdownCmd.Flags().String("goals", "", "Goal ids, first step first, comma separated (max 10): each row gets each step's reached, rate, step_rate, drop_off")

	addReportFilters(reportTimeseriesCmd)
	reportTimeseriesCmd.Flags().StringP("interval", "i", "", "Interval: hour, day, week, month")
	reportTimeseriesCmd.Flags().String("group-by", "", "A series per value (null group: none)")
	enumFlag(reportTimeseriesCmd, "group-by", newEnum(timeseriesGroups, enumAliases(dimensionAliases), enumFoldCase()))

	addReportFilters(reportDaypartCmd)
	addSortFlags(reportDaypartCmd, daypartSorts)

	addReportFilters(reportWeekpartCmd)
	addSortFlags(reportWeekpartCmd, weekpartSorts)

	reportCmd.AddCommand(reportSummaryCmd, reportBreakdownCmd, reportTimeseriesCmd, reportDaypartCmd, reportWeekpartCmd)
	rootCmd.AddCommand(reportCmd)
}
