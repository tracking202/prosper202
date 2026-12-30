package cmd

import (
	"errors"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/spf13/cobra"

	"p202/internal/api"
)

// The forms the server reads (Api\V3\Support\TestPlanParams): rates and
// lifts are percents, an amount has at most four decimals, a day is
// YYYY-MM-DD.
var (
	testPlanRateRe       = regexp.MustCompile(`^[0-9]{1,2}(\.[0-9]{1,4})?$`)
	testPlanMdeRe        = regexp.MustCompile(`^[0-9]{1,4}(\.[0-9]{1,2})?$`)
	testPlanConfidenceRe = regexp.MustCompile(`^[0-9]{1,2}(\.[0-9]{1,2})?$`)
	testPlanPowerRe      = regexp.MustCompile(`^[0-9]{1,2}(\.[0-9])?$`)
	testPlanCostRe       = regexp.MustCompile(`^[0-9]{1,7}(\.[0-9]{1,4})?$`)
	testPlanWeightsRe    = regexp.MustCompile(`^[0-9]{1,6}(,[0-9]{1,6}){1,9}$`)
	testPlanWholeRe      = regexp.MustCompile(`^[1-9][0-9]{0,8}$`)
)

// testPlanCorrections are TestPlanParams::CORRECTIONS.
var testPlanCorrections = []string{"bonferroni", "none"}

// testPlanMaxDaily is TestPlanParams::MAX_DAILY.
const testPlanMaxDaily = 100_000_000

const testPlanLong = "A test plan says how big a split test has to be before it starts: the visitors each version needs\n" +
	"to catch the smallest lift worth finding (--mde, a percent of the baseline rate, default 10), the days\n" +
	"that takes rounded up to whole weeks so every weekday counts the same, the day it can stop\n" +
	"(planned_end), what it could catch if it stopped sooner (curve), and ways to finish faster. With\n" +
	"--end it checks the power at that day (power_check); with clicks already in, how far along it is\n" +
	"(progress, by the version furthest behind).\n\n" +
	"The visitors are what the split test results need to call the lift at --confidence (default 95) with\n" +
	"--power (default 80): their sequential test, read as often as you like, two-sided, challengers sharing\n" +
	"the confidence (Bonferroni), no call before a week and 30 conversions a version (settings.rule).\n" +
	"Over 4 weeks is status warn, over 8 bad: long tests drift with seasons and cookie loss."

// addTestPlanFlags registers the figures every plan takes; fixed adds a
// fixed-sample test's own (Maxx's plan: TestPlanParams refuses them for the
// split test results' rule).
func addTestPlanFlags(cmd *cobra.Command, measured, fixed bool) {
	baseline := "The conversion rate the test starts from, a percent such as 3.2"
	daily := "Visitors a day the test gets, all versions together"
	start := "The day the test starts, YYYY-MM-DD (default today)"
	if measured {
		baseline += " (default the test's own rate)"
		daily += " (default its clicks of the last 7 days, a day)"
		start = "The day the test started, YYYY-MM-DD (default its first visitor)"
	}
	cmd.Flags().String("baseline", "", baseline)
	cmd.Flags().String("mde", "", "The smallest lift worth finding, a percent of the baseline (default 10)")
	cmd.Flags().String("confidence", "", "How sure a winner must be, a percent below 100 (default 95)")
	cmd.Flags().String("power", "", "The chance of catching the lift if it is real, a percent from 50 to 99.9 (default 80)")
	if fixed {
		cmd.Flags().Bool("one-sided", false, "Only look for a lift, not a drop (needs fewer visitors)")
		cmd.Flags().String("correction", "", "How challengers are corrected for each other: {values} (default bonferroni)")
		enumFlag(cmd, "correction", newEnum(testPlanCorrections))
	}
	cmd.Flags().String("visitors-per-day", "", daily)
	cmd.Flags().String("cost-per-visitor", "", "What a visitor costs, in the account's currency, to price the test")
	cmd.Flags().String("upstream", "", "The rate of an earlier step (a click to the offer), a percent: the plan says how much faster testing there would be")
	cmd.Flags().String("start", "", start)
	cmd.Flags().String("end", "", "A day the test must end by, YYYY-MM-DD: checks its power then")
}

// testPlanParams validates the plan's figures before any request and adds
// them to params under the server's names.
func testPlanParams(cmd *cobra.Command, params map[string]string) error {
	for _, f := range []struct {
		flag, param string
		re          *regexp.Regexp
		ok          func(float64) bool
		form        string
	}{
		{"baseline", "baseline", testPlanRateRe, func(n float64) bool { return n > 0 && n < 100 }, "a percent above 0 and below 100 with at most 4 decimals, e.g. --baseline 3.2"},
		{"mde", "mde", testPlanMdeRe, func(n float64) bool { return n > 0 && n <= 1000 }, "a percent above 0 and up to 1000 with at most 2 decimals, e.g. --mde 10"},
		{"confidence", "confidence", testPlanConfidenceRe, func(n float64) bool { return n > 50 && n < 100 }, "a percent above 50 and below 100, e.g. --confidence 90, 95 or 99"},
		{"power", "power", testPlanPowerRe, func(n float64) bool { return n >= 50 && n < 100 }, "a percent from 50 to 99.9 with at most 1 decimal, e.g. --power 80 or 90"},
		{"cost-per-visitor", "cost_per_visitor", testPlanCostRe, func(n float64) bool { return n >= 0 }, "an amount with at most 4 decimals, e.g. --cost-per-visitor 0.42"},
		{"upstream", "upstream", testPlanRateRe, func(n float64) bool { return n > 0 && n < 100 }, "a percent above 0 and below 100 with at most 4 decimals, e.g. --upstream 18"},
	} {
		v, _ := cmd.Flags().GetString(f.flag)
		if v == "" {
			continue
		}
		n, err := strconv.ParseFloat(v, 64)
		if !f.re.MatchString(v) || err != nil || !f.ok(n) {
			return validationError("--%s %q is not %s", f.flag, v, strings.SplitN(f.form, ", e.g.", 2)[0]).
				WithHint("Pass %s.", f.form)
		}
		params[f.param] = v
	}
	if cmd.Flags().Lookup("one-sided") != nil {
		if one, _ := cmd.Flags().GetBool("one-sided"); one {
			params["one_sided"] = "1"
		}
		if v := enumValue(cmd, "correction"); v != "" {
			params["correction"] = v
		}
	}
	if v, _ := cmd.Flags().GetString("visitors-per-day"); v != "" {
		n, err := strconv.Atoi(v)
		if !testPlanWholeRe.MatchString(v) || err != nil || n < 1 || n > testPlanMaxDaily {
			return validationError("--visitors-per-day %q is not a whole number from 1 to %d", v, testPlanMaxDaily).
				WithHint("Pass the visitors a day the test gets, all versions together, e.g. --visitors-per-day 4000.")
		}
		params["visitors_per_day"] = v
	}
	days := map[string]time.Time{}
	for _, name := range []string{"start", "end"} {
		v, _ := cmd.Flags().GetString(name)
		if v == "" {
			continue
		}
		d, err := time.Parse("2006-01-02", v)
		if err != nil || d.Format("2006-01-02") != v {
			return validationError("--%s %q is not a day written YYYY-MM-DD", name, v).WithHint("For example --%s 2026-12-14.", name)
		}
		days[name] = d
		params[name] = v
	}
	if s, ok := days["start"]; ok {
		if e, ok := days["end"]; ok && !e.After(s) {
			return validationError("--end %s is not after --start %s", params["end"], params["start"]).
				WithHint("Pass an --end later than --start.")
		}
	}
	return nil
}

// testPlanFailure explains the refusals a test's plan adds to the split
// test's: no second version, and figures the test has no clicks to measure.
func testPlanFailure(err error, splitTest string) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) {
		return err
	}
	switch refusalStatus(apiErr) {
	case 409:
		return withHint(err, "Give a second version a weight above 0 (`%s` shows the versions), or size it with `p202 report test-plan`.", splitTest)
	case 422:
		_, base := apiErr.FieldErrors["baseline"]
		_, daily := apiErr.FieldErrors["visitors_per_day"]
		switch {
		case base && daily:
			return withHint(err, "Pass --baseline (a percent such as 3.2) and --visitors-per-day yourself, or widen the window (--period last30).")
		case base:
			return withHint(err, "Pass --baseline, the conversion rate it starts from (a percent such as 3.2), or widen the window (--period last30).")
		case daily:
			return withHint(err, "Pass --visitors-per-day, the traffic it will get, or widen the window (--period last30).")
		}
	}
	return err
}

var reportTestPlanCmd = &cobra.Command{
	Use:   "test-plan",
	Short: "Size a split test",
	Long: "Sizes a test that does not exist yet from the figures given, from GET /reports/test-plan. To plan a\n" +
		"running test from its own clicks, use `p202 landing-page test-plan`, `p202 rotator test-plan` or\n" +
		"`p202 maxx experiment test-plan`.\n\n" +
		testPlanLong + "\n\n" +
		"--variants counts the control (default 2); --weights gives each version's share, control first\n" +
		"(70,30): the smallest share sets the pace. --per-variant reads --visitors-per-day as one version's.\n" +
		"Needs a key with read scope on reports.",
	Example: "  p202 report test-plan --baseline 3.2 --visitors-per-day 4000\n" +
		"  p202 report test-plan --baseline 3.2 --mde 15 --visitors-per-day 4000 --variants 3 --end 2026-12-30\n" +
		"  p202 report test-plan --baseline 10 --mde 20 --visitors-per-day 1000 --weights 70,30 --json",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		if err := testPlanParams(cmd, params); err != nil {
			return err
		}
		if _, ok := params["baseline"]; !ok {
			return validationError("--baseline is required").WithHint("Pass the conversion rate the test starts from, e.g. --baseline 3.2.")
		}
		if _, ok := params["visitors_per_day"]; !ok {
			return validationError("--visitors-per-day is required").WithHint("Pass the visitors a day the test gets, e.g. --visitors-per-day 4000.")
		}
		weights, _ := cmd.Flags().GetString("weights")
		count := 0
		if weights != "" {
			if !testPlanWeightsRe.MatchString(weights) {
				return validationError("--weights %q is not 2 to 10 whole numbers, comma-separated", weights).
					WithHint("One weight per version, control first: --weights 50,50 or --weights 70,30.")
			}
			parts := strings.Split(weights, ",")
			for _, p := range parts {
				if n, _ := strconv.Atoi(p); n == 0 {
					return validationError("--weights gives a version weight 0, so the test would never finish").
						WithHint("Give every version a weight above 0, or leave that version out.")
				}
			}
			count = len(parts)
			params["weights"] = weights
		}
		if cmd.Flags().Changed("variants") {
			n, _ := cmd.Flags().GetInt("variants")
			if n < 2 || n > 10 {
				return validationError("--variants must be 2 to 10, counting the control").WithHint("For an A/B test pass --variants 2.")
			}
			if count != 0 && n != count {
				return validationError("--variants %d but --weights gives %d weights", n, count).WithHint("Give one weight per version, or leave --variants out.")
			}
			params["variants"] = strconv.Itoa(n)
		}
		if per, _ := cmd.Flags().GetBool("per-variant"); per {
			if count != 0 {
				return validationError("--per-variant does not go with --weights").
					WithHint("With weights, --visitors-per-day is the whole test's; leave --per-variant out.")
			}
			params["per_variant"] = "1"
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/test-plan", params)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 {
				return withHint(err, "This server has no GET /reports/test-plan; upgrade it to plan tests.")
			}
			return err
		}
		return render(data)
	},
}

func newLandingPageTestPlanCmd(entity crudEntity) *cobra.Command {
	cmd := &cobra.Command{
		Use:   "test-plan <id>",
		Short: "Size a landing page's test",
		Long: "A landing page's split test (Setup > Landing Pages > Split test) sized from its own clicks, from\n" +
			"GET /landing-pages/{id}/test-plan: the baseline is the tested versions' conversion rate, the traffic\n" +
			"their clicks of the last 7 days of the window, the versions and weights the test's own, the start its\n" +
			"first click. --baseline, --visitors-per-day and --start replace what it measured; source says which.\n\n" +
			testPlanLong + "\n\n" +
			"Takes the window and filters every report takes (all time when no window is given); counts are real\n" +
			"clicks unless --show says otherwise. --metric click_throughs plans for clicks out to the offer.\n" +
			"Needs a key with read scope on reports.",
		Example: "  p202 landing-page test-plan 12\n" +
			"  p202 landing-page test-plan 12 --mde 15 --end 2026-12-30\n" +
			"  p202 landing-page test-plan 12 --period last30 --metric click_throughs --json",
		Args: cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			id, err := validateID(args[0])
			if err != nil {
				return withHint(err, "Pass the landing page's id from `p202 landing-page list`.")
			}
			params := collectReportParams(cmd)
			if err := testPlanParams(cmd, params); err != nil {
				return err
			}
			if v, _ := cmd.Flags().GetString("metric"); v != "" {
				params["metric"] = v
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			data, err := c.Get("landing-pages/"+id+"/test-plan", params)
			if err != nil {
				var apiErr *api.APIError
				if errors.As(err, &apiErr) && apiErr.Status == 404 {
					switch msg := strings.ToLower(apiErr.Message); {
					case strings.Contains(msg, "no split test"):
						return withHint(err, "Set the test up in Setup > Landing Pages (Split test) on this page, or size it with `p202 report test-plan`.")
					case strings.Contains(msg, "landing page"):
						if internal := resolvePublicID(c, entity, id); internal != "" && internal != id {
							return withHint(err, "%s is landing page %s's public id; run `p202 landing-page test-plan %s`.", id, internal, internal)
						}
						return withHint(err, "No landing page %s on this account; `p202 landing-page list` shows the ids.", id)
					}
					return withHint(err, "This server has no GET /landing-pages/{id}/test-plan; upgrade it to plan tests.")
				}
				return testPlanFailure(err, "p202 landing-page split-test "+id)
			}
			return render(data)
		},
	}
	addReportFilters(cmd)
	if f := cmd.Flags().Lookup("show"); f != nil {
		f.Usage = strings.Replace(f.Usage, "(default all)", "(default real)", 1)
	}
	addTestPlanFlags(cmd, true, false)
	cmd.Flags().String("metric", "", "What counts as a conversion: {values} (default conversions)")
	enumFlag(cmd, "metric", newEnum(splitTestMetrics))
	return cmd
}

var rotatorTestPlanCmd = &cobra.Command{
	Use:   "test-plan <rotator_id> <rule_id>",
	Short: "Size a rotator test",
	Long: "A rotator rule with two destinations or more, sized from its own clicks, from\n" +
		"GET /rotators/{id}/rules/{ruleId}/test-plan: the baseline is the destinations' conversion rate, the\n" +
		"traffic their clicks of the last 7 days of the window, the weights the rule's own, the start its first\n" +
		"click. --baseline, --visitors-per-day and --start replace what it measured; source says which.\n" +
		"`p202 rotator get <id>` lists the rules.\n\n" +
		testPlanLong + "\n\n" +
		"Takes the window and filters every report takes; counts are real clicks unless --show says otherwise.\n" +
		"Needs a key with read scope on reports.",
	Example: "  p202 rotator test-plan 3 7\n" +
		"  p202 rotator test-plan 3 7 --mde 20 --end 2026-12-30 --json",
	Args: cobra.ExactArgs(2),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := validateID(args[0])
		if err != nil {
			return withHint(err, "Pass the rotator's id from `p202 rotator list`.")
		}
		rule, err := validateID(args[1])
		if err != nil {
			return withHint(err, "Pass the rule's id from `p202 rotator get %s`.", id)
		}
		params := collectReportParams(cmd)
		if err := testPlanParams(cmd, params); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("rotators/"+id+"/rules/"+rule+"/test-plan", params)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 {
				switch msg := strings.ToLower(apiErr.Message); {
				case strings.Contains(msg, "destination"):
					return withHint(err, "Give the rule a second destination with a weight (`p202 rotator rule-update`) to plan its test.")
				case strings.Contains(msg, "rule not found"):
					return withHint(err, "No rule %s on rotator %s of this account; `p202 rotator get %s` lists its rules.", rule, id, id)
				}
				return withHint(err, "This server has no GET /rotators/{id}/rules/{ruleId}/test-plan; upgrade it to plan tests.")
			}
			return testPlanFailure(err, "p202 rotator split-test "+id+" "+rule)
		}
		return render(data)
	},
}

var maxxExperimentTestPlanCmd = &cobra.Command{
	Use:   "test-plan <experiment-key>",
	Short: "Size a Maxx test",
	Long: "A Maxx experiment's section sized from Maxx's daily results, from GET /maxx/experiments/{key}/test-plan:\n" +
		"the baseline is the section's conversion rate in --days of results (default 180), the visitors per\n" +
		"day its pace in the 7 most recent days, the start its first day. --section names the section when\n" +
		"there are several. --baseline, --visitors-per-day and --start replace what it measured, and the\n" +
		"answer says which were measured.\n\n" +
		testPlanLong + "\n\n" +
		"Maxx calls with its own rule, so this plan is for a two-proportion z-test read once at its end\n" +
		"(settings.rule fixed), two-sided unless --one-sided, Bonferroni unless --correction none. Maxx sends\n" +
		"more visitors to the variants that convert, so they reach their visitors sooner and the others\n" +
		"later; the plan assumes an even split. Its days are Maxx's (UTC).",
	Example: "  p202 maxx experiment test-plan exp_hero\n" +
		"  p202 maxx experiment test-plan exp_hero --section headline --mde 15 --end 2026-12-30 --json",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := maxxExperimentArg(args[0]); err != nil {
			return err
		}
		params := map[string]string{}
		if err := testPlanParams(cmd, params); err != nil {
			return err
		}
		if v, _ := cmd.Flags().GetString("section"); v != "" {
			params["section"] = v
		}
		if err := maxxIntParam(cmd, params, "days", "days", 1, 180, "Maxx keeps 180 days of daily results."); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("maxx/experiments/"+args[0]+"/test-plan", params)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) {
				if _, ok := apiErr.FieldErrors["section"]; ok && apiErr.Status == 422 {
					return withHint(err, "Pass --section with one of the sections named above (`p202 maxx experiment get %s` lists them).", args[0])
				}
				if refusalStatus(apiErr) == 409 {
					return withHint(err, "Give the section 2 to 10 variants with `p202 maxx experiment set-sections`, then plan it again.")
				}
				if apiErr.Status == 422 {
					return testPlanFailure(err, "p202 maxx experiment stats "+args[0])
				}
			}
			return maxxFailure(err, maxxExperimentListHint)
		}
		return render(data)
	},
}

func init() {
	addTestPlanFlags(reportTestPlanCmd, false, false)
	reportTestPlanCmd.Flags().Int("variants", 2, "Versions in the test, counting the control (2-10)")
	reportTestPlanCmd.Flags().String("weights", "", "Each version's share, control first, comma-separated (70,30); the smallest sets the pace")
	reportTestPlanCmd.Flags().Bool("per-variant", false, "--visitors-per-day counts one version's visitors, not the whole test's")
	reportCmd.AddCommand(reportTestPlanCmd)

	addReportFilters(rotatorTestPlanCmd)
	if f := rotatorTestPlanCmd.Flags().Lookup("show"); f != nil {
		f.Usage = strings.Replace(f.Usage, "(default all)", "(default real)", 1)
	}
	addTestPlanFlags(rotatorTestPlanCmd, true, false)
	rotatorCmd.AddCommand(rotatorTestPlanCmd)

	addTestPlanFlags(maxxExperimentTestPlanCmd, true, true)
	maxxExperimentTestPlanCmd.Flags().String("section", "", "The section to plan (required when the experiment tests several)")
	maxxExperimentTestPlanCmd.Flags().Int("days", 180, "Days of results to measure from (1-180)")
	maxxExperimentCmd.AddCommand(maxxExperimentTestPlanCmd)
}
