package output

import (
	"bytes"
	"encoding/csv"
	"encoding/json"
	"strings"
	"testing"
	"unicode/utf8"
)

// A value printed into a table or a CSV stays in its cell, whatever it holds
// (documentation/invariants/api.md, API-24 and API-25): report and click
// fields carry text the visitor wrote.

// cellIsInert is what terminalCell promises of its output: nothing that moves
// the cursor, ends the line, starts a column or hides text, and no run of
// spaces tabwriter or a reader could take for a column gap.
func cellIsInert(s string) string {
	for _, r := range s {
		switch {
		case r < 0x20, r == 0x7F, r >= 0x80 && r <= 0x9F:
			return "a control character"
		case isInvisibleRune(r):
			return "an invisible character"
		}
	}
	switch {
	case strings.Contains(s, "  "):
		return "a run of spaces"
	case s != strings.TrimSpace(s):
		return "space at an end"
	}
	return ""
}

// Every Unicode scalar value, alone and between two letters: the whole
// domain of single characters, not a sample of it.
func TestTerminalCellIsInertForEveryCharacter(t *testing.T) {
	checked := 0
	for r := rune(0); r <= utf8.MaxRune; r++ {
		if r >= 0xD800 && r <= 0xDFFF {
			continue
		}
		for _, in := range []string{string(r), "a" + string(r) + "b", string(r) + string(r)} {
			out := terminalCell(in)
			if why := cellIsInert(out); why != "" {
				t.Fatalf("terminalCell(%q) = %q holds %s", in, out, why)
			}
			if again := terminalCell(out); again != out {
				t.Fatalf("terminalCell is not idempotent on %q: %q then %q", in, out, again)
			}
		}
		checked++
	}
	if checked != 0x110000-0x800 {
		t.Fatalf("checked %d characters, want every scalar value", checked)
	}
}

func FuzzTerminalCellStaysInItsCell(f *testing.F) {
	for _, seed := range []string{"", "plain", "a\tb", "a\nb\r\nc", "\x1b[2J\x1b[H", "a  b", " x ", "\u202eevil", "a\u200bb", "\xff\xfe", "=1+1", "a|b"} {
		f.Add(seed)
	}
	f.Fuzz(func(t *testing.T, in string) {
		out := terminalCell(in)
		if why := cellIsInert(out); why != "" {
			t.Fatalf("terminalCell(%q) = %q holds %s", in, out, why)
		}
		if terminalCell(out) != out {
			t.Fatalf("terminalCell is not idempotent on %q", in)
		}
	})
}

// A table of one row has three lines (header, rule, row) and an object view
// one line per key, whatever the keys and the values hold.
func FuzzTableRowsAndHeadersStayOnTheirLines(f *testing.F) {
	f.Add("name", "value", "other", "x")
	f.Add("a\tb", "v\nw", "k\r", "\x1b[31m")
	f.Add("id", "1\t2\t3", "a  b", "\u2028")
	f.Fuzz(func(t *testing.T, k1, v1, k2, v2 string) {
		if !utf8.ValidString(k1) || !utf8.ValidString(k2) || k1 == k2 {
			t.Skip()
		}
		row := map[string]interface{}{k1: v1, k2: v2}
		table := captureStdout(t, func() { renderTable([]interface{}{row}, Opts{Wide: true, RawHeaders: true}) })
		if lines := strings.Count(table, "\n"); lines != 3 {
			t.Fatalf("a one-row table of %q has %d lines:\n%q", row, lines, table)
		}
		object := captureStdout(t, func() { renderObject(row) })
		if lines := strings.Count(object, "\n"); lines != 2 {
			t.Fatalf("an object of two keys %q has %d lines:\n%q", row, lines, object)
		}
		for _, r := range strings.ReplaceAll(table+object, "\n", "") {
			if r < 0x20 || r == 0x7F || (r >= 0x80 && r <= 0x9F) {
				t.Fatalf("a control character %U reached the terminal from %q", r, row)
			}
		}
	})
}

// csvCorpus: values that end a field, a record or a quote in some CSV dialect.
var csvCorpus = []string{
	"", "plain", "a,b", `a"b`, "a\nb", "a\r\nb", "a\rb", " lead", "trail ", "\t", `"`, `""`, `","`, "a;b", "é😀",
	"=1+1", "+1", "-1", "@SUM(A1)", "\ufeff", "\x00",
}

func csvOf(t *testing.T, payload interface{}) [][]string {
	t.Helper()
	return csvOfWith(t, payload, Opts{})
}

func csvOfWith(t *testing.T, payload interface{}, opts Opts) [][]string {
	t.Helper()
	data, err := json.Marshal(payload)
	if err != nil {
		t.Fatal(err)
	}
	out := captureStdout(t, func() { renderCSVData(data, opts) })
	reader := csv.NewReader(bytes.NewReader([]byte(out)))
	reader.FieldsPerRecord = -1
	records, err := reader.ReadAll()
	if err != nil {
		t.Fatalf("the CSV written for %s does not parse: %v\n%q", data, err, out)
	}
	return records
}

// Reading the CSV back gives the cells that were written: no value opens a
// second field or a second record. A lone "\r" is the one character a CSV
// reader does not hand back as written (RFC 4180 has no bare CR; Go's reader
// reads "\r\n" inside quotes as "\n"), so values are compared with it folded.
func csvFold(s string) string {
	return strings.ReplaceAll(s, "\r\n", "\n")
}

// guardedCell is what a spreadsheet-safe CSV cell holds for the text s,
// written from the rule (API-25): s with a leading ' when its first
// character is one a spreadsheet starts a formula with (= + - @ tab CR) and
// s is not a signed decimal number.
func guardedCell(s string) string {
	if s == "" || !strings.ContainsRune("=+-@\t\r", rune(s[0])) {
		return s
	}
	digits, point := 0, 0
	for i, r := range s {
		switch {
		case r >= '0' && r <= '9':
			digits++
		case (r == '+' || r == '-') && i == 0:
		case r == '.' && point == 0 && digits > 0 && i < len(s)-1:
			point++
		default:
			return "'" + s
		}
	}
	if digits == 0 {
		return "'" + s
	}
	return s
}

func checkCSVRoundTrip(t *testing.T, a, b string) {
	t.Helper()
	checkCSVRoundTripWith(t, a, b, Opts{RawCSV: true}, func(s string) string { return s })
	checkCSVRoundTripWith(t, a, b, Opts{}, guardedCell)
}

func checkCSVRoundTripWith(t *testing.T, a, b string, opts Opts, cell func(string) string) {
	t.Helper()
	// encoding/json writes invalid UTF-8 as U+FFFD: compare with what the API could have sent.
	a, b = strings.ToValidUTF8(a, "\ufffd"), strings.ToValidUTF8(b, "\ufffd")
	rows := []interface{}{
		map[string]interface{}{"id": float64(1), "keyword": a, "referer": b},
		map[string]interface{}{"id": float64(2), "keyword": b, "referer": a},
	}
	got := csvOfWith(t, map[string]interface{}{"data": rows}, opts)
	ca, cb := csvFold(cell(a)), csvFold(cell(b))
	want := [][]string{{"id", "keyword", "referer"}, {"1", ca, cb}, {"2", cb, ca}}
	if len(got) != len(want) {
		t.Fatalf("%q, %q: %d records, want %d: %q", a, b, len(got), len(want), got)
	}
	for i := range want {
		if len(got[i]) != len(want[i]) {
			t.Fatalf("%q, %q: record %d has %d fields, want %d: %q", a, b, i, len(got[i]), len(want[i]), got[i])
		}
		for j := range want[i] {
			if got[i][j] != want[i][j] {
				t.Fatalf("%q, %q: record %d field %d is %q, want %q", a, b, i, j, got[i][j], want[i][j])
			}
		}
	}
	object := csvOfWith(t, map[string]interface{}{"data": map[string]interface{}{"keyword": a}}, opts)
	if len(object) != 2 || len(object[1]) != 2 || object[1][1] != ca {
		t.Fatalf("the object view of %q reads back as %q", a, object)
	}
}

func TestCSVCellsReadBackAsWritten(t *testing.T) {
	for _, a := range csvCorpus {
		for _, b := range csvCorpus {
			checkCSVRoundTrip(t, a, b)
		}
	}
}

func FuzzCSVCellsReadBackAsWritten(f *testing.F) {
	for i, a := range csvCorpus {
		f.Add(a, csvCorpus[(i+7)%len(csvCorpus)])
	}
	f.Fuzz(func(t *testing.T, a, b string) {
		checkCSVRoundTrip(t, a, b)
	})
}

// A text cell a spreadsheet would run as a formula is written with a leading
// ' unless --raw-csv; numbers, and texts that are only a signed decimal, are
// not (API-25). Keys are cells too.
func TestCSVCellsASpreadsheetWouldRunAreMarkedAsText(t *testing.T) {
	for sent, want := range map[string]string{
		"=1+1": "'=1+1", "+1+1": "'+1+1", "-1+1": "'-1+1", "@A1": "'@A1", "\tx": "'\tx", "\rx": "'\rx",
		"-": "'-", "+": "'+", "-.5": "'-.5", "-5.": "'-5.", "1.": "1.",
		"-5": "-5", "+5": "+5", "-5.00": "-5.00", "12.50000": "12.50000", "a=b": "a=b", "": "", " =1": " =1",
	} {
		if got := guardedCell(sent); got != want {
			t.Fatalf("the oracle reads %q as %q, want %q", sent, got, want)
		}
		if sent == "" {
			continue // a record of one empty field is a blank line, which a CSV reader skips
		}
		got := csvOf(t, map[string]interface{}{"data": []interface{}{map[string]interface{}{"k": sent}}})
		if got[1][0] != csvFold(want) {
			t.Errorf("--csv writes %q as %q, want %q", sent, got[1][0], want)
		}
		raw := csvOfWith(t, map[string]interface{}{"data": []interface{}{map[string]interface{}{"k": sent}}}, Opts{RawCSV: true})
		if raw[1][0] != csvFold(sent) {
			t.Errorf("--csv --raw-csv writes %q as %q", sent, raw[1][0])
		}
	}
	got := csvOf(t, map[string]interface{}{"data": []interface{}{map[string]interface{}{"=k": json.Number("-3")}}})
	if got[0][0] != "'=k" || got[1][0] != "-3" {
		t.Errorf("a key is a cell, and a negative JSON number is a number: %q", got)
	}
	object := csvOf(t, map[string]interface{}{"data": map[string]interface{}{"@k": "=v"}})
	if object[1][0] != "'@k" || object[1][1] != "'=v" {
		t.Errorf("the object view: %q", object)
	}
}

// A whole number is printed as the digits the API sent, in the table and in
// CSV, for every integer a float64 holds exactly (up to 2^53), and past it
// (API-26): the renderers decode numbers as json.Number.
func TestIntegersUpTo2To53ArePrintedAsSent(t *testing.T) {
	for _, n := range []string{
		"0", "1", "-1", "42", "4294967295", "16777215", "-2147483648", "1700000000", "999999999999",
		"9007199254740991", "9007199254740992", "-9007199254740992", "123456789012",
	} {
		got := csvOf(t, map[string]interface{}{"data": map[string]interface{}{"n": json.Number(n)}})
		if got[1][1] != n {
			t.Errorf("CSV prints %s as %s", n, got[1][1])
		}
		var v interface{}
		if err := json.Unmarshal([]byte(n), &v); err != nil {
			t.Fatal(err)
		}
		if shown := formatValue(v); shown != n {
			t.Errorf("the table prints %s as %s", n, shown)
		}
	}
}

// Past 2^53 a float64 has no integer of its own for every whole number; the
// table, CSV, JSON, NDJSON and quiet views print the digits the API sent
// (API-26). 9007199254740993 printed as 9007199254740992, and
// 18446744073709551615 as 18446744073709552000.
func TestIntegersPast2To53ArePrintedAsSent(t *testing.T) {
	for _, n := range []string{
		"9007199254740993", "-9007199254740993", "9223372036854775807", "-9223372036854775808",
		"18446744073709551615", "123456789012345678901234567890",
	} {
		list := []byte(`{"data":[{"id":` + n + `,"n":` + n + `}]}`)
		object := []byte(`{"data":{"n":` + n + `}}`)
		for name, out := range map[string]string{
			"table":  captureStdout(t, func() { RenderWith(list, Opts{}) }),
			"object": captureStdout(t, func() { RenderWith(object, Opts{}) }),
			"csv":    captureStdout(t, func() { RenderWith(list, Opts{CSV: true}) }),
			"json":   captureStdout(t, func() { RenderWith(list, Opts{JSON: true}) }),
			"ndjson": captureStdout(t, func() { RenderWith(list, Opts{NDJSON: true}) }),
			"quiet":  captureStdout(t, func() { RenderWith(list, Opts{Quiet: true}) }),
		} {
			if !strings.Contains(out, n) {
				t.Errorf("the %s view of %s prints %q", name, n, out)
			}
		}
	}
	// A fraction is still the number it names, rounded for the table as before.
	if got := formatValue(json.Number("0.288613861")); got != "0.2886" {
		t.Errorf("the table prints 0.288613861 as %s", got)
	}
	if got := formatValueExact(json.Number("0.288613861")); got != "0.288613861" {
		t.Errorf("CSV prints 0.288613861 as %s", got)
	}
}
