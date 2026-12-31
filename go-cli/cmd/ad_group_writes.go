package cmd

import (
	"bufio"
	"encoding/json"
	"io"
	"os"
	"regexp"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// ChatGPT Ads ad group writes (/api/v3/ad-connections/{id}/ad-groups/{id}/hints,
// …/target, …/campaigns/{id}/ad-groups): each takes --dry-run, and --staged
// records it as a proposal for `p202 change apply`.

var (
	adThemePattern  = regexp.MustCompile(`^[a-z0-9_-]{1,40}$`)
	adTargetPattern = regexp.MustCompile(`^[0-9]{1,7}(\.[0-9]{1,6})?$`)
	adGroupStatuses = newEnum([]string{"paused", "active"})
)

const (
	adGroupMaxHints     = 2000
	adGroupMaxHintChars = 500
)

// readHintsFile reads one context hint a line from a file or piped stdin (-); blank lines are skipped.
func readHintsFile(file string) ([]string, error) {
	var r io.Reader
	var stdin *io.LimitedReader
	if file == "-" {
		if isTerminal(os.Stdin) {
			return nil, validationError("--hints-file - reads piped stdin, and nothing is piped").WithHint("Pipe the hints in, one a line, or pass a file path.")
		}
		stdin = &io.LimitedReader{R: os.Stdin, N: (4 << 20) + 1}
		r = stdin
	} else {
		f, err := os.Open(file)
		if err != nil {
			return nil, validationError("reading --hints-file: %v", err).WithHint("Pass a text file with one context hint a line, or - for piped stdin.")
		}
		defer func() { _ = f.Close() }()
		r = f
	}
	var hints []string
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 64*1024), 64*1024)
	for sc.Scan() {
		if line := strings.TrimSpace(sc.Text()); line != "" {
			hints = append(hints, line)
		}
	}
	if err := sc.Err(); err != nil {
		return nil, validationError("reading --hints-file: %v", err).WithHint("One context hint a line, each at most %d characters.", adGroupMaxHintChars)
	}
	if stdin != nil && stdin.N == 0 {
		return nil, validationError("--hints-file - takes at most 4 MiB of piped input").
			WithHint("Remove blank lines or save the full list and pass its path to --hints-file.")
	}
	return hints, nil
}

// adGroupHints is the list --hint and --hints-file give, checked as the server checks it (trimmed, no
// duplicates, at most 2000, each 1-500 characters with no control characters).
func adGroupHints(cmd *cobra.Command, required bool) ([]string, bool, error) {
	given, _ := cmd.Flags().GetStringArray("hint")
	file, _ := cmd.Flags().GetString("hints-file")
	if file != "" {
		if len(given) > 0 {
			return nil, false, validationError("pass the hints with --hint or --hints-file, not both").WithHint("A long list reads best from a file, one hint a line.")
		}
		var err error
		if given, err = readHintsFile(file); err != nil {
			return nil, false, err
		}
	}
	if len(given) == 0 && file == "" && !cmd.Flags().Changed("hint") {
		if required {
			return nil, false, validationError("no context hints given").WithHint("Pass --hint once for each (repeatable) or --hints-file with one a line.")
		}
		return nil, false, nil
	}
	seen := map[string]bool{}
	out := make([]string, 0, len(given))
	for _, h := range given {
		h = strings.TrimSpace(h)
		if h == "" || len([]rune(h)) > adGroupMaxHintChars || strings.ContainsFunc(h, func(r rune) bool { return r < 0x20 || r == 0x7f }) {
			return nil, false, validationError("context hint %q must be 1 to %d characters with no tabs or line breaks", h, adGroupMaxHintChars).WithHint("Each hint is a short phrase people would type, such as \"budget weekend trips\".")
		}
		if seen[h] {
			return nil, false, validationError("context hint %q is given twice", h).WithHint("Give each hint once.")
		}
		seen[h] = true
		out = append(out, h)
	}
	if len(out) == 0 || len(out) > adGroupMaxHints {
		return nil, false, validationError("an ad group takes 1 to %d context hints, not %d", adGroupMaxHints, len(out)).WithHint("Split a longer list across ad groups, one theme each.")
	}
	return out, true, nil
}

func adTarget(cmd *cobra.Command) (string, bool, error) {
	if !cmd.Flags().Changed("target") {
		return "", false, nil
	}
	t, _ := cmd.Flags().GetString("target")
	t = strings.TrimSpace(t)
	if !adTargetPattern.MatchString(t) || strings.Trim(strings.ReplaceAll(t, ".", ""), "0") == "" {
		return "", false, validationError("--target must be an amount above 0 in the ad account's currency, with at most 6 decimals: %s", t).
			WithHint("For example --target 42.50. `p202 destination strategy <id> --parts target` suggests one from your sales.")
	}
	return t, true, nil
}

// adCampaignRead reads one object from OpenAI through the connection.
func adCampaignRead(connectionID, level, objectID string) (map[string]interface{}, error) {
	c, err := api.NewFromConfig()
	if err != nil {
		return nil, err
	}
	data, err := c.Get("ad-connections/"+connectionID+"/"+level+"/"+objectID, nil)
	if err != nil {
		return nil, adCampaignFailure(err, connectionID, adCampaignListHint)
	}
	var env struct {
		Data map[string]interface{} `json:"data"`
	}
	if err := json.Unmarshal(data, &env); err != nil || env.Data == nil {
		return nil, validationError("the server's answer for %s is not a record", objectID).WithHint("Run it again; if it persists, check the server's error log.")
	}
	return env.Data, nil
}

var adCampaignSetHintsCmd = &cobra.Command{
	Use:   "set-hints <connection-id> <ad-group-id>",
	Short: "Replace, add or remove an ad group's context hints",
	Long: "OpenAI replaces an ad group's context hints whole. This reads the list it has now, makes the new one\n" +
		"(--hint/--hints-file for the whole list, or --add/--remove on the current one) and sends it with the list it\n" +
		"was made against: if someone changed the hints at OpenAI in between, it is refused and nothing is sent. The\n" +
		"answer keeps the previous list. With --staged the check runs again when the change is applied with `p202 change apply`.\n\n" +
		"  p202 ad-campaign set-hints 1 adgrp_12 --add \"budget weekend trips\" --dry-run\n" +
		"  p202 ad-campaign set-hints 1 adgrp_12 --hints-file hints.txt --staged",
	Args: cobra.ExactArgs(2),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := adCampaignArgs(args); err != nil {
			return err
		}
		list, whole, err := adGroupHints(cmd, false)
		if err != nil {
			return err
		}
		add, _ := cmd.Flags().GetStringArray("add")
		remove, _ := cmd.Flags().GetStringArray("remove")
		if whole == (len(add)+len(remove) > 0) {
			return validationError("pass the whole list (--hint or --hints-file) or changes to the current one (--add, --remove), one of the two").
				WithHint("`p202 ad-campaign get %s %s --level ad-groups` shows the hints it has now.", args[0], args[1])
		}
		group, err := adCampaignRead(args[0], "ad-groups", args[1])
		if err != nil {
			return err
		}
		raw, ok := group["context_hints"].([]interface{})
		if !ok {
			return validationError("the server did not answer %s's context hints, so the change cannot be checked against them", args[1]).
				WithHint("Upgrade the server to 1.9.81 or later.")
		}
		current := make([]string, 0, len(raw))
		for _, h := range raw {
			s, isText := h.(string)
			if !isText {
				return validationError("%s's context hints are not a list of text", args[1]).WithHint("Run it again; if it persists, check the server's error log.")
			}
			current = append(current, s)
		}
		if !whole {
			drop := map[string]bool{}
			for _, h := range remove {
				h = strings.TrimSpace(h)
				if !containsString(current, h) {
					return validationError("%s has no context hint %q to remove", args[1], h).
						WithHint("`p202 ad-campaign get %s %s --level ad-groups` lists them; matching is exact.", args[0], args[1])
				}
				drop[h] = true
			}
			for _, h := range current {
				if !drop[h] {
					list = append(list, h)
				}
			}
			for _, h := range add {
				h = strings.TrimSpace(h)
				if !containsString(list, h) {
					list = append(list, h)
				}
			}
			list, err = checkHintList(list)
			if err != nil {
				return err
			}
		}
		return adCampaignWrite(cmd, "set-hints", "ad-connections/"+args[0]+"/ad-groups/"+args[1]+"/hints",
			map[string]interface{}{"hints": list, "expected": current})
	},
}

// checkHintList holds a list made from the current one to the rules adGroupHints holds a given one to.
func checkHintList(list []string) ([]string, error) {
	if len(list) == 0 || len(list) > adGroupMaxHints {
		return nil, validationError("an ad group takes 1 to %d context hints; this change leaves %d", adGroupMaxHints, len(list)).
			WithHint("Pause the ad group to stop it serving instead of removing every hint.")
	}
	for _, h := range list {
		if h == "" || len([]rune(h)) > adGroupMaxHintChars || strings.ContainsFunc(h, func(r rune) bool { return r < 0x20 || r == 0x7f }) {
			return nil, validationError("context hint %q must be 1 to %d characters with no tabs or line breaks", h, adGroupMaxHintChars).
				WithHint("Each hint is a short phrase people would type.")
		}
	}
	return list, nil
}

var adCampaignSetTargetCmd = &cobra.Command{
	Use:   "set-target <connection-id> <ad-group-id> --target <amount>",
	Short: "Set an ad group's target cost per conversion",
	Long: "Keeps the billing event and audience bid multipliers. An ad group on another bidding strategy moves to\n" +
		"Target CPA only with --switch-strategy. `p202 destination strategy <id> --parts target` suggests a target\n" +
		"from your sales, with how sure it is.\n\n" +
		"  p202 ad-campaign set-target 1 adgrp_12 --target 42.50 --dry-run",
	Args: cobra.ExactArgs(2),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := adCampaignArgs(args); err != nil {
			return err
		}
		target, ok, err := adTarget(cmd)
		if err != nil {
			return err
		}
		if !ok {
			return validationError("--target is required").WithHint("For example --target 42.50, in the ad account's currency.")
		}
		switchStrategy, _ := cmd.Flags().GetBool("switch-strategy")
		return adCampaignWrite(cmd, "set-target", "ad-connections/"+args[0]+"/ad-groups/"+args[1]+"/target",
			map[string]interface{}{"target": target, "switch_strategy": switchStrategy})
	},
}

var adCampaignCreateAdGroupCmd = &cobra.Command{
	Use:   "create-ad-group <connection-id> <campaign-id> --name <name> --theme <key> --like <ad-group-id> --hint …",
	Short: "Create an ad group for one theme, copying another's bids",
	Long: "Makes an ad group in the campaign with the hints of one theme, bidding and audience multipliers copied\n" +
		"from --like (an ad group of the same campaign; --target sets Target CPA instead), and p202_theme=<theme>\n" +
		"added to its tracking template so its clicks read by theme and the landing page can match its wording. It\n" +
		"starts paused unless --status active.\n\n" +
		"  p202 ad-campaign create-ad-group 1 cmpn_101 --name \"Budget trips\" --theme budget --like adgrp_12 \\\n" +
		"      --hint \"budget weekend trips\" --hint \"cheap flights\" --dry-run",
	Args: cobra.ExactArgs(2),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := adCampaignArgs(args); err != nil {
			return err
		}
		hints, _, err := adGroupHints(cmd, true)
		if err != nil {
			return err
		}
		name, _ := cmd.Flags().GetString("name")
		name = strings.TrimSpace(name)
		if l := len([]rune(name)); l < 3 || l > 1000 {
			return validationError("--name must be 3 to 1000 characters").WithHint("Name it for its theme, such as \"Budget trips\".")
		}
		theme, _ := cmd.Flags().GetString("theme")
		if !adThemePattern.MatchString(theme) {
			return validationError("--theme must be 1 to 40 lowercase letters, digits, - or _: %q", theme).
				WithHint("It goes in the template as p202_theme=<theme>; for example --theme budget.")
		}
		like, _ := cmd.Flags().GetString("like")
		if !adObjectIDPattern.MatchString(like) {
			return validationError("--like must be an ad group of the campaign to copy bidding from (adgrp_…): %q", like).
				WithHint("`p202 ad-campaign list %s --level ad-groups --campaign-id %s` lists them.", args[0], args[1])
		}
		body := map[string]interface{}{"name": name, "hints": hints, "theme": theme, "like_ad_group": like}
		if target, ok, err := adTarget(cmd); err != nil {
			return err
		} else if ok {
			body["target"] = target
		}
		if cmd.Flags().Changed("template") {
			t, _ := cmd.Flags().GetString("template")
			t = strings.TrimPrefix(strings.TrimSpace(t), "?")
			if t == "" || len(t) > 2048 || strings.ContainsAny(t, " \t\r\n#") {
				return validationError("--template must be a query string of at most 2048 characters with no spaces or #").
					WithHint("Leave it out to use --like's template; p202_theme is added either way.")
			}
			if reserved := adTemplateReservedKeys(t); len(reserved) > 0 {
				return validationError("--template must not set %s: OpenAI adds its click id itself", strings.Join(reserved, " or ")).
					WithHint("Take %s out of the template.", strings.Join(reserved, ", "))
			}
			body["template"] = t
		}
		if v := enumValue(cmd, "status"); v != "" {
			body["status"] = v
		}
		return adCampaignWrite(cmd, "create-ad-group", "ad-connections/"+args[0]+"/campaigns/"+args[1]+"/ad-groups", body)
	},
}

func init() {
	for _, c := range []*cobra.Command{adCampaignSetHintsCmd, adCampaignSetTargetCmd, adCampaignCreateAdGroupCmd} {
		c.Flags().Bool("dry-run", false, "Say what would change; change nothing")
	}
	for _, c := range []*cobra.Command{adCampaignSetHintsCmd, adCampaignCreateAdGroupCmd} {
		c.Flags().StringArray("hint", nil, "A context hint (repeatable), at most 500 characters")
		c.Flags().String("hints-file", "", "A text file with one context hint a line; - reads piped stdin")
	}
	adCampaignSetHintsCmd.Flags().StringArray("add", nil, "Add this hint to the current list (repeatable)")
	adCampaignSetHintsCmd.Flags().StringArray("remove", nil, "Remove this hint from the current list (repeatable, exact match)")
	for _, c := range []*cobra.Command{adCampaignSetTargetCmd, adCampaignCreateAdGroupCmd} {
		c.Flags().String("target", "", "Target cost per conversion, such as 42.50, in the ad account's money")
	}
	adCampaignSetTargetCmd.Flags().Bool("switch-strategy", false, "Move an ad group on another bidding strategy to Target CPA")
	adCampaignCreateAdGroupCmd.Flags().String("name", "", "The ad group's name (3-1000 characters)")
	adCampaignCreateAdGroupCmd.Flags().String("theme", "", "The theme key added to its template as p202_theme (lowercase letters, digits, - and _)")
	adCampaignCreateAdGroupCmd.Flags().String("like", "", "An ad group of the same campaign whose bidding and template to copy (adgrp_…)")
	adCampaignCreateAdGroupCmd.Flags().String("template", "", "Its tracking template; default --like's (p202_theme is added)")
	adCampaignCreateAdGroupCmd.Flags().String("status", "", "One of {values} (default paused)")
	enumFlag(adCampaignCreateAdGroupCmd, "status", adGroupStatuses)
	adCampaignCmd.AddCommand(adCampaignSetHintsCmd, adCampaignSetTargetCmd, adCampaignCreateAdGroupCmd)
}
