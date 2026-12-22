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
}

// operatorDimensions are named by the account's own records or by a fixed
// list of the install's. A dimension in neither list is fenced.
var operatorDimensions = []string{
	"campaign", "aff_network", "ppc_account", "ppc_network", "traffic_source", "landing_page", "text_ad",
	"rotator", "rotator_rule", "publisher", "publisher_link", "country", "device_type", "ad", "day", "hour", "weekday",
}

// visitorFields are the answers' members a visitor wrote, or that came with
// the visitor's own request or purchase, whichever tool answers them.
// TestEveryClickAndConversionFieldSaysWhoWroteIt holds them to the API.
var visitorFields = []string{
	"keyword", "c1", "c2", "c3", "c4", "referer", "landing", "outbound", "ip_address",
	"region_name", "city_name", "isp_name", "platform_name", "browser_name", "device_name",
	"gclid", "gbraid", "wbraid", "ttclid", "msclkid", "fbclid", "oppref",
	"transaction_id", "external_ref", "event_name", "event_id",
}

// visitorToolFields are members that hold such text in one tool's answer and
// something else in another's.
var visitorToolFields = map[string][]string{
	"report_bot_clicks":     {"address", "isp", "placement", "ips", "placements", "block", "text"},
	"report_account_health": {"evidence", "items", "copy", "fix_list"},
}

// visitorRowFields name or quote a row, so they hold a visitor's text when
// the row's dimension is one of visitorDimensions. The rest have "name".
var visitorRowFields = map[string][]string{
	"report_waste":      {"name", "text", "phrase"},
	"report_geo":        {"name", "location", "google_ads", "microsoft_ads", "exclusions", "budget_moves"},
	"autopilot_suggest": {"segment", "reason"},
}

// visitorFence moves an answer's visitor-written members into visitorTextKey.
type visitorFence struct {
	fields    map[string]bool // fenced wherever they are
	rowFields map[string]bool // fenced in a row of a visitor's dimension
	rows      bool            // the dimension the call asked for is a visitor's
	crossRow  string          // report_crosstab's row dimension, a member of each row
	columns   bool            // report_crosstab's column names are visitor-written
}

// newVisitorFence reads the call's dimensions from the tool's command, once
// its flags are parsed.
func newVisitorFence(tool string, cmd *cobra.Command) *visitorFence {
	f := &visitorFence{fields: map[string]bool{}, rowFields: map[string]bool{"name": true}}
	for _, name := range append(append([]string{}, visitorFields...), visitorToolFields[tool]...) {
		f.fields[name] = true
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
	if tool == "report_crosstab" {
		f.crossRow = enumValue(cmd, "rows")
		if visitorNamed(f.crossRow) {
			f.fields[f.crossRow] = true
		}
		f.columns = visitorNamed(enumValue(cmd, "cols"))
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
		if kind := dec.PeekKind(); column || (f.fields[key] || rows && f.rowFields[key]) && kind != '{' {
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
		if (key == "breakdown" || key == "by" || key == "dimension") && dec.PeekKind() == '"' {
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
