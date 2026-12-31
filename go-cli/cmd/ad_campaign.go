package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// ChatGPT Ads campaigns, ad groups and ads through an ad connection
// (/api/v3/ad-connections/{id}/campaigns, /ad-groups, /ads, /spend): read
// from OpenAI, paused and activated, the tracking template set, event
// settings attached. Every write takes --dry-run.

var (
	adObjectIDPattern = regexp.MustCompile(`^[a-z]+_[A-Za-z0-9-]{1,64}$`)
	adCampaignLevels  = newEnum([]string{"campaigns", "ad-groups", "ads"}, enumHint("Which kind of object: campaigns, their ad groups, or ads."))
	adSpendDate       = regexp.MustCompile(`^[0-9]{4}-[0-9]{2}-[0-9]{2}$`)
)

const adCampaignListHint = "`p202 ad-campaign list <connection-id>` lists the campaigns (--level ad-groups or ads for the rest); `p202 ad-connection list` the connections."

// adCampaignFailure scopes a hint to the answer it is true of: notFound for a
// 404, replacing the key for a 422 naming api_key. OpenAI not reached (503),
// its rate limit (429) and an answer that cannot be used (502) keep
// api.HintFor's "wait and run it again".
func adCampaignFailure(err error, connectionID, notFound string) error {
	replace := "OpenAI refused the stored key: replace it with `p202 ad-connection update " + connectionID + " --api-key-file <file>`. " + advertiserKeyWhere
	return withStatusHint(err, statusHint{http.StatusNotFound, "", notFound},
		statusHint{http.StatusUnprocessableEntity, "api_key", replace})
}

// adCampaignWriteFailure is adCampaignFailure for a write, which may have
// landed when the answer was lost (503) or did not show it (502): read the
// object before sending it again. OpenAI refusing it (409) is its decision,
// which sending it again does not change.
func adCampaignWriteFailure(err error, connectionID, level, objectID string) error {
	get := "`p202 ad-campaign get " + connectionID + " " + objectID
	if level != "campaigns" {
		get += " --level " + level
	}
	get += " --json`"
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && refusalStatus(apiErr) == http.StatusConflict {
		if details, _ := apiErr.Raw["details"].(map[string]interface{}); details["reason"] == "stale" {
			return withHint(err, "The settings changed. Run %s and preview the change again with --dry-run.", get)
		}
	}
	check := "The change may have been applied. Run " + get + " before sending it again."
	return withStatusHint(adCampaignFailure(err, connectionID, adCampaignListHint),
		statusHint{http.StatusServiceUnavailable, "", check},
		statusHint{http.StatusBadGateway, "", check},
		statusHint{http.StatusGatewayTimeout, "", check},
		statusHint{http.StatusConflict, "", "OpenAI refused it. Sending it again unchanged gets the same answer. Run " + get + " to check the current settings."})
}

// An uncertain create has no group ID to get. Its parent identifies the
// exact list to reconcile, including on a staged error without route args.
func adGroupCreateReconcileHint(err error, connectionID, campaignID string) string {
	apiErr := writeGatewayError(err)
	if apiErr == nil {
		return ""
	}
	details, _ := apiErr.Raw["details"].(map[string]interface{})
	upstream, _ := details["upstream"].(string)
	reason, _ := details["reason"].(string)
	// A gateway can lose the write response without returning the API details.
	if (upstream != "" && upstream != "openai_ads") || (reason != "" && reason != "unconfirmed") {
		return ""
	}
	if connectionID == "" {
		if details["action"] != "create-ad-group" {
			return ""
		}
		connectionID = scalarString(details["connection_id"])
		campaignID, _ = details["campaign_id"].(string)
	}
	if adConnectionArg(connectionID) != nil || !strings.HasPrefix(campaignID, "cmpn_") || !adObjectIDPattern.MatchString(campaignID) {
		return "The ad group may have been created. Check the campaign's ad groups before resubmitting the create."
	}
	return fmt.Sprintf("The ad group may have been created. Run `p202 ad-campaign list %s --level ad-groups --campaign-id %s --json` and reconcile the result before resubmitting the create.", connectionID, campaignID)
}

var adCampaignCmd = &cobra.Command{
	Use:   "ad-campaign",
	Short: "ChatGPT Ads campaigns, ad groups and ads: list with status and serving issues, pause, activate, set the tracking template, spend",
	Long: "Works through an ad connection (`p202 ad-connection`), live at OpenAI. Every write takes --dry-run, which\n" +
		"reads the object and says what would change without changing it.\n\n" +
		"  p202 ad-campaign list 1\n" +
		"  p202 ad-campaign list 1 --level ads --ad-group-id adgrp_12\n" +
		"  p202 ad-campaign pause 1 cmpn_101 --dry-run\n" +
		"  p202 ad-campaign set-template 1 cmpn_101          (the generic ChatGPT Ads template)\n" +
		"  p202 ad-campaign attach-events 1 cmpn_101         (the ones made when it was connected)\n" +
		"  p202 ad-campaign spend 1 --since 2026-11-01 --until 2026-11-10",
}

func adCampaignArgs(args []string) error {
	if err := adConnectionArg(args[0]); err != nil {
		return err
	}
	if len(args) > 1 && !adObjectIDPattern.MatchString(args[1]) {
		return validationError("%q is not a ChatGPT Ads id (cmpn_…, adgrp_…, ad_…)", args[1]).WithHint("%s", adCampaignListHint)
	}
	return nil
}

func adCampaignLevel(cmd *cobra.Command) string {
	if v := enumValue(cmd, "level"); v != "" {
		return v
	}
	return "campaigns"
}

// adCampaignWrite posts one write, with ?dry_run=1 when asked.
func adCampaignWrite(cmd *cobra.Command, name, path string, body map[string]interface{}) error {
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	var params map[string]string
	dry, _ := cmd.Flags().GetBool("dry-run")
	if dry {
		params = map[string]string{"dry_run": "1"}
	}
	data, err := c.PostUpdate(path, params, body)
	if err != nil {
		parts := strings.Split(path, "/")
		if dry || api.StagedMode() {
			return adCampaignFailure(err, parts[1], adCampaignListHint)
		}
		if name == "create-ad-group" {
			if hint := adGroupCreateReconcileHint(err, parts[1], parts[3]); hint != "" {
				return withHint(err, "%s", hint)
			}
			return adCampaignFailure(err, parts[1], adCampaignListHint)
		}
		return adCampaignWriteFailure(err, parts[1], parts[2], parts[3])
	}
	return render(data)
}

var adCampaignListCmd = &cobra.Command{
	Use:   "list <connection-id>",
	Short: "List ChatGPT Ads campaigns, ad groups or ads, with serving issues",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := adCampaignArgs(args); err != nil {
			return err
		}
		level := adCampaignLevel(cmd)
		params := map[string]string{}
		for flag, key := range map[string]string{"campaign-id": "campaign_id", "ad-group-id": "ad_group_id", "after": "after"} {
			if !cmd.Flags().Changed(flag) {
				continue
			}
			v, _ := cmd.Flags().GetString(flag)
			if (flag == "campaign-id" && level != "ad-groups") || (flag == "ad-group-id" && level != "ads") {
				return validationError("--%s narrows %s, not %s", flag, map[string]string{"campaign-id": "ad groups (--level ad-groups)", "ad-group-id": "ads (--level ads)"}[flag], level).
					WithHint("Give --level ad-groups with --campaign-id, or --level ads with --ad-group-id.")
			}
			if flag != "after" && !adObjectIDPattern.MatchString(v) {
				return validationError("--%s %q is not a ChatGPT Ads id", flag, v).WithHint("%s", adCampaignListHint)
			}
			params[key] = v
		}
		if cmd.Flags().Changed("limit") {
			n, _ := cmd.Flags().GetInt("limit")
			if n < 1 || n > 500 {
				return validationError("--limit must be 1 to 500").WithHint("For more rows, pass --after with the meta.after the answer gives.")
			}
			params["limit"] = strconv.Itoa(n)
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("ad-connections/"+args[0]+"/"+level, params)
		if err != nil {
			return adCampaignFailure(err, args[0], adCampaignListHint)
		}
		if err := render(data); err != nil {
			return err
		}
		noteForPeople(cmd, adCampaignMoreNote(data))
		return nil
	},
}

// adCampaignMoreNote says that rows remain after a page and names the --after
// that reads them; "" for the last page.
func adCampaignMoreNote(data []byte) string {
	var answer struct {
		Meta struct {
			HasMore bool   `json:"has_more"`
			After   string `json:"after"`
		} `json:"meta"`
	}
	if json.Unmarshal(data, &answer) != nil || !answer.Meta.HasMore || answer.Meta.After == "" {
		return ""
	}
	return "Note: more rows remain; add `--after " + answer.Meta.After + "` for the next page."
}

var adCampaignGetCmd = &cobra.Command{
	Use:   "get <connection-id> <id>",
	Short: "One ChatGPT Ads campaign, ad group or ad, as OpenAI has it",
	Args:  cobra.ExactArgs(2),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := adCampaignArgs(args); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("ad-connections/"+args[0]+"/"+adCampaignLevel(cmd)+"/"+args[1], nil)
		if err != nil {
			return adCampaignFailure(err, args[0], adCampaignListHint)
		}
		return render(data)
	},
}

func adCampaignStatusCmd(action, short string) *cobra.Command {
	return &cobra.Command{
		Use:   action + " <connection-id> <id>",
		Short: short,
		Args:  cobra.ExactArgs(2),
		RunE: func(cmd *cobra.Command, args []string) error {
			if err := adCampaignArgs(args); err != nil {
				return err
			}
			return adCampaignWrite(cmd, action, "ad-connections/"+args[0]+"/"+adCampaignLevel(cmd)+"/"+args[1]+"/"+action, map[string]interface{}{})
		},
	}
}

var (
	adCampaignPauseCmd    = adCampaignStatusCmd("pause", "Pause a ChatGPT Ads campaign, ad group or ad")
	adCampaignActivateCmd = adCampaignStatusCmd("activate", "Resume a ChatGPT Ads campaign, ad group or ad")
)

var adCampaignSetTemplateCmd = &cobra.Command{
	Use:   "set-template <connection-id> <id>",
	Short: "Set the tracking template OpenAI appends to ad URLs",
	Long: "Sets the query string OpenAI appends to the ad's URL on a campaign (or --level ad-groups, ads; the\n" +
		"lowest level set wins). Without --template it is the generic ChatGPT Ads template, not your tracker's. It\n" +
		"matches Get Links only when the destination is the tracking link, campaign_id and ad_id keep their default\n" +
		"placeholders, and the link has no other variables; otherwise pass the template `p202 tracker get-url <id>`\n" +
		"gives (for a landing page whose URL has a host, it carries the tracker's t202id). A template must not set\n" +
		"oppref: OpenAI adds its click id to the URL itself and refuses one that does.",
	Args: cobra.ExactArgs(2),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := adCampaignArgs(args); err != nil {
			return err
		}
		body := map[string]interface{}{}
		if cmd.Flags().Changed("template") {
			t, _ := cmd.Flags().GetString("template")
			t = strings.TrimPrefix(strings.TrimSpace(t), "?")
			if t == "" || len(t) > 2048 || strings.ContainsAny(t, " \t\r\n#") {
				return validationError("--template must be a query string of at most 2048 characters with no spaces or #").
					WithHint("For example utm_source=chatgpt&campaign_id={campaign_id}&ad_id={ad_id}; leave --template out for the generic ChatGPT Ads template.")
			}
			if reserved := adTemplateReservedKeys(t); len(reserved) > 0 {
				return validationError("--template must not set %s: OpenAI adds its click id (oppref) to the ad's URL itself and refuses a template that sets it", strings.Join(reserved, " or ")).
					WithHint("Take %s out of the template; Prosper202 still records oppref from the URL. For example utm_source=chatgpt&campaign_id={campaign_id}&ad_id={ad_id}.", strings.Join(reserved, ", "))
			}
			body["template"] = t
		}
		return adCampaignWrite(cmd, "set-template", "ad-connections/"+args[0]+"/"+adCampaignLevel(cmd)+"/"+args[1]+"/template", body)
	},
}

// adTemplateReservedQueryKeys are the query keys OpenAI refuses in a tracking template, because it adds them to
// the landing URL itself (ChatGptAdsSource::RESERVED_KEYS on the server).
var adTemplateReservedQueryKeys = []string{"oppref"}

// adTemplateReservedKeys lists the reserved keys a template sets, each once: a key is the text before a pair's
// first '=', percent-decoded, compared exactly, as the server reads it. {oppref} as another key's value is fine.
func adTemplateReservedKeys(template string) []string {
	var found []string
	for _, pair := range strings.Split(strings.TrimLeft(template, "?"), "&") {
		key, _, _ := strings.Cut(pair, "=")
		if decoded, err := url.PathUnescape(key); err == nil {
			key = decoded
		}
		if slices.Contains(adTemplateReservedQueryKeys, key) && !slices.Contains(found, key) {
			found = append(found, key)
		}
	}
	return found
}

var adCampaignAttachEventsCmd = &cobra.Command{
	Use:   "attach-events <connection-id> <campaign-id>",
	Short: "Add conversion event settings to a ChatGPT Ads campaign",
	Long: "OpenAI replaces a campaign's list of event settings whole, so this reads the campaign, adds the ones\n" +
		"named (or, without --event-setting-id, the ones made when the connection was set up) and writes the list back.",
	Args: cobra.ExactArgs(2),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := adCampaignArgs(args); err != nil {
			return err
		}
		ids, _ := cmd.Flags().GetStringArray("event-setting-id")
		for _, id := range ids {
			if !adObjectIDPattern.MatchString(id) {
				return validationError("--event-setting-id %q is not an event setting id (ces_…)", id).
					WithHint("`p202 ad-connection get %s` shows the ones made for it.", args[0])
			}
		}
		body := map[string]interface{}{}
		if len(ids) > 0 {
			body["event_setting_ids"] = ids
		}
		return adCampaignWrite(cmd, "attach-events", "ad-connections/"+args[0]+"/campaigns/"+args[1]+"/event-settings", body)
	},
}

var adCampaignSpendCmd = &cobra.Command{
	Use:   "spend <connection-id> [--since YYYY-MM-DD --until YYYY-MM-DD]",
	Short: "ChatGPT Ads spend by campaign (default yesterday)",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := adCampaignArgs(args); err != nil {
			return err
		}
		params := map[string]string{}
		for _, flag := range []string{"since", "until"} {
			if cmd.Flags().Changed(flag) {
				v, _ := cmd.Flags().GetString(flag)
				if !adSpendDate.MatchString(v) {
					return validationError("--%s must be a date, YYYY-MM-DD: %s", flag, v).WithHint("Days are the ad account's own (`p202 ad-connection get` shows its time zone).")
				}
				params[flag] = v
			}
		}
		if len(params) == 1 {
			return validationError("--since and --until go together").WithHint("Give both, or neither for yesterday.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("ad-connections/"+args[0]+"/spend", params)
		if err != nil {
			return adCampaignFailure(err, args[0], adConnectionListHint)
		}
		return render(data)
	},
}

func init() {
	for _, c := range []*cobra.Command{adCampaignListCmd, adCampaignGetCmd, adCampaignPauseCmd, adCampaignActivateCmd, adCampaignSetTemplateCmd} {
		c.Flags().String("level", "", "campaigns (default), ad-groups or ads: one of {values}")
		enumFlag(c, "level", adCampaignLevels)
	}
	for _, c := range []*cobra.Command{adCampaignPauseCmd, adCampaignActivateCmd, adCampaignSetTemplateCmd, adCampaignAttachEventsCmd} {
		c.Flags().Bool("dry-run", false, "Say what would change; change nothing")
	}
	adCampaignListCmd.Flags().String("campaign-id", "", "With --level ad-groups: only this campaign's (id from `p202 ad-campaign list <connection-id>`)")
	adCampaignListCmd.Flags().String("ad-group-id", "", "With --level ads: only this ad group's (id from `p202 ad-campaign list <connection-id> --level ad-groups`)")
	adCampaignListCmd.Flags().Int("limit", 100, "Rows to return (1-500)")
	adCampaignListCmd.Flags().String("after", "", "Continue after this row: meta.after of the previous answer")
	adCampaignSetTemplateCmd.Flags().String("template", "", "The query string to append (at most 2048 characters); default the generic ChatGPT Ads template, not your tracker's")
	adCampaignAttachEventsCmd.Flags().StringArray("event-setting-id", nil, "An event setting to add (ces_…, repeatable); default the ones made for the connection")
	adCampaignSpendCmd.Flags().String("since", "", "First day, YYYY-MM-DD (the ad account's zone)")
	adCampaignSpendCmd.Flags().String("until", "", "Last day, included")
	adCampaignCmd.AddCommand(adCampaignListCmd, adCampaignGetCmd, adCampaignPauseCmd, adCampaignActivateCmd,
		adCampaignSetTemplateCmd, adCampaignAttachEventsCmd, adCampaignSpendCmd)
	rootCmd.AddCommand(adCampaignCmd)
}
