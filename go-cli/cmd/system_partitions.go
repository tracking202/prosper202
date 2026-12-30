package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// The tables a new install partitions that are in one piece on this one, over
// GET /system/partitions. The command only reads: the operator runs the SQL
// it prints, since partitioning a table holds its clicks back.

type partitionsAnswer struct {
	Data struct {
		State         string                   `json:"state"`
		Unpartitioned []map[string]interface{} `json:"unpartitioned"`
		Notice        *string                  `json:"notice"`
		SQL           *string                  `json:"sql"`
	} `json:"data"`
}

func partitionsError(err error) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == 404 {
		return withHint(err, "This server does not report its partitions: upgrade Prosper202 to 1.9.80 or later.")
	}
	return err
}

var systemPartitionsCmd = &cobra.Command{
	Use:   "partitions",
	Short: "Large tables not partitioned here, and the SQL to partition them",
	Long: "A new install partitions the click and report tables, 202_clicks and 202_dataengine, by week.\n" +
		"An install made on MySQL 8 before 1.9.80 has them in one piece; tracking and reports work the\n" +
		"same. The other tables are in one piece by design. Lists those of the two that are, with the\n" +
		"server's estimate of their rows and size. state is partitioned (nothing to do), unpartitioned,\n" +
		"or unsupported (this server cannot partition).\n\n" +
		"--sql prints the SQL that partitions them, for the mysql client. This command runs none of it:\n" +
		"each statement copies its table, and clicks wait while it does. The SQL's first lines say how\n" +
		"long that takes and how much disk it needs. With --json the SQL is the `sql` field.\n\n" +
		systemSettingsNeeds + ", and system:read.",
	Example: "  p202 system partitions\n  p202 system partitions --sql > partitions.sql",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		withSQL, _ := cmd.Flags().GetBool("sql")
		params := map[string]string{}
		if withSQL {
			params["sql"] = "1"
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("system/partitions", params)
		if err != nil {
			return partitionsError(err)
		}
		// The SQL goes to a file for the mysql client: JSON chosen only because
		// an agent runs p202 would not run there.
		if (jsonOutput || ndjsonOutput) && (!withSQL || !strings.HasPrefix(outputSource, sourceAgent)) {
			return render(data)
		}
		var answer partitionsAnswer
		if err := json.Unmarshal(data, &answer); err != nil {
			return systemMalformed("Partitions", err)
		}
		if answer.Data.State == "" || answer.Data.Unpartitioned == nil {
			return systemMalformed("Partitions", errors.New("no state or no list of tables"))
		}
		if withSQL && answer.Data.SQL != nil {
			fmt.Print(*answer.Data.SQL)
			return nil
		}
		said := map[string]string{
			"partitioned": "Every table a new install partitions is partitioned here.",
			"unsupported": "This database server cannot partition tables, so none are. Tracking and reports work the same.",
		}[answer.Data.State]
		switch {
		case withSQL && said == "":
			return systemMalformed("Partitions", errors.New("no SQL for the tables it lists"))
		case withSQL:
			fmt.Println("-- " + said) // a file for the mysql client, with nothing to run
			return nil
		case said != "":
			fmt.Println(said)
			return nil
		}
		rows, err := json.Marshal(map[string]interface{}{"data": answer.Data.Unpartitioned})
		if err != nil {
			return fmt.Errorf("encoding the tables: %w", err)
		}
		if err := render(rows); err != nil {
			return err
		}
		if answer.Data.Notice != nil && !quietOutput {
			fmt.Fprintln(os.Stderr, "Note: "+*answer.Data.Notice+" `p202 system partitions --sql` prints the SQL and what it costs.")
		}
		return nil
	},
}

func init() {
	systemPartitionsCmd.Flags().Bool("sql", false, "Print the SQL that partitions them, for the mysql client (nothing is run)")
	systemCmd.AddCommand(systemPartitionsCmd)
}
