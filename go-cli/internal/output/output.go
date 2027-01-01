package output

import (
	"bytes"
	"encoding/csv"
	"encoding/json"
	"fmt"
	"os"
	"sort"
	"strconv"
	"strings"
	"text/tabwriter"
)

// Opts controls how a response is rendered. The zero value renders a human
// table to stdout; flags select JSON/CSV/quiet/ndjson and column shaping.
type Opts struct {
	JSON         bool
	CSV          bool
	Quiet        bool     // id-only: one id per line, no header (for scripting)
	NDJSON       bool     // newline-delimited JSON, one row per line
	Wide         bool     // show all columns (no width cap)
	RawHeaders   bool     // keep raw API keys as headers instead of friendly names
	Fields       []string // explicit column selection (in order)
	Compact      bool     // JSON on one line, HTML characters unescaped (for agents)
	ExactNumbers bool     // preserve the digits of JSON integers such as click IDs
	NoAll        bool     // the command has no --all that reads every page, so none is offered
	// Kinds are the columns whose name does not say what they count: a pivot's
	// values, a forecast's bounds. The rest are read by KindOf.
	Kinds map[string]Kind
}

func (o Opts) kindOf(field string) Kind {
	if k, ok := o.Kinds[field]; ok {
		return k
	}
	return KindOf(field)
}

// friendlyHeaders maps raw API field names to human-readable column headers.
var friendlyHeaders = map[string]string{
	"total_clicks":         "Clicks",
	"total_click_throughs": "Clickthroughs",
	"total_leads":          "Conversions",
	"total_income":         "Revenue",
	"total_cost":           "Cost",
	"total_net":            "Profit",
	"roi":                  "ROI %",
	"epc":                  "EPC",
	"cpa":                  "CPA",
	"avg_cpc":              "Avg CPC",
	"conv_rate":            "Conv %",
	"click_conv_rate":      "Conv % of clicks",
	"breakeven_cpc":        "Breakeven CPC",
	"margin":               "Margin",
	"payout_net":           "Profit at payout",
	"unique_visitors":      "Visitors",
	"identified_visitors":  "Identified visitors",
	"unidentified_clicks":  "Unidentified clicks",
	"total_conversions":    "Recorded conversions",
	"total_refunds":        "Refunds",
	"total_refund_amount":  "Refunded",
	"refund_rate":          "Refund %",
	"other_currencies":     "Other currencies",
}

// metricOrder is the fixed business sequence for metric columns so the row
// label stays left and numbers read in a consistent order across commands.
var metricOrder = []string{
	"window", "period", "group_name", "geo", "device", "name", "keyword",
	"total_clicks", "total_click_throughs", "total_leads", "conv_rate", "click_conv_rate",
	"total_income", "total_cost", "total_net", "roi", "epc", "cpa", "avg_cpc",
	"unique_visitors", "identified_visitors", "unidentified_clicks", "total_conversions", "total_refunds", "total_refund_amount", "refund_rate",
	"payout_net", "breakeven_cpc", "margin", "verdict", "bucket", "reason",
	"matched_rule", "status", "destination", "criteria",
}

const maxColWidth = 42 // cap wide columns unless --wide

// Render outputs API response data as either raw JSON or a formatted table.
// Retained for the many existing call sites; delegates to RenderWith.
func Render(data []byte, jsonMode bool) error {
	return RenderWith(data, Opts{JSON: jsonMode})
}

// RenderCSV outputs API response data as CSV. Retained for call sites.
func RenderCSV(data []byte) error {
	return RenderWith(data, Opts{CSV: true})
}

// RenderWith renders data according to opts. Its error is a row --ndjson could not encode, with nothing printed.
func RenderWith(data []byte, opts Opts) error {
	if opts.Quiet {
		renderQuiet(data)
		return nil
	}
	if opts.NDJSON {
		return renderNDJSON(data, opts.ExactNumbers)
	}
	if opts.JSON {
		renderJSON(data, opts.Compact, opts.ExactNumbers)
		return nil
	}
	if opts.CSV {
		renderCSVData(data, opts)
		noteMasked(data)
		noteSpendLedger(data)
		return nil
	}

	var parsed interface{}
	if err := decodeOutput(data, &parsed, opts.ExactNumbers); err != nil {
		_, _ = os.Stdout.Write(data)
		fmt.Println()
		return nil
	}
	defer noteSpendLedger(data)
	defer noteMasked(data)

	switch v := parsed.(type) {
	case []interface{}:
		renderTable(v, opts)
	case map[string]interface{}:
		if items, ok := v["data"].([]interface{}); ok {
			renderTable(items, opts)
			if pg, ok := v["pagination"].(map[string]interface{}); ok {
				renderPagination(pg, v["truncated"], len(items), !opts.NoAll)
			}
		} else if inner, ok := v["data"].(map[string]interface{}); ok {
			renderObject(inner)
		} else {
			renderObject(v)
		}
	default:
		fmt.Println(string(data))
	}
	return nil
}

// MaskedNote is what a human view prints, on stderr, under an answer the
// server masked: a role without access_to_campaign_data reads reports,
// clicks and conversions with the absolute clicks, leads and money null
// (`"masked": true`), which a table shows as blank cells. JSON and NDJSON
// carry the flag themselves and keep stderr for errors.
const MaskedNote = "Note: this account's role does not have the access_to_campaign_data permission, so clicks, leads and money are hidden (blank); the ratios are shown."

func noteMasked(data []byte) {
	var top struct {
		Masked bool `json:"masked"`
	}
	if json.Unmarshal(data, &top) == nil && top.Masked {
		fmt.Fprintln(os.Stderr, MaskedNote)
	}
}

// noteSpendLedger prints, on stderr under a human view, what a report whose
// cost read the spend ledger says beside its figures (`spend_ledger`): how
// far the spend data reaches and the spend no click carries. A table shows
// only the rows, and ROI quoted from it must say how far its cost reaches.
func noteSpendLedger(data []byte) {
	var top struct {
		SpendLedger *struct {
			Note        string `json:"note"`
			Unallocated struct {
				TotalCost *json.Number `json:"total_cost"`
			} `json:"unallocated"`
		} `json:"spend_ledger"`
	}
	if json.Unmarshal(data, &top) != nil || top.SpendLedger == nil || top.SpendLedger.Note == "" {
		return
	}
	line := "Note: " + top.SpendLedger.Note
	if c := top.SpendLedger.Unallocated.TotalCost; c != nil && c.String() != "0" {
		line += " Spend no click carries (unallocated, in no row): " + c.String() + "."
	}
	fmt.Fprintln(os.Stderr, line)
}

func decodeOutput(data []byte, dst *interface{}, exactNumbers bool) error {
	if !exactNumbers || !json.Valid(data) {
		return json.Unmarshal(data, dst)
	}
	decoder := json.NewDecoder(bytes.NewReader(data))
	decoder.UseNumber()
	return decoder.Decode(dst)
}

func renderJSON(data []byte, compact, exactNumbers bool) {
	if compact && !exactNumbers {
		if out, ok := canonicalCompact(data); ok {
			writeJSON(out)
			return
		}
	}
	var parsed interface{}
	if decodeOutput(data, &parsed, exactNumbers) == nil {
		if compact {
			renderCompactJSON(data, parsed)
			return
		}
		pretty, err := json.MarshalIndent(parsed, "", "  ")
		if err != nil {
			fmt.Fprintln(os.Stderr, "Error formatting JSON:", err)
			writeJSON(data)
			return
		}
		writeJSON(append(pretty, '\n'))
		return
	}
	writeJSON(append(bytes.Clone(data), '\n'))
}

// jsonFilter changes a JSON answer on its way out (SetJSONFilter).
var jsonFilter func([]byte) []byte

// SetJSONFilter has every JSON answer pass through fn before it is printed;
// nil prints it as it is, the default.
func SetJSONFilter(fn func([]byte) []byte) { jsonFilter = fn }

func writeJSON(data []byte) {
	if jsonFilter != nil {
		data = jsonFilter(data)
	}
	// A closed stdout (piping to `head`) is not actionable here.
	_, _ = os.Stdout.Write(data)
}

// renderCompactJSON prints parsed as one line. It decodes and sorts exactly
// as the pretty form does; only whitespace and HTML escaping differ, since an
// agent reads the bytes and \u0026 in every URL costs tokens.
func renderCompactJSON(data []byte, parsed interface{}) {
	var buf bytes.Buffer
	enc := json.NewEncoder(&buf)
	enc.SetEscapeHTML(false)
	if err := enc.Encode(parsed); err != nil {
		fmt.Fprintln(os.Stderr, "Error formatting JSON:", err)
		writeJSON(data)
		return
	}
	writeJSON(buf.Bytes())
}

// renderQuiet prints one id per row (no header) for scripting pipelines.
func renderQuiet(data []byte) {
	for _, obj := range rowsOf(data, true) {
		if id := idOf(obj); id != "" {
			fmt.Println(id)
		}
	}
}

// renderNDJSON prints one compact JSON object per row, or nothing and the error when a row cannot be encoded.
func renderNDJSON(data []byte, exactNumbers bool) error {
	// A masked answer's flag sits beside its rows; each line carries it, so
	// a reader of one line knows its blanks are hidden, not zero. So does a
	// truncated one's: a reader summing the lines knows rows remain.
	var top struct {
		Masked bool `json:"masked"`
		// Raw: a `truncated` that is a count elsewhere must not unread masked.
		Truncated json.RawMessage `json:"truncated"`
	}
	parsed := json.Unmarshal(data, &top) == nil
	masked := parsed && top.Masked
	truncated := parsed && string(top.Truncated) == "true"
	lines, err := ndjsonLines(rowsOf(data, exactNumbers), masked, truncated)
	if err != nil {
		return err
	}
	// A closed stdout (piping to `head`) is not actionable here.
	_, _ = os.Stdout.Write(lines)
	return nil
}

// ndjsonLines encodes each row as one line, stamped with its answer's masked and truncated flags.
func ndjsonLines(rows []map[string]interface{}, masked, truncated bool) ([]byte, error) {
	var lines bytes.Buffer
	for i, obj := range rows {
		if masked {
			obj["masked"] = true
		}
		if truncated {
			obj["truncated"] = true
		}
		b, err := json.Marshal(obj)
		if err != nil {
			return nil, &encodeError{row: i + 1, err: err}
		}
		lines.Write(b)
		lines.WriteByte('\n')
	}
	return lines.Bytes(), nil
}

// encodeError is a row that could not be encoded as JSON: the server's failure (exit 4), with its next step.
type encodeError struct {
	row int
	err error
}

func (e *encodeError) Error() string {
	return fmt.Sprintf("row %d could not be encoded as JSON (%v)", e.row, e.err)
}

func (e *encodeError) Unwrap() error { return e.err }

// CategoryName and HintText are what the CLI reads an error's category and hint through (api.ErrorCategory, api.HintFor).
func (e *encodeError) CategoryName() string { return "server" }

func (e *encodeError) HintText() string {
	return "JSON carries only finite numbers, and a figure in that row is out of range. Run the same command with --json to read the answer as the server sent it, and check the server with `p202 system health`."
}

// rowsOf extracts the list of row objects from any of the response shapes.
func rowsOf(data []byte, exactNumbers bool) []map[string]interface{} {
	var parsed interface{}
	if decodeOutput(data, &parsed, exactNumbers) != nil {
		return nil
	}
	var items []interface{}
	switch v := parsed.(type) {
	case []interface{}:
		items = v
	case map[string]interface{}:
		if arr, ok := v["data"].([]interface{}); ok {
			items = arr
		} else if inner, ok := v["data"].(map[string]interface{}); ok {
			return []map[string]interface{}{inner}
		} else {
			return []map[string]interface{}{v}
		}
	}
	out := make([]map[string]interface{}, 0, len(items))
	for _, it := range items {
		if obj, ok := it.(map[string]interface{}); ok {
			out = append(out, obj)
		}
	}
	return out
}

// idOf returns the best identifier field for a row (id, or a known primary key).
func idOf(obj map[string]interface{}) string {
	// The row's OWN key must come before any key that appears on it as a
	// reference, or quiet mode prints a foreign key and scripts feed the
	// wrong entity's id to get/delete. The order is a topological sort of the
	// API's row shapes (docs/openapi.yaml): conversions carry click_id;
	// clicks carry campaign, account, landing-page, rotator and rule ids;
	// trackers carry campaign, account, text-ad, landing-page and rotator
	// ids; text ads and landing pages carry aff_campaign_id; campaigns carry
	// aff_network_id; accounts carry ppc_network_id; snapshots and exports
	// carry model_id; subscriptions carry customer_id; webhook deliveries
	// carry webhook_id, and customer_id precedes company_id because an LTV
	// customer row carries the company it belongs to. A goal outcome carries
	// goal_id, and SKAN encodings, app notifications, conversions and app
	// report groups carry it as a reference, so goal_id sits after every key
	// those rows own and outcome_id ahead of it. user_id is last because it
	// is a foreign key on almost every row.
	// TestRenderQuietPrefersTheRowsOwnPrimaryKeyOverUserId pins one row per
	// shape, including the nullable-foreign-key case.
	for _, k := range []string{"id", "conv_id", "outcome_id", "click_id", "tracker_id", "text_ad_id",
		"landing_page_id", "aff_campaign_id", "ppc_account_id", "aff_network_id",
		"ppc_network_id", "rule_id", "rotator_id", "event_id", "encoding_id",
		"postback_id", "registration_id", "snapshot_id", "export_id", "model_id", "delivery_id",
		"webhook_id", "integration_id", "field_id", "alias_id", "subscription_id",
		"customer_id", "company_id", "product_id", "goal_id", "user_id"} {
		// Presence is not enough: a nullable foreign key (a customer with no
		// company) is present with a nil value, and returning its empty
		// string here both shadows the row's real key and makes renderQuiet
		// drop the row entirely.
		if v, ok := obj[k]; ok {
			if id := formatValue(v); id != "" {
				return id
			}
		}
	}
	return ""
}

// Success prints a success message for void operations (delete, etc) to stderr
// so it does not corrupt piped data on stdout.
func Success(format string, args ...interface{}) {
	fmt.Fprintf(os.Stderr, format+"\n", args...)
}

// orderColumns returns the display column order: id first, then the configured
// business sequence for known fields, then remaining keys alphabetically.
func orderColumns(keys []string, opts Opts) []string {
	if len(opts.Fields) > 0 {
		present := map[string]bool{}
		for _, k := range keys {
			present[k] = true
		}
		out := make([]string, 0, len(opts.Fields))
		for _, f := range opts.Fields {
			if present[f] {
				out = append(out, f)
			}
		}
		return out
	}

	has := map[string]bool{}
	for _, k := range keys {
		has[k] = true
	}
	used := map[string]bool{}
	ordered := make([]string, 0, len(keys))

	if has["id"] {
		ordered = append(ordered, "id")
		used["id"] = true
	}
	for _, k := range metricOrder {
		if has[k] && !used[k] {
			ordered = append(ordered, k)
			used[k] = true
		}
	}
	rest := make([]string, 0)
	for _, k := range keys {
		if !used[k] {
			rest = append(rest, k)
		}
	}
	sort.Strings(rest)
	return append(ordered, rest...)
}

func headerFor(key string, raw bool) string {
	if raw {
		return key
	}
	if h, ok := friendlyHeaders[key]; ok {
		return h
	}
	return key
}

func renderTable(items []interface{}, opts Opts) {
	if len(items) == 0 {
		fmt.Fprintln(os.Stderr, "No results.")
		return
	}

	keySet := map[string]bool{}
	for _, item := range items {
		if obj, ok := item.(map[string]interface{}); ok {
			for k := range obj {
				keySet[k] = true
			}
		}
	}
	keys := make([]string, 0, len(keySet))
	for k := range keySet {
		keys = append(keys, k)
	}
	keys = orderColumns(keys, opts)

	w := tabwriter.NewWriter(os.Stdout, 0, 0, 2, ' ', 0)

	headers := make([]string, len(keys))
	for i, k := range keys {
		headers[i] = truncate(headerFor(k, opts.RawHeaders), opts.Wide)
	}
	fmt.Fprintln(w, strings.Join(headers, "\t"))

	// Separator sized to each column's display width (header vs widest value),
	// so the underline spans the full column instead of just the key length.
	seps := make([]string, len(keys))
	for i, k := range keys {
		width := len([]rune(headers[i]))
		for _, item := range items {
			obj, _ := item.(map[string]interface{})
			cell := truncate(terminalCell(tableCell(obj[k], opts.kindOf(k))), opts.Wide)
			if n := len([]rune(cell)); n > width {
				width = n
			}
		}
		seps[i] = strings.Repeat("-", width)
	}
	fmt.Fprintln(w, strings.Join(seps, "\t"))

	for _, item := range items {
		obj, ok := item.(map[string]interface{})
		if !ok {
			continue
		}
		vals := make([]string, len(keys))
		for i, k := range keys {
			vals[i] = truncate(terminalCell(tableCell(obj[k], opts.kindOf(k))), opts.Wide)
		}
		fmt.Fprintln(w, strings.Join(vals, "\t"))
	}
	// Flushing a table to a closed stdout is not actionable.
	_ = w.Flush()
}

// tableCell is a value as its column shows it, but a list of amounts by
// currency (a row's other_currencies) as "EUR 720.00; 4.00 not recorded",
// which the column's width cut off as JSON before either was said.
func tableCell(v interface{}, kind Kind) string {
	if list, ok := v.([]interface{}); ok && len(list) > 0 {
		parts := make([]string, 0, len(list))
		for _, item := range list {
			o, _ := item.(map[string]interface{})
			code, named := o["currency"]
			amount, ok := o["amount"]
			if !ok {
				amount, ok = o["attributed_revenue"]
			}
			if !named || !ok {
				return trimLongDecimal(formatKind(v, kind))
			}
			shown := trimLongDecimal(formatKind(amount, KindMoney))
			if amount == nil {
				shown = "(hidden)" // from a role that is not shown the money
			}
			if code == nil || code == "" {
				parts = append(parts, shown+" not recorded")
			} else {
				parts = append(parts, formatValue(code)+" "+shown)
			}
		}
		return strings.Join(parts, "; ")
	}
	return trimLongDecimal(formatKind(v, kind))
}

// trimLongDecimal shortens noisy long-decimal numeric strings (e.g. the API's
// "0.288613861" or "-54.807953180") to 4 decimal places for the human table,
// trimming trailing zeros. Non-numeric strings and integers pass through. Only
// applied to the table view; JSON/CSV keep the raw values for machine consumers.
func trimLongDecimal(s string) string {
	dot := strings.IndexByte(s, '.')
	if dot < 0 || len(s)-dot-1 <= 4 {
		return s
	}
	f, err := strconv.ParseFloat(s, 64)
	if err != nil {
		return s
	}
	out := strconv.FormatFloat(f, 'f', 4, 64)
	out = strings.TrimRight(strings.TrimRight(out, "0"), ".")
	if f != 0 && (out == "0" || out == "-0") {
		// Smaller than four decimals show: the value itself, not a zero.
		return strconv.FormatFloat(f, 'f', -1, 64)
	}
	return out
}

// TerminalText is terminalCell for a command that prints an answer's text itself.
func TerminalText(s string) string { return terminalCell(s) }

// terminalCell makes a value safe to print into a human terminal. Report and
// click fields carry visitor-authored text (keywords, geo/device names), and
// a hostile value can smuggle ANSI escape sequences (clear the screen, move
// the cursor, restyle later output) or invisible/bidi characters that make
// the rendered table lie about its contents. Control characters (C0, C1,
// DEL) become spaces; invisible and bidirectional format characters are
// dropped; whitespace runs collapse so tabwriter columns stay intact. Only
// the human table/object views go through this — JSON, NDJSON, CSV, and
// --quiet keep raw values for machine consumers, which must treat them as
// data anyway (docs/cli-agent.md, "Untrusted data in responses").
func terminalCell(s string) string {
	var b strings.Builder
	b.Grow(len(s))
	lastSpace := false
	for _, r := range s {
		switch {
		case r < 0x20 || r == 0x7F || (r >= 0x80 && r <= 0x9F), // C0, DEL, C1
			r == '\t', r == '\n', r == '\r':
			if !lastSpace {
				b.WriteRune(' ')
				lastSpace = true
			}
		case IsInvisible(r):
			// dropped outright
		case r == ' ':
			// Ordinary spaces collapse too. lastSpace was tracked here but
			// never consulted, so a value padded with hundreds of spaces
			// passed through at full width and the column-sizing pass below
			// then squeezed every other column off screen.
			if !lastSpace {
				b.WriteRune(' ')
				lastSpace = true
			}
		default:
			b.WriteRune(r)
			lastSpace = false
		}
	}
	return strings.TrimSpace(b.String())
}

// IsInvisible reports the zero-width, bidirectional, and format
// characters that hide or reorder rendered text (the same ranges the server
// strips at serialization; this guards output from servers that predate
// that, and any field the server does not cover).
func IsInvisible(r rune) bool {
	switch {
	case r == 0x00AD, // soft hyphen
		r >= 0x200B && r <= 0x200F, // zero-width space/joiners, LRM/RLM
		r == 0x2028, r == 0x2029,   // line/paragraph separators
		r >= 0x202A && r <= 0x202E,   // bidi embedding/overrides
		r >= 0x2060 && r <= 0x2064,   // word joiner, invisible operators
		r >= 0x2066 && r <= 0x2069,   // bidi isolates
		r == 0x061C,                  // Arabic letter mark
		r == 0x180E,                  // Mongolian vowel separator
		r >= 0x206A && r <= 0x206F,   // deprecated format controls
		r >= 0xFE00 && r <= 0xFE0F,   // variation selectors
		r >= 0xFFF9 && r <= 0xFFFB,   // interlinear annotation controls
		r == 0xFEFF,                  // BOM / zero-width no-break space
		r >= 0xE0000 && r <= 0xE007F, // tag characters (invisible ASCII)
		r >= 0xE0100 && r <= 0xE01EF: // variation selectors supplement
		return true
	}
	return false
}

func truncate(s string, wide bool) string {
	if wide {
		return s
	}
	r := []rune(s)
	if len(r) <= maxColWidth {
		return s
	}
	return string(r[:maxColWidth-1]) + "…"
}

// RenderExactObject displays a single API object decoded with UseNumber.
// Do not canonicalize it through float64: even a single rounded cursor
// can skip the next row or keep returning the current one.
func RenderExactObject(doc map[string]any, opts Opts) error {
	inner, ok := doc["data"].(map[string]any)
	if !ok {
		return fmt.Errorf("expected an API data object")
	}
	switch {
	case opts.Quiet:
		if id := idOf(inner); id != "" {
			fmt.Println(id)
		}
	case opts.NDJSON:
		return json.NewEncoder(os.Stdout).Encode(inner)
	case opts.JSON:
		var buf bytes.Buffer
		enc := json.NewEncoder(&buf)
		if opts.Compact {
			enc.SetEscapeHTML(false)
		} else {
			enc.SetIndent("", "  ")
		}
		if err := enc.Encode(doc); err != nil {
			return err
		}
		writeJSON(buf.Bytes())
		return nil
	case opts.CSV:
		renderObjectCSV(inner)
	default:
		renderObject(inner)
	}
	return nil
}

func renderObject(obj map[string]interface{}) {
	keys := make([]string, 0, len(obj))
	for k := range obj {
		keys = append(keys, k)
	}
	sort.Strings(keys)

	w := tabwriter.NewWriter(os.Stdout, 0, 0, 2, ' ', 0)
	for _, k := range keys {
		fmt.Fprintf(w, "%s:\t%s\n", k, terminalCell(formatKind(obj[k], KindOf(k))))
	}
	// Flushing a table to a closed stdout is not actionable.
	_ = w.Flush()
}

// renderPagination writes the page summary and the truncation warning to
// stderr, keeping stdout strictly data.
// renderPagination prints a list page's pagination and, when rows remain after the page, a warning naming how to
// read them. truncated is the answer's own `truncated` (every v3 answer to a request taking offset carries it), which
// decides when it is a boolean; from a server before it, the total and the limit do. rows is the page's row count;
// all is whether the command has the --all that reads every page.
func renderPagination(pg map[string]interface{}, truncated interface{}, rows int, all bool) {
	parts := []string{}
	if total, ok := pg["total"]; ok {
		parts = append(parts, fmt.Sprintf("Total: %v", total))
	}
	if limit, ok := pg["limit"]; ok {
		parts = append(parts, fmt.Sprintf("Limit: %v", limit))
	}
	if offset, ok := pg["offset"]; ok {
		parts = append(parts, fmt.Sprintf("Offset: %v", offset))
	}
	if len(parts) > 0 {
		fmt.Fprintf(os.Stderr, "%s\n", strings.Join(parts, " | "))
	}

	total, hasTotal := numericValue(pg["total"])
	limit, hasLimit := numericValue(pg["limit"])
	offset, hasOffset := numericValue(pg["offset"])
	if more, ok := truncated.(bool); ok {
		if more {
			orAll := ""
			if all {
				orAll = ", or --all to fetch all"
			}
			fmt.Fprintf(os.Stderr, "Warning: more rows remain after rows %.0f-%.0f. Use --offset %.0f for the next page%s.\n",
				offset+1, offset+float64(rows), offset+float64(rows), orAll)
		}
		return
	}
	if !hasTotal || !hasLimit {
		return
	}
	if !hasOffset {
		offset = 0
	}
	shown := limit
	if offset+limit > total {
		shown = total - offset
	}
	if shown < 0 {
		shown = 0
	}
	if shown > 0 && shown < total {
		next := "Use --all to fetch all."
		if !all {
			next = fmt.Sprintf("Use --offset %.0f for the next page.", offset+shown)
		}
		fmt.Fprintf(os.Stderr, "Warning: Showing %.0f of %.0f results. %s\n", shown, total, next)
	}
}

func numericValue(raw interface{}) (float64, bool) {
	switch v := raw.(type) {
	case nil:
		return 0, false
	case float64:
		return v, true
	case float32:
		return float64(v), true
	case int:
		return float64(v), true
	case int64:
		return float64(v), true
	case int32:
		return float64(v), true
	case uint:
		return float64(v), true
	case uint64:
		return float64(v), true
	case string:
		if strings.TrimSpace(v) == "" {
			return 0, false
		}
		var parsed float64
		n, err := fmt.Sscanf(v, "%f", &parsed)
		if err != nil || n != 1 {
			return 0, false
		}
		return parsed, true
	default:
		return 0, false
	}
}

func renderCSVData(data []byte, opts Opts) {
	var parsed interface{}
	if err := decodeOutput(data, &parsed, opts.ExactNumbers); err != nil {
		_, _ = os.Stdout.Write(data)
		if len(data) == 0 || data[len(data)-1] != '\n' {
			fmt.Println()
		}
		return
	}
	switch v := parsed.(type) {
	case []interface{}:
		renderTableCSV(v, opts)
	case map[string]interface{}:
		if items, ok := v["data"].([]interface{}); ok {
			renderTableCSV(items, opts)
		} else if inner, ok := v["data"].(map[string]interface{}); ok {
			renderObjectCSV(inner)
		} else {
			renderObjectCSV(v)
		}
	default:
		_, _ = os.Stdout.Write(data)
		if len(data) == 0 || data[len(data)-1] != '\n' {
			fmt.Println()
		}
	}
}

func renderTableCSV(items []interface{}, opts Opts) {
	if len(items) == 0 {
		return
	}
	keySet := map[string]bool{}
	for _, item := range items {
		if obj, ok := item.(map[string]interface{}); ok {
			for k := range obj {
				keySet[k] = true
			}
		}
	}
	keys := make([]string, 0, len(keySet))
	for k := range keySet {
		keys = append(keys, k)
	}
	keys = orderColumns(keys, opts)

	writer := csv.NewWriter(os.Stdout)
	// CSV headers stay raw field names — CSV is machine-facing and scripts key
	// on stable column names. The human table uses the friendly names.
	if err := writer.Write(keys); err != nil {
		fmt.Fprintln(os.Stderr, "Error writing CSV header:", err)
		return
	}
	for _, item := range items {
		obj, ok := item.(map[string]interface{})
		if !ok {
			continue
		}
		record := make([]string, len(keys))
		for i, k := range keys {
			record[i] = formatValueExact(obj[k])
		}
		if err := writer.Write(record); err != nil {
			fmt.Fprintln(os.Stderr, "Error writing CSV row:", err)
			return
		}
	}
	writer.Flush()
	if err := writer.Error(); err != nil {
		fmt.Fprintln(os.Stderr, "Error finalizing CSV output:", err)
	}
}

func renderObjectCSV(obj map[string]interface{}) {
	keys := make([]string, 0, len(obj))
	for k := range obj {
		keys = append(keys, k)
	}
	sort.Strings(keys)

	writer := csv.NewWriter(os.Stdout)
	if err := writer.Write([]string{"field", "value"}); err != nil {
		fmt.Fprintln(os.Stderr, "Error writing CSV header:", err)
		return
	}
	for _, k := range keys {
		if err := writer.Write([]string{k, formatValueExact(obj[k])}); err != nil {
			fmt.Fprintln(os.Stderr, "Error writing CSV row:", err)
			return
		}
	}
	writer.Flush()
	if err := writer.Error(); err != nil {
		fmt.Fprintln(os.Stderr, "Error finalizing CSV output:", err)
	}
}

// FormatNumber is a number as the table shows it.
func FormatNumber(v float64) string {
	return trimLongDecimal(formatValue(v))
}

// TrimDecimal is a decimal the API sent as a string, as the table shows it.
func TrimDecimal(s string) string { return trimLongDecimal(s) }

// formatValue renders a value for human display, a float to 4 decimals at most.
func formatValue(v interface{}) string {
	return formatScalar(v, false)
}

// formatValueExact renders a value without lossy rounding, for machine-facing
// output. The API sends computed metrics (roi, epc, margin) as JSON numbers
// rather than strings, so rounding them here truncated exported data: a --csv
// export of 0.288613861 came out as 0.29, and the caller had no way to tell it
// had lost precision.
func formatValueExact(v interface{}) string {
	return formatScalar(v, true)
}

func formatScalar(v interface{}, exact bool) string {
	if v == nil {
		return ""
	}
	switch val := v.(type) {
	case string:
		return val
	case float64:
		if val == float64(int64(val)) {
			return strconv.FormatInt(int64(val), 10)
		}
		if exact {
			return strconv.FormatFloat(val, 'f', -1, 64)
		}
		// A plain number here has no kind: 1.5 is not written 1.50, which reads as
		// money (formatKind writes that), and a value below four decimals shows
		// itself, not 0.
		return trimLongDecimal(strconv.FormatFloat(val, 'f', -1, 64))
	case bool:
		if val {
			return "true"
		}
		return "false"
	case map[string]interface{}, []interface{}:
		data, err := json.Marshal(val)
		if err != nil {
			return fmt.Sprintf("%v", val)
		}
		return string(data)
	default:
		return fmt.Sprintf("%v", val)
	}
}
