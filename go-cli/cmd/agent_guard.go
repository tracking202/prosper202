package cmd

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// The account's AI agent limits (/agent-guard): caps on what an agent with an
// API key may spend or change, the kill switch, the log of every decision, and
// a check an agent asks before a write it makes elsewhere.

// agentGuardAppliesTo are GuardStore::APPLIES_TO; agentGuardModes the policy's modes.
var (
	agentGuardAppliesTo = []string{"ai_connections", "api_keys"}
	agentGuardModes     = []string{"dry_run", "enforce"}
)

// agentGuardAmount is a policy limit: a plain number of 0 or more (0 turns it off).
var agentGuardAmount = regexp.MustCompile(`^[0-9]{1,12}(\.[0-9]{1,6})?$`)

// agentGuardToolName is Policy::NAME, the spelling of a tool's name.
var agentGuardToolName = regexp.MustCompile(`^[A-Za-z0-9_.\-]{1,64}$`)

// agentGuardLimitFlags maps each limit flag to its place in the policy.
var agentGuardLimitFlags = []struct{ flag, group, key, desc string }{
	{"daily_cap", "caps", "daily_spend", "Most the account may spend in its own day (its time zone), on every platform, in the policy's currency (0 turns it off)"},
	{"monthly_cap", "caps", "monthly_spend", "Most the account may spend in its own month, as projected from today's budgets (0 turns it off)"},
	{"campaign_cap", "caps", "campaign_daily_budget", "Largest daily budget one campaign may have (0 turns it off)"},
	{"max_budget_step", "steps", "max_budget_change_pct", "Largest budget raise in one change, in percent, when not every raise waits (--ask-any-raise 0)"},
	{"max_bid_step", "steps", "max_bid_change_pct", "Largest bid raise in one change, in percent, when not every raise waits"},
	{"max_budget_cut", "steps", "max_budget_cut_pct", "Largest cut of a campaign's budget in 24 hours, in percent; a larger one waits for a person (0 turns it off; pausing never waits)"},
	{"max_changes", "steps", "max_changes_per_24h", "Most changes to what spends in 24 hours"},
	{"cooldown_hours", "steps", "cooldown_hours", "Hours before the same campaign may be raised again"},
	{"ask_over", "approval", "budget_increase_over", "A budget raise larger than this a day waits for a person (0 turns it off)"},
	{"target_cpa", "kill_switch", "target_cpa", "Target cost per sale the kill switch judges sales against (0 turns it off)"},
	{"cpa_multiple", "kill_switch", "cpa_multiple", "Judge at this multiple of the target: it trips when so few sales would come by chance less than once in 2,400 checks"},
	{"kill_hours", "kill_switch", "hours", "Hours of clicks the kill switch reads, before the hours too young for half their sales to be in"},
	{"min_spend", "kill_switch", "min_spend", "Spend in those hours before the kill switch may trip (it also waits until they would bring 5 sales)"},
	{"roas_floor", "kill_switch", "roas_floor", "Return on spend judged the same way (0 turns it off)"},
	{"pause_hours", "kill_switch", "pause_hours", "When the kill switch goes on, pause what agents changed in this many hours before (0 pauses nothing, 2160 at most)"},
	{"spike_multiple", "anomaly", "spend_multiple", "A full hour spending this many times the usual waits for a person (0 turns it off)"},
}

// agentGuardAsks maps each 0|1 flag of what waits for a person to its place in the policy's approval.
var agentGuardAsks = map[string]string{"ask_any_raise": "any_increase", "ask_new_spend": "new_spend"}

// agentGuardPauses is what the kill switch paused, as the server answers it.
type agentGuardPauses struct {
	KilledAt string         `json:"killed_at"`
	Listed   bool           `json:"listed"`
	Counts   map[string]int `json:"counts"`
	Items    []struct {
		Platform string `json:"platform"`
		Level    string `json:"level"`
		ObjectID string `json:"object_id"`
		Status   string `json:"status"`
		Detail   string `json:"detail"`
	} `json:"items"`
	HasMore bool `json:"has_more"`
}

var agentGuardCmd = &cobra.Command{
	Use:     "agent-guard",
	Aliases: []string{"guard"},
	Short:   "AI agent limits: spend caps, step limits, approvals and a kill switch for what agents change",
	Long: "Limits on what an agent using a key of this account may change: spend caps (daily, monthly, per campaign),\n" +
		"the largest step a budget or bid may take, how many changes a day, which writes wait for a person,\n" +
		"a kill switch that trips when sales or their value fall short of a target by more than chance, and a\n" +
		"spend-spike check. Every write a held key sends is checked before it runs and logged. They hold the\n" +
		"keys made by connecting an AI assistant, or every key (--applies-to). A person signed in is never held.\n\n" +
		"They are on before you save any: every raise of a budget or a bid, and turning on anything that spends,\n" +
		"waits for a person. The kill switch pauses what agents changed in the last --pause-hours hours and deletes\n" +
		"nothing. In a dry run (--mode dry_run) every write is refused and logged with what the limits would have\n" +
		"decided. An agent that changes budgets or bids on an ad platform itself asks `p202 agent-guard check` first.",
}

var agentGuardShowCmd = &cobra.Command{
	Use:   "show",
	Short: "Limits, spend against the caps, and what the kill switch paused",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("agent-guard", nil)
		if err != nil {
			return err
		}
		return renderAgentGuard(cmd, data)
	},
}

var agentGuardSetCmd = &cobra.Command{
	Use:   "set",
	Short: "Change the limits: on/off, mode, caps, steps",
	Long: "Changes only what is given; the rest keep their values (the starting limits on first use).\n" +
		"--policy-file replaces the whole policy (JSON, or - for stdin) before the other flags apply.\n" +
		"The limits are in the policy's currency, the account's unless --currency names another.",
	Example: "  p202 agent-guard set --enabled 1 --daily-cap 500 --monthly-cap 12000\n" +
		"  p202 agent-guard set --mode enforce\n" +
		"  p202 agent-guard set --policy-file policy.json --enabled 1",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		overlay, err := agentGuardOverlay(cmd)
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := c.BindTaskReads(); err != nil {
			return err
		}
		current, err := c.Get("agent-guard", nil)
		if err != nil {
			return err
		}
		body, err := agentGuardBody(current, overlay)
		if err != nil {
			return err
		}
		data, err := c.Put("agent-guard", body)
		if err != nil {
			return err
		}
		return renderAgentGuard(cmd, data)
	},
}

var agentGuardKillCmd = &cobra.Command{
	Use:   "kill",
	Short: "Kill switch on: pauses what agents changed",
	Long: "Turns the kill switch on: a key the limits cover may only pause until you reset it, and the ChatGPT ads, Maxx\n" +
		"experiments and offer tests agents changed in the last --pause-hours hours (72 unless you set it) are paused.\n" +
		"Nothing is deleted. What agents changed on other ad platforms is listed for you to pause there, in the answer\n" +
		"and in `p202 agent-guard show`. The cron job goes on with what a platform did not answer for.\n\n" +
		"It works with the limits off too. Agents are the keys the limits cover: those made by connecting an AI\n" +
		"assistant, unless --applies-to is api_keys. Another key, this command's own included, is not stopped, and only\n" +
		"what it asked `p202 agent-guard check` about is listed. What you turn on yourself while it is on, or by\n" +
		"applying a proposal then, keeps running. A switch that is on already stays as it is.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		// The server waits for an agent's write under way, then pauses for a while: longer than most requests get.
		data, err := c.PostUpdate("agent-guard/kill", nil, map[string]interface{}{})
		if err != nil {
			return err
		}
		return renderAgentGuard(cmd, data)
	},
}

var agentGuardResetCmd = &cobra.Command{
	Use:   "reset",
	Short: "Kill switch off; what it paused stays paused",
	Long: "Turns the kill switch off. What it paused stays paused until you turn it back on.\n\n" +
		"A key the limits cover is refused, which with --applies-to api_keys is every key: reset it on Account › AI agent\n" +
		"limits then.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("agent-guard/reset", map[string]interface{}{})
		if err != nil {
			return err
		}
		return renderAgentGuard(cmd, data)
	},
}

var agentGuardLogCmd = &cobra.Command{
	Use:   "log",
	Short: "Decisions, newest first, with why",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		for _, f := range []string{"limit", "before"} {
			if cmd.Flags().Changed(f) {
				v, _ := cmd.Flags().GetString(f)
				v = strings.TrimSpace(v)
				n, err := strconv.Atoi(v)
				if !isAllDigits(v) || err != nil || n < 1 || (f == "limit" && n > 500) {
					return validationError("invalid --%s %q: a whole number%s", f, v, map[bool]string{true: " from 1 to 500", false: " of 1 or more (a log entry's id)"}[f == "limit"])
				}
				params[f] = v
			}
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("agent-guard/log", params)
		if err != nil {
			return err
		}
		if err := render(data); err != nil {
			return err
		}
		var page struct {
			Meta struct {
				HasMore bool         `json:"has_more"`
				Before  *json.Number `json:"before"`
			} `json:"meta"`
		}
		dec := json.NewDecoder(bytes.NewReader(data))
		dec.UseNumber()
		if dec.Decode(&page) == nil && page.Meta.HasMore && page.Meta.Before != nil {
			noteForPeople(cmd, fmt.Sprintf("More entries: p202 agent-guard log --before %s", page.Meta.Before.String()))
		}
		return nil
	},
}

var agentGuardCheckCmd = &cobra.Command{
	Use:   "check",
	Short: "Check a budget or bid change against the limits",
	Long: "Checks one call against the limits and the account's spend now, and logs the decision. Name the tool as\n" +
		"the policy lists it and give its arguments; for a budget or bid change, give the current budgets or bids\n" +
		"read from the platform, by campaign id, so the size of the step can be checked. Under a daily, monthly or\n" +
		"per-campaign cap, give every running campaign's budget (--budgets) and every paused one's (--paused-budgets):\n" +
		"without them a call that raises or turns on spend asks. With --will-run, a call the limits allow is logged as\n" +
		"made and counts toward the change limits. may_run in the answer says whether to go ahead.",
	Example: "  p202 agent-guard check --tool google_ads.set_budget --args '{\"campaign_id\":\"123\",\"amount_micros\":60000000}' --budgets '{\"123\":50}' --will-run",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if api.StagedMode() || api.ReadOnlyMode() {
			return validationError("agent-guard check logs a decision immediately and cannot be staged").
				WithHint("Inspect the limits with p202 agent-guard show. Run the check in a session that permits immediate writes.")
		}
		body, err := agentGuardCheckBody(cmd)
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("agent-guard/check", body)
		if err != nil {
			return err
		}
		return render(data)
	},
}

// agentGuardOverlay reads set's flags, refusing before any request what the server would refuse.
func agentGuardOverlay(cmd *cobra.Command) (map[string]interface{}, error) {
	overlay := map[string]interface{}{}
	if cmd.Flags().Changed("policy_file") {
		file, _ := cmd.Flags().GetString("policy_file")
		var raw []byte
		var err error
		if file == "-" {
			raw, err = io.ReadAll(io.LimitReader(os.Stdin, 1<<20))
		} else {
			raw, err = os.ReadFile(file)
		}
		if err != nil {
			return nil, validationError("reading --policy-file: %v", err).WithHint("Pass a readable path, or - to read the policy from stdin.")
		}
		var policy map[string]interface{}
		if err := decodeOneJSON(raw, &policy); errors.Is(err, errTrailingJSON) {
			return nil, validationError("--policy-file holds more than one JSON value: %v", err).WithHint("A policy is one object.")
		} else if err != nil || policy == nil {
			return nil, validationError("--policy-file is not a JSON object").
				WithHint("`p202 agent-guard show --json` prints the policy in the shape to send (data.policy).")
		}
		overlay["policy"] = policy
	}
	if cmd.Flags().Changed("enabled") {
		overlay["enabled"] = enumValue(cmd, "enabled") == "1"
	}
	if cmd.Flags().Changed("applies_to") {
		overlay["applies_to"] = enumValue(cmd, "applies_to")
	}
	if cmd.Flags().Changed("mode") {
		overlay["mode"] = enumValue(cmd, "mode")
	}
	if cmd.Flags().Changed("currency") {
		v, _ := cmd.Flags().GetString("currency")
		v = strings.TrimSpace(v)
		if !regexp.MustCompile(`^[A-Z]{3}$`).MatchString(v) {
			return nil, validationError("invalid --currency %q: a three-letter currency code, like USD", v)
		}
		overlay["currency"] = v
	}
	limits := map[string]map[string]interface{}{}
	for _, f := range agentGuardLimitFlags {
		if !cmd.Flags().Changed(f.flag) {
			continue
		}
		v, _ := cmd.Flags().GetString(f.flag)
		v = strings.TrimSpace(v)
		if !agentGuardAmount.MatchString(v) {
			return nil, validationError("invalid --%s %q: a number of 0 or more, with up to 6 decimals", strings.ReplaceAll(f.flag, "_", "-"), v).
				WithHint("Pass a plain number with no currency or %% sign; 0 turns the limit off.")
		}
		if limits[f.group] == nil {
			limits[f.group] = map[string]interface{}{}
		}
		limits[f.group][f.key] = json.Number(v)
	}
	if len(limits) > 0 {
		overlay["limits"] = limits
	}
	approval := map[string]bool{}
	for flag, key := range agentGuardAsks {
		if cmd.Flags().Changed(flag) {
			approval[key] = enumValue(cmd, flag) == "1"
		}
	}
	if len(approval) > 0 {
		overlay["approval"] = approval
	}
	if len(overlay) == 0 {
		return nil, validationError("nothing to change; pass at least one of --enabled, --applies-to, --mode, --policy-file or a limit such as --daily-cap").
			WithHint("`p202 agent-guard show` shows the current limits; `p202 agent-guard set --help` lists every flag.")
	}
	return overlay, nil
}

// agentGuardBody is the PUT body: the limits as the server holds them now, with the overlay applied.
func agentGuardBody(current []byte, overlay map[string]interface{}) (map[string]interface{}, error) {
	var answer struct {
		Data struct {
			Enabled   bool                   `json:"enabled"`
			AppliesTo string                 `json:"applies_to"`
			Policy    map[string]interface{} `json:"policy"`
		} `json:"data"`
	}
	dec := json.NewDecoder(bytes.NewReader(current))
	dec.UseNumber()
	if err := dec.Decode(&answer); err != nil || answer.Data.Policy == nil {
		if err == nil {
			err = errors.New("no policy")
		}
		return nil, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: fmt.Sprintf("the AI agent limits could not be read (%v)", err),
			Hint:    "The server answered something other than the limits. Check it with `p202 system health`, or read the answer with `p202 agent-guard show --json`."}
	}
	policy := answer.Data.Policy
	if p, ok := overlay["policy"].(map[string]interface{}); ok {
		policy = p
	}
	if v, ok := overlay["mode"]; ok {
		policy["mode"] = v
	}
	if v, ok := overlay["currency"]; ok {
		policy["currency"] = v
	}
	set := func(group, key string, v interface{}) {
		g, _ := policy[group].(map[string]interface{})
		if g == nil {
			g = map[string]interface{}{}
		}
		g[key] = v
		policy[group] = g
	}
	if limits, ok := overlay["limits"].(map[string]map[string]interface{}); ok {
		for group, values := range limits {
			for key, v := range values {
				set(group, key, v)
			}
		}
	}
	if approval, ok := overlay["approval"].(map[string]bool); ok {
		for key, v := range approval {
			set("approval", key, v)
		}
	}
	body := map[string]interface{}{"enabled": answer.Data.Enabled, "applies_to": answer.Data.AppliesTo, "policy": policy}
	if v, ok := overlay["enabled"]; ok {
		body["enabled"] = v
	}
	if v, ok := overlay["applies_to"]; ok {
		body["applies_to"] = v
	}
	return body, nil
}

// agentGuardCheckBody reads check's flags.
func agentGuardCheckBody(cmd *cobra.Command) (map[string]interface{}, error) {
	tool, _ := cmd.Flags().GetString("tool")
	tool = strings.TrimSpace(tool)
	if !agentGuardToolName.MatchString(tool) {
		return nil, validationError("--tool is required: the tool's name as the policy lists it (letters, numbers, dots, underscores, hyphens)").
			WithHint("`p202 agent-guard show --json` lists the policy's tools under data.policy.tools.")
	}
	body := map[string]interface{}{"tool": tool}
	for _, f := range []struct{ flag, field, what string }{
		{"args", "args", "the tool's arguments"},
		{"budgets", "budgets", "campaign id to its current daily budget"},
		{"bids", "bids", "campaign id to its current bid"},
		{"paused_budgets", "paused_budgets", "paused campaign id to its daily budget"},
	} {
		if !cmd.Flags().Changed(f.flag) {
			continue
		}
		raw, _ := cmd.Flags().GetString(f.flag)
		var v map[string]interface{}
		if err := decodeOneJSON([]byte(raw), &v); err != nil || v == nil {
			return nil, validationError("--%s is not a JSON object of %s", strings.ReplaceAll(f.flag, "_", "-"), f.what).
				WithHint("e.g. --%s '{\"123\": 50}'.", strings.ReplaceAll(f.flag, "_", "-"))
		}
		body[f.field] = v
	}
	if run, _ := cmd.Flags().GetBool("will_run"); run {
		body["will_run"] = true
	}
	return body, nil
}

// renderAgentGuard shows the settings and the live status; --json and the other machine formats get the answer whole.
func renderAgentGuard(cmd *cobra.Command, data []byte) error {
	if jsonOutput || ndjsonOutput || quietOutput || csvOutput {
		return render(data)
	}
	var answer struct {
		Data struct {
			Saved     bool   `json:"saved"`
			Enabled   bool   `json:"enabled"`
			AppliesTo string `json:"applies_to"`
			Killed    bool   `json:"killed"`
			KilledBy  string `json:"killed_by"`
			Policy    struct {
				Mode     string                 `json:"mode"`
				Currency string                 `json:"currency"`
				Caps     map[string]json.Number `json:"caps"`
				Steps    map[string]json.Number `json:"steps"`
				Approval struct {
					AnyIncrease bool `json:"any_increase"`
					NewSpend    bool `json:"new_spend"`
				} `json:"approval"`
				KillSwitch map[string]json.Number `json:"kill_switch"`
			} `json:"policy"`
			Pauses *agentGuardPauses `json:"pauses"`
			Status struct {
				KillSwitch struct {
					Tripped bool   `json:"tripped"`
					Text    string `json:"text"`
				} `json:"kill_switch"`
				SpendToday json.Number       `json:"spend_today"`
				SpendMonth json.Number       `json:"spend_month"`
				Changes24h int               `json:"changes_24h"`
				Unknown    map[string]string `json:"unknown"`
			} `json:"status"`
		} `json:"data"`
	}
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.UseNumber()
	if err := dec.Decode(&answer); err != nil {
		return fmt.Errorf("reading the AI agent limits: %w", err)
	}
	d := answer.Data
	state := "off"
	if d.Enabled {
		state = "on, " + map[string]string{"dry_run": "dry run (writes are logged, not run)", "enforce": "enforcing"}[d.Policy.Mode]
	}
	if !d.Saved {
		state += " (the starting limits: you saved none)"
	}
	kill := "off"
	if d.Killed {
		kill = "on (" + d.KilledBy + ")"
	} else if d.Status.KillSwitch.Tripped {
		kill = "tripped: " + d.Status.KillSwitch.Text
	}
	waits := []string{}
	if d.Policy.Approval.AnyIncrease {
		waits = append(waits, "every raise of a budget or bid")
	}
	if d.Policy.Approval.NewSpend {
		waits = append(waits, "turning on what spends")
	}
	if len(waits) == 0 {
		waits = append(waits, "what goes over a limit")
	}
	rows := [][2]string{
		{"limits", state},
		{"holds", map[string]string{"ai_connections": "keys made by connecting an AI assistant", "api_keys": "every API key"}[d.AppliesTo]},
		{"waits for you", strings.Join(waits, ", ")},
		{"kill switch", kill},
		{"kill switch pauses", agentGuardLookBack(d.Policy.KillSwitch["pause_hours"])},
		{"daily cap", agentGuardCap(d.Policy.Caps["daily_spend"], d.Policy.Currency)},
		{"monthly cap", agentGuardCap(d.Policy.Caps["monthly_spend"], d.Policy.Currency)},
		{"campaign budget cap", agentGuardCap(d.Policy.Caps["campaign_daily_budget"], d.Policy.Currency)},
		{"spend today", d.Status.SpendToday.String() + " " + d.Policy.Currency},
		{"spend this month", d.Status.SpendMonth.String() + " " + d.Policy.Currency},
		{"changes in 24h", fmt.Sprintf("%d of %s", d.Status.Changes24h, d.Policy.Steps["max_changes_per_24h"].String())},
	}
	out := cmd.OutOrStdout()
	for _, r := range rows {
		if _, err := fmt.Fprintf(out, "%-20s %s\n", r[0], r[1]); err != nil {
			return err
		}
	}
	if err := agentGuardPaused(out, d.Pauses); err != nil {
		return err
	}
	for what, why := range d.Status.Unknown {
		noteForPeople(cmd, "Not known ("+what+"): "+why)
	}
	return nil
}

// agentGuardPaused writes what the kill switch paused and what is left for a person, one line each.
func agentGuardPaused(out io.Writer, p *agentGuardPauses) error {
	if p == nil {
		return nil
	}
	if !p.Listed {
		_, err := fmt.Fprintln(out, "\nThe cron job pauses what agents changed within a minute; see it with `p202 agent-guard show`.")
		return err
	}
	if len(p.Items) == 0 {
		_, err := fmt.Fprintf(out, "\nWhen it went on (%s) there was nothing to pause in the hours it looks back: no agent changed an ad, an experiment or an offer test, or none did since an earlier time it was on.\n", p.KilledAt)
		return err
	}
	said := map[string]string{"paused": "paused", "pending": "still to pause", "not_paused": "NOT paused", "by_hand": "pause it yourself", "cancelled": "left running"}
	if _, err := fmt.Fprintf(out, "\nWhat agents changed before it went on (%s):\n", p.KilledAt); err != nil {
		return err
	}
	for _, item := range p.Items {
		status := said[item.Status]
		if status == "" {
			status = item.Status
		}
		id := item.ObjectID
		if id == "" {
			id = "(not named)"
		}
		line := fmt.Sprintf("  %-18s %s %s %s", status, item.Platform, item.Level, id)
		if item.Detail != "" {
			line += ": " + item.Detail
		}
		if _, err := fmt.Fprintln(out, line); err != nil {
			return err
		}
	}
	if p.HasMore {
		_, err := fmt.Fprintln(out, "  and more; the ones that need you are first.")
		return err
	}
	return nil
}

// agentGuardLookBack says what the kill switch pauses; a server before 1.9.80 answers no hours and pauses nothing.
func agentGuardLookBack(hours json.Number) string {
	if hours == "" || strings.Trim(strings.ReplaceAll(hours.String(), ".", ""), "0") == "" {
		return "nothing"
	}
	return "what agents changed in the last " + hours.String() + " hours"
}

func agentGuardCap(v json.Number, currency string) string {
	if v == "" || strings.Trim(strings.ReplaceAll(v.String(), ".", ""), "0") == "" {
		return "none"
	}
	return v.String() + " " + currency
}

func init() {
	agentGuardSetCmd.Flags().String("enabled", "", "1 turns the limits on, 0 off")
	enumFlag(agentGuardSetCmd, "enabled", newEnum(binaryValues))
	agentGuardSetCmd.Flags().String("applies_to", "", "Which keys the limits hold ({values})")
	enumFlag(agentGuardSetCmd, "applies_to", newEnum(agentGuardAppliesTo))
	agentGuardSetCmd.Flags().String("mode", "", "dry_run logs every write and runs none; enforce runs what the limits allow ({values})")
	enumFlag(agentGuardSetCmd, "mode", newEnum(agentGuardModes))
	agentGuardSetCmd.Flags().String("currency", "", "Currency of the caps, a three-letter code (default: the account's)")
	agentGuardSetCmd.Flags().String("policy_file", "", "A whole policy as JSON, or - for stdin")
	for _, f := range agentGuardLimitFlags {
		agentGuardSetCmd.Flags().String(f.flag, "", f.desc)
	}
	agentGuardSetCmd.Flags().String("ask_any_raise", "", "1: every raise of a budget or bid waits for a person; 0: only one over the step limits or --ask-over")
	enumFlag(agentGuardSetCmd, "ask_any_raise", newEnum(binaryValues))
	agentGuardSetCmd.Flags().String("ask_new_spend", "", "1: turning on or creating something that spends waits for a person; 0: it is checked against the caps")
	enumFlag(agentGuardSetCmd, "ask_new_spend", newEnum(binaryValues))

	agentGuardLogCmd.Flags().String("limit", "", "Entries to show, 1 to 500 (default 50)")
	agentGuardLogCmd.Flags().String("before", "", "Show entries older than this log entry id")

	agentGuardCheckCmd.Flags().String("tool", "", "The tool's name, as the policy lists it")
	agentGuardCheckCmd.Flags().String("args", "", "The tool's arguments, a JSON object")
	agentGuardCheckCmd.Flags().String("budgets", "", "Current daily budgets by campaign id, a JSON object, in the policy's currency")
	agentGuardCheckCmd.Flags().String("bids", "", "Current bids by campaign id, a JSON object")
	agentGuardCheckCmd.Flags().String("paused_budgets", "", "Daily budgets of paused campaigns by id, a JSON object")
	agentGuardCheckCmd.Flags().Bool("will_run", false, "Log an allowed call as made, so it counts toward the change limits")

	agentGuardCmd.AddCommand(agentGuardShowCmd, agentGuardSetCmd, agentGuardKillCmd, agentGuardResetCmd, agentGuardLogCmd, agentGuardCheckCmd)
	rootCmd.AddCommand(agentGuardCmd)
}
