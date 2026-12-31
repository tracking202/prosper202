package cmd

import (
	"errors"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// What Prosper202 learned from the account's own data (/learning on the
// server, My Account › What Prosper202 Learned): each setting a value can be
// learned for, the value used now (learned or the expert default) and why.
// A learned value replaces the expert default only when it beat it on the
// account's past data.

const learningEndpoint = "learning"

// learningSubjectKinds are Prosper202\Learning\Subject::KINDS.
var learningSubjectKinds = []string{"account", "ppc_network", "ppc_account", "aff_campaign", "landing_page"}

var learningKeyPattern = regexp.MustCompile(`^[a-z0-9_.]{1,64}$`)

var learningCmd = &cobra.Command{
	Use:   "learning",
	Short: "What Prosper202 learned from your data, and the expert defaults it replaced",
	Long: "Prosper202 starts from expert defaults and switches a setting to a value learned from your own\n" +
		"data only when that value did better on your past results. Settings are checked weekly by the\n" +
		"hourly cron; `refresh` checks now. `hold` keeps the expert default for a setting until `release`.\n\n" +
		"  p202 learning list\n" +
		"  p202 learning refresh                                  # every setting, now\n" +
		"  p202 learning hold --key <key> --subject ppc_network:3\n" +
		"  p202 learning release --key <key> --subject ppc_network:3",
}

// learningSubject reads --subject: "account" or <kind>:<id>.
func learningSubject(spec string) (map[string]interface{}, error) {
	spec = strings.TrimSpace(spec)
	if spec == "account" || spec == "account:0" {
		return map[string]interface{}{"kind": "account", "id": 0}, nil
	}
	kind, idText, ok := strings.Cut(spec, ":")
	id, err := strconv.Atoi(idText)
	if !ok || err != nil || id < 1 || !containsString(learningSubjectKinds, kind) || kind == "account" {
		return nil, validationError("--subject must be account or <kind>:<id> with kind one of %s, got %q",
			strings.Join(learningSubjectKinds[1:], ", "), spec).
			WithHint("`p202 learning list` shows each setting's subjects (subject.kind and subject.id).")
	}
	return map[string]interface{}{"kind": kind, "id": id}, nil
}

func learningKey(cmd *cobra.Command, required bool) (string, bool, error) {
	if !cmd.Flags().Changed("key") {
		if required {
			return "", false, validationError("--key is required: the setting's key").
				WithHint("`p202 learning list` shows each setting's key.")
		}
		return "", false, nil
	}
	v, _ := cmd.Flags().GetString("key")
	v = strings.TrimSpace(v)
	if !learningKeyPattern.MatchString(v) {
		return "", false, validationError("--key must be a setting's key (lower-case letters, digits, _ and .), got %q", v).
			WithHint("`p202 learning list` shows each setting's key.")
	}
	return v, true, nil
}

// learningBody builds refresh's, hold's and release's body from --key and --subject.
func learningBody(cmd *cobra.Command, required bool) (map[string]interface{}, error) {
	body := map[string]interface{}{}
	key, haveKey, err := learningKey(cmd, required)
	if err != nil {
		return nil, err
	}
	if haveKey {
		body["key"] = key
	}
	if cmd.Flags().Changed("subject") || required {
		spec, _ := cmd.Flags().GetString("subject")
		subject, err := learningSubject(spec)
		if err != nil {
			return nil, err
		}
		body["subject"] = subject
	}
	return body, nil
}

func hintLearningError(err error) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) {
		return err
	}
	switch refusalStatus(apiErr) {
	case 404:
		return withHint(err, "`p202 learning list` shows which subjects each setting is learned for in this account.")
	case 403:
		return withHint(err, "Learned values come from cost and income: the key's user needs the access_to_campaign_data permission, and the key the learning:read scope (learning:write to refresh, hold or release).")
	case 409:
		return withHint(err, "Another run (the hourly cron or another refresh) is learning for this account; try again in a minute.")
	case 422:
		fields := make([]string, 0, len(apiErr.FieldErrors))
		for f := range apiErr.FieldErrors {
			fields = append(fields, f)
		}
		sort.Strings(fields)
		for _, field := range fields {
			switch {
			case field == "key":
				return withHint(err, "`p202 learning list` shows each setting's key.")
			case strings.HasPrefix(field, "subject"):
				return withHint(err, "--subject takes account or <kind>:<id>; `p202 learning list` shows each setting's subjects.")
			case field == "dry_run":
				return withHint(err, "A refresh has no preview: `p202 learning list` shows what is used now without changing anything.")
			}
		}
	}
	return err
}

// learningWriteClient refuses --staged: the learning writes are not
// stageable, and the server would refuse the parameter.
func learningWriteClient(name string) (*api.Client, error) {
	if api.StagedMode() {
		return nil, validationError("--staged cannot apply to `learning %s`: the route is not stageable", name).
			WithHint("Run it without --staged.")
	}
	return api.NewFromConfig()
}

var learningListCmd = &cobra.Command{
	Use:   "list",
	Short: "Learned values and expert defaults in use",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get(learningEndpoint, nil)
		if err != nil {
			return hintLearningError(err)
		}
		return render(data)
	},
}

var learningRefreshCmd = &cobra.Command{
	Use:   "refresh",
	Short: "Learn now from your data",
	Long: "Learns every setting that is not held (or only --key and --subject) from the account's own data,\n" +
		"for up to 25 seconds; what that time did not reach is answered as left_for_later and the hourly\n" +
		"cron takes it. Each result's outcome is learned, default (not reliably better than the expert\n" +
		"default on past data), thin (too little data), failed, held, left_for_later or error.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		body, err := learningBody(cmd, false)
		if err != nil {
			return err
		}
		c, err := learningWriteClient("refresh")
		if err != nil {
			return err
		}
		data, err := c.PostUpdate(learningEndpoint+"/refresh", nil, body)
		if err != nil {
			return hintLearningError(err)
		}
		return render(data)
	},
}

var learningHoldCmd = &cobra.Command{
	Use:   "hold",
	Short: "Keep a setting's expert default",
	Long:  "Readers get the expert default for this setting and subject, and the cron leaves it, until `release`.",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		body, err := learningBody(cmd, true)
		if err != nil {
			return err
		}
		c, err := learningWriteClient("hold")
		if err != nil {
			return err
		}
		data, err := c.Post(learningEndpoint+"/hold", body)
		if err != nil {
			return hintLearningError(err)
		}
		return render(data)
	},
}

var learningReleaseCmd = &cobra.Command{
	Use:   "release",
	Short: "Learn a held setting again",
	Long:  "Undoes `hold` and learns that setting and subject again now; relearned: false when another run held the lock (the cron then takes it).",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		body, err := learningBody(cmd, true)
		if err != nil {
			return err
		}
		c, err := learningWriteClient("release")
		if err != nil {
			return err
		}
		data, err := c.PostUpdate(learningEndpoint+"/release", nil, body)
		if err != nil {
			return hintLearningError(err)
		}
		return render(data)
	},
}

func init() {
	learningRefreshCmd.Flags().String("key", "", "Only this setting (key from `p202 learning list`)")
	learningRefreshCmd.Flags().String("subject", "", "Only this subject: account or <kind>:<id>")
	for _, c := range []*cobra.Command{learningHoldCmd, learningReleaseCmd} {
		c.Flags().String("key", "", "The setting's key (from `p202 learning list`)")
		c.Flags().String("subject", "account", "account or <kind>:<id> ("+strings.Join(learningSubjectKinds[1:], ", ")+")")
	}
	learningCmd.AddCommand(learningListCmd, learningRefreshCmd, learningHoldCmd, learningReleaseCmd)
	rootCmd.AddCommand(learningCmd)
}
