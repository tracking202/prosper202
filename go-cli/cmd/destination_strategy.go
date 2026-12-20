package cmd

import (
	"encoding/json"
	"fmt"
	"math"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// A ChatGPT Ads destination's optimization strategy (/api/v3/destinations/{id}/strategy): which sales
// OpenAI is told about as the goal, after a wait, valued by revenue or profit; and what the install's own
// data says about it (a target cost, ad groups read by theme, goal counts, last click beside multi-touch).

var (
	strategyParts  = []string{"preview", "target", "ad_groups", "goal_counts", "attribution"}
	strategyOthers = newEnum([]string{"custom", "withhold"})
	strategyValues = newEnum([]string{"revenue", "profit"})
	strategyMoney  = regexp.MustCompile(`^[0-9]{1,9}(\.[0-9]{1,5})?$`)
	strategyAmount = regexp.MustCompile(`^[0-9]{1,9}(\.[0-9]{1,2})?$`)
)

const strategyHint = "`p202 destination strategy <id>` shows what the strategy would do with your recent sales; `p202 destination list` the ids."

var destinationStrategyCmd = &cobra.Command{
	Use:   "strategy <id>",
	Short: "ChatGPT Ads optimization strategy: sales it would send, a target cost, ad groups by theme",
	Long: "Reads the strategy (on or off) against your own data: which of the last 30 days of sales would go as the\n" +
		"goal and why the others would not (preview), a target cost per goal from breakeven and customer value with\n" +
		"how sure it is (target; it says when there are too few sales), clicks, sales and spend by ad group and by\n" +
		"p202_theme (ad_groups), goal events sent beside those OpenAI counted (goal_counts), and last click beside multi-touch\n" +
		"(attribution). Nothing is changed or sent.\n\n" +
		"  p202 destination strategy 3\n" +
		"  p202 destination strategy 3 --parts target --breakeven 40",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		params := map[string]string{}
		if cmd.Flags().Changed("parts") {
			parts, _ := cmd.Flags().GetStringSlice("parts")
			for _, p := range parts {
				if !containsString(strategyParts, p) {
					return validationError("--parts %q is not a part; the parts are %s", p, strings.Join(strategyParts, ", ")).
						WithHint("For example --parts preview,target.")
				}
			}
			if len(parts) == 0 {
				return validationError("--parts needs at least one part: %s", strings.Join(strategyParts, ", ")).WithHint("Leave --parts out for all of them.")
			}
			params["parts"] = strings.Join(parts, ",")
		}
		if cmd.Flags().Changed("days") {
			d, _ := cmd.Flags().GetInt("days")
			if d < 1 || d > 90 {
				return validationError("--days must be 1 to 90").WithHint("The default is 30.")
			}
			params["days"] = strconv.Itoa(d)
		}
		if cmd.Flags().Changed("breakeven") {
			b, _ := cmd.Flags().GetString("breakeven")
			if !strategyAmount.MatchString(b) || strings.Trim(strings.ReplaceAll(b, ".", ""), "0") == "" {
				return validationError("--breakeven must be a cost per goal event above 0, such as 42.50: %s", b).
					WithHint("Leave it out to work it out from the sales' profit.")
			}
			params["breakeven"] = b
		}
		if cmd.Flags().Changed("campaign-id") {
			id, _ := cmd.Flags().GetString("campaign-id")
			if !adObjectIDPattern.MatchString(id) {
				return validationError("--campaign-id %q is not a ChatGPT Ads campaign id (cmpn_…)", id).WithHint("%s", adCampaignListHint)
			}
			params["campaign_ref"] = id
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("destinations/"+args[0]+"/strategy", params)
		if err != nil {
			return withHint(err, "%s", destinationListHint)
		}
		return render(data)
	},
}

var destinationSetStrategyCmd = &cobra.Command{
	Use:   "set-strategy <id> (--on | --off | --remove) [settings]",
	Short: "Turn the ChatGPT Ads optimization strategy on or off, or change its rules",
	Long: "With the strategy on, a sale goes to OpenAI as the goal event only after --hold-days, and only if it was\n" +
		"not refunded past --max-refund-pct in that time, was a new customer's first (--new-customers-only) and meets\n" +
		"--min-value and --min-profit. Other sales go as the custom event p202_sale (--others custom) or not at all\n" +
		"(--others withhold). --value profit sends profit instead of revenue. Settings left out keep what they\n" +
		"are; \"none\" clears a minimum or the margin. --dry-run shows the change and, when it switches the strategy\n" +
		"on, what it would have done with the last 30 days' sales.\n\n" +
		"  p202 destination set-strategy 3 --on --dry-run\n" +
		"  p202 destination set-strategy 3 --min-value 20 --value profit --margin-pct 35 --staged",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		on, _ := cmd.Flags().GetBool("on")
		off, _ := cmd.Flags().GetBool("off")
		remove, _ := cmd.Flags().GetBool("remove")
		if (on && off) || (remove && (on || off)) {
			return validationError("pass one of --on, --off and --remove").WithHint("--off keeps the rules for later; --remove takes them off.")
		}
		settingFlags := []string{"hold-days", "max-refund-pct", "new-customers-only", "min-value", "min-profit", "others", "value", "margin-pct"}
		changed := false
		for _, f := range settingFlags {
			if cmd.Flags().Changed(f) {
				changed = true
			}
		}
		if remove && changed {
			return validationError("--remove takes the strategy off with its rules; it takes no settings").WithHint("Use --off to keep the rules.")
		}
		if !on && !off && !remove && !changed {
			return validationError("nothing to change").WithHint("Pass --on, --off, --remove or a setting such as --hold-days 3. %s", strategyHint)
		}
		patch := map[string]interface{}{}
		if on {
			patch["enabled"] = true
		}
		if off {
			patch["enabled"] = false
		}
		for flag, key := range map[string]string{"hold-days": "hold_days", "max-refund-pct": "max_refund_pct"} {
			if cmd.Flags().Changed(flag) {
				n, _ := cmd.Flags().GetInt(flag)
				lo, hi := 0, 6
				if flag == "max-refund-pct" {
					lo, hi = 1, 100
				}
				if n < lo || n > hi {
					return validationError("--%s must be %d to %d", flag, lo, hi).WithHint("%s", map[string]string{
						"hold-days":      "OpenAI refuses events more than 7 days old, so the wait is at most 6 days; the default is 3.",
						"max-refund-pct": "The share of a sale refunded during the wait at which it stops counting; the default is 50.",
					}[flag])
				}
				patch[key] = n
			}
		}
		if cmd.Flags().Changed("new-customers-only") {
			b, _ := cmd.Flags().GetBool("new-customers-only")
			patch["new_customers_only"] = b
		}
		for flag, key := range map[string]string{"min-value": "min_value", "min-profit": "min_profit"} {
			if cmd.Flags().Changed(flag) {
				v, _ := cmd.Flags().GetString(flag)
				switch {
				case v == "none":
					patch[key] = nil
				case strategyMoney.MatchString(v):
					patch[key] = v
				default:
					return validationError("--%s must be an amount of at least 0, such as 25 or 25.50, or none: %s", flag, v).WithHint("In the account's currency.")
				}
			}
		}
		if cmd.Flags().Changed("margin-pct") {
			v, _ := cmd.Flags().GetString("margin-pct")
			if v == "none" {
				patch["margin_pct"] = nil
			} else {
				f, err := strconv.ParseFloat(v, 64)
				if err != nil || math.IsNaN(f) || f < 0.01 || f > 100 {
					return validationError("--margin-pct must be between 0.01 and 100, or none: %s", v).
						WithHint("The gross margin profit is worked out with; none uses the campaign's, then the account's.")
				}
				patch["margin_pct"] = f
			}
		}
		for flag, key := range map[string]string{"others": "others", "value": "value"} {
			if v := enumValue(cmd, flag); v != "" {
				patch[key] = v
			}
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		var params map[string]string
		if dry, _ := cmd.Flags().GetBool("dry-run"); dry {
			params = map[string]string{"dry_run": "1"}
		}
		if remove {
			data, err := c.PostUpdate("destinations/"+args[0]+"/strategy", params, map[string]interface{}{"optimize": nil})
			if err != nil {
				return withHint(err, "%s", strategyHint)
			}
			return render(data)
		}
		data, err := c.Get("destinations/"+args[0], nil)
		if err != nil {
			return withHint(err, "%s", destinationListHint)
		}
		var env struct {
			Data struct {
				Type     string                 `json:"type"`
				Settings map[string]interface{} `json:"settings"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &env); err != nil {
			return validationError("the server's answer for destination %s is not a record", args[0]).WithHint("Run it again; if it persists, check the server's error log.")
		}
		if env.Data.Type != "" && env.Data.Type != "openai_ads" {
			return validationError("destination %s is %s; the optimization strategy is for ChatGPT Ads destinations", args[0], env.Data.Type).WithHint("%s", destinationListHint)
		}
		optimize := map[string]interface{}{"enabled": false}
		if was, ok := env.Data.Settings["optimize"].(map[string]interface{}); ok {
			for k, v := range was {
				if k != "since" {
					optimize[k] = v
				}
			}
		}
		for k, v := range patch {
			optimize[k] = v
		}
		data, err = c.PostUpdate("destinations/"+args[0]+"/strategy", params, map[string]interface{}{
			"optimize": optimize,
			// A staged request can be applied long after this read. Null
			// means the strategy must still be absent at apply time.
			"expected_optimize": env.Data.Settings["optimize"],
		})
		if err != nil {
			return withHint(err, "%s", strategyHint)
		}
		return render(data)
	},
}

func init() {
	destinationStrategyCmd.Flags().StringSlice("parts", nil, "Only these parts, comma-separated: preview, target, ad_groups, goal_counts, attribution")
	destinationStrategyCmd.Flags().Var(newDecimalInt(30), "days", "Days for ad groups, goal counts and attribution (1-90)")
	destinationStrategyCmd.Flags().String("breakeven", "", "Your breakeven cost per goal event, if you know it; default worked out from the sales' profit")
	destinationStrategyCmd.Flags().String("campaign-id", "", "Only this ChatGPT Ads campaign's ad groups (cmpn_…)")
	f := destinationSetStrategyCmd.Flags()
	f.Bool("on", false, "Switch the strategy on")
	f.Bool("off", false, "Switch it off, keeping its rules")
	f.Bool("remove", false, "Take the strategy and its rules off")
	f.Var(newDecimalInt(3), "hold-days", "Days to wait before deciding about a sale (0-6)")
	f.Var(newDecimalInt(50), "max-refund-pct", "A sale refunded past this share during the wait does not count (1-100)")
	f.Bool("new-customers-only", true, "Count only a customer's first sale (--new-customers-only=false for every sale)")
	f.String("min-value", "", "The least a sale's value can be to count, or none")
	f.String("min-profit", "", "The least a sale's profit can be to count, or none")
	f.String("others", "", "Sales that do not count go as the custom event p202_sale or not at all: one of {values}")
	f.String("value", "", "The value sent: one of {values}")
	f.String("margin-pct", "", "Gross margin for profit, in percent, or none for the campaign's, then the account's")
	f.Bool("dry-run", false, "Show the change and what the strategy would have done; change nothing")
	enumFlag(destinationSetStrategyCmd, "others", strategyOthers)
	enumFlag(destinationSetStrategyCmd, "value", strategyValues)
	destinationCmd.AddCommand(destinationStrategyCmd, destinationSetStrategyCmd)
}

// decimalInt is an int flag read in base 10 only: pflag's Int reads 050 as octal 40.
type decimalInt int

func newDecimalInt(v int) *decimalInt { d := decimalInt(v); return &d }

func (d *decimalInt) String() string { return strconv.Itoa(int(*d)) }

func (d *decimalInt) Set(s string) error {
	n, err := strconv.ParseInt(s, 10, 64)
	if err != nil {
		return fmt.Errorf("%q is not a whole number", s)
	}
	*d = decimalInt(n)
	return nil
}

// Type is "int" so GetInt reads it and help and the MCP schema show an integer.
func (d *decimalInt) Type() string { return "int" }
