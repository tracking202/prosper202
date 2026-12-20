package cmd

import (
	"encoding/json"
	"fmt"
	"os"
	"strconv"
	"strings"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

var portableEntities = map[string]string{
	"campaigns":     "campaigns",
	"aff-networks":  "aff-networks",
	"ppc-networks":  "ppc-networks",
	"ppc-accounts":  "ppc-accounts",
	"rotators":      "rotators",
	"trackers":      "trackers",
	"landing-pages": "landing-pages",
	"text-ads":      "text-ads",
}

var exportCmd = &cobra.Command{
	Use:   "export <entity|all>",
	Short: "Export entities to JSON",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}

		target := args[0]
		var payload interface{}

		if target == "all" {
			out := map[string]interface{}{}
			for entityName, endpoint := range portableEntities {
				rows, err := fetchAllRows(c, endpoint)
				if err != nil {
					return fmt.Errorf("export %s failed: %w", entityName, err)
				}
				out[entityName] = rows
			}
			payload = out
		} else {
			endpoint, ok := portableEntities[target]
			if !ok {
				return validationError("unsupported entity %q (supported: all, %s)", target, strings.Join(sortedPortableEntities(), ", ")).WithHint("Pass one of those as the first argument; `all` exports every entity.")
			}
			rows, err := fetchAllRows(c, endpoint)
			if err != nil {
				return err
			}
			payload = map[string]interface{}{
				"entity": target,
				"data":   rows,
			}
		}

		encoded, err := json.Marshal(payload)
		if err != nil {
			return err
		}

		outputPath, _ := cmd.Flags().GetString("output")
		if outputPath != "" {
			pretty, err := json.MarshalIndent(payload, "", "  ")
			if err != nil {
				return err
			}
			pretty = append(pretty, '\n')
			if err := os.WriteFile(outputPath, pretty, 0600); err != nil {
				return err
			}
			output.Success("Export written to %s", outputPath)
			return nil
		}

		return render(encoded)
	},
}

func fetchAllRows(c *api.Client, endpoint string) ([]map[string]interface{}, error) {
	return fetchLookupRows(c, endpoint, nil)
}

// Background lookups for a report, export or comparison must not
// initialize missing public IDs as a side effect of reading the rows.
func lookupGet(c *api.Client) func(string, map[string]string) ([]byte, error) {
	return func(path string, params map[string]string) ([]byte, error) {
		return c.GetWithHeaders(path, params, map[string]string{"X-P202-Skip-Initialization": "1"})
	}
}

func fetchLookupRows(c *api.Client, endpoint string, params map[string]string) ([]map[string]interface{}, error) {
	rows, _, err := fetchPagesWith(lookupGet(c), endpoint, params, 100)
	return rows, err
}

func fetchAllRowsWithParams(c *api.Client, endpoint string, baseParams map[string]string) ([]map[string]interface{}, error) {
	return fetchAllRowsPaged(c, endpoint, baseParams, 100)
}

// fetchAllRowsPaged is fetchAllRowsWithParams with the page size to request.
func fetchAllRowsPaged(c *api.Client, endpoint string, baseParams map[string]string, pageSize int) ([]map[string]interface{}, error) {
	rows, _, err := fetchAllPages(c, endpoint, baseParams, pageSize)
	return rows, err
}

// fetchAllRowsMasked is fetchAllRowsWithParams that also says whether the
// server masked the rows (`"masked": true`: a click's or conversion's money
// hidden from a role without access_to_campaign_data). A caller that rebuilds
// the answer from the rows carries the flag (listEnvelope), or --ndjson rows
// and the table's note lose it and the nulls read as zeros.
func fetchAllRowsMasked(c *api.Client, endpoint string, baseParams map[string]string) ([]map[string]interface{}, bool, error) {
	return fetchAllPages(c, endpoint, baseParams, 100)
}

// listEnvelope is a list's answer rebuilt from every page: the rows, a
// pagination that says they are all of them, and the masked flag.
func listEnvelope(rows []map[string]interface{}, masked bool) map[string]interface{} {
	env := map[string]interface{}{
		"data": rows,
		"pagination": map[string]interface{}{
			"total":  len(rows),
			"limit":  len(rows),
			"offset": 0,
		},
	}
	if masked {
		env["masked"] = true
	}
	return env
}

// fetchAllPages reads every page of endpoint, and whether any was masked.
func fetchAllPages(c *api.Client, endpoint string, baseParams map[string]string, pageSize int) ([]map[string]interface{}, bool, error) {
	return fetchPagesWith(c.Get, endpoint, baseParams, pageSize)
}

func fetchPagesWith(get func(string, map[string]string) ([]byte, error), endpoint string, baseParams map[string]string, pageSize int) ([]map[string]interface{}, bool, error) {
	const maxPages = 10000

	offset := 0
	all := make([]map[string]interface{}, 0)
	seenKeys := map[string]struct{}{}
	masked := false
	// remain is whether the last page read said rows remain after it.
	remain := false

	for page := 0; page < maxPages; page++ {
		params := map[string]string{
			"limit":  strconv.Itoa(pageSize),
			"offset": strconv.Itoa(offset),
		}
		for key, value := range baseParams {
			if value == "" {
				continue
			}
			params[key] = value
		}
		data, err := get(endpoint, params)
		if err != nil {
			return nil, false, err
		}
		// The report rows paged here are summed or compared by every caller
		// (list --stats, analytics --split-at); hidden figures are not zeros.
		if strings.HasPrefix(endpoint, "reports/") {
			if err := refuseMaskedFigures(data, "This command"); err != nil {
				return nil, false, err
			}
		}
		if maskedFigures(data) {
			masked = true
		}
		rows, err := parseDataArray(data)
		if err != nil {
			return nil, false, err
		}
		pg := extractPaginationInfo(data)
		if len(rows) == 0 {
			if pg.hasTruncated && pg.truncated {
				return nil, false, withHint(fmt.Errorf("pagination stalled for %s: the page at offset %d is empty but says rows remain (truncated)", endpoint, offset), "The server contradicts itself; retry, and if it persists check the API version with `p202 system version` and the server logs.")
			}
			break
		}

		added := 0
		for _, row := range rows {
			key := rowDedupeKey(endpoint, row)
			if _, exists := seenKeys[key]; exists {
				continue
			}
			seenKeys[key] = struct{}{}
			all = append(all, row)
			added++
		}

		step := pageSize
		if pg.hasLimit && pg.limit > 0 {
			step = pg.limit
		}
		if step <= 0 {
			return nil, false, withHint(fmt.Errorf("pagination stalled for %s: invalid page size at offset %d", endpoint, offset), "The server returned an unusable page; retry, and if it persists check the API version with `p202 system version` and the server logs.")
		}

		// `truncated` says whether rows remain after the page; a server from before it says nothing, and the total
		// or a short page decides.
		switch {
		case pg.hasTruncated && !pg.truncated:
			return all, masked, nil
		case pg.hasTruncated:
			// Rows remain: the next page starts after the rows this one held, whatever its length.
			step = len(rows)
		case pg.hasTotal && len(all) >= pg.total:
			return all, masked, nil
		case !pg.hasTotal && len(rows) < step:
			return all, masked, nil
		}

		if added == 0 {
			return nil, false, withHint(fmt.Errorf("pagination stalled for %s: page at offset %d contained no new rows", endpoint, offset), "The server keeps returning the same page; retry, and if it persists check the API version with `p202 system version` and the server logs.")
		}

		reportedOffset := offset
		if pg.hasOffset {
			reportedOffset = pg.offset
		}
		nextOffset := reportedOffset + step
		if nextOffset <= offset {
			return nil, false, withHint(fmt.Errorf("pagination stalled for %s: next offset %d did not advance from %d", endpoint, nextOffset, offset), "The server's pagination cursor did not advance; retry, and if it persists check the API version with `p202 system version` and the server logs.")
		}

		offset = nextOffset
		if !pg.hasTruncated {
			pageSize = step
		}
		remain = pg.hasTruncated
	}
	if remain {
		return nil, false, withHint(fmt.Errorf("%s has more than %d pages: the server still says rows remain at offset %d", endpoint, maxPages, offset), "Narrow the read with the command's filters or a shorter window, so every row fits.")
	}

	return all, masked, nil
}

type paginationInfo struct {
	total        int
	limit        int
	offset       int
	hasTotal     bool
	hasLimit     bool
	hasOffset    bool
	truncated    bool
	hasTruncated bool
}

func extractPaginationInfo(data []byte) paginationInfo {
	var payload map[string]interface{}
	if err := json.Unmarshal(data, &payload); err != nil {
		return paginationInfo{}
	}
	info := paginationInfo{}
	if t, ok := payload["truncated"].(bool); ok {
		info.truncated = t
		info.hasTruncated = true
	}
	rawPagination, ok := payload["pagination"].(map[string]interface{})
	if !ok {
		if v, ok := intValue(payload["offset"]); ok {
			info.offset = v
			info.hasOffset = true
		}
		return info
	}

	if v, ok := intValue(rawPagination["total"]); ok {
		info.total = v
		info.hasTotal = true
	}
	if v, ok := intValue(rawPagination["limit"]); ok {
		info.limit = v
		info.hasLimit = true
	}
	if v, ok := intValue(rawPagination["offset"]); ok {
		info.offset = v
		info.hasOffset = true
	}

	return info
}

func intValue(raw interface{}) (int, bool) {
	switch v := raw.(type) {
	case nil:
		return 0, false
	case int:
		return v, true
	case int64:
		return int(v), true
	case float64:
		return int(v), true
	case float32:
		return int(v), true
	case json.Number:
		parsed, err := v.Int64()
		if err != nil {
			return 0, false
		}
		return int(parsed), true
	case string:
		trimmed := strings.TrimSpace(v)
		if trimmed == "" {
			return 0, false
		}
		parsed, err := strconv.Atoi(trimmed)
		if err != nil {
			return 0, false
		}
		return parsed, true
	default:
		return 0, false
	}
}

// pagedRowIDFields names the id column of paged endpoints that are not sync
// entities, so --all recognises a row it already has by its id rather than
// by its whole JSON: a customer whose revenue changed between two pages is
// still one customer.
var pagedRowIDFields = map[string][]string{
	"ltv/customers": {"customer_id"},
}

func rowDedupeKey(endpoint string, row map[string]interface{}) string {
	candidateFields := []string{"id", "public_id"}
	if fields, exists := syncEntityIDFields[endpoint]; exists {
		candidateFields = append(candidateFields, fields...)
	}
	candidateFields = append(candidateFields, pagedRowIDFields[endpoint]...)
	for _, field := range candidateFields {
		if val := scalarString(row[field]); val != "" {
			return field + ":" + val
		}
	}

	encoded, err := json.Marshal(row)
	if err != nil {
		return fmt.Sprintf("%v", row)
	}
	return "json:" + string(encoded)
}

func init() {
	exportCmd.Flags().StringP("output", "O", "", "Output file path (-O; -o is reserved for --offset)")
	rootCmd.AddCommand(exportCmd)
}
