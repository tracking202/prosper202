package cmd

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// What support asks about an install, over GET /system/diagnostics: the file
// Account › Settings downloads.

var systemDiagnosticsCmd = &cobra.Command{
	Use:   "diagnostics",
	Short: "A file for a support ticket: versions, cron, recent errors",
	Long: "Prints what support asks about this install, as JSON to save and attach to a ticket: the versions\n" +
		"of Prosper202, PHP and the database, PHP's extensions and limits, the installer's checks, when the\n" +
		"cron job last ran, the age of the GeoIP database, the tracking domain, tables that are missing, and\n" +
		"the last 20 database errors.\n\n" +
		"It holds no passwords, keys, tokens, clicks, visitors, sales or campaigns, and nobody's IP or email\n" +
		"address; the errors have the values taken out. It does name your tracking domain. Read it before\n" +
		"you send it. Nothing is sent anywhere by this command.\n\n" +
		"A part that could not be read is null and named under could_not_read. With --json the file is the\n" +
		"`data` field.\n\n" +
		systemSettingsNeeds + ", and system:read.",
	Example: "  p202 system diagnostics > prosper202-diagnostics.json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("system/diagnostics", nil)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 {
				return withHint(err, "This server makes no diagnostics file: upgrade Prosper202 to 1.9.84 or later. `p202 system info` says some of the same.")
			}
			return systemAdminError(err)
		}
		// The file is the answer without its envelope, also when an agent runs p202.
		if (jsonOutput || ndjsonOutput) && !strings.HasPrefix(outputSource, sourceAgent) {
			return render(data)
		}
		var answer struct {
			Data json.RawMessage `json:"data"`
		}
		if err := json.Unmarshal(data, &answer); err != nil {
			return systemMalformed("Diagnostics", err)
		}
		var said struct {
			About  *json.RawMessage `json:"about"`
			Unread []string         `json:"could_not_read"`
		}
		if err := json.Unmarshal(answer.Data, &said); err != nil || said.About == nil {
			return systemMalformed("Diagnostics", errors.New("no diagnostics in it"))
		}
		var file bytes.Buffer
		if err := json.Indent(&file, answer.Data, "", "  "); err != nil {
			return systemMalformed("Diagnostics", err)
		}
		fmt.Println(file.String())
		if len(said.Unread) > 0 && !quietOutput {
			fmt.Fprintln(os.Stderr, "Note: not read: "+strings.Join(said.Unread, ", ")+". The server's PHP error log says why; send the file all the same.")
		}
		return nil
	},
}

func init() {
	systemCmd.AddCommand(systemDiagnosticsCmd)
}
