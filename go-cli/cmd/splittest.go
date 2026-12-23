package cmd

import (
	"errors"
	"regexp"
	"strconv"
	"strings"

	"github.com/spf13/cobra"

	"p202/internal/api"
)

// splitTestPercentRe is how the server reads --confidence and --mde: a
// percent with at most two decimals.
var splitTestPercentRe = regexp.MustCompile(`^[0-9]{1,4}(\.[0-9]{1,2})?$`)

// splitTestMetrics are the landing page test's --metric values.
var splitTestMetrics = []string{"conversions", "click_throughs"}

const splitTestLong = "For each version, the chance it really converts best and the conversion rate given up by keeping\n" +
	"it if it does not (expected loss); for each challenger, its lift over the control with a range, the\n" +
	"chance it beats the control, and a sequential test that stays right however often the test is read;\n" +
	"a sample ratio mismatch check (did traffic split as the weights say); how many more clicks and days\n" +
	"would find the smallest difference worth finding; and, when the versions earned in one currency,\n" +
	"revenue per click compared the same way. verdict.summary says it in one sentence; profit says which\n" +
	"version earns the most per visitor after its costs, where those are known, and send_to_winner whether\n" +
	"every visitor can be sent to the winner (the send-to-winner command). No call is made\n" +
	"before the test has run a week and has 30 conversions a version between them, and the summary of\n" +
	"a held call quotes no chance.\n\n" +
	"A version is the clicks that reached it in the window; a version with weight 0 is listed and not\n" +
	"compared. A conversion is a click that kept a sale (one refunded in full does not count). Counts\n" +
	"are real clicks (not filtered) unless --show says otherwise. Takes the window and the filters every\n" +
	"report takes (all time when no window is given); a test counts from when its split was\n" +
	"last set (counted_from). A rotator rule last changed before 1.9.82 has no such time (split_set_at is\n" +
	"null): pass --time-from with the day after its last change.\n\n" +
	"--confidence is how sure a verdict must be (a percent, default 95); --mde the smallest difference\n" +
	"worth finding (a percent of the control's rate, default 10); --control the version compared\n" +
	"against (default the first)."

// addSplitTestFlags registers the report window and filters and the test's
// own flags. The server counts real clicks unless asked, so --show says so.
func addSplitTestFlags(cmd *cobra.Command) {
	addReportFilters(cmd)
	if f := cmd.Flags().Lookup("show"); f != nil {
		f.Usage = strings.Replace(f.Usage, "(default all)", "(default real)", 1)
	}
	cmd.Flags().String("confidence", "", "How sure a verdict must be, as a percent below 100 (default 95; 90 and 99 are common)")
	cmd.Flags().String("mde", "", "The smallest difference worth finding, as a percent of the control's rate (default 10)")
	cmd.Flags().String("control", "", "The version the others are compared with: its name, or a destination's id (default the first)")
}

// splitTestParams validates the test's own flags before any request and
// adds them to the report parameters.
func splitTestParams(cmd *cobra.Command) (map[string]string, error) {
	params := collectReportParams(cmd)
	if err := splitTestSettings(cmd, params); err != nil {
		return nil, err
	}
	if v, _ := cmd.Flags().GetString("control"); v != "" {
		params["control"] = v
	}
	if cmd.Flags().Lookup("metric") != nil {
		if v, _ := cmd.Flags().GetString("metric"); v != "" {
			params["metric"] = v
		}
	}
	return params, nil
}

// splitTestSettings validates --confidence and --mde before any request, as
// the server reads them, and adds the ones given to params.
func splitTestSettings(cmd *cobra.Command, params map[string]string) error {
	for _, f := range []struct {
		name     string
		low, top float64
		closed   bool
		example  string
	}{
		{"confidence", 50, 100, false, "--confidence 90, 95 or 99"},
		{"mde", 0, 1000, true, "--mde 5 for a 5% difference"},
	} {
		v, _ := cmd.Flags().GetString(f.name)
		if v == "" {
			continue
		}
		n, err := strconv.ParseFloat(v, 64)
		inRange := err == nil && n > f.low && (n < f.top || (f.closed && n == f.top))
		if !splitTestPercentRe.MatchString(v) || !inRange {
			bound := "below"
			if f.closed {
				bound = "up to"
			}
			return validationError("--%s %q is not a percent above %g and %s %g", f.name, v, f.low, bound, f.top).
				WithHint("Pass a plain percent with at most two decimals, e.g. %s.", f.example)
		}
		params[f.name] = v
	}
	return nil
}

func newLandingPageSplitTestCmd(entity crudEntity) *cobra.Command {
	cmd := &cobra.Command{
		Use:   "split-test <id>",
		Short: "Read a landing page's split test: which variant is ahead, how sure, and how much longer it needs",
		Long: "A landing page's split test (Setup > Landing Pages > Split test), read from its clicks by the variant\n" +
			"each visitor was shown (the click's C4), from GET /landing-pages/{id}/split-test.\n\n" +
			splitTestLong + "\n\n--metric click_throughs compares clicks out to the offer instead of conversions.\n" +
			"Needs a key with read scope on reports.",
		Example: "  p202 landing-page split-test 12\n" +
			"  p202 landing-page split-test 12 --period last30 --confidence 90\n" +
			"  p202 landing-page split-test 12 --metric click_throughs --control headline-a --json",
		Args: cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			id, err := validateID(args[0])
			if err != nil {
				return withHint(err, "Pass the landing page's id from `p202 landing-page list`.")
			}
			params, err := splitTestParams(cmd)
			if err != nil {
				return err
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			data, err := c.Get("landing-pages/"+id+"/split-test", params)
			if err != nil {
				return landingPageTestNotFound(err, c, entity, id, "split-test", "GET /landing-pages/{id}/split-test")
			}
			return render(data)
		},
	}
	addSplitTestFlags(cmd)
	cmd.Flags().String("metric", "", "What counts as a conversion: {values} (default conversions)")
	enumFlag(cmd, "metric", newEnum(splitTestMetrics))
	return cmd
}

var rotatorSplitTestCmd = &cobra.Command{
	Use:   "split-test <rotator_id> <rule_id>",
	Short: "Read a rotator rule's split test: which destination is ahead, how sure, and how much longer it needs",
	Long: "A rotator rule with two destinations or more picks one per click by weight. This reads that split\n" +
		"test from the clicks (the destination each one went to), from GET /rotators/{id}/rules/{ruleId}/split-test.\n" +
		"`p202 rotator get <id>` lists the rules and their destinations' ids.\n\n" +
		splitTestLong + "\n\nNeeds a key with read scope on reports.",
	Example: "  p202 rotator split-test 3 7\n" +
		"  p202 rotator split-test 3 7 --period last30 --control 41 --json",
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
		params, err := splitTestParams(cmd)
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("rotators/"+id+"/rules/"+rule+"/split-test", params)
		if err != nil {
			return rotatorTestNotFound(err, id, rule, "GET /rotators/{id}/rules/{ruleId}/split-test")
		}
		return render(data)
	},
}

// landingPageTestNotFound gives a 404 from a landing page's test endpoint
// (split-test, price-test) its next step; any other error is returned as is.
// route is what was asked for, named when the server has none.
func landingPageTestNotFound(err error, c *api.Client, entity crudEntity, id, command, route string) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) || apiErr.Status != 404 {
		return err
	}
	switch msg := strings.ToLower(apiErr.Message); {
	case strings.Contains(msg, "no split test"):
		return withHint(err, "Set the test up in Setup > Landing Pages (Split test) on this page, then run it again.")
	case strings.Contains(msg, "landing page"):
		if internal := resolvePublicID(c, entity, id); internal != "" && internal != id {
			return withHint(err, "%s is landing page %s's public id; run `p202 landing-page %s %s`.", id, internal, command, internal)
		}
		return withHint(err, "No landing page %s on this account; `p202 landing-page list` shows the ids.", id)
	}
	return withHint(err, "This server has no %s; upgrade it.", route)
}

// rotatorTestNotFound is landingPageTestNotFound for a rotator rule's test.
func rotatorTestNotFound(err error, id, rule, route string) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) || apiErr.Status != 404 {
		return err
	}
	switch msg := strings.ToLower(apiErr.Message); {
	case strings.Contains(msg, "rotator not found"):
		return withHint(err, "No rotator %s on this account; `p202 rotator list` shows the ids.", id)
	case strings.Contains(msg, "destination"):
		return withHint(err, "Give the rule a second destination with a weight (`p202 rotator rule-update %s %s`) to split-test it.", id, rule)
	case strings.Contains(msg, "rule not found"):
		return withHint(err, "No rule %s on rotator %s of this account; `p202 rotator get %s` lists its rules.", rule, id, id)
	}
	return withHint(err, "This server has no %s; upgrade it.", route)
}

func init() {
	addSplitTestFlags(rotatorSplitTestCmd)
	rotatorCmd.AddCommand(rotatorSplitTestCmd)
}
