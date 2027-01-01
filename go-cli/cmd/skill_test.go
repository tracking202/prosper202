package cmd

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"testing"
)

// skillServer answers reports/skills like the API: the list, and each
// skill's SKILL.md with the query it was asked with written into it.
func skillServer(t *testing.T, ids ...string) (string, *[]string) {
	t.Helper()
	var seen []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		seen = append(seen, r.Method+" "+r.URL.Path+"?"+r.URL.RawQuery)
		path := strings.TrimPrefix(r.URL.Path, "/api/v3/")
		switch {
		case path == "reports/skills" && r.Method == "GET":
			list := []map[string]string{}
			for _, id := range ids {
				list = append(list, map[string]string{"id": id})
			}
			out, _ := json.Marshal(map[string]interface{}{"data": map[string]interface{}{"skills": list}})
			_, _ = w.Write(out)
		case path == "reports/skills/check" && r.Method == "POST":
			_, _ = w.Write([]byte(`{"data":{"ok":true,"problems":[]}}`))
		case strings.HasPrefix(path, "reports/skills/") && r.Method == "GET":
			id := strings.TrimPrefix(path, "reports/skills/")
			out, _ := json.Marshal(map[string]interface{}{"data": map[string]interface{}{
				"id": id, "skill_md": "---\nname: " + id + "\n---\n\nquery " + r.URL.RawQuery + "\n"}})
			_, _ = w.Write(out)
		default:
			w.WriteHeader(http.StatusNotFound)
			_, _ = w.Write([]byte(`{"error":true,"message":"not found"}`))
		}
	}))
	t.Cleanup(srv.Close)
	home := t.TempDir()
	setTestHome(t, home)
	writeTestConfig(t, home, srv.URL, "test-key")
	return home, &seen
}

func TestSkillInstallWritesEverySkillUnderClaudeSkills(t *testing.T) {
	home, seen := skillServer(t, "ad-account-audit", "weekly-performance-review")
	stdout, stderr, err := executeCommand("skill", "install", "--business", "store", "--target", "3", "--json")
	if err != nil {
		t.Fatalf("skill install: %v %s", err, stderr)
	}
	for _, id := range []string{"ad-account-audit", "weekly-performance-review"} {
		got, err := os.ReadFile(filepath.Join(home, ".claude", "skills", id, "SKILL.md"))
		if err != nil {
			t.Fatalf("%s: %v", id, err)
		}
		if !strings.Contains(string(got), "name: "+id) || !strings.Contains(string(got), "business=store") || !strings.Contains(string(got), "target=3") {
			t.Errorf("%s's SKILL.md is not the one asked for with the settings: %s", id, got)
		}
	}
	for _, req := range *seen {
		if strings.Contains(req, "reports/skills") && (strings.Contains(req, "currency=") || strings.Contains(req, "late_days=")) {
			t.Errorf("a setting not given was sent: %s", req)
		}
	}
	if !strings.Contains(stdout, `"state":"written"`) && !strings.Contains(stdout, `"state": "written"`) {
		t.Errorf("the answer does not say what was written: %s", stdout)
	}

	// Again with the same text: nothing changes.
	stdout, _, err = executeCommand("skill", "install", "--business", "store", "--target", "3", "--json")
	if err != nil {
		t.Fatalf("second install: %v", err)
	}
	if strings.Contains(stdout, "written") || !strings.Contains(stdout, "unchanged") {
		t.Errorf("an install over the same text says %s", stdout)
	}
}

func TestSkillInstallLeavesAnEditedSkillAloneWithoutForce(t *testing.T) {
	_, _ = skillServer(t, "ad-account-audit", "search-terms-cleanup")
	dir := t.TempDir()
	edited := filepath.Join(dir, "search-terms-cleanup", "SKILL.md")
	if err := os.MkdirAll(filepath.Dir(edited), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(edited, []byte("my own edits\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	_, _, err := executeCommand("skill", "install", "--dir", dir)
	if err == nil {
		t.Fatal("an install over an edited SKILL.md succeeded without --force")
	}
	if exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "--force") {
		t.Errorf("exit %d, hint %q", exitCodeForError(err), hintFor(err))
	}
	if got, _ := os.ReadFile(edited); string(got) != "my own edits\n" {
		t.Errorf("the edited SKILL.md was changed: %s", got)
	}
	if _, err := os.Stat(filepath.Join(dir, "ad-account-audit")); !os.IsNotExist(err) {
		t.Errorf("a skill was written although the install was refused (%v)", err)
	}

	if _, _, err := executeCommand("skill", "install", "--dir", dir, "--force"); err != nil {
		t.Fatalf("install --force: %v", err)
	}
	if got, _ := os.ReadFile(edited); !strings.Contains(string(got), "name: search-terms-cleanup") {
		t.Errorf("--force did not replace it: %s", got)
	}
}

func TestSkillCommandsRefuseBadInputBeforeAsking(t *testing.T) {
	_, seen := skillServer(t, "ad-account-audit")
	for _, args := range [][]string{
		{"skill", "show", "../etc"},
		{"skill", "install", "Ad-Account-Audit"},
		{"skill", "install", "--dir", "x", "--project"},
		{"skill", "show", "ad-account-audit", "--business", "charity"},
		{"skill", "list", "--week-start", "wed"},
	} {
		_, _, err := executeCommand(args...)
		if err == nil {
			t.Errorf("%q succeeded", args)
			continue
		}
		if exitCodeForError(err) != ExitValidation {
			t.Errorf("%q: exit %d (%v)", args, exitCodeForError(err), err)
		}
	}
	for _, req := range *seen {
		if strings.Contains(req, "reports/skills") {
			t.Errorf("a refused command still asked the server: %s", req)
		}
	}
}

func TestSkillShowMarkdownPrintsOnlyTheSkill(t *testing.T) {
	_, _ = skillServer(t, "creative-fatigue-check")
	stdout, _, err := executeCommand("skill", "show", "creative-fatigue-check", "--markdown", "--week-start", "sun")
	if err != nil {
		t.Fatal(err)
	}
	if !strings.HasPrefix(stdout, "---\nname: creative-fatigue-check\n") || !strings.Contains(stdout, "week_start=sun") {
		t.Errorf("--markdown printed %q", stdout)
	}
}

// The enum flags take any case, and the server's lists are lower-case, so
// the value sent is the list's own spelling.
func TestSkillSettingsSendTheCanonicalEnumValues(t *testing.T) {
	_, seen := skillServer(t, "ad-account-audit")
	if _, _, err := executeCommand("skill", "show", "ad-account-audit", "--business", "STORE", "--week-start", "Sun"); err != nil {
		t.Fatal(err)
	}
	last := (*seen)[len(*seen)-1]
	if !strings.Contains(last, "business=store") || !strings.Contains(last, "week_start=sun") {
		t.Errorf("sent %q, want business=store and week_start=sun", last)
	}
}

// skillCheckServer answers reports/skills/check with the given answer and
// records each body it was sent.
func skillCheckServer(t *testing.T, answer string) *[]map[string]interface{} {
	t.Helper()
	var bodies []map[string]interface{}
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/api/v3/reports/skills/check" || r.Method != "POST" {
			w.WriteHeader(http.StatusNotFound)
			_, _ = w.Write([]byte(`{"error":true,"message":"not found"}`))
			return
		}
		var body map[string]interface{}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			t.Errorf("decoding the body: %v", err)
		}
		bodies = append(bodies, body)
		_, _ = w.Write([]byte(answer))
	}))
	t.Cleanup(srv.Close)
	home := t.TempDir()
	setTestHome(t, home)
	writeTestConfig(t, home, srv.URL, "test-key")
	return &bodies
}

func writeSkillDraft(t *testing.T, dir string) string {
	t.Helper()
	if err := os.MkdirAll(dir, 0o755); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(dir, "SKILL.md")
	if err := os.WriteFile(path, []byte("---\nname: my-skill\n---\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	return path
}

func TestSkillCheckSendsTheTextAndItsFolder(t *testing.T) {
	bodies := skillCheckServer(t, `{"data":{"ok":true,"problems":[]}}`)
	dir := filepath.Join(t.TempDir(), "my-skill")
	writeSkillDraft(t, dir)
	if _, _, err := executeCommand("skill", "check", dir); err != nil {
		t.Fatal(err)
	}
	if len(*bodies) != 1 || (*bodies)[0]["folder"] != "my-skill" || (*bodies)[0]["skill_md"] != "---\nname: my-skill\n---\n" {
		t.Errorf("sent %v, want the text and folder my-skill", *bodies)
	}
}

// A file named on its own may be a draft not yet in its folder, so the folder
// it happens to sit in is not sent; --folder names the folder it will go in.
func TestSkillCheckOfAFileSendsAFolderOnlyWhenNamed(t *testing.T) {
	bodies := skillCheckServer(t, `{"data":{"ok":true,"problems":[]}}`)
	path := writeSkillDraft(t, filepath.Join(t.TempDir(), "Downloads"))
	if _, _, err := executeCommand("skill", "check", path); err != nil {
		t.Fatal(err)
	}
	if _, _, err := executeCommand("skill", "check", path, "--folder", "my-skill"); err != nil {
		t.Fatal(err)
	}
	if len(*bodies) != 2 {
		t.Fatalf("sent %v", *bodies)
	}
	if folder, sent := (*bodies)[0]["folder"]; sent {
		t.Errorf("a file alone sent folder %v", folder)
	}
	if (*bodies)[1]["folder"] != "my-skill" {
		t.Errorf("--folder sent %v", (*bodies)[1]["folder"])
	}
}

// A check that finds problems fails (exit 1) naming them, so `p202 skill check
// x && upload` does not go on with a SKILL.md that fails the check.
func TestSkillCheckWithProblemsExitsOne(t *testing.T) {
	skillCheckServer(t, `{"data":{"ok":false,"problems":["name is missing.","description is missing."]}}`)
	dir := filepath.Join(t.TempDir(), "my-skill")
	writeSkillDraft(t, dir)
	for _, args := range [][]string{{"skill", "check", dir}, {"skill", "check", dir, "--json"}} {
		stdout, _, err := executeCommand(args...)
		if err == nil {
			t.Fatalf("%v: no error for ok:false (stdout %q)", args, stdout)
		}
		if exitCodeForError(err) != 1 {
			t.Errorf("%v: exit %d, want 1", args, exitCodeForError(err))
		}
		if !strings.Contains(err.Error(), "name is missing.") || !strings.Contains(err.Error(), "description is missing.") {
			t.Errorf("%v: error %q does not list the problems", args, err)
		}
		if hintFor(err) == "" {
			t.Errorf("%v: no hint", args)
		}
		if stdout != "" {
			t.Errorf("%v: stdout %q, want nothing on failure", args, stdout)
		}
	}
}

// An answer the CLI cannot read is not a pass.
func TestSkillCheckOfAnUnreadableAnswerFails(t *testing.T) {
	skillCheckServer(t, `{"data":{"problems":[]}}`)
	dir := filepath.Join(t.TempDir(), "my-skill")
	writeSkillDraft(t, dir)
	if _, _, err := executeCommand("skill", "check", dir); err == nil {
		t.Fatal("an answer without ok passed")
	}
}

// The calls each skill tells an assistant to make (202-config/Skills/skills.json)
// are calls the connector takes: the tool exists, each argument is one of its
// inputs, and each value is one its description lists. A renamed argument or
// value fails here rather than in a skill someone has installed.
func TestSkillCallsAreCatalogueCalls(t *testing.T) {
	src, err := os.ReadFile(repoPath("202-config", "Skills", "skills.json"))
	if err != nil {
		t.Fatal(err)
	}
	var bundle struct {
		Skills []struct {
			ID    string `json:"id"`
			Calls []struct {
				Tool string                   `json:"tool"`
				Args map[string]interface{}   `json:"args"`
				Then map[string][]interface{} `json:"then"`
				Set  map[string]string        `json:"set"`
			} `json:"calls"`
		} `json:"skills"`
	}
	if err := json.Unmarshal(src, &bundle); err != nil {
		t.Fatal(err)
	}
	cat, err := buildMCPCatalog(rootCmd, true, false)
	if err != nil {
		t.Fatal(err)
	}
	deferred, err := buildMCPDeferredTools(rootCmd, true, false)
	if err != nil {
		t.Fatal(err)
	}
	tools := map[string]mcpTool{}
	for _, tool := range append(cat.Tools, deferred...) {
		tools[tool.Name] = tool
	}
	checkValue := func(where string, prop mcpProperty, value interface{}) {
		switch v := value.(type) {
		case bool:
			if prop.Type != "boolean" {
				t.Errorf("%s: a boolean for a %s argument", where, prop.Type)
			}
		case float64:
			if prop.Type != "integer" && prop.Type != "number" {
				t.Errorf("%s: a number for a %s argument", where, prop.Type)
			}
		case string:
			if prop.Type != "string" {
				t.Errorf("%s: a string for a %s argument", where, prop.Type)
				return
			}
			if !regexp.MustCompile(`(^|[^a-z0-9_])` + regexp.QuoteMeta(v) + `([^a-z0-9_]|$)`).MatchString(strings.ToLower(prop.Description)) {
				t.Errorf("%s: %q is not a value the argument's description lists: %s", where, v, prop.Description)
			}
		default:
			t.Errorf("%s: value %v of type %T", where, value, value)
		}
	}
	calls := 0
	for _, s := range bundle.Skills {
		for i, call := range s.Calls {
			calls++
			where := fmt.Sprintf("%s call %d (%s)", s.ID, i+1, call.Tool)
			tool, ok := tools[call.Tool]
			if !ok {
				t.Errorf("%s: no read tool named %s", where, call.Tool)
				continue
			}
			props := tool.InputSchema.Properties
			for _, name := range skillArgNames(call.Args) {
				prop, ok := props[name]
				if !ok {
					t.Errorf("%s: %s takes no argument %s", where, call.Tool, name)
					continue
				}
				checkValue(where+" "+name, prop, call.Args[name])
			}
			for name, values := range call.Then {
				prop, ok := props[name]
				if !ok {
					t.Errorf("%s: %s takes no argument %s (then)", where, call.Tool, name)
					continue
				}
				for _, v := range values {
					checkValue(where+" then "+name, prop, v)
				}
			}
			for name := range call.Set {
				if _, ok := props[name]; !ok {
					t.Errorf("%s: %s takes no argument %s (set)", where, call.Tool, name)
				}
			}
		}
	}
	if calls < 10 {
		t.Fatalf("read %d calls from skills.json; the skills make more", calls)
	}
}

func TestWeeklyReviewModelsFollowDeferredAvailability(t *testing.T) {
	src, err := os.ReadFile(repoPath("202-config", "Skills", "skills.json"))
	if err != nil {
		t.Fatal(err)
	}

	var bundle struct {
		Skills []struct {
			ID    string `json:"id"`
			Calls []struct {
				Tool string                 `json:"tool"`
				Args map[string]interface{} `json:"args"`
			} `json:"calls"`
		} `json:"skills"`
	}
	if err := json.Unmarshal(src, &bundle); err != nil {
		t.Fatal(err)
	}

	for _, skill := range bundle.Skills {
		if skill.ID != "weekly-performance-review" {
			continue
		}

		positions := map[string]int{}
		for i, call := range skill.Calls {
			if _, exists := positions[call.Tool]; exists {
				t.Fatalf("weekly review registers %s more than once", call.Tool)
			}
			positions[call.Tool] = i
			if call.Tool == "report_late_sales" || call.Tool == "report_pacing" {
				for _, key := range []string{"period", "time_from", "time_to"} {
					if _, present := call.Args[key]; present {
						t.Errorf("%s must not pass %s", call.Tool, key)
					}
				}
			}
		}

		late, hasLate := positions["report_late_sales"]
		attribution, hasAttribution := positions["attribution_breakdown"]
		if !hasLate || !hasAttribution || late >= attribution {
			t.Fatal("report_late_sales must precede attribution_breakdown")
		}
		lateSpec, lateAvailable := findMCPDeferredSpec("report_late_sales")
		if !lateAvailable || lateSpec.Kind != mcpRead {
			t.Fatal("report_late_sales must be a deferred read tool")
		}

		paceSpec, paceAvailable := findMCPDeferredSpec("report_pacing")
		pace, paceRegistered := positions["report_pacing"]
		if paceAvailable != paceRegistered {
			t.Fatalf("pacing availability=%v but skill registered=%v", paceAvailable, paceRegistered)
		}
		if paceAvailable {
			if paceSpec.Kind != mcpRead {
				t.Fatal("report_pacing must be a read-only deferred tool")
			}
			if pace <= late || pace >= attribution {
				t.Fatal("report_pacing must follow late sales and precede attribution fallback")
			}
		}
		return
	}
	t.Fatal("weekly-performance-review missing")
}

func skillArgNames(m map[string]interface{}) []string {
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	return keys
}

// Each tool a skill may propose is a connector tool that writes and takes
// dry_run, which the skill tells the assistant to preview with first.
func TestSkillProposalsAreWritesThatPreview(t *testing.T) {
	src, err := os.ReadFile(repoPath("202-config", "Skills", "skills.json"))
	if err != nil {
		t.Fatal(err)
	}
	var bundle struct {
		Skills []struct {
			ID       string   `json:"id"`
			Proposes []string `json:"proposes"`
		} `json:"skills"`
	}
	if err := json.Unmarshal(src, &bundle); err != nil {
		t.Fatal(err)
	}
	cat, err := buildMCPCatalog(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	deferred, err := buildMCPDeferredTools(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	tools := map[string]mcpTool{}
	for _, tool := range append(cat.Tools, deferred...) {
		tools[tool.Name] = tool
	}
	proposals := 0
	for _, s := range bundle.Skills {
		for _, name := range s.Proposes {
			proposals++
			tool, ok := tools[name]
			switch {
			case !ok:
				t.Errorf("%s proposes %s, which the connector does not have", s.ID, name)
			case tool.Annotations.ReadOnlyHint:
				t.Errorf("%s lists %s under proposes, but it is a read: put it in calls", s.ID, name)
			default:
				if _, ok := tool.InputSchema.Properties["dry_run"]; !ok {
					t.Errorf("%s proposes %s, which takes no dry_run to preview with", s.ID, name)
				}
			}
		}
	}
	if proposals == 0 {
		t.Fatal("read no proposals from skills.json; chatgpt-ads proposes changes")
	}
}

type fakeSkillGetter struct {
	answers map[string]string
	asked   []string
}

func (f *fakeSkillGetter) Get(path string, params map[string]string) ([]byte, error) {
	f.asked = append(f.asked, path+"?source="+params["source"]+"&target="+params["target"])
	return []byte(f.answers[params["source"]]), nil
}

// An update that names a tool this CLI lacks is set aside for the skill as
// shipped, keeping the settings asked for; one whose tools are all here is used.
func TestSkillUpdateNamingAnUnknownToolFallsBackToTheShippedSkill(t *testing.T) {
	update := `{"data":{"id":"chatgpt-ads","skill_md":"updated","source":"update","version":"1.1.0","tools":["destination_list"],"proposes":["ad_campaign_set_hints","ad_campaign_split_hints"]}}`
	shipped := `{"data":{"id":"chatgpt-ads","skill_md":"shipped","source":"bundled","version":"1.0.0","tools":["destination_list"],"proposes":["ad_campaign_set_hints"]}}`
	f := &fakeSkillGetter{answers: map[string]string{"": update, "bundled": shipped}}
	_, skill, err := fetchSkill(f, "chatgpt-ads", map[string]string{"target": "40"})
	if err != nil {
		t.Fatal(err)
	}
	if skill.Markdown != "shipped" || len(f.asked) != 2 || f.asked[1] != "reports/skills/chatgpt-ads?source=bundled&target=40" {
		t.Errorf("got %q after %v", skill.Markdown, f.asked)
	}

	known := strings.Replace(update, `,"ad_campaign_split_hints"`, "", 1)
	f = &fakeSkillGetter{answers: map[string]string{"": known, "bundled": shipped}}
	_, skill, err = fetchSkill(f, "chatgpt-ads", nil)
	if err != nil {
		t.Fatal(err)
	}
	if skill.Markdown != "updated" || len(f.asked) != 1 {
		t.Errorf("an update whose tools are all here was not used: %q after %v", skill.Markdown, f.asked)
	}
}

func TestSkillUpdatesSendsWhatWasAskedAndRefusesMixedRequests(t *testing.T) {
	var seen []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body := make([]byte, 256)
		n, _ := r.Body.Read(body)
		seen = append(seen, r.Method+" "+strings.TrimPrefix(r.URL.Path, "/api/v3/")+" "+string(body[:n]))
		_, _ = w.Write([]byte(`{"data":{"ready":false,"not_ready":"no key","skills":[]}}`))
	}))
	t.Cleanup(srv.Close)
	home := t.TempDir()
	setTestHome(t, home)
	writeTestConfig(t, home, srv.URL, "test-key")

	for _, args := range [][]string{
		{"skill", "updates", "--json"},
		{"skill", "updates", "--check", "--json"},
		{"skill", "updates", "chatgpt-ads", "--check", "--json"},
		{"skill", "updates", "chatgpt-ads", "--mode", "Pinned", "--json"},
	} {
		if _, stderr, err := executeCommand(args...); err != nil {
			t.Fatalf("%v: %v %s", args, err, stderr)
		}
	}
	want := []string{
		"GET reports/skills/updates ",
		`POST reports/skills/updates/check {}`,
		`POST reports/skills/updates/check {"skill":"chatgpt-ads"}`,
		`PATCH reports/skills/updates/chatgpt-ads {"mode":"pinned"}`,
	}
	var got []string
	for _, s := range seen {
		if strings.Contains(s, "skills/updates") {
			got = append(got, strings.TrimSpace(s))
		}
	}
	for i := range want {
		want[i] = strings.TrimSpace(want[i])
	}
	if strings.Join(got, "\n") != strings.Join(want, "\n") {
		t.Errorf("sent\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}

	before := len(seen)
	for _, args := range [][]string{
		{"skill", "updates", "--mode", "off"},
		{"skill", "updates", "chatgpt-ads"},
		{"skill", "updates", "chatgpt-ads", "--check", "--mode", "off"},
		{"skill", "updates", "chatgpt-ads", "--mode", "sometimes"},
		{"skill", "updates", "../x", "--check"},
	} {
		_, _, err := executeCommand(args...)
		if err == nil || exitCodeForError(err) != ExitValidation || hintFor(err) == "" && !strings.Contains(err.Error(), "auto") {
			t.Errorf("%v: err %v, exit %d, hint %q", args, err, exitCodeForError(err), hintFor(err))
		}
	}
	if len(seen) != before {
		t.Errorf("a refused request reached the server: %v", seen[before:])
	}
}
