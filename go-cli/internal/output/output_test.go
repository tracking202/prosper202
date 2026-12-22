package output

import (
	"bytes"
	"encoding/json"
	"io"
	"math"
	"os"
	"strings"
	"testing"

	"p202/internal/api"
)

// captureStdout captures everything written to os.Stdout during fn().
func captureStdout(t *testing.T, fn func()) string {
	t.Helper()

	oldStdout := os.Stdout
	r, w, err := os.Pipe()
	if err != nil {
		t.Fatalf("os.Pipe() error: %v", err)
	}
	os.Stdout = w

	fn()

	w.Close()
	os.Stdout = oldStdout

	var buf bytes.Buffer
	io.Copy(&buf, r)
	r.Close()

	return buf.String()
}

// captureStderr captures everything written to os.Stderr during fn().
func captureStderr(t *testing.T, fn func()) string {
	t.Helper()

	oldStderr := os.Stderr
	r, w, err := os.Pipe()
	if err != nil {
		t.Fatalf("os.Pipe() error: %v", err)
	}
	os.Stderr = w

	fn()

	w.Close()
	os.Stderr = oldStderr

	var buf bytes.Buffer
	io.Copy(&buf, r)
	r.Close()

	return buf.String()
}

func TestRenderJSONModePrettyPrints(t *testing.T) {
	input := `{"id":1,"name":"test"}`
	out := captureStdout(t, func() {
		Render([]byte(input), true)
	})

	// Pretty-printed JSON should have indentation
	if !strings.Contains(out, "  ") {
		t.Errorf("JSON mode should produce indented output, got:\n%s", out)
	}

	// Verify it's valid JSON
	var parsed interface{}
	trimmed := strings.TrimSpace(out)
	if err := json.Unmarshal([]byte(trimmed), &parsed); err != nil {
		t.Errorf("output is not valid JSON: %v\noutput:\n%s", err, out)
	}

	// Verify the values are preserved
	obj, ok := parsed.(map[string]interface{})
	if !ok {
		t.Fatalf("expected map, got %T", parsed)
	}
	if obj["id"] != float64(1) {
		t.Errorf("id = %v, want 1", obj["id"])
	}
	if obj["name"] != "test" {
		t.Errorf("name = %v, want %q", obj["name"], "test")
	}
}

// Compact is the agent form: the same document as --json on one line, with
// & < > left as they are. Pretty (--json) keeps its indentation and escaping.
func TestRenderJSONCompactVersusPretty(t *testing.T) {
	input := `{"data":[{"id":2,"url":"https://x.example/?a=1&b=<2>"},{"id":1,"name":"n"}],"pagination":{"total":2}}`

	compact := captureStdout(t, func() {
		RenderWith([]byte(input), Opts{JSON: true, Compact: true})
	})
	if strings.Count(compact, "\n") != 1 || !strings.HasSuffix(compact, "}\n") {
		t.Fatalf("compact JSON should be exactly one line, got %q", compact)
	}
	if !strings.Contains(compact, `"url":"https://x.example/?a=1&b=<2>"`) {
		t.Errorf("compact JSON should keep & < > unescaped and have no spaces, got %s", compact)
	}

	pretty := captureStdout(t, func() {
		RenderWith([]byte(input), Opts{JSON: true})
	})
	if !strings.Contains(pretty, "\n  \"data\": [") || !strings.Contains(pretty, `\u0026`) {
		t.Errorf("--json output should stay indented and HTML-escaped as before, got:\n%s", pretty)
	}

	var a, b interface{}
	if err := json.Unmarshal([]byte(compact), &a); err != nil {
		t.Fatalf("compact output is not JSON: %v", err)
	}
	if err := json.Unmarshal([]byte(pretty), &b); err != nil {
		t.Fatalf("pretty output is not JSON: %v", err)
	}
	ca, _ := json.Marshal(a)
	cb, _ := json.Marshal(b)
	if string(ca) != string(cb) {
		t.Errorf("compact and pretty must carry the same document:\n%s\n%s", ca, cb)
	}
}

func TestRenderJSONModeWithArray(t *testing.T) {
	input := `[{"id":1},{"id":2}]`
	out := captureStdout(t, func() {
		Render([]byte(input), true)
	})

	// Should contain indentation (pretty-printed)
	if !strings.Contains(out, "  ") {
		t.Errorf("JSON mode should produce indented output, got:\n%s", out)
	}

	var parsed interface{}
	if err := json.Unmarshal([]byte(strings.TrimSpace(out)), &parsed); err != nil {
		t.Errorf("output is not valid JSON: %v", err)
	}
}

func TestRenderJSONModeWithInvalidJSON(t *testing.T) {
	input := `not json`
	out := captureStdout(t, func() {
		Render([]byte(input), true)
	})

	// Should output raw data followed by newline
	if !strings.Contains(out, "not json") {
		t.Errorf("expected raw data in output, got:\n%s", out)
	}
}

func TestRenderTableWithArrayOfObjects(t *testing.T) {
	input := `[{"id":1,"name":"Campaign A"},{"id":2,"name":"Campaign B"}]`
	out := captureStdout(t, func() {
		Render([]byte(input), false)
	})

	// Should contain table headers
	if !strings.Contains(out, "id") {
		t.Errorf("table should contain 'id' header, got:\n%s", out)
	}
	if !strings.Contains(out, "name") {
		t.Errorf("table should contain 'name' header, got:\n%s", out)
	}

	// Should contain separator line (dashes)
	if !strings.Contains(out, "--") {
		t.Errorf("table should contain separator line, got:\n%s", out)
	}

	// Should contain data values
	if !strings.Contains(out, "Campaign A") {
		t.Errorf("table should contain 'Campaign A', got:\n%s", out)
	}
	if !strings.Contains(out, "Campaign B") {
		t.Errorf("table should contain 'Campaign B', got:\n%s", out)
	}

	// id should appear before name (id is moved to front)
	idIdx := strings.Index(out, "id")
	nameIdx := strings.Index(out, "name")
	if idIdx >= nameIdx {
		t.Errorf("'id' column should appear before 'name', id at %d, name at %d", idIdx, nameIdx)
	}
}

func TestRenderTableWithDataAndPagination(t *testing.T) {
	input := `{
		"data": [
			{"id":1,"name":"Item 1"},
			{"id":2,"name":"Item 2"}
		],
		"pagination": {
			"total": 50,
			"limit": 10,
			"offset": 0
		}
	}`
	out := captureStdout(t, func() {
		Render([]byte(input), false)
	})
	errOut := captureStderr(t, func() {
		Render([]byte(input), false)
	})

	// Should render the data table to stdout
	if !strings.Contains(out, "Item 1") {
		t.Errorf("should contain 'Item 1', got:\n%s", out)
	}
	if !strings.Contains(out, "Item 2") {
		t.Errorf("should contain 'Item 2', got:\n%s", out)
	}

	// Pagination info goes to stderr
	if !strings.Contains(errOut, "Total: 50") {
		t.Errorf("stderr should contain 'Total: 50', got:\n%s", errOut)
	}
	if !strings.Contains(errOut, "Limit: 10") {
		t.Errorf("stderr should contain 'Limit: 10', got:\n%s", errOut)
	}
	if !strings.Contains(errOut, "Offset: 0") {
		t.Errorf("stderr should contain 'Offset: 0', got:\n%s", errOut)
	}
}

func TestRenderSingleObject(t *testing.T) {
	input := `{"id":42,"name":"My Campaign","status":"active"}`
	out := captureStdout(t, func() {
		Render([]byte(input), false)
	})

	// Single object renders as key-value pairs
	if !strings.Contains(out, "id:") {
		t.Errorf("should contain 'id:', got:\n%s", out)
	}
	if !strings.Contains(out, "42") {
		t.Errorf("should contain '42', got:\n%s", out)
	}
	if !strings.Contains(out, "name:") {
		t.Errorf("should contain 'name:', got:\n%s", out)
	}
	if !strings.Contains(out, "My Campaign") {
		t.Errorf("should contain 'My Campaign', got:\n%s", out)
	}
	if !strings.Contains(out, "status:") {
		t.Errorf("should contain 'status:', got:\n%s", out)
	}
	if !strings.Contains(out, "active") {
		t.Errorf("should contain 'active', got:\n%s", out)
	}
}

func TestRenderSingleObjectWrappedInData(t *testing.T) {
	// API responses like GET /campaigns/1 return {"data": {...}}
	input := `{"data":{"id":42,"name":"My Campaign","status":"active"}}`
	out := captureStdout(t, func() {
		Render([]byte(input), false)
	})

	// Should unwrap the "data" envelope and render the inner object
	if !strings.Contains(out, "id:") {
		t.Errorf("should contain 'id:', got:\n%s", out)
	}
	if !strings.Contains(out, "42") {
		t.Errorf("should contain '42', got:\n%s", out)
	}
	if !strings.Contains(out, "name:") {
		t.Errorf("should contain 'name:', got:\n%s", out)
	}
	// Should NOT contain "data:" as a key — it should be unwrapped
	if strings.Contains(out, "data:") {
		t.Errorf("should NOT contain 'data:' key (should unwrap), got:\n%s", out)
	}
}

func TestRenderEmptyArray(t *testing.T) {
	input := `[]`
	// "No results." goes to stderr so stdout stays strictly data.
	out := captureStderr(t, func() {
		Render([]byte(input), false)
	})

	if !strings.Contains(out, "No results.") {
		t.Errorf("empty array should show 'No results.' on stderr, got:\n%s", out)
	}
}

func TestRenderEmptyDataArray(t *testing.T) {
	input := `{"data":[],"pagination":{"total":0,"limit":50,"offset":0}}`
	out := captureStderr(t, func() {
		Render([]byte(input), false)
	})

	if !strings.Contains(out, "No results.") {
		t.Errorf("empty data array should show 'No results.' on stderr, got:\n%s", out)
	}
}

func TestSuccess(t *testing.T) {
	// Success messages go to stderr so they don't corrupt piped data.
	out := captureStderr(t, func() {
		Success("Campaign %s deleted.", "42")
	})

	expected := "Campaign 42 deleted.\n"
	if out != expected {
		t.Errorf("Success() output = %q, want %q", out, expected)
	}
}

func TestSuccessNoArgs(t *testing.T) {
	out := captureStderr(t, func() {
		Success("Operation completed.")
	})

	expected := "Operation completed.\n"
	if out != expected {
		t.Errorf("Success() output = %q, want %q", out, expected)
	}
}

func TestFormatValue(t *testing.T) {
	tests := []struct {
		name  string
		input interface{}
		want  string
	}{
		{
			name:  "nil",
			input: nil,
			want:  "",
		},
		{
			name:  "string",
			input: "hello",
			want:  "hello",
		},
		{
			name:  "float64 integer",
			input: float64(42),
			want:  "42",
		},
		{
			name:  "float64 decimal",
			input: float64(3.14),
			want:  "3.14",
		},
		{
			name:  "float64 zero",
			input: float64(0),
			want:  "0",
		},
		{
			name:  "float64 negative integer",
			input: float64(-5),
			want:  "-5",
		},
		{
			name:  "float64 large integer",
			input: float64(1000000),
			want:  "1000000",
		},
		// Money the API sends as numbers: cents stay cents, a finer amount keeps up
		// to four decimals as a long decimal string does, and none reads as zero.
		{name: "float64 cents", input: float64(12.5), want: "12.50"},
		{name: "float64 sub-cent CPC", input: float64(0.00125), want: "0.0013"},
		{name: "float64 half-cent CPC", input: float64(0.015), want: "0.015"},
		{name: "float64 computed metric", input: float64(0.288613861), want: "0.2886"},
		{name: "float64 smallest stored amount", input: float64(0.00001), want: "0.00001"},
		{name: "float64 negative sub-cent", input: float64(-0.00001), want: "-0.00001"},
		{name: "float64 large amount", input: float64(1234567.89), want: "1234567.89"},
		{
			name:  "bool true",
			input: true,
			want:  "true",
		},
		{
			name:  "bool false",
			input: false,
			want:  "false",
		},
		{
			name:  "nested object",
			input: map[string]interface{}{"key": "value"},
			want:  `{"key":"value"}`,
		},
		{
			name:  "nested array",
			input: []interface{}{"a", "b"},
			want:  `["a","b"]`,
		},
		{
			name:  "empty string",
			input: "",
			want:  "",
		},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			got := formatValue(tt.input)
			if got != tt.want {
				t.Errorf("formatValue(%v) = %q, want %q", tt.input, got, tt.want)
			}
		})
	}
}

func TestRenderTableIdColumnFirst(t *testing.T) {
	// Verify that the "id" column is moved to the front even when other
	// columns come alphabetically before it.
	input := `[{"alpha":"a","id":1,"zeta":"z"}]`
	out := captureStdout(t, func() {
		Render([]byte(input), false)
	})

	lines := strings.Split(out, "\n")
	if len(lines) < 1 {
		t.Fatal("expected at least one line of output")
	}

	headerLine := lines[0]
	idIdx := strings.Index(headerLine, "id")
	alphaIdx := strings.Index(headerLine, "alpha")
	zetaIdx := strings.Index(headerLine, "zeta")

	if idIdx < 0 || alphaIdx < 0 || zetaIdx < 0 {
		t.Fatalf("expected all columns in header, got: %q", headerLine)
	}
	if idIdx >= alphaIdx {
		t.Errorf("'id' should come before 'alpha' in header, got: %q", headerLine)
	}
	if alphaIdx >= zetaIdx {
		t.Errorf("'alpha' should come before 'zeta' in header, got: %q", headerLine)
	}
}

func TestRenderNonJSONData(t *testing.T) {
	input := `plain text response`
	out := captureStdout(t, func() {
		Render([]byte(input), false)
	})

	if !strings.Contains(out, "plain text response") {
		t.Errorf("non-JSON data should be passed through, got:\n%s", out)
	}
}

func TestRenderTableMissingFieldsInSomeRows(t *testing.T) {
	// When some objects have fields others don't, the table should still render
	input := `[{"id":1,"name":"A"},{"id":2,"extra":"value"}]`
	out := captureStdout(t, func() {
		Render([]byte(input), false)
	})

	// Should contain all columns: id, extra, name
	if !strings.Contains(out, "id") {
		t.Errorf("should contain 'id' column, got:\n%s", out)
	}
	if !strings.Contains(out, "name") {
		t.Errorf("should contain 'name' column, got:\n%s", out)
	}
	if !strings.Contains(out, "extra") {
		t.Errorf("should contain 'extra' column, got:\n%s", out)
	}
}

func TestRenderPaginationPartialFields(t *testing.T) {
	// pagination with only some fields present
	input := `{"data":[{"id":1}],"pagination":{"total":10}}`
	out := captureStderr(t, func() {
		Render([]byte(input), false)
	})

	if !strings.Contains(out, "Total: 10") {
		t.Errorf("should contain 'Total: 10' on stderr, got:\n%s", out)
	}
	// Should NOT contain "Limit" since limit is not present
	lines := strings.Split(out, "\n")
	paginationFound := false
	for _, line := range lines {
		if strings.Contains(line, "Total:") {
			paginationFound = true
			if strings.Contains(line, "Limit") {
				t.Errorf("should not contain 'Limit' when limit is absent, got: %q", line)
			}
		}
	}
	if !paginationFound {
		t.Error("pagination line with 'Total:' not found")
	}
}

func TestRenderQuietIdOnly(t *testing.T) {
	input := `{"data":[{"aff_campaign_id":90008,"name":"A"},{"aff_campaign_id":90010,"name":"B"}]}`
	out := captureStdout(t, func() {
		RenderWith([]byte(input), Opts{Quiet: true})
	})
	if strings.TrimSpace(out) != "90008\n90010" {
		t.Errorf("quiet output = %q, want two ids one per line", out)
	}
}

func TestRenderQuietPrefersTheRowsOwnPrimaryKeyOverUserId(t *testing.T) {
	// user_id is a foreign key on almost every row; printing it as the id
	// hands scripts the OWNER's id to feed into get/delete. Each row here
	// carries its entity's primary key plus user_id, and the primary key
	// must win.
	// Row shapes mirror the API's actual response schemas (docs/openapi.yaml)
	// for each list endpoint, including the foreign keys that ride along; the
	// ids are chosen so a wrong pick is visible.
	cases := map[string]string{
		`{"data":[{"registration_id":2,"app_key":"525463029","user_id":1}]}`:            "2",
		`{"data":[{"encoding_id":7,"registration_id":2,"user_id":1}]}`:                  "7",
		`{"data":[{"postback_id":31,"user_id":1,"registration_id":2,"campaign_id":9}]}`: "31",
		`{"data":[{"event_id":12,"user_id":1,"event_name":"Black Friday"}]}`:            "12",
		`{"data":[{"model_id":3,"user_id":1,"model_name":"U-shaped"}]}`:                 "3",
		`{"data":[{"snapshot_id":44,"model_id":3,"user_id":1}]}`:                        "44",
		`{"data":[{"export_id":5,"user_id":1,"model_id":3}]}`:                           "5",
		`{"data":[{"subscription_id":8,"customer_id":21,"user_id":1}]}`:                 "8",
		`{"data":[{"customer_id":21,"user_id":1,"company":"Acme"}]}`:                    "21",
		`{"data":[{"company_id":6,"name":"Acme","domain":"acme.io"}]}`:                  "6",
		`{"data":[{"product_id":9,"sku":"pro-annual"}]}`:                                "9",
		`{"data":[{"field_id":2,"field_key":"plan","user_id":1}]}`:                      "2",
		`{"data":[{"webhook_id":4,"webhook_url":"https://x","user_id":1}]}`:             "4",
		`{"data":[{"delivery_id":15,"webhook_id":4,"user_id":1}]}`:                      "15",
		`{"data":[{"integration_id":3,"provider":"stripe","user_id":1}]}`:               "3",
		`{"data":[{"alias_id":11,"alias_type":"email"}]}`:                               "11",
		// Core entities, whose rows carry other entities' keys as references.
		`{"data":[{"click_id":6,"aff_campaign_id":2,"ppc_account_id":1,"landing_page_id":4,"rotator_id":null,"rule_id":null,"user_id":1}]}`: "6",
		`{"data":[{"conv_id":3,"click_id":6,"campaign_id":2,"user_id":1}]}`:                                                                 "3",
		`{"data":[{"tracker_id":7,"aff_campaign_id":2,"ppc_account_id":1,"text_ad_id":5,"landing_page_id":4,"rotator_id":0,"user_id":1}]}`:  "7",
		`{"data":[{"text_ad_id":5,"aff_campaign_id":2,"landing_page_id":4,"user_id":1}]}`:                                                   "5",
		`{"data":[{"landing_page_id":4,"aff_campaign_id":2,"user_id":1}]}`:                                                                  "4",
		`{"data":[{"aff_campaign_id":2,"aff_network_id":1,"user_id":1}]}`:                                                                   "2",
		`{"data":[{"ppc_account_id":3,"ppc_network_id":1,"user_id":1}]}`:                                                                    "3",
		`{"data":[{"rule_id":9,"rotator_id":1,"weight":50}]}`:                                                                               "9",
		// Goals: a goal row owns goal_id; its outcomes, versions' encodings and
		// the conversion a goal writes carry it as a reference.
		`{"data":{"goal_id":12}}`: "12",
		`{"data":[{"goal_id":12,"scope":"campaign","scope_id":316,"current_version":1}]}`:                                     "12",
		`{"data":[{"outcome_id":40,"subject_type":"click","subject_id":6,"goal_id":12,"campaign_id":316,"conversion_id":3}]}`: "40",
		`{"data":[{"outcome_id":9007199254740993,"subject_type":"click","subject_id":6,"goal_id":12}]}`:                       "9007199254740993",
		`{"data":[{"encoding_id":7,"registration_id":2,"goal_id":12,"user_id":1}]}`:                                           "7",
		`{"data":[{"conv_id":3,"click_id":6,"goal_id":12,"user_id":1}]}`:                                                      "3",
	}
	for input, want := range cases {
		out := captureStdout(t, func() {
			RenderWith([]byte(input), Opts{Quiet: true})
		})
		if strings.TrimSpace(out) != want {
			t.Errorf("quiet output for %s = %q, want %q", input, out, want)
		}
	}
}

func TestRenderFieldsSelection(t *testing.T) {
	input := `[{"id":1,"name":"A","total_net":5,"roi":10}]`
	out := captureStdout(t, func() {
		RenderWith([]byte(input), Opts{Fields: []string{"id", "roi"}, RawHeaders: true})
	})
	if !strings.Contains(out, "roi") || strings.Contains(out, "name") {
		t.Errorf("fields selection should include roi, exclude name, got:\n%s", out)
	}
}

func TestRenderFriendlyHeaders(t *testing.T) {
	input := `[{"id":1,"total_net":5}]`
	out := captureStdout(t, func() {
		RenderWith([]byte(input), Opts{})
	})
	if !strings.Contains(out, "Profit") {
		t.Errorf("total_net should render as friendly header 'Profit', got:\n%s", out)
	}
	rawOut := captureStdout(t, func() {
		RenderWith([]byte(input), Opts{RawHeaders: true})
	})
	if !strings.Contains(rawOut, "total_net") {
		t.Errorf("--raw-headers should keep 'total_net', got:\n%s", rawOut)
	}
}

func TestRenderSeparatorSpansColumnWidth(t *testing.T) {
	// The dash separator under a wide value column must span the value width,
	// not just the (short) header length.
	input := `[{"id":1,"name":"A Very Long Campaign Name Here"}]`
	out := captureStdout(t, func() {
		RenderWith([]byte(input), Opts{})
	})
	var sepLine string
	for _, ln := range strings.Split(out, "\n") {
		if strings.Contains(ln, "----") {
			sepLine = ln
		}
	}
	// "name" header is 4 chars but the value is long; separator must be wider.
	dashes := strings.Count(sepLine, "-")
	if dashes < len("A Very Long Campaign Name Here") {
		t.Errorf("separator should span the widest cell, got %d dashes in %q", dashes, sepLine)
	}
}

func TestRenderNDJSON(t *testing.T) {
	input := `{"data":[{"id":1},{"id":2}]}`
	out := captureStdout(t, func() {
		RenderWith([]byte(input), Opts{NDJSON: true})
	})
	lines := strings.Split(strings.TrimSpace(out), "\n")
	if len(lines) != 2 || !strings.Contains(lines[0], "\"id\":1") {
		t.Errorf("ndjson should emit one compact object per line, got:\n%s", out)
	}
}

// A truncated answer's flag sits beside its rows, as masked does: each NDJSON
// line carries it, so a reader summing the lines knows rows remain. A
// `truncated` that is not true (false, or a count) stamps nothing and leaves
// masked read.
func TestRenderNDJSONStampsATruncatedAnswersLines(t *testing.T) {
	out := captureStdout(t, func() {
		RenderWith([]byte(`{"data":[{"id":1},{"id":2}],"truncated":true,"limit":2}`), Opts{NDJSON: true})
	})
	lines := strings.Split(strings.TrimSpace(out), "\n")
	if len(lines) != 2 || !strings.Contains(lines[0], `"truncated":true`) || !strings.Contains(lines[1], `"truncated":true`) {
		t.Errorf("every line carries truncated, got:\n%s", out)
	}
	for _, body := range []string{
		`{"data":[{"id":1}],"truncated":false}`,
		`{"data":[{"id":1}],"truncated":3,"masked":true}`,
	} {
		out = captureStdout(t, func() { RenderWith([]byte(body), Opts{NDJSON: true}) })
		if strings.Contains(out, "truncated") {
			t.Errorf("%s: no stamp, got %s", body, out)
		}
		if strings.Contains(body, "masked") && !strings.Contains(out, `"masked":true`) {
			t.Errorf("%s: a count in truncated must not unread masked, got %s", body, out)
		}
	}
}

// A row JSON cannot carry was left out of --ndjson with nothing said. No decoded answer holds one, so the rows are
// given here: the lines are all or none, and the error is the server's (exit 4) with its next step.
func TestNDJSONLinesFailOnARowTheyCannotEncode(t *testing.T) {
	lines, err := ndjsonLines([]map[string]interface{}{{"id": 1}, {"id": 2, "total_net": math.Inf(1)}}, false, true)
	if err == nil || lines != nil {
		t.Fatalf("an unencodable row: %q, %v; want no lines and an error", lines, err)
	}
	if api.ErrorCategory(err) != "server" || !strings.Contains(err.Error(), "row 2 could not be encoded as JSON") ||
		!strings.Contains(api.HintFor(err), "--json") {
		t.Errorf("%v: category %q, hint %q", err, api.ErrorCategory(err), api.HintFor(err))
	}

	lines, err = ndjsonLines([]map[string]interface{}{{"id": 1}, {"id": 2}}, true, true)
	want := `{"id":1,"masked":true,"truncated":true}` + "\n" + `{"id":2,"masked":true,"truncated":true}` + "\n"
	if err != nil || string(lines) != want {
		t.Errorf("rows that encode: %q, %v; want %q", lines, err, want)
	}
	out := captureStdout(t, func() { err = RenderWith([]byte(`{"data":[{"id":1}],"masked":true}`), Opts{NDJSON: true}) })
	if err != nil || out != `{"id":1,"masked":true}`+"\n" {
		t.Errorf("RenderWith --ndjson: %q, %v", out, err)
	}
}

func TestTrimLongDecimal(t *testing.T) {
	cases := map[string]string{
		"0.288613861":   "0.2886",
		"-54.807953180": "-54.808",
		"2.20":          "2.20",  // <=4 decimals untouched
		"90008":         "90008", // integer untouched
		"Bing - Search": "Bing - Search",
		"0.00001":       "0.00001", // smaller than four decimals show: not "0"
	}
	for in, want := range cases {
		if got := trimLongDecimal(in); got != want {
			t.Errorf("trimLongDecimal(%q) = %q, want %q", in, got, want)
		}
	}
}

// --- terminal hardening ---

func TestTerminalCellStripsAnsiEscapes(t *testing.T) {
	got := terminalCell("evil\x1b[2J\x1b[0;31mred")
	if strings.Contains(got, "\x1b") {
		t.Errorf("terminalCell left an ESC byte in %q", got)
	}
	if !strings.Contains(got, "evil") || !strings.Contains(got, "red") {
		t.Errorf("visible text should survive, got %q", got)
	}
}

func TestTerminalCellDropsInvisibleAndBidi(t *testing.T) {
	got := terminalCell("safe\u202E\u2066\u200B\uFEFFtext")
	if got != "safetext" {
		t.Errorf("terminalCell = %q, want %q", got, "safetext")
	}
	// Tag characters spell out invisible ASCII.
	got = terminalCell("x\U000E0069\U000E0067y")
	if got != "xy" {
		t.Errorf("terminalCell = %q, want %q", got, "xy")
	}
}

func TestTerminalCellCollapsesControlRunsAndKeepsColumns(t *testing.T) {
	if got := terminalCell("a\n\t\r\x00b"); got != "a b" {
		t.Errorf("terminalCell = %q, want %q", got, "a b")
	}
	if got := terminalCell("plain keyword 42"); got != "plain keyword 42" {
		t.Errorf("plain text must pass unchanged, got %q", got)
	}
}

func TestTableRenderingSanitizesCellsButJSONStaysRaw(t *testing.T) {
	payload := []byte("{\"data\":[{\"name\":\"kw\\u001b[2Jboom\",\"total_clicks\":3}]}")

	table := captureStdout(t, func() { RenderWith(payload, Opts{}) })
	if strings.Contains(table, "\x1b") {
		t.Errorf("table output contains a raw ESC byte:\n%q", table)
	}
	if !strings.Contains(table, "boom") {
		t.Errorf("visible text should survive in the table:\n%q", table)
	}

	raw := captureStdout(t, func() { RenderWith(payload, Opts{JSON: true}) })
	if !strings.Contains(raw, "\\u001b") && !strings.Contains(raw, "\x1b") {
		t.Errorf("JSON output must keep the raw value for machine consumers:\n%q", raw)
	}
}

func TestQuietIdSkipsANullForeignKeyRatherThanDroppingTheRow(t *testing.T) {
	// An LTV customer row selects customer_id AND company_id, and company_id
	// is NULL for a customer attached to no company. Returning on key
	// presence printed the company's id when set and nothing at all when
	// null, so `p202 ltv customers <id> -q` silently produced no output for
	// the ordinary case.
	for name, row := range map[string]map[string]interface{}{
		"no company":   {"customer_id": 8821, "company_id": nil, "user_id": 1},
		"with company": {"customer_id": 8821, "company_id": 44, "user_id": 1},
	} {
		if got := idOf(row); got != "8821" {
			t.Errorf("%s: idOf = %q, want \"8821\"", name, got)
		}
	}
}

// A masked answer (a role without access_to_campaign_data) says so in every
// view: the table and CSV with a note on stderr (their cells are blank), each
// NDJSON line with "masked": true, JSON as the server sent it, and stderr
// left to errors in the machine views.
func TestAMaskedAnswerSaysSoInEveryView(t *testing.T) {
	masked := []byte(`{"data":[{"name":"A","total_clicks":null,"epc":2.5}],"masked":true}`)
	plain := []byte(`{"data":[{"name":"A","total_clicks":4,"epc":2.5}]}`)

	for _, view := range []struct {
		name string
		opts Opts
		note bool
	}{
		{"table", Opts{}, true},
		{"csv", Opts{CSV: true}, true},
		{"json", Opts{JSON: true}, false},
		{"ndjson", Opts{NDJSON: true}, false},
	} {
		var stdout string
		stderr := captureStderr(t, func() {
			stdout = captureStdout(t, func() { RenderWith(masked, view.opts) })
		})
		if got := strings.Contains(stderr, MaskedNote); got != view.note {
			t.Errorf("%s: note on stderr = %v, want %v (stderr %q)", view.name, got, view.note, stderr)
		}
		if !view.note && stderr != "" {
			t.Errorf("%s: stderr is for errors, got %q", view.name, stderr)
		}
		if view.name == "ndjson" && !strings.Contains(stdout, `"masked":true`) {
			t.Errorf("ndjson: each line carries the flag, got %q", stdout)
		}
		if view.name == "json" && !strings.Contains(stdout, `"masked": true`) {
			t.Errorf("json: the flag is in the answer, got %q", stdout)
		}

		stderr = captureStderr(t, func() {
			_ = captureStdout(t, func() { RenderWith(plain, view.opts) })
		})
		if stderr != "" {
			t.Errorf("%s: an unmasked answer printed %q", view.name, stderr)
		}
	}
}
