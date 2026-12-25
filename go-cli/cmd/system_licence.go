package cmd

import (
	"encoding/json"
	"errors"
	"io"
	"os"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// The install's signed licence (Account › Licence), over GET and POST
// /system/licence and POST /system/licence/renew. The licence file is read
// from a file or stdin, never an argument, and never printed back. The
// server serves these to an install without a licence too.

// licenceFileMax is longer than any licence file (Bundle::MAX_FILE_BYTES).
const licenceFileMax = 300000

const licenceFileHint = "Copy the whole licence file (it starts with { and ends with }) from my.prosper202.com into a file and name it with --file, or pipe it with --file -."

func licenceError(err error) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) {
		return err
	}
	switch refusalStatus(apiErr) {
	case 404:
		return withHint(err, "This server does not know signed licences: upgrade Prosper202 to 1.9.83 or later.")
	case 409:
		return withHint(err, "Nothing changed. `p202 system licence show` says what is installed and what to do.")
	case 422:
		return withHint(err, "Nothing changed. Copy the whole licence file for this install again, from my.prosper202.com or the company that hosts the install; `p202 system licence show` names the install_id and tracking_domain it has to be for.")
	case 503:
		return withHint(err, "Nothing changed. Check that the server running Prosper202 can reach the host the message names over HTTPS and try again; if it cannot, get the licence file from my.prosper202.com, or from the company that hosts the install, and install it: `p202 system licence install --file licence.json`.")
	}
	return err
}

func readLicenceFile(name string) (map[string]interface{}, error) {
	var in io.Reader = os.Stdin
	if name == "" || (name == "-" && isTerminal(os.Stdin)) {
		return nil, validationError("a licence file is required").WithHint("%s", licenceFileHint)
	}
	if name != "-" {
		f, err := os.Open(name)
		if err != nil {
			return nil, validationError("the licence file could not be opened: %v", err).WithHint("%s", licenceFileHint)
		}
		defer func() { _ = f.Close() }()
		in = f
	}
	raw, err := io.ReadAll(io.LimitReader(in, licenceFileMax+1))
	if err != nil {
		return nil, validationError("the licence file could not be read: %v", err).WithHint("%s", licenceFileHint)
	}
	var file map[string]interface{}
	if len(raw) > licenceFileMax || json.Unmarshal(raw, &file) != nil || file["p202_licence"] == nil {
		return nil, validationError("that is not a licence file").WithHint("%s", licenceFileHint)
	}
	return file, nil
}

func postLicence(cmd *cobra.Command, path string, body map[string]interface{}) error {
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := c.Post(path, body)
	if err != nil {
		return licenceError(err)
	}
	var answer struct {
		Data struct {
			Message  string `json:"message"`
			Headline string `json:"headline"`
		} `json:"data"`
	}
	if err := json.Unmarshal(data, &answer); err != nil || answer.Data.Message == "" {
		return systemMalformed(cmd.CommandPath(), errors.New("no data.message"))
	}
	if err := render(data); err != nil {
		return err
	}
	output.Success("%s %s", answer.Data.Message, answer.Data.Headline)
	return nil
}

var systemLicenceCmd = &cobra.Command{
	Use:   "licence",
	Short: "This install's signed licence",
	Long: "Account › Licence. The install asks my.prosper202.com for its licence by itself, from the cron\n" +
		"job, or the partner company that hosts it when that company issued the licence it holds;\n" +
		"`install` is for a server that cannot reach them. These work on an install whose licence ran\n" +
		"out. Clicks, conversions and redirects never depend on the licence.\n\n" + systemSettingsNeeds + ".",
}

var systemLicenceShowCmd = &cobra.Command{
	Use:   "show",
	Short: "Whether this install is licensed, until when",
	Long: "state is one of licensed, grace (ran out, still works until works_until), expired, revoked,\n" +
		"not_this_install, refused, none, unreadable, or unavailable (this version does not use signed\n" +
		"licences yet). what_to_do says the next step. install_id and tracking_domain are what a licence\n" +
		"for this install names. Times are unix seconds.\n\n" + systemSettingsNeeds + ", and system:read.",
	Example: "  p202 system licence show --json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("system/licence", nil)
		if err != nil {
			return licenceError(err)
		}
		return render(data)
	},
}

var systemLicenceInstallCmd = &cobra.Command{
	Use:   "install --file <licence.json>",
	Short: "Install a licence file on an offline server",
	Long: "Sends the licence file as it is. The server checks its signature, that it is for this install and\n" +
		"tracking domain, and that it is newer than the one installed, and changes nothing otherwise.\n" +
		"Cannot be staged. " + systemSettingsNeeds + ", and system:write.",
	Example: "  p202 system licence install --file licence.json\n  p202 system licence install --file - < licence.json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := refuseStagedSystem(cmd); err != nil {
			return err
		}
		name, _ := cmd.Flags().GetString("file")
		file, err := readLicenceFile(name)
		if err != nil {
			return err
		}
		return postLicence(cmd, "system/licence", file)
	},
}

var systemLicenceRenewCmd = &cobra.Command{
	Use:   "renew",
	Short: "Ask for a new licence now",
	Long: "The server asks with its own ClickServer API key, or with the licence it holds when a partner\n" +
		"company issued that, as the cron job does by itself. When no new licence comes, the one\n" +
		"installed stays as it is.\n" +
		"Cannot be staged. " + systemSettingsNeeds + ", and system:write.",
	Example: "  p202 system licence renew",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := refuseStagedSystem(cmd); err != nil {
			return err
		}
		return postLicence(cmd, "system/licence/renew", map[string]interface{}{})
	},
}

func init() {
	systemLicenceInstallCmd.Flags().StringP("file", "f", "", "The licence file (JSON); - reads piped stdin")
	systemLicenceCmd.AddCommand(systemLicenceShowCmd, systemLicenceInstallCmd, systemLicenceRenewCmd)
	systemCmd.AddCommand(systemLicenceCmd)
}
