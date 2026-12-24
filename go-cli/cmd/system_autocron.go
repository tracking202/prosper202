package cmd

import (
	"errors"
	"net/http"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// ─── p202 system autocron ───────────────────────────────────────────────
//
// Account › Settings › AutoCron over GET and PUT /system/autocron. The
// server asks the hosted AutoCron service before it saves the switch, so a
// failure's next step depends on which half stopped: details.reason.

var systemAutocronCmd = &cobra.Command{
	Use:   "autocron",
	Short: "AutoCron, the hosted service that runs this install's cron: show, enable, disable",
	Long: "Account › Settings › AutoCron: Prosper202's hosted service opens this install's cron address\n" +
		"every minute, for an install with no cron job of its own. It needs the install at a public web\n" +
		"address. The switch is the key's own user's, as on the page.\n\n" + systemSettingsNeeds + ".",
}

var systemAutocronShowCmd = &cobra.Command{
	Use:   "show",
	Short: "Show whether AutoCron is on",
	Long: "enabled is this install's switch. cron_last_ran_at is the last run a cron job or AutoCron made (a\n" +
		"signed-in page's ping is not one); null when none was recorded.\n" +
		"own_cron_job_ran_recently says whether that was within five minutes while AutoCron is off;\n" +
		"null while it is on, because the run may be AutoCron's. Just after AutoCron is turned off, true may\n" +
		"still be its last run, and anyone can open the cron address: a sign of a cron job, not proof.\n\n" +
		systemSettingsNeeds + ", and system:read.",
	Example: "  p202 system autocron show --json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		return systemGet("system/autocron", nil)
	},
}

var systemAutocronEnableCmd = &cobra.Command{
	Use:   "enable",
	Short: "Turn AutoCron on",
	Long: "Puts this install's address on the AutoCron service, then saves the switch. Refused when a cron\n" +
		"job ran here within five minutes, as AutoCron may not be needed; if that run was not your own\n" +
		"cron job's, --no-own-cron-job turns it on anyway. A repeat while AutoCron is on asks\n" +
		"the service again, which also gets a new switch-off key.\n\n" +
		"Cannot be staged. " + systemSettingsNeeds + ", and system:write.",
	Example: "  p202 system autocron enable\n  p202 system autocron enable --no-own-cron-job",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		body := map[string]interface{}{"enabled": true}
		noOwn, err := cmd.Flags().GetBool("no-own-cron-job")
		if err != nil {
			return err
		}
		if noOwn {
			body["no_own_cron_job"] = true
		}
		return setAutocron(cmd, body, "AutoCron is on.")
	},
}

var systemAutocronDisableCmd = &cobra.Command{
	Use:   "disable",
	Short: "Turn AutoCron off",
	Long: "Takes this install's address off the AutoCron service, then saves the switch. Without a cron job\n" +
		"of its own, the install's cron then runs only while someone is signed in.\n\n" +
		"Cannot be staged. " + systemSettingsNeeds + ", and system:write.",
	Example: "  p202 system autocron disable",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		return setAutocron(cmd, map[string]interface{}{"enabled": false}, "AutoCron is off.")
	},
}

func setAutocron(cmd *cobra.Command, body map[string]interface{}, done string) error {
	if err := refuseStagedSystem(cmd); err != nil {
		return err
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := c.Put("system/autocron", body)
	if err != nil {
		return autocronError(err)
	}
	if err := render(data); err != nil {
		return err
	}
	output.Success("%s", done)
	return nil
}

// autocronError names the next step for each way the switch stops.
func autocronError(err error) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) {
		return err
	}
	if apiErr.Status == http.StatusNotFound {
		return withHint(err, "This server has no /system/autocron (it is new in Prosper202 1.9.82): upgrade Prosper202, or use Account › Settings › AutoCron in the UI.")
	}
	if apiErr.Code == "write_committed" {
		return withHint(err, "Run the same command again: the service takes a repeat, and the setting here is saved with it.")
	}
	details, _ := apiErr.Raw["details"].(map[string]interface{})
	reason, _ := details["reason"].(string)
	switch reason {
	case "cron_ran_recently":
		return withHint(err, "With a cron job of your own, leave AutoCron off. If you have none, run `p202 system autocron enable --no-own-cron-job`.")
	case "settings_busy", "address_unreadable", "switch_off_key_unreadable", "turned_away":
		return withHint(err, "Nothing was changed. Run the same command again in a few minutes.")
	case "no_answer":
		return withHint(err, "Check that the server can make outbound HTTPS requests to my.tracking202.com, then run the same command again; `p202 system autocron show` reads the setting saved here.")
	case "address_refused":
		return withHint(err, "Run a cron job on the server instead: 202-cronjobs/index.php every minute (`p202 system cron` shows whether it ticks). AutoCron needs the install at a public web address.")
	case "switch_off_key_damaged":
		return withHint(err, "Run `p202 system autocron enable` to get a new switch-off key, then `p202 system autocron disable`.")
	case "switch_off_key_refused":
		return withHint(err, "Check that 202-cronjobs/autocron-proof.php on this install can be opened from the internet, run `p202 system autocron enable` to get a new switch-off key, then `p202 system autocron disable`.")
	}
	return err
}

func init() {
	systemAutocronEnableCmd.Flags().Bool("no-own-cron-job", false, "Turn it on although a cron job just ran here: that run was not your own cron job's")
	systemAutocronCmd.AddCommand(systemAutocronShowCmd, systemAutocronEnableCmd, systemAutocronDisableCmd)
	systemCmd.AddCommand(systemAutocronCmd)
}
