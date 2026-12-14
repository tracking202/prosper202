//go:build !js

package cmd

import (
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"
)

// mcpInstallFixture is a home with a profile on a server that answers, the
// apps' folders, a p202 to start, and fake `claude`/`codex` programs.
type mcpInstallFixture struct {
	home    string
	command string
	calls   [][]string
	// servers is what the fake programs hold, by program and name.
	servers map[string]map[string][]string
}

func newMCPInstallFixture(t *testing.T) *mcpInstallFixture {
	t.Helper()
	if runtime.GOOS == "windows" {
		t.Skip("paths below are the Unix ones")
	}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			_, _ = w.Write([]byte(`{"data":{"features":{},"principal":{"user_id":7,"roles":["admin"],"scopes":["*"]}}}`))
		case strings.HasSuffix(r.URL.Path, "/versions"):
			_, _ = w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
		default:
			w.WriteHeader(404)
		}
	}))
	t.Cleanup(srv.Close)
	f := &mcpInstallFixture{home: t.TempDir(), servers: map[string]map[string][]string{"claude": {}, "codex": {}}}
	setTestHome(t, f.home)
	writeTestConfigWithProfiles(t, f.home, "main", map[string]map[string]interface{}{
		"main":     {"url": srv.URL, "api_key": "key-main-0001"},
		"client-b": {"url": srv.URL, "api_key": "key-b-0000001"},
	})
	for _, dir := range []string{filepath.Join(f.home, ".cursor"), filepath.Join(f.home, ".config", "Claude")} {
		if err := os.MkdirAll(dir, 0o700); err != nil {
			t.Fatal(err)
		}
	}
	f.command = filepath.Join(f.home, "bin", "p202")
	if err := os.MkdirAll(filepath.Dir(f.command), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(f.command, []byte("#!/bin/sh\n"), 0o700); err != nil {
		t.Fatal(err)
	}

	oldRun, oldLook, oldGOOS, oldNow := mcpInstallRun, mcpInstallLookPath, mcpInstallGOOS, mcpInstallNow
	t.Cleanup(func() {
		mcpInstallRun, mcpInstallLookPath, mcpInstallGOOS, mcpInstallNow = oldRun, oldLook, oldGOOS, oldNow
	})
	mcpInstallGOOS = "linux"
	mcpInstallNow = func() time.Time { return time.Date(2026, 12, 14, 8, 0, 0, 0, time.UTC) }
	mcpInstallLookPath = func(name string) (string, error) {
		if name == "claude" || name == "codex" {
			return "/fake/" + name, nil
		}
		return "", errors.New("not found")
	}
	// The fakes behave as the real programs were measured to: claude's add
	// refuses a name it has and its remove refuses one it lacks; codex's add
	// replaces a name it has and its remove answers success either way.
	mcpInstallRun = func(program string, args ...string) ([]byte, []byte, error) {
		prog := filepath.Base(program)
		f.calls = append(f.calls, append([]string{prog}, args...))
		held := f.servers[prog]
		fail := errors.New("exit status 1")
		switch {
		case len(args) > 2 && args[1] == "add":
			i := indexOf(args, "--")
			name := args[i-1]
			if _, ok := held[name]; ok && prog == "claude" {
				return nil, []byte("MCP server " + name + " already exists in user config"), fail
			}
			held[name] = append([]string{}, args[i+1:]...)
		case len(args) > 2 && args[1] == "remove":
			if _, ok := held[args[2]]; !ok && prog == "claude" {
				return nil, []byte(`No MCP server named "` + args[2] + `" in user scope`), fail
			}
			delete(held, args[2])
		case len(args) > 2 && args[1] == "get":
			cmdline, ok := held[args[2]]
			if !ok {
				return nil, []byte("Error: No MCP server named '" + args[2] + "' found."), fail
			}
			out, _ := json.Marshal(map[string]interface{}{"name": args[2], "transport": map[string]interface{}{
				"type": "stdio", "command": cmdline[0], "args": cmdline[1:]}})
			return out, []byte("WARNING: a note codex prints on stderr"), nil
		}
		return nil, nil, nil
	}
	return f
}

func indexOf(list []string, want string) int {
	for i, s := range list {
		if s == want {
			return i
		}
	}
	return -1
}

func (f *mcpInstallFixture) install(t *testing.T, args ...string) (map[string]interface{}, error) {
	t.Helper()
	full := append([]string{"mcp", "install", "--json", "--command", f.command}, args...)
	stdout, _, err := executeCommand(full...)
	if err != nil {
		return nil, err
	}
	var got struct {
		Data map[string]interface{} `json:"data"`
	}
	if jerr := json.Unmarshal([]byte(stdout), &got); jerr != nil {
		t.Fatalf("install output is not JSON: %v\n%s", jerr, stdout)
	}
	return got.Data, nil
}

func readMCPServers(t *testing.T, path string) map[string]map[string]interface{} {
	t.Helper()
	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	var file struct {
		Servers map[string]map[string]interface{} `json:"mcpServers"`
	}
	if err := json.Unmarshal(data, &file); err != nil {
		t.Fatalf("%s: %v", path, err)
	}
	return file.Servers
}

func argsOf(entry map[string]interface{}) []string {
	var out []string
	for _, a := range entry["args"].([]interface{}) {
		out = append(out, a.(string))
	}
	return out
}

func TestMCPInstallAccessDecidesTheServerArgs(t *testing.T) {
	for access, want := range map[string][]string{
		"read-only": {"--profile=main", "mcp", "--read-only"},
		"staged":    {"--profile=main", "--staged", "mcp"},
		"full":      {"--profile=main", "mcp"},
	} {
		if got := mcpServerArgs("main", access); !equalStrings(got, want) {
			t.Errorf("%s: args %q, want %q", access, got, want)
		}
	}
}

func TestMCPInstallWritesCursorReadOnlyAndKeepsTheRestOfTheFile(t *testing.T) {
	f := newMCPInstallFixture(t)
	path := filepath.Join(f.home, ".cursor", "mcp.json")
	before := `{"mcpServers":{"other":{"command":"/usr/bin/other","args":["x"],"env":{"K":"<v>&"}}},"theme":"dark"}`
	if err := os.WriteFile(path, []byte(before), 0o640); err != nil {
		t.Fatal(err)
	}
	got, err := f.install(t, "--client", "cursor")
	if err != nil {
		t.Fatal(err)
	}
	if got["changed"] != true || got["access"] != "read-only" || got["profile"] != "main" {
		t.Fatalf("result %v", got)
	}
	if !strings.Contains(got["connection"].(string), "user 7") {
		t.Errorf("connection %q does not name the key's user", got["connection"])
	}
	servers := readMCPServers(t, path)
	entry := servers["prosper202"]
	if entry["type"] != "stdio" || entry["command"] != f.command {
		t.Errorf("entry %v", entry)
	}
	if a := argsOf(entry); !equalStrings(a, []string{"--profile=main", "mcp", "--read-only"}) {
		t.Errorf("args %q", a)
	}
	data, _ := os.ReadFile(path)
	if !strings.Contains(string(data), `"theme": "dark"`) || !strings.Contains(string(data), `"<v>&"`) {
		t.Errorf("the rest of the file was not kept as written:\n%s", data)
	}
	if _, ok := servers["other"]; !ok {
		t.Error("another server was dropped")
	}
	info, _ := os.Stat(path)
	if info.Mode().Perm() != 0o640 {
		t.Errorf("mode %v, want the file's own 0640", info.Mode().Perm())
	}
	backup, _ := got["backup"].(string)
	if old, err := os.ReadFile(backup); err != nil || string(old) != before {
		t.Errorf("backup %q holds %q (%v), want the file as it was", backup, old, err)
	}
}

func TestMCPInstallClaudeDesktopHasNoTypeAndANewFileIsPrivate(t *testing.T) {
	f := newMCPInstallFixture(t)
	got, err := f.install(t, "--client", "claude-desktop", "--access", "staged")
	if err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(f.home, ".config", "Claude", "claude_desktop_config.json")
	if got["file"] != path {
		t.Errorf("file %v, want %s", got["file"], path)
	}
	entry := readMCPServers(t, path)["prosper202"]
	if _, ok := entry["type"]; ok {
		t.Errorf("Claude Desktop entry carries a type: %v", entry)
	}
	if a := argsOf(entry); !equalStrings(a, []string{"--profile=main", "--staged", "mcp"}) {
		t.Errorf("args %q", a)
	}
	if _, ok := got["backup"]; ok {
		t.Error("a new file has no earlier version to copy")
	}
	info, _ := os.Stat(path)
	if info.Mode().Perm() != 0o600 {
		t.Errorf("new file mode %v, want 0600", info.Mode().Perm())
	}
}

func TestMCPInstallLeavesADifferentServerAloneWithoutForce(t *testing.T) {
	f := newMCPInstallFixture(t)
	if _, err := f.install(t, "--client", "cursor"); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(f.home, ".cursor", "mcp.json")
	again, err := f.install(t, "--client", "cursor")
	if err != nil || again["changed"] != false {
		t.Fatalf("the same setup again: %v, %v; want no change", again, err)
	}
	_, err = f.install(t, "--client", "cursor", "--access", "full")
	if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "--force") {
		t.Fatalf("a different server of the same name: %v (hint %q)", err, hintFor(err))
	}
	if a := argsOf(readMCPServers(t, path)["prosper202"]); a[len(a)-1] != "--read-only" {
		t.Errorf("a refused install changed the file: %q", a)
	}
	got, err := f.install(t, "--client", "cursor", "--access", "full", "--force")
	if err != nil || got["changed"] != true {
		t.Fatalf("--force: %v, %v", got, err)
	}
	if a := argsOf(readMCPServers(t, path)["prosper202"]); !equalStrings(a, []string{"--profile=main", "mcp"}) {
		t.Errorf("args after --force %q", a)
	}
}

func TestMCPInstallBackupsInOneSecondDoNotReplaceEachOther(t *testing.T) {
	f := newMCPInstallFixture(t)
	path := filepath.Join(f.home, ".cursor", "mcp.json")
	if err := os.WriteFile(path, []byte(`{"mcpServers":{}}`), 0o600); err != nil {
		t.Fatal(err)
	}
	first, err := f.install(t, "--client", "cursor")
	if err != nil {
		t.Fatal(err)
	}
	second, err := f.install(t, "--client", "cursor", "--access", "full", "--force")
	if err != nil {
		t.Fatal(err)
	}
	if first["backup"] == second["backup"] {
		t.Fatalf("both changes copied the file to %v", first["backup"])
	}
	if old, _ := os.ReadFile(first["backup"].(string)); string(old) != `{"mcpServers":{}}` {
		t.Errorf("the first copy no longer holds the original file: %s", old)
	}
}

func TestMCPInstallDryRunWritesNothing(t *testing.T) {
	f := newMCPInstallFixture(t)
	got, err := f.install(t, "--client", "cursor", "--dry-run")
	if err != nil || got["changed"] != false || got["dry_run"] != true {
		t.Fatalf("%v, %v", got, err)
	}
	if _, err := os.Stat(filepath.Join(f.home, ".cursor", "mcp.json")); !errors.Is(err, os.ErrNotExist) {
		t.Errorf("a dry run wrote the file: %v", err)
	}
	if _, err := f.install(t, "--client", "codex", "--dry-run"); err != nil {
		t.Fatal(err)
	}
	if len(f.servers["codex"]) != 0 {
		t.Errorf("a dry run added a Codex server: %v", f.servers["codex"])
	}
}

func TestMCPInstallRefusesAFileItCannotRead(t *testing.T) {
	f := newMCPInstallFixture(t)
	path := filepath.Join(f.home, ".cursor", "mcp.json")
	for _, body := range []string{`{"mcpServers": {}, }`, `[]`, `{"mcpServers": []}`} {
		if err := os.WriteFile(path, []byte(body), 0o600); err != nil {
			t.Fatal(err)
		}
		if _, err := f.install(t, "--client", "cursor"); err == nil || exitCodeForError(err) != ExitValidation {
			t.Errorf("%s: err %v, want a validation refusal", body, err)
		}
		if after, _ := os.ReadFile(path); string(after) != body {
			t.Errorf("%s: the file was changed to %s", body, after)
		}
	}
}

func TestMCPInstallRefusesAMissingAppFolder(t *testing.T) {
	f := newMCPInstallFixture(t)
	if err := os.RemoveAll(filepath.Join(f.home, ".cursor")); err != nil {
		t.Fatal(err)
	}
	_, err := f.install(t, "--client", "cursor")
	if err == nil || !strings.Contains(hintFor(err), "--config") {
		t.Fatalf("err %v hint %q", err, hintFor(err))
	}
	other := filepath.Join(f.home, "elsewhere.json")
	if got, err := f.install(t, "--client", "cursor", "--config", other); err != nil || got["file"] != other {
		t.Fatalf("--config: %v, %v", got, err)
	}
}

func TestMCPInstallFollowsALinkedConfigFile(t *testing.T) {
	f := newMCPInstallFixture(t)
	real := filepath.Join(f.home, "dotfiles", "cursor-mcp.json")
	if err := os.MkdirAll(filepath.Dir(real), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(real, []byte(`{}`), 0o600); err != nil {
		t.Fatal(err)
	}
	link := filepath.Join(f.home, ".cursor", "mcp.json")
	if err := os.Symlink(real, link); err != nil {
		t.Fatal(err)
	}
	if _, err := f.install(t, "--client", "cursor"); err != nil {
		t.Fatal(err)
	}
	if info, err := os.Lstat(link); err != nil || info.Mode()&os.ModeSymlink == 0 {
		t.Fatalf("the link was replaced: %v", err)
	}
	if _, ok := readMCPServers(t, real)["prosper202"]; !ok {
		t.Error("the linked file was not changed")
	}
}

func TestMCPInstallPinsTheProfileInUse(t *testing.T) {
	f := newMCPInstallFixture(t)
	got, err := f.install(t, "--profile", "client-b", "--client", "cursor", "--name", "prosper202-b")
	if err != nil {
		t.Fatal(err)
	}
	entry := readMCPServers(t, filepath.Join(f.home, ".cursor", "mcp.json"))["prosper202-b"]
	if a := argsOf(entry); a[0] != "--profile=client-b" {
		t.Errorf("args %q do not pin client-b", a)
	}
	if got["undo"] != "p202 mcp uninstall --client cursor --name prosper202-b" {
		t.Errorf("undo %v", got["undo"])
	}
}

func TestMCPInstallRefusesWhatItCannotSetUp(t *testing.T) {
	f := newMCPInstallFixture(t)
	cases := map[string][]string{
		"staged root flag":   {"--staged", "mcp", "install", "--client", "cursor", "--command", f.command},
		"no client":          {"mcp", "install", "--command", f.command},
		"bad name":           {"mcp", "install", "--client", "cursor", "--name", "a b", "--command", f.command},
		"config for program": {"mcp", "install", "--client", "codex", "--config", "/x.json", "--command", f.command},
		"relative command":   {"mcp", "install", "--client", "cursor", "--command", "bin/p202"},
		"unknown profile":    {"--profile", "nope", "mcp", "install", "--client", "cursor", "--command", f.command},
		"unknown client":     {"mcp", "install", "--client", "vscode", "--command", f.command},
	}
	for name, args := range cases {
		_, _, err := executeCommand(args...)
		if err == nil {
			t.Errorf("%s: no error", name)
			continue
		}
		if hintFor(err) == "" {
			t.Errorf("%s: %v has no hint", name, err)
		}
	}
	if _, err := os.Stat(filepath.Join(f.home, ".cursor", "mcp.json")); !errors.Is(err, os.ErrNotExist) {
		t.Error("a refused install wrote the file")
	}
}

func TestMCPInstallRefusesATemporaryBuild(t *testing.T) {
	newMCPInstallFixture(t)
	// The test binary runs from Go's build cache, as `go run` does.
	_, _, err := executeCommand("mcp", "install", "--client", "cursor")
	if err == nil || !strings.Contains(hintFor(err), "--command") {
		t.Fatalf("err %v hint %q", err, hintFor(err))
	}
}

func TestMCPInstallRefusesAProfileThatDoesNotConnect(t *testing.T) {
	f := newMCPInstallFixture(t)
	writeTestConfigWithProfiles(t, f.home, "main", map[string]map[string]interface{}{
		"main": {"url": "http://127.0.0.1:1", "api_key": "key-main-0001"},
	})
	_, err := f.install(t, "--client", "cursor")
	if err == nil || !strings.Contains(hintFor(err), "--skip-check") {
		t.Fatalf("err %v hint %q", err, hintFor(err))
	}
	if exitCodeForError(err) != ExitNetwork {
		t.Errorf("exit code %d, want the network one", exitCodeForError(err))
	}
	got, err := f.install(t, "--client", "cursor", "--skip-check")
	if err != nil || got["changed"] != true {
		t.Fatalf("--skip-check: %v, %v", got, err)
	}
}

func TestMCPInstallClaudeCodeGoesThroughItsOwnCommand(t *testing.T) {
	f := newMCPInstallFixture(t)
	got, err := f.install(t, "--client", "claude-code")
	if err != nil {
		t.Fatal(err)
	}
	want := []string{"claude", "mcp", "add", "--scope", "user", "prosper202", "--", f.command, "--profile=main", "mcp", "--read-only"}
	if len(f.calls) != 1 || !equalStrings(f.calls[0], want) {
		t.Fatalf("calls %q, want %q", f.calls, want)
	}
	if got["runs"] != strings.Join(want, " ") {
		t.Errorf("runs %v", got["runs"])
	}
	_, err = f.install(t, "--client", "claude-code", "--access", "full")
	if err == nil || !strings.Contains(err.Error(), "already exists") || !strings.Contains(hintFor(err), "--force") {
		t.Fatalf("existing name: %v (hint %q)", err, hintFor(err))
	}
	if _, err := f.install(t, "--client", "claude-code", "--access", "full", "--force"); err != nil {
		t.Fatal(err)
	}
	if a := f.servers["claude"]["prosper202"]; !equalStrings(a, []string{f.command, "--profile=main", "mcp"}) {
		t.Errorf("after --force %q", a)
	}
	if _, _, err := executeCommand("mcp", "uninstall", "--client", "claude-code", "--json"); err != nil {
		t.Fatal(err)
	}
	if len(f.servers["claude"]) != 0 {
		t.Errorf("uninstall left %v", f.servers["claude"])
	}
}

func TestMCPInstallCodexIsNotOverwrittenWithoutForce(t *testing.T) {
	f := newMCPInstallFixture(t)
	if _, err := f.install(t, "--client", "codex"); err != nil {
		t.Fatal(err)
	}
	again, err := f.install(t, "--client", "codex")
	if err != nil || again["changed"] != false {
		t.Fatalf("the same setup again: %v, %v; want no change", again, err)
	}
	if _, err := f.install(t, "--client", "codex", "--access", "staged"); err == nil || !strings.Contains(hintFor(err), "--force") {
		t.Fatalf("a different server of the same name: %v", err)
	}
	if a := f.servers["codex"]["prosper202"]; a[len(a)-1] != "--read-only" {
		t.Errorf("Codex's server was replaced without --force: %q", a)
	}
	if _, err := f.install(t, "--client", "codex", "--access", "staged", "--force"); err != nil {
		t.Fatal(err)
	}
	if a := f.servers["codex"]["prosper202"]; !equalStrings(a, []string{f.command, "--profile=main", "--staged", "mcp"}) {
		t.Errorf("after --force %q", a)
	}
}

func TestMCPUninstallSaysWhenThereIsNothingToRemove(t *testing.T) {
	f := newMCPInstallFixture(t)
	for _, client := range []string{"codex", "cursor"} {
		stdout, _, err := executeCommand("mcp", "uninstall", "--client", client, "--json")
		if err != nil {
			t.Fatalf("%s: %v", client, err)
		}
		if !strings.Contains(stdout, "nothing was changed") || !strings.Contains(stdout, `"changed": false`) {
			t.Errorf("%s: %s", client, stdout)
		}
	}
	for _, call := range f.calls {
		if call[2] == "remove" {
			t.Errorf("ran %q for a server Codex does not have", call)
		}
	}
	if _, err := os.Stat(filepath.Join(f.home, ".cursor", "mcp.json")); !errors.Is(err, os.ErrNotExist) {
		t.Error("an uninstall with nothing to remove made the file")
	}
}

func TestMCPUninstallRemovesOnlyItsServerFromAFile(t *testing.T) {
	f := newMCPInstallFixture(t)
	path := filepath.Join(f.home, ".config", "Claude", "claude_desktop_config.json")
	if err := os.WriteFile(path, []byte(`{"mcpServers":{"other":{"command":"/o","args":[]}},"globalShortcut":"Ctrl+Space"}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := f.install(t, "--client", "claude-desktop"); err != nil {
		t.Fatal(err)
	}
	if _, _, err := executeCommand("mcp", "uninstall", "--client", "claude-desktop", "--json"); err != nil {
		t.Fatal(err)
	}
	servers := readMCPServers(t, path)
	if _, ok := servers["prosper202"]; ok {
		t.Error("the server is still there")
	}
	if _, ok := servers["other"]; !ok {
		t.Error("another server was removed")
	}
	if data, _ := os.ReadFile(path); !strings.Contains(string(data), "globalShortcut") {
		t.Errorf("the rest of the file was lost: %s", data)
	}
}

func TestMCPInstallAndUninstallAnswerLikeAnyCommand(t *testing.T) {
	f := newMCPInstallFixture(t)
	stdout, _, err := executeCommand("mcp", "install", "--client", "cursor", "--command", f.command, "--table")
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"Cursor is set up to use Prosper202 with read-only access.", "Undo: p202 mcp uninstall --client cursor", "Then ask it:"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("output lacks %q:\n%s", want, stdout)
		}
	}
	stdout, _, err = executeCommand("mcp", "install", "--client", "cursor", "--command", f.command, "--access", "full", "--force", "--table")
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(stdout, "approval prompt") {
		t.Errorf("full access gives no warning:\n%s", stdout)
	}
}

func TestMCPInstallAcceptsAServerThatPredatesThePrincipal(t *testing.T) {
	f := newMCPInstallFixture(t)
	old := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(404) }))
	defer old.Close()
	writeTestConfigWithProfiles(t, f.home, "main", map[string]map[string]interface{}{
		"main": {"url": old.URL, "api_key": "key-main-0001"},
	})
	got, err := f.install(t, "--client", "cursor")
	if err != nil {
		t.Fatal(err)
	}
	if c, _ := got["connection"].(string); !strings.HasSuffix(c, "answers and accepts the key") {
		t.Errorf("connection %q", c)
	}
}
