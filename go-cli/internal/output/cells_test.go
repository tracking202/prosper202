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
	data, err := json.Marshal(payload)
	if err != nil {
		t.Fatal(err)
	}
	out := captureStdout(t, func() { renderCSVData(data, Opts{}) })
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

func checkCSVRoundTrip(t *testing.T, a, b string) {
	t.Helper()
	// encoding/json writes invalid UTF-8 as U+FFFD: compare with what the API could have sent.
	a, b = strings.ToValidUTF8(a, "\ufffd"), strings.ToValidUTF8(b, "\ufffd")
	rows := []interface{}{
		map[string]interface{}{"id": float64(1), "keyword": a, "referer": b},
		map[string]interface{}{"id": float64(2), "keyword": b, "referer": a},
	}
	got := csvOf(t, map[string]interface{}{"data": rows})
	want := [][]string{{"id", "keyword", "referer"}, {"1", csvFold(a), csvFold(b)}, {"2", csvFold(b), csvFold(a)}}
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
	object := csvOf(t, map[string]interface{}{"data": map[string]interface{}{"keyword": a}})
	if len(object) != 2 || len(object[1]) != 2 || object[1][1] != csvFold(a) {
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

// A whole number is printed as the digits the API sent, in the table and in
// CSV, for every integer a float64 holds exactly (up to 2^53). Past that the
// renderers decode into float64 and the digits change (API-26).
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
