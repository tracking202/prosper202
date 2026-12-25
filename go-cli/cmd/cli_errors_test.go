package cmd

import (
	"bytes"
	"encoding/json"
	"fmt"
	"go/ast"
	"go/parser"
	"go/token"
	"net/http"
	"path/filepath"
	"strconv"
	"strings"
	"testing"

	"p202/internal/api"
)

func TestExitCodeForError_SeesThroughWrapping(t *testing.T) {
	cases := []struct {
		name string
		err  error
		want int
	}{
		{"bare 401", &api.APIError{Status: 401, Message: "bad key"}, ExitAuth},
		{"wrapped 401", fmt.Errorf("fetching historical data: %w", &api.APIError{Status: 401}), ExitAuth},
		{"wrapped 500", fmt.Errorf("fetching: %w", &api.APIError{Status: 500}), ExitServer},
		{"wrapped network", fmt.Errorf("fetching: %w", &api.RequestError{Kind: "network", Op: "GET", Err: fmt.Errorf("refused")}), ExitNetwork},
		{"hinted wrapped 403", withHint(fmt.Errorf("x: %w", &api.APIError{Status: 403}), "check key"), ExitAuth},
		{"validation", validationError("bad flag"), ExitValidation},
		{"wrapped validation", fmt.Errorf("outer: %w", validationError("bad flag")), ExitValidation},
		{"partial", partialFailureError("2 of 5 failed"), ExitPartialFailure},
		{"plain", fmt.Errorf("something"), ExitValidation},
		{"nil", nil, ExitOK},
	}
	for _, tc := range cases {
		if got := exitCodeForError(tc.err); got != tc.want {
			t.Errorf("%s: exit code = %d, want %d", tc.name, got, tc.want)
		}
	}
}

func TestHintFor_ExplicitHintWins(t *testing.T) {
	err := validationError("--tracker is required").WithHint("run `p202 tracker list`")
	if got := hintFor(err); got != "run `p202 tracker list`" {
		t.Errorf("hint = %q", got)
	}
	wrapped := withHint(fmt.Errorf("fetch: %w", &api.APIError{Status: 401}), "custom")
	if got := hintFor(wrapped); got != "custom" {
		t.Errorf("explicit hint should win over the 401 default, got %q", got)
	}
	// Generic API hints still apply to bare API errors.
	if got := hintFor(&api.APIError{Status: 500}); !strings.Contains(got, "system health") {
		t.Errorf("5xx hint = %q", got)
	}
	if got := hintFor(&api.APIError{Status: 429}); !strings.Contains(got, "Rate limited") {
		t.Errorf("429 hint = %q", got)
	}
}

// A 429 is not an input error: it has its own category and exit code, the
// envelope carries the wait, and neither the class-wide hint nor the --help
// fallback tells the agent to change its flags.
func TestA429IsRateLimitedWithItsWaitInTheEnvelope(t *testing.T) {
	old := activeCommandPath
	defer func() { activeCommandPath = old }()
	activeCommandPath = "p202 sync plan"

	err := fmt.Errorf("planning: %w", &api.APIError{Status: 429, Message: "Rate limit exceeded", RetryAfter: 41})
	if code := exitCodeForError(err); code != ExitRateLimited {
		t.Errorf("exit = %d, want %d", code, ExitRateLimited)
	}
	hint := hintFor(err)
	if !strings.Contains(hint, "Wait 41 seconds") || strings.Contains(hint, "--help") {
		t.Errorf("hint = %q, want the wait and no --help", hint)
	}
	env := errorEnvelope(err)["error"].(map[string]interface{})
	if env["category"] != "rate_limited" || env["exit_code"] != ExitRateLimited || env["retry_after_seconds"] != 41 || env["http_status"] != 429 {
		t.Errorf("envelope = %v", env)
	}

	jsonOutput, ndjsonOutput = true, false
	defer func() { jsonOutput, ndjsonOutput = false, false }()
	var buf bytes.Buffer
	printError(&buf, err)
	var parsed map[string]map[string]interface{}
	if jErr := json.Unmarshal(buf.Bytes(), &parsed); jErr != nil {
		t.Fatalf("--json error output is not JSON: %v\n%s", jErr, buf.String())
	}
	if parsed["error"]["retry_after_seconds"] != float64(41) || parsed["error"]["category"] != "rate_limited" {
		t.Errorf("printed envelope = %v", parsed["error"])
	}

	// No wait known: no retry_after_seconds, and the hint still says to wait.
	bare := errorEnvelope(&api.APIError{Status: 429})["error"].(map[string]interface{})
	if _, has := bare["retry_after_seconds"]; has || !strings.Contains(fmt.Sprint(bare["hint"]), "Wait a minute") {
		t.Errorf("bare 429 envelope = %v", bare)
	}
	if code := exitCodeForError(&api.APIError{Status: 422}); code != ExitValidation {
		t.Errorf("a 422 still exits %d, got %d", ExitValidation, code)
	}
}

func TestHintFor_GenericHelpFallback(t *testing.T) {
	old := activeCommandPath
	defer func() { activeCommandPath = old }()
	activeCommandPath = "p202 rotator create"
	if got := hintFor(validationError("required flag --name is missing")); !strings.Contains(got, "p202 rotator create --help") {
		t.Errorf("expected --help fallback naming the command, got %q", got)
	}
	activeCommandPath = ""
	if got := hintFor(validationError("required flag --name is missing")); got != "" {
		t.Errorf("no command path: expected no fallback hint, got %q", got)
	}
}

// hintFor(nil) panicked in unknownInputHint, which would hide the failure being reported.
func TestHintForNilIsNoHint(t *testing.T) {
	old := activeCommandPath
	defer func() { activeCommandPath = old }()
	// A known command, so the --help fallback is in reach.
	activeCommandPath = "p202 rotator create"
	for name, fn := range map[string]func(error) string{
		"hintFor":          hintFor,
		"rawHintFor":       rawHintFor,
		"unknownInputHint": unknownInputHint,
	} {
		if got := fn(nil); got != "" {
			t.Errorf("%s(nil) = %q, want no hint", name, got)
		}
	}
}

func TestErrorEnvelope(t *testing.T) {
	old := activeCommandPath
	defer func() { activeCommandPath = old }()
	activeCommandPath = "p202 campaign create"

	err := fmt.Errorf("creating campaign: %w", &api.APIError{
		Status: 422, Message: "validation failed", Code: "validation_failed",
		FieldErrors: map[string]string{"campaign_name": "required"},
	})
	env := errorEnvelope(err)["error"].(map[string]interface{})
	if env["category"] != "validation" || env["exit_code"] != ExitValidation {
		t.Errorf("category/exit = %v/%v", env["category"], env["exit_code"])
	}
	if env["http_status"] != 422 {
		t.Errorf("http_status = %v", env["http_status"])
	}
	if env["api_code"] != "validation_failed" {
		t.Errorf("api_code = %v", env["api_code"])
	}
	// A server older than the codes sends none, and the envelope names none.
	if _, ok := errorEnvelope(&api.APIError{Status: 404, Message: "Not found"})["error"].(map[string]interface{})["api_code"]; ok {
		t.Error("api_code without a code from the server")
	}
	if env["command"] != "p202 campaign create" {
		t.Errorf("command = %v", env["command"])
	}
	fe, _ := env["field_errors"].(map[string]string)
	if fe["campaign_name"] != "required" {
		t.Errorf("field_errors = %v", env["field_errors"])
	}
	if env["hint"] == nil || env["hint"] == "" {
		t.Error("expected a hint for a 422 with field errors")
	}
}

func TestPrintError_JSONVsText(t *testing.T) {
	oldJSON, oldND := jsonOutput, ndjsonOutput
	defer func() { jsonOutput, ndjsonOutput = oldJSON, oldND }()
	err := withHint(fmt.Errorf("fetching: %w", &api.APIError{Status: 401, Message: "bad key"}), "set a key")

	jsonOutput, ndjsonOutput = true, false
	var buf bytes.Buffer
	printError(&buf, err)
	var parsed map[string]map[string]interface{}
	if jErr := json.Unmarshal(buf.Bytes(), &parsed); jErr != nil {
		t.Fatalf("--json error output is not JSON: %v\n%s", jErr, buf.String())
	}
	if parsed["error"]["category"] != "auth" || parsed["error"]["hint"] != "set a key" || parsed["error"]["exit_code"] != float64(ExitAuth) {
		t.Errorf("envelope = %v", parsed["error"])
	}

	jsonOutput, ndjsonOutput = false, false
	buf.Reset()
	printError(&buf, err)
	out := buf.String()
	if !strings.HasPrefix(out, "Error [auth]: ") || !strings.Contains(out, "\nHint: set a key\n") {
		t.Errorf("text output = %q", out)
	}
}

func TestRecoverCommandContext(t *testing.T) {
	oldPath, oldJSON, oldND := activeCommandPath, jsonOutput, ndjsonOutput
	defer func() { activeCommandPath, jsonOutput, ndjsonOutput = oldPath, oldJSON, oldND }()

	activeCommandPath, jsonOutput, ndjsonOutput = "", false, false
	recoverCommandContext([]string{"campaign", "get", "--json"})
	if activeCommandPath != "p202 campaign get" {
		t.Errorf("command path = %q, want p202 campaign get", activeCommandPath)
	}
	if !jsonOutput {
		t.Error("--json should select the JSON envelope even when Cobra never parsed flags")
	}

	activeCommandPath, jsonOutput, ndjsonOutput = "", false, false
	recoverCommandContext([]string{"bogus", "--ndjson"})
	if activeCommandPath != "p202" {
		t.Errorf("unknown command path = %q, want p202", activeCommandPath)
	}
	if !ndjsonOutput {
		t.Error("--ndjson should select the JSON envelope")
	}

	// Flags after "--" belong to the wrapped command (exec), not to p202.
	activeCommandPath, jsonOutput, ndjsonOutput = "", false, false
	recoverCommandContext([]string{"exec", "--all-profiles", "--", "campaign", "list", "--json"})
	if activeCommandPath != "p202 exec" || jsonOutput {
		t.Errorf("exec: path %q json=%v, want p202 exec and json=false", activeCommandPath, jsonOutput)
	}

	// A path recorded by PersistentPreRunE is kept.
	activeCommandPath = "p202 forecast"
	recoverCommandContext([]string{"campaign"})
	if activeCommandPath != "p202 forecast" {
		t.Errorf("recorded path overwritten: %q", activeCommandPath)
	}
}

func TestArgCountErrorNamesCommandInEnvelope(t *testing.T) {
	// Cobra rejects a missing positional argument before PersistentPreRunE
	// runs; the envelope must still carry the command and the --help hint.
	old := activeCommandPath
	defer func() { activeCommandPath = old }()
	activeCommandPath = ""

	_, _, err := executeCommand("campaign", "get")
	if err == nil {
		t.Fatal("expected an argument-count error")
	}
	recoverCommandContext([]string{"campaign", "get"})
	env := errorEnvelope(err)["error"].(map[string]interface{})
	if env["command"] != "p202 campaign get" {
		t.Errorf("command = %v, want p202 campaign get", env["command"])
	}
	if hint, _ := env["hint"].(string); !strings.Contains(hint, "p202 campaign get --help") {
		t.Errorf("hint = %q, want a pointer to `p202 campaign get --help`", hint)
	}
	if env["exit_code"] != ExitValidation {
		t.Errorf("exit_code = %v, want %d", env["exit_code"], ExitValidation)
	}
}

// A 409 is three unrelated situations. An agent reading "update it instead of
// creating" after an interrupted apply would do the wrong thing, so each shape
// must resolve to its own next step.
func TestConflictHintsAreSpecificPerCause(t *testing.T) {
	cases := []struct {
		name    string
		message string
		want    string
	}{
		{
			name:    "in flight idempotency retry",
			message: "A request with this Idempotency-Key is still in flight; retry once it completes to receive the recorded response.",
			want:    "Wait, then retry the same command",
		},
		{
			name:    "spent idempotency key",
			message: "A previous request with this Idempotency-Key did not finish, so whether it created the record is unknown and this key can be neither replayed nor reused.",
			want:    "retry with a new --idempotency-key",
		},
		{
			name:    "interrupted apply",
			message: "Change chg_0123456789abcdef01234567 was claimed for apply by a process that never finished, so whether the write landed is unknown - it is now recorded as apply_interrupted.",
			want:    "stage it again if it did not",
		},
		{
			name:    "staged change in the wrong state",
			message: "Change chg_0123456789abcdef01234567 is applied, not staged - nothing to apply.",
			want:    "p202 change show",
		},
		{
			name:    "an actual duplicate still gets the create/update hint",
			message: "A campaign with that name already exists",
			want:    "update` it instead of creating",
		},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			got := hintFor(&api.APIError{Status: 409, Message: tc.message})
			if !strings.Contains(got, tc.want) {
				t.Errorf("hintFor(409 %q)\n  got:  %q\n  want substring: %q", tc.name, got, tc.want)
			}
		})
	}
}

// A class-wide hint names the failing command's own list/update sibling
// where the tree has one, and keeps its generic words where it does not.
func TestHintForNamesTheSiblingCommand(t *testing.T) {
	old := activeCommandPath
	defer func() { activeCommandPath = old }()

	activeCommandPath = "p202 campaign get"
	if got := hintFor(&api.APIError{Status: 404}); !strings.Contains(got, "Run `p202 campaign list`") || strings.Contains(got, "...") {
		t.Errorf("404 from campaign get: hint = %q", got)
	}
	activeCommandPath = "p202 tracker create"
	if got := hintFor(&api.APIError{Status: 409}); !strings.Contains(got, "`p202 tracker list`") || !strings.Contains(got, "`p202 tracker update`") {
		t.Errorf("409 from tracker create: hint = %q", got)
	}
	// `ltv customer` has no list (it is `ltv customers`): no invented command.
	activeCommandPath = "p202 ltv customer update"
	if got := hintFor(&api.APIError{Status: 404}); strings.Contains(got, "p202 ltv customer list") || !strings.Contains(got, "`... list`") {
		t.Errorf("404 from ltv customer update: hint = %q", got)
	}
}

func TestCanonicalFlagsSpellsKnownFlagsAsHelpDoes(t *testing.T) {
	for _, tc := range []struct{ in, want string }{
		{"--aff_campaign_id is required", "--aff-campaign-id is required"},
		{"window --time_from/--time_to", "window --time-from/--time-to"},
		{"use `--user_active 1`", "use `--user-active 1`"},
		{"--not_a_flag stays as typed", "--not_a_flag stays as typed"},
		{"value \"x--aff_campaign_id\" is quoted text", "value \"x--aff_campaign_id\" is quoted text"},
	} {
		if got := canonicalFlags(tc.in); got != tc.want {
			t.Errorf("canonicalFlags(%q) = %q, want %q", tc.in, got, tc.want)
		}
	}
	err := validationError("--%s is required", "aff_campaign_id").WithHint("Pass --%s.", "aff_campaign_id")
	if err.Error() != "--aff-campaign-id is required" || hintFor(err) != "Pass --aff-campaign-id." {
		t.Errorf("error %q / hint %q, want both in kebab-case", err.Error(), hintFor(err))
	}
}

// A write the AI agent limits' lock put off (details.reason
// agent_limits_busy) never reached the command's own handler, so no command
// gives the reason its own 409 has: OpenAI refused it, the id was used, the
// figures moved. TestConflictsAreReadThroughRefusalStatus finds the rest.
func TestAWriteTheAgentLimitsPutOffHasNoReasonOfTheCommands(t *testing.T) {
	for name, c := range map[string]struct {
		wrap func(error) error
		own  string
	}{
		"ad-campaign": {func(err error) error { return adCampaignWriteFailure(err, "1", "campaigns", "cmpn_101") }, "refused it"},
		"maxx":        {func(err error) error { return maxxWriteFailure(err, maxxExperimentListHint, "read it") }, "refused it"},
		"event":       {hintEventError, "already used"},
		"extension":   {hintExtensionError, "extension get"},
		"learning":    {hintLearningError, "Another run"},
		"licence":     {licenceError, "system licence show"},
		"test plan":   {func(err error) error { return testPlanFailure(err, "p202 rotator get 1") }, "second version"},
		"company":     {ltvCompanyConflict, "names the company"},
		"product":     {ltvProductDeleteRefused, "Nothing was deleted"},
		"references":  {func(err error) error { return ltvReferenceRefused(err, "7") }, "Nothing was written"},
		"clicks":      {func(err error) error { return clickDeleteRequestError(err, false, "", []string{"1"}) }, "Nothing was deleted"},
	} {
		answer := func(reason string) error {
			return c.wrap(&api.APIError{Status: http.StatusConflict, Raw: map[string]interface{}{"details": map[string]interface{}{"reason": reason}}})
		}
		if hint := hintFor(answer("agent_limits_busy")); !strings.HasPrefix(hint, "Nothing was sent.") || strings.Contains(hint, c.own) {
			t.Errorf("%s: hint %q", name, hint)
		}
		if hint := hintFor(answer("refused")); !strings.Contains(hint, c.own) {
			t.Errorf("%s, a refusal of its own: hint %q, want one with %q", name, hint, c.own)
		}
	}

	// A batch that stopped at one still says where to go on from.
	busy := &api.APIError{Status: http.StatusConflict, Raw: map[string]interface{}{"details": map[string]interface{}{"reason": "agent_limits_busy"}}}
	if hint := hintFor(batchStopped(busy, busy, []string{"campaign delete 4"}, 2)); !strings.HasPrefix(hint, "Nothing was sent.") || !strings.Contains(hint, "2 command(s) before it already ran") {
		t.Errorf("a batch: hint %q", hint)
	}
}

// A command that picks a hint by a 409 asks refusalStatus() for the status:
// a comparison of .Status with 409, or a switch on .Status with a case for
// it, would give the command's own reason for a write the AI agent limits
// put off. Not seen: a status copied to a variable first, and a range.
func TestConflictsAreReadThroughRefusalStatus(t *testing.T) {
	files, err := filepath.Glob("*.go")
	if err != nil || len(files) == 0 {
		t.Fatalf("no source files found: %v", err)
	}
	fset := token.NewFileSet()
	read := 0
	for _, file := range files {
		if strings.HasSuffix(file, "_test.go") {
			continue
		}
		f, err := parser.ParseFile(fset, file, nil, 0)
		if err != nil {
			t.Fatalf("%s: %v", file, err)
		}
		bare, asked := conflictReads(f)
		read += asked
		for _, n := range bare {
			t.Errorf("%s: a 409 is read from .Status; ask refusalStatus()", fset.Position(n.Pos()))
		}
	}
	// A scan that saw no asking at all read nothing.
	if read < 25 {
		t.Fatalf("read only %d uses of refusalStatus() in cmd; the scan no longer sees them", read)
	}

	for src, want := range map[string]int{
		`_ = e.Status == 409`:                                                1,
		`_ = 409 == e.Status`:                                                1,
		`_ = e.Status != http.StatusConflict`:                                1,
		`_ = (e.Status) == (409)`:                                            1,
		`_ = e.Status == 0x199`:                                              1,
		`switch e.Status { case 404, 409: }`:                                 1,
		`switch (e.Status) { case http.StatusConflict: }`:                    1,
		`switch { case e.Status == 409: }`:                                   1,
		`switch 409 { case e.Status: }`:                                      1,
		`switch e.Status { case 404: switch other { case 409: } }`:           0,
		`switch refusalStatus(e) { case 409: }; _ = refusalStatus(e) == 409`: 0,
		`_ = e.Status == 404; _ = e.Code == 409`:                             0,
	} {
		f, err := parser.ParseFile(token.NewFileSet(), "x.go", "package cmd\nfunc f() { "+src+" }", 0)
		if err != nil {
			t.Fatalf("%s: %v", src, err)
		}
		if bare, _ := conflictReads(f); len(bare) != want {
			t.Errorf("%s: %d read, want %d", src, len(bare), want)
		}
	}
}

// conflictReads finds the places that read a 409 from a .Status, and counts
// the calls of refusalStatus().
func conflictReads(f *ast.File) (bare []ast.Node, asked int) {
	plain := func(e ast.Expr) ast.Expr {
		for {
			p, ok := e.(*ast.ParenExpr)
			if !ok {
				return e
			}
			e = p.X
		}
	}
	status := func(e ast.Expr) bool {
		sel, ok := plain(e).(*ast.SelectorExpr)
		return ok && sel.Sel.Name == "Status"
	}
	conflict := func(e ast.Expr) bool {
		e = plain(e)
		if lit, ok := e.(*ast.BasicLit); ok && lit.Kind == token.INT {
			n, err := strconv.ParseInt(lit.Value, 0, 64)
			return err == nil && n == http.StatusConflict
		}
		return isSelector(e, "http", "StatusConflict")
	}
	ast.Inspect(f, func(n ast.Node) bool {
		switch n := n.(type) {
		case *ast.CallExpr:
			if id, ok := n.Fun.(*ast.Ident); ok && id.Name == "refusalStatus" {
				asked++
			}
		case *ast.BinaryExpr:
			if (n.Op == token.EQL || n.Op == token.NEQ) && ((status(n.X) && conflict(n.Y)) || (conflict(n.X) && status(n.Y))) {
				bare = append(bare, n)
			}
		case *ast.SwitchStmt:
			if n.Tag == nil {
				return true
			}
			for _, stmt := range n.Body.List {
				clause, ok := stmt.(*ast.CaseClause)
				if !ok {
					continue
				}
				for _, e := range clause.List {
					if (status(n.Tag) && conflict(e)) || (conflict(n.Tag) && status(e)) {
						bare = append(bare, e)
					}
				}
			}
		}
		return true
	})
	return bare, asked
}
