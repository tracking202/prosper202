package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// The hosting survey (Account › Settings › Hosting details): whether this
// install tells Tracking202 what it runs on. A yes names the values it agrees
// to, so `share` reads them first, shows them and asks.

type hostSurveyAnswer struct {
	Data struct {
		SentAt *int64            `json:"sent_at"`
		Values map[string]string `json:"values"`
	} `json:"data"`
}

// The four values, in the order they are shown.
var hostSurveyFields = []string{"panel", "container", "php", "database"}

func hostSurveyError(err error) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == 404 {
		return withHint(err, "This server has no hosting survey: upgrade Prosper202 to 1.9.82 or later.")
	}
	return systemAdminError(err)
}

func readHostSurvey(data []byte) (hostSurveyAnswer, error) {
	var answer hostSurveyAnswer
	if err := json.Unmarshal(data, &answer); err != nil {
		return answer, systemMalformed("Hosting survey", err)
	}
	for _, field := range hostSurveyFields {
		if answer.Data.Values[field] == "" {
			return answer, systemMalformed("Hosting survey", fmt.Errorf("no %s among its values", field))
		}
	}
	return answer, nil
}

var systemHostSurveyCmd = &cobra.Command{
	Use:   "host-survey",
	Short: "Whether Tracking202 learns what this install runs on: show, share, decline",
	Long: "Account › Settings › Hosting details. Nothing is sent unless you say yes; a yes sends four\n" +
		"values once, with nothing that names this install, so they cannot be taken back.\n\n" + systemSettingsNeeds + ".",
}

var systemHostSurveyShowCmd = &cobra.Command{
	Use:   "show",
	Short: "Hosting details: your answer, and the values a yes sends",
	Long: "answer is yes, no or null (not answered); values is what a yes would send now.\n\n" +
		systemSettingsNeeds + ", and system:read.",
	Example: "  p202 system host-survey show --json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("system/host-survey", nil)
		if err != nil {
			return hostSurveyError(err)
		}
		return render(data)
	},
}

var systemHostSurveyShareCmd = &cobra.Command{
	Use:   "share",
	Short: "Send Tracking202 what this server runs, once (asks first)",
	Long: "--panel and --container fill in one the server shows as unknown. The daily cron job sends\n" +
		"them. Cannot be staged.\n\n" +
		systemSettingsNeeds + ", and system:write.",
	Example: "  p202 system host-survey share\n  p202 system host-survey share --panel cpanel --container no",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := refuseStagedSystem(cmd); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("system/host-survey", nil)
		if err != nil {
			return hostSurveyError(err)
		}
		survey, err := readHostSurvey(data)
		if err != nil {
			return err
		}
		values := map[string]interface{}{}
		for _, field := range hostSurveyFields {
			values[field] = survey.Data.Values[field]
		}
		for _, field := range []string{"panel", "container"} {
			if cmd.Flags().Changed(field) {
				values[field], _ = cmd.Flags().GetString(field)
			}
		}
		if force, _ := cmd.Flags().GetBool("force"); !force {
			fmt.Fprintf(os.Stderr, "Sent to Tracking202, once: panel %v, container %v, PHP %v, database %v. Nothing else, and it cannot be taken back.\n",
				values["panel"], values["container"], values["php"], values["database"])
			ok, err := confirmAction(cmd, "Send these values?")
			if err != nil {
				return err
			}
			if !ok {
				fmt.Fprintln(os.Stderr, "Cancelled: your answer is unchanged. `p202 system host-survey decline` says no.")
				return nil
			}
		}
		data, err = c.Put("system/host-survey", map[string]interface{}{"answer": "yes", "values": values})
		if err != nil {
			return hostSurveyError(err)
		}
		saved, err := readHostSurvey(data)
		if err != nil {
			return err
		}
		if err := render(data); err != nil {
			return err
		}
		if saved.Data.SentAt != nil {
			output.Success("Saved. This install has sent its values already, and sends them only once.")
		} else {
			output.Success("Saved. The daily cron job sends the values.")
		}
		return nil
	},
}

var systemHostSurveyDeclineCmd = &cobra.Command{
	Use:     "decline",
	Short:   "Send Tracking202 nothing about this server",
	Long:    "Cannot be staged. " + systemSettingsNeeds + ", and system:write.",
	Example: "  p202 system host-survey decline",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := refuseStagedSystem(cmd); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Put("system/host-survey", map[string]interface{}{"answer": "no"})
		if err != nil {
			return hostSurveyError(err)
		}
		if err := render(data); err != nil {
			return err
		}
		output.Success("Nothing about this server is sent.")
		return nil
	},
}

func init() {
	systemHostSurveyShareCmd.Flags().String("panel", "", "The control panel, when the server shows unknown")
	enumFlag(systemHostSurveyShareCmd, "panel", newEnum([]string{"none", "cpanel", "plesk", "directadmin", "cyberpanel", "hestia", "aapanel",
		"cloudpanel", "cwp", "ispconfig", "webmin", "runcloud", "other", "unknown"}, enumHint("Use other for a panel not listed, none for a server without one.")))
	systemHostSurveyShareCmd.Flags().String("container", "", "Whether it runs in a container such as Docker, when the server shows unknown")
	enumFlag(systemHostSurveyShareCmd, "container", newEnum([]string{"yes", "no", "unknown"}, enumHint("Leave it out if you do not know.")))
	systemHostSurveyShareCmd.Flags().BoolP("force", "f", false, "Skip the question")
	systemHostSurveyCmd.AddCommand(systemHostSurveyShowCmd, systemHostSurveyShareCmd, systemHostSurveyDeclineCmd)
	systemCmd.AddCommand(systemHostSurveyCmd)
}
