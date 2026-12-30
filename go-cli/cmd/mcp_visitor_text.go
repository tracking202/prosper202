package cmd

import (
	"bytes"
	"encoding/json/jsontext"
	"fmt"
	"strings"
	"unicode/utf8"

	"p202/internal/output"

	"github.com/spf13/cobra"
)

// visitorTextKey holds, in each JSON object of an MCP tool's answer, the
// members whose text a visitor chose or that quote such text. mcpInstructions
// says what it means. A visitor can close it only by typing a quote, which
// stays inside a JSON string (writeVisitorText).
const visitorTextKey = "visitor_text"

// visitorDimensions are the report dimensions whose rows a visitor names.
// With operatorDimensions they are every dimension a report breaks down by;
// TestEveryReportDimensionSaysWhoWroteIt holds the two to the API's lists.
var visitorDimensions = []string{
	"keyword", "c1", "c2", "c3", "c4",
	"utm_source", "utm_medium", "utm_campaign", "utm_term", "utm_content",
	"referer", "referer_url", "ip", "isp", "city", "region", "browser", "platform", "device",
	"transaction", // a sale's id, sent on a public postback
}

// operatorDimensions are named by the account's own records or by a fixed
// list of the install's. A dimension in neither list is fenced.
var operatorDimensions = []string{
	"campaign", "aff_network", "ppc_account", "ppc_network", "traffic_source", "landing_page", "text_ad",
	"rotator", "rotator_rule", "rotator_rule_redirect", "publisher", "publisher_link", "country", "device_type", "ad", "day", "hour", "weekday", "hour_of_day",
	"agent", "agent_kind", "agent_proof", "chatgpt", "goal", "match_method",
}

// visitorFields are the answers' members a visitor wrote, or that came with
// the visitor's own request or purchase, whichever tool answers them.
// TestEveryClickAndConversionFieldSaysWhoWroteIt holds them to the API.
var visitorFields = []string{
	"keyword", "c1", "c2", "c3", "c4", "referer", "landing", "outbound", "ip_address",
	"region_name", "city_name", "isp_name", "platform_name", "browser_name", "device_name",
	"gclid", "gbraid", "wbraid", "ttclid", "msclkid", "fbclid", "oppref", "click_ad_id",
	"transaction_id", "external_ref", "event_name", "event_id",
}

// visitorTools are the tools that answer what visitors sent. In their answers
// text is a visitor's unless accountFields, or the tool's own members here,
// say that the account or the server wrote it: a member the API adds is fenced
// until someone has read what it holds. TestEveryToolSaysWhetherVisitorsWroteInIt
// asks the question of every tool.
var visitorTools = map[string]string{
	"click_list": "", "click_get": "", "click_conversions": "", "conversion_list": "", "conversion_get": "",
	"goal_outcomes": "", "ltv_ledger": "sku",
	"ltv_reconcile_preview": "batch_id", "ltv_reconcile_apply": "batch_id", "ltv_reconcile_receipt": "batch_id",
	"offer_test_report":      "decision variant goal roles descriptive_leader approval next_after",
	"destination_deliveries": "conversion_action click_id action_source event_source event conversion user user_identifiers left_out adUserData adPersonalization ad_user_data ad_personalization",
	"delivery_list":          "channel channels endpoint event next_before replay_note",
	"integration_list":       "key name direction does sends api page settings unread",
	"integration_get":        "key name direction does sends api page settings url event",
	"integration_test":       "key name sends step",
	"report_breakdown":       "", "report_groups": "group", "report_crosstab": "",
	"report_winners": "", "report_losers": "", "report_breakeven": "",
	"attribution_breakdown": "description cohort backfill model_name model_type",
	"report_waste":          "action title where show",
	"report_geo":            "class previous_class state warning proxy_warning built_on call_toward curve_basis metric shrunk_toward not_judged_because exports_withheld_because available_levels",
	"report_fatigue": "basis rate events exposures platforms starts_from learned_at first_day last_day settled_day new_ad_live_by" +
		" sales_note sales_settled_note ads_without_sales_note other_currency_note",
	"report_bot_clicks": "platform platform_name place_by countries targets signal label what where not_checked ip_note placement_note",
	"report_account_health": "id area title issues grade needs fix copy_label judged_on account campaigns keywords search_terms" +
		" not_found_by_spend export_accounts currency_from revenue_currency delay_basis money_kind from to period time_zone time_zone_from what",
	"autopilot_suggest":       "where guardrail notes model seed paired_with source_id",
	"landing_page_price_test": "pick summary problems warnings held held_by few_sales price_from money_note",
	"rotator_price_test":      "pick summary problems warnings held held_by few_sales price_from money_note",
	// An alert can name the campaign id a visitor's link carried, and a check the reason a postback was refused.
	"attention_list": "id signal title page page_label",
	"tracking_health": "id endpoint outcome domain base_url domain_problem failed_step reached_by format install_id version" +
		" postback_auth_mode postback_presented conversion_currency",
	"review_plan_run":  "check title page path command direction tells",
	"review_plan_runs": "check title page path command direction tells",
}

// accountFields are the members of those answers that the account's own
// records, a fixed list or the server's own sentences fill, in every tool.
var accountFields = strings.Fields(`aff_campaign_name campaign_name ppc_account_name ppc_network_name landing_page_nickname text_ad_name
	country_name country_code device_type agent agent_kind agent_proof filter_reason click_id_public source source_ref source_label linked_to match_method match_method_label
	superseded_reason not_counted_reason ineligible_reason explanation label type kind mode status reason why note action
	currency currency_recorded stated_currency value_currency other_currencies payout_mode ledger_state subject_type value_note value_source event_type
	breakdown by dimension group_by level report timezone available_breakdowns scope bucket verdict fallback_curve target_basis
	click_in click_out click_time time_from time_to`)

// visitorRowFields name or quote a row, so they hold a visitor's text when
// the row's dimension is one of visitorDimensions, and the account's when it
// is not. The rest have "name".
var visitorRowFields = map[string][]string{
	"report_breakdown":  {"name", "id"}, // text for a goal, a match method, a transaction or a custom variable
	"report_groups":     {"name", "id"},
	"report_waste":      {"name", "text", "phrase", "examples"},
	"report_geo":        {"name", "location", "google_ads", "microsoft_ads", "exclusions", "budget_moves"},
	"autopilot_suggest": {"segment", "reason"},
	"delivery_list":     {"reason"},
	"integration_list":  {"detail"},
	"integration_get":   {"detail", "reason"},
	"integration_test":  {"detail"},
}

// quotingTools have no dimension: their visitorRowFields quote an outside
// system in every row, which can repeat what it was sent.
var quotingTools = []string{"delivery_list", "integration_list", "integration_get", "integration_test"}

// accountRecords hold records of the account's own inside a report by any
// dimension: a test and its versions, goals, the accounts that pay a flat CPC.
// Their name is never the row's.
var accountRecords = []string{"test", "versions", "prices", "flat_cpc_accounts", "goals"}

// visitorFence moves an answer's visitor-written members into visitorTextKey.
type visitorFence struct {
	fields    map[string]bool // fenced wherever they are
	account   map[string]bool // never fenced
	strict    bool            // text in any other member is fenced too
	rowFields map[string]bool // fenced in a row of a visitor's dimension
	rows      bool            // the dimension the call asked for is a visitor's
	crossRow  string          // report_crosstab's row dimension, a member of each row
	columns   bool            // report_crosstab's column names are visitor-written
}

// newVisitorFence reads the call's dimensions from the tool's command, once
// its flags are parsed.
func newVisitorFence(tool string, cmd *cobra.Command) *visitorFence {
	f := &visitorFence{fields: map[string]bool{}, account: map[string]bool{}, rowFields: map[string]bool{"name": true}}
	for _, name := range visitorFields {
		f.fields[name] = true
	}
	own, strict := visitorTools[tool]
	f.strict = strict
	for _, name := range append(strings.Fields(own), accountFields...) {
		f.account[name] = strict
	}
	if names, ok := visitorRowFields[tool]; ok {
		f.rowFields = map[string]bool{}
		for _, name := range names {
			f.rowFields[name] = true
		}
	}
	for _, flag := range visitorDimensionFlags(cmd) {
		if visitorNamed(enumValue(cmd, flag)) {
			f.rows = true
		}
	}
	if strings.HasPrefix(tool, "review_plan_run") || containsString(quotingTools, tool) {
		f.rows = true // until a run names its report
	}
	if tool == "report_crosstab" {
		f.crossRow = enumValue(cmd, "rows")
		f.fields[f.crossRow] = visitorNamed(f.crossRow)
		f.account[f.crossRow] = !f.fields[f.crossRow]
		f.columns = visitorNamed(enumValue(cmd, "cols"))
		// cells_in_other_currencies names each cell by the two.
		f.account["row"], f.account["col"] = f.account[f.crossRow], !f.columns
	}
	return f
}

// visitorDimensionFlags are the command's flags that can name a visitor's
// dimension.
func visitorDimensionFlags(cmd *cobra.Command) []string {
	var names []string
	for f, spec := range enumSpecs {
		if cmd.Flags().Lookup(f.Name) != f {
			continue
		}
		for _, v := range spec.values {
			if containsString(visitorDimensions, v) {
				names = append(names, f.Name)
				break
			}
		}
	}
	return names
}

// visitorNamed reports whether a dimension, or any of a comma-separated list,
// is not known to be the operator's. None given counts, as the default is the
// server's to choose.
func visitorNamed(dimensions string) bool {
	for _, d := range strings.Split(dimensions, ",") {
		if !containsString(operatorDimensions, resolveDimension(d)) {
			return true
		}
	}
	return false
}

// apply is the answer with its visitor-written text fenced. What does not
// parse as JSON is fenced whole.
func (f *visitorFence) apply(data []byte) []byte {
	dec := jsontext.NewDecoder(bytes.NewBuffer(data))
	out := bytes.NewBuffer(make([]byte, 0, len(data)+len(data)/16+64))
	if err := f.value(dec, out, f.rows, ""); err == nil && dec.PeekKind() == 0 && dec.InputOffset() >= int64(len(bytes.TrimSpace(data))) {
		return append(out.Bytes(), '\n')
	}
	quoted, err := jsontext.AppendQuote(nil, bytes.ToValidUTF8(bytes.TrimSpace(data), []byte("\uFFFD")))
	if err != nil {
		return []byte(fmt.Sprintf("{%q:%q}\n", visitorTextKey, "(an answer that could not be read)"))
	}
	out.Reset()
	fmt.Fprintf(out, "{%q:", visitorTextKey)
	writeVisitorText(out, quoted)
	out.WriteString("}\n")
	return out.Bytes()
}

// value copies the next value. rows says whether the nearest dimension named
// around it is a visitor's; parent is the member it is under.
func (f *visitorFence) value(dec *jsontext.Decoder, out *bytes.Buffer, rows bool, parent string) error {
	switch dec.PeekKind() {
	case '{':
		return f.object(dec, out, rows, parent)
	case '[':
		if _, err := dec.ReadToken(); err != nil {
			return err
		}
		out.WriteByte('[')
		for i := 0; dec.PeekKind() != ']'; i++ {
			if i > 0 {
				out.WriteByte(',')
			}
			if err := f.value(dec, out, rows, parent); err != nil {
				return err
			}
		}
		out.WriteByte(']')
		_, err := dec.ReadToken()
		return err
	default:
		v, err := dec.ReadValue()
		out.Write(v)
		return err
	}
}

func (f *visitorFence) object(dec *jsontext.Decoder, out *bytes.Buffer, rows bool, parent string) error {
	if _, err := dec.ReadToken(); err != nil {
		return err
	}
	out.WriteByte('{')
	var fenced bytes.Buffer
	first := true
	for dec.PeekKind() != '}' {
		raw, err := dec.ReadValue()
		if err != nil {
			return err
		}
		name := bytes.Clone(raw)
		plain, err := jsontext.AppendUnquote(nil, name)
		if err != nil {
			return err
		}
		key := string(plain)
		column := f.columns && parent == "data" && key != f.crossRow && hasText(name)
		if kind := dec.PeekKind(); column || f.fences(key, parent, rows) && kind != '{' {
			v, err := dec.ReadValue()
			if err != nil {
				return err
			}
			if column || hasText(v) && !holdsObject(v) {
				if fenced.Len() > 0 {
					fenced.WriteByte(',')
				}
				writeVisitorText(&fenced, name)
				fenced.WriteByte(':')
				writeVisitorText(&fenced, v)
				continue
			}
			writeMember(out, name, &first)
			if !holdsObject(v) {
				out.Write(v)
				continue
			}
			// A list of records: each is fenced by its own members.
			if err := f.value(jsontext.NewDecoder(bytes.NewBuffer(v)), out, rows, key); err != nil {
				return err
			}
			continue
		}
		writeMember(out, name, &first)
		// An answer names its rows' dimension before them: members are sorted.
		if (key == "breakdown" || key == "by" || key == "dimension" || key == "report" && f.strict) && dec.PeekKind() == '"' {
			v, err := dec.ReadValue()
			if err != nil {
				return err
			}
			dimension, err := jsontext.AppendUnquote(nil, v)
			if err != nil {
				return err
			}
			rows = visitorNamed(string(dimension))
			out.Write(v)
			continue
		}
		if err := f.value(dec, out, rows, key); err != nil {
			return err
		}
	}
	if fenced.Len() > 0 {
		writeMember(out, []byte(`"`+visitorTextKey+`"`), &first)
		out.WriteByte('{')
		out.Write(fenced.Bytes())
		out.WriteByte('}')
	}
	out.WriteByte('}')
	_, err := dec.ReadToken()
	return err
}

// fences reports whether text in a member is a visitor's.
func (f *visitorFence) fences(key, parent string, rows bool) bool {
	switch {
	case f.rowFields[key]:
		return rows && (key != "name" || !containsString(accountRecords, parent))
	case f.account[key]:
		return false
	default:
		return f.fields[key] || f.strict
	}
}

func writeMember(out *bytes.Buffer, name []byte, first *bool) {
	if !*first {
		out.WriteByte(',')
	}
	*first = false
	out.Write(name)
	out.WriteByte(':')
}

// holdsObject reports whether a compact JSON value has an object in it.
func holdsObject(v []byte) bool {
	found := false
	eachPart(v, func(part []byte, inString bool) {
		found = found || !inString && bytes.IndexByte(part, '{') >= 0
	})
	return found
}

// hasText reports whether a JSON value's strings say anything: a number, an
// IPv4 address or a date written as a string cannot be read as words, so it
// stays where it is.
func hasText(v []byte) bool {
	found := false
	eachPart(v, func(part []byte, inString bool) {
		for _, c := range part {
			if inString && strings.IndexByte(`"0123456789 .,:-/+%`, c) < 0 {
				found = true
				return
			}
		}
	})
	return found
}

// eachPart calls fn with each string of a JSON value, its quotes included,
// and with what stands between them.
func eachPart(v []byte, fn func(part []byte, inString bool)) {
	for i := 0; i < len(v); {
		start := i
		if v[i] != '"' {
			for i < len(v) && v[i] != '"' {
				i++
			}
			fn(v[start:i], false)
			continue
		}
		for i++; i < len(v) && v[i] != '"'; i++ {
			if v[i] == '\\' {
				i++
			}
		}
		i = min(i+1, len(v))
		fn(v[start:i], true)
	}
}

// writeVisitorText copies a JSON value with every quote, `<` and invisible
// character inside its strings written as an escape. It decodes to the same
// text, and holds nothing that looks like the end of the string, a
// tag or a hidden character to a reader of the raw answer.
func writeVisitorText(out *bytes.Buffer, v []byte) {
	eachPart(v, func(part []byte, inString bool) {
		if !inString {
			out.Write(part)
			return
		}
		out.WriteByte('"')
		inner := part[1 : len(part)-1]
		for i := 0; i < len(inner); {
			r, size := utf8.DecodeRune(inner[i:])
			switch {
			case r == '\\' && i+1 < len(inner) && inner[i+1] == '"':
				out.WriteString(`\u0022`)
				size = 2
			case r == '\\' && i+1 < len(inner):
				out.Write(inner[i : i+2])
				size = 2
			case r == '<':
				out.WriteString(`\u003c`)
			case output.IsInvisible(r):
				if r > 0xFFFF {
					r -= 0x10000
					fmt.Fprintf(out, `\u%04x\u%04x`, 0xD800+(r>>10), 0xDC00+(r&0x3FF))
				} else {
					fmt.Fprintf(out, `\u%04x`, r)
				}
			default:
				out.Write(inner[i : i+size])
			}
			i += size
		}
		out.WriteByte('"')
	})
}
