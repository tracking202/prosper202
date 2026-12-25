package cmd

import (
	"encoding/json"
	"fmt"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// touchedByParams are what --touched-by can name, and the request's
// parameter for each.
var touchedByParams = map[string]string{"ppc_account": "ppc_account_id", "ppc_network": "ppc_network_id"}

// touchedByParam reads --touched-by, KIND:ID.
func touchedByParam(v string) (param, id string, err error) {
	kind, id, found := strings.Cut(strings.TrimSpace(v), ":")
	param, known := touchedByParams[strings.ReplaceAll(strings.ToLower(kind), "-", "_")]
	if !found || !known || !positiveIntPattern.MatchString(id) {
		return "", "", validationError("invalid --touched-by %q: ppc_account:<id> (a traffic source account) or ppc_network:<id> (a traffic source)", v).
			WithHint("Find the id with `p202 ppc-account list` or `p202 ppc-network list`, e.g. --touched-by ppc_account:3.")
	}
	return param, id, nil
}

var attrJourneysListCmd = &cobra.Command{
	Use:   "list",
	Short: "List conversions by journey, newest first: --touched-by keeps those a traffic source had a click in",
	Long: `Lists the conversions in the range with the shape of each one's journey, newest first.

--touched-by ppc_account:<id> (a traffic source account) or ppc_network:<id> (a traffic source)
keeps the conversions with a click from it anywhere in the journey, not only the converting one.
source_touches is how many of the journey's clicks were its, and source_converted says whether the
converting click was.

amount is what the conversion counts for, net of its reversals, in the row's currency. Read one journey's clicks and each
model's credit with ` + "`p202 attribution journey <conv_id>`" + `.

Without a range it reads the last 30 days; --period alltime reads them all.`,
	Example: `  p202 attribution journeys list --touched-by ppc_account:3 --limit 5
  p202 attribution journeys list --touched-by ppc_network:2 --period alltime --limit 5`,
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		if cmd.Flags().Changed("touched-by") {
			v, _ := cmd.Flags().GetString("touched-by")
			param, id, err := touchedByParam(v)
			if err != nil {
				return err
			}
			params[param] = id
		}
		limit, _ := cmd.Flags().GetInt("limit")
		if limit < 1 || limit > 500 {
			return validationError("invalid --limit %d; 1 to 500", limit)
		}
		params["limit"] = strconv.Itoa(limit)
		offset, _ := cmd.Flags().GetInt("offset")
		if offset < 0 {
			return validationError("invalid --offset %d: a whole number, 0 or more", offset)
		}
		if offset > 0 {
			params["offset"] = strconv.Itoa(offset)
		}
		if err := attributionRangeParams(cmd, params); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("attribution/journeys", params)
		if err != nil {
			var apiErr *api.APIError
			if asAPIError(err, &apiErr) && apiErr.Status == 404 {
				return withHint(err, "This server cannot list journeys (1.9.83 and later). Upgrade it, or read them one at a time: `p202 conversion list`, then `p202 attribution journey <conv_id>` for each.")
			}
			return err
		}
		if err := render(data); err != nil {
			return err
		}
		notePagedRows(cmd, data)
		noteForPeople(cmd, defaultRangeNote(data, params, limit))
		return nil
	},
}

// defaultRangeNote says a short answer covers only the default 30 days.
func defaultRangeNote(data []byte, params map[string]string, limit int) string {
	if params["period"] != "" || params["time_from"] != "" || params["offset"] != "" {
		return ""
	}
	var resp struct {
		Data []json.RawMessage `json:"data"`
	}
	if json.Unmarshal(data, &resp) != nil || len(resp.Data) >= limit {
		return ""
	}
	return fmt.Sprintf("Note: %d in the last 30 days; --period alltime looks further back.", len(resp.Data))
}

func init() {
	f := attrJourneysListCmd.Flags()
	f.String("touched-by", "", "Only conversions with a click from this source: ppc_account:<id> (from `p202 ppc-account list`) or ppc_network:<id> (from `p202 ppc-network list`)")
	f.Int("limit", 50, "Conversions, 1-500")
	f.Int("offset", 0, "Conversions to skip")
	registerAttributionRangeFlags(attrJourneysListCmd)
	attrJourneysCmd.AddCommand(attrJourneysListCmd)
}
