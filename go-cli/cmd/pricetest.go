package cmd

import (
	"regexp"
	"strconv"
	"strings"

	"github.com/spf13/cobra"

	"p202/internal/api"
)

// priceTestAmountRe is how the server reads --cost-per-sale and each of
// --prices: digits with at most four decimals.
var priceTestAmountRe = regexp.MustCompile(`^[0-9]{1,9}(\.[0-9]{1,4})?$`)

// priceTestSegments are the breakdowns --segment takes (PriceTestsController::SEGMENTS).
var priceTestSegments = []string{"country", "region", "device_type", "platform", "browser", "ppc_network", "ppc_account"}

const priceTestLong = "The price test verdict: which price wins on revenue per visitor. For each version the test sends\n" +
	"visitors to: its buyers, net revenue and refunds from the conversion ledger, the chance it really earns\n" +
	"the most per visitor and the revenue per visitor given up by keeping it if it does not (expected loss),\n" +
	"with refunds and --cost-per-sale taken off every sale. verdict.kind is clear (the pick is best with the\n" +
	"confidence asked), safe (what it risks is under 1% of what it earns) or open, and verdict.summary says\n" +
	"it in one sentence. No call is made before the test has run a week and its prices have 30 buyers each\n" +
	"between them: verdict.held names the call it leans to. plan gives the visitors each price needs to\n" +
	"find a --mde difference in revenue per visitor (default 10%), and the days that takes.\n" +
	"prices_differ says whether the versions sell at different prices at all.\n\n" +
	"Without --prices the report shows observed average sales only. For a verdict, state fixed prices, one\n" +
	"per version the test sends visitors to, in order. --segment judges the biggest groups of the test's\n" +
	"clicks by that breakdown at the same prices, and says where the pick differs. Counts are real clicks\n" +
	"(not filtered) unless --show says otherwise. Takes the window and the filters every report takes."

// addPriceTestFlags registers the report window and filters and the test's own flags.
func addPriceTestFlags(cmd *cobra.Command) {
	addReportFilters(cmd)
	if f := cmd.Flags().Lookup("show"); f != nil {
		f.Usage = strings.Replace(f.Usage, "(default all)", "(default real)", 1)
	}
	cmd.Flags().String("confidence", "", "How sure a clear verdict must be, a percent (default 95)")
	cmd.Flags().String("mde", "", "Smallest difference in revenue per visitor worth finding, a percent (default 10)")
	cmd.Flags().String("cost-per-sale", "", "What each sale costs you, in the account's currency (default 0)")
	cmd.Flags().String("prices", "", "Each version's price, comma-separated in order (required for a winner)")
	cmd.Flags().String("segment", "", "Also judge each group of: {values}")
	enumFlag(cmd, "segment", newEnum(priceTestSegments))
	cmd.Flags().String("segment-limit", "", "Groups --segment judges, biggest first (1 to 25, default 10)")
}

// priceTestParams validates the test's own flags before any request and
// adds them to the report parameters.
func priceTestParams(cmd *cobra.Command) (map[string]string, error) {
	params := collectReportParams(cmd)
	if v, _ := cmd.Flags().GetString("confidence"); v != "" {
		n, err := strconv.ParseFloat(v, 64)
		if !splitTestPercentRe.MatchString(v) || err != nil || n <= 50 || n >= 100 {
			return nil, validationError("--confidence %q is not a percent above 50 and below 100", v).
				WithHint("Pass a plain percent with at most two decimals, e.g. --confidence 90, 95 or 99.")
		}
		params["confidence"] = v
	}
	if v, _ := cmd.Flags().GetString("mde"); v != "" {
		n, err := strconv.ParseFloat(v, 64)
		if !splitTestPercentRe.MatchString(v) || err != nil || n <= 0 || n > 1000 {
			return nil, validationError("--mde %q is not a percent above 0 and up to 1000", v).
				WithHint("Pass a plain percent with at most two decimals, e.g. --mde 5 for a 5%% difference.")
		}
		params["mde"] = v
	}
	if v, _ := cmd.Flags().GetString("cost-per-sale"); v != "" {
		if !priceTestAmountRe.MatchString(v) {
			return nil, validationError("--cost-per-sale %q is not an amount of 0 or more", v).
				WithHint("Pass digits with at most four decimals and no currency sign, e.g. --cost-per-sale 4.50.")
		}
		params["cost_per_sale"] = v
	}
	if v, _ := cmd.Flags().GetString("prices"); v != "" {
		for _, part := range strings.Split(v, ",") {
			p := strings.TrimSpace(part)
			n, err := strconv.ParseFloat(p, 64)
			if !priceTestAmountRe.MatchString(p) || err != nil || n <= 0 {
				return nil, validationError("--prices %q: %q is not a price above 0", v, p).
					WithHint("Pass one price per version the test sends visitors to, comma-separated in the test's order, e.g. --prices 29,39,49.")
			}
		}
		params["prices"] = v
	}
	segment, _ := cmd.Flags().GetString("segment")
	if segment != "" {
		params["segment"] = segment
	}
	if v, _ := cmd.Flags().GetString("segment-limit"); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil || n < 1 || n > 25 || strconv.Itoa(n) != v {
			return nil, validationError("--segment-limit %q is not a whole number from 1 to 25", v).
				WithHint("Pass how many groups to judge, biggest first, e.g. --segment-limit 5.")
		}
		if segment == "" {
			return nil, validationError("--segment-limit needs --segment").
				WithHint("Name the breakdown to judge by, e.g. --segment country --segment-limit 5.")
		}
		params["segment_limit"] = v
	}
	return params, nil
}

func newLandingPagePriceTestCmd(entity crudEntity) *cobra.Command {
	cmd := &cobra.Command{
		Use:   "price-test <id>",
		Short: "Read a landing page's split test as a price test: which price wins on revenue per visitor",
		Long: "A landing page's split test (Setup > Landing Pages > Split test) whose variants each sell at\n" +
			"their own price, read from its clicks by the variant each visitor was shown (the click's C4), from\n" +
			"GET /landing-pages/{id}/price-test.\n\n" + priceTestLong + "\n\nNeeds a key with read scope on reports.",
		Example: "  p202 landing-page price-test 12\n" +
			"  p202 landing-page price-test 12 --period last30 --cost-per-sale 6\n" +
			"  p202 landing-page price-test 12 --prices 29,39,49 --segment country --json",
		Args: cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			id, err := validateID(args[0])
			if err != nil {
				return withHint(err, "Pass the landing page's id from `p202 landing-page list`.")
			}
			params, err := priceTestParams(cmd)
			if err != nil {
				return err
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			data, err := c.Get("landing-pages/"+id+"/price-test", params)
			if err != nil {
				return landingPageTestNotFound(err, c, entity, id, "price-test", "GET /landing-pages/{id}/price-test")
			}
			return render(data)
		},
	}
	addPriceTestFlags(cmd)
	return cmd
}

var rotatorPriceTestCmd = &cobra.Command{
	Use:   "price-test <rotator_id> <rule_id>",
	Short: "Read a rotator rule's split test as a price test: which price wins on revenue per visitor",
	Long: "A rotator rule whose destinations each sell at their own price, read from the clicks by the destination\n" +
		"each one went to, from GET /rotators/{id}/rules/{ruleId}/price-test. `p202 rotator get <id>` lists\n" +
		"the rules and their destinations.\n\n" + priceTestLong + "\n\nNeeds a key with read scope on reports.",
	Example: "  p202 rotator price-test 3 7\n" +
		"  p202 rotator price-test 3 7 --prices 19,24 --segment device_type --json",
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
		params, err := priceTestParams(cmd)
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("rotators/"+id+"/rules/"+rule+"/price-test", params)
		if err != nil {
			return rotatorTestNotFound(err, id, rule, "GET /rotators/{id}/rules/{ruleId}/price-test")
		}
		return render(data)
	},
}

func init() {
	addPriceTestFlags(rotatorPriceTestCmd)
	rotatorCmd.AddCommand(rotatorPriceTestCmd)
}
