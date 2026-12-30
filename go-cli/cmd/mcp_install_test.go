//go:build !js

package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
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
	home          string
	command       string
	calls         [][]string
	directories   []string
	projectServer []string
	// servers is what the fake programs hold, by program and name.
	servers map[string]map[string][]string
	// fail makes one fake call fail as a broken setup would: "codex get",
	// "claude remove", "claude add".
	fail map[string]bool
	xdg  string
	// got replaces what a fake get prints, by "program name".
	got map[string][]byte
	url string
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
	home, err := filepath.EvalSymlinks(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	f := &mcpInstallFixture{home: home, servers: map[string]map[string][]string{"claude": {}, "codex": {}}, fail: map[string]bool{}, got: map[string][]byte{}, url: srv.URL}
	setTestHome(t, f.home)
	t.Setenv("CODEX_HOME", "")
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

	oldRun, oldLook, oldGOOS, oldNow, oldEnv := mcpInstallRun, mcpInstallLookPath, mcpInstallGOOS, mcpInstallNow, mcpInstallGetenv
	oldExecutable := mcpUninstallExecutable
	oldCodexRead := mcpCodexReadUser
	t.Cleanup(func() {
		mcpInstallRun, mcpInstallLookPath, mcpInstallGOOS, mcpInstallNow, mcpInstallGetenv = oldRun, oldLook, oldGOOS, oldNow, oldEnv
		mcpUninstallExecutable = oldExecutable
		mcpCodexReadUser = oldCodexRead
	})
	mcpCodexReadUser = func(_, server string) (mcpFound, error) {
		args, present := f.servers["codex"][server]
		if !present {
			return mcpFound{}, nil
		}
		return mcpFound{present: true, known: true, command: args[0], args: args[1:]}, nil
	}
	mcpUninstallExecutable = func() (string, error) { return f.command, nil }
	mcpInstallGetenv = func(key string) string {
		if key == "XDG_CONFIG_HOME" {
			return f.xdg
		}
		return os.Getenv(key)
	}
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
	// replaces a name it has and its remove answers success either way. Both
	// get commands exit 1 for a missing name, claude saying so on stdout in
	// text and codex on stderr; codex answers a found one in JSON.
	mcpInstallRun = func(program, directory, _ string, args ...string) ([]byte, []byte, error) {
		prog := filepath.Base(program)
		f.calls = append(f.calls, append([]string{prog}, args...))
		f.directories = append(f.directories, directory)
		held := f.servers[prog]
		fail := errors.New("exit status 1")
		if len(args) > 1 && f.fail[prog+" "+args[1]] {
			return nil, []byte("Error: failed to load configuration: line 1: key with no value"), fail
		}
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
		case len(args) > 2 && args[1] == "get" && f.got[prog+" "+args[2]] != nil:
			return f.got[prog+" "+args[2]], nil, nil
		case len(args) > 2 && args[1] == "get" && prog == "claude":
			cmdline, ok := held[args[2]]
			if !ok {
				return []byte(`No MCP server named "` + args[2] + "\". Run `claude mcp add` to add one.\n"), nil, fail
			}
			return []byte(args[2] + ":\n  Scope: User config (available in all your projects)\n  Status: ✓ Connected\n  Type: stdio\n" +
				"  Command: " + cmdline[0] + "\n  Args: " + strings.Join(cmdline[1:], " ") + "\n\nTo remove this server, run: claude mcp remove " + args[2] + " -s user\n"), nil, nil
		case len(args) > 2 && args[1] == "get":
			cmdline, ok := held[args[2]]
			if directory == "" && f.projectServer != nil {
				cmdline, ok = f.projectServer, true
			}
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

func TestMCPInstallWritesCursorStagedByDefaultAndKeepsTheRestOfTheFile(t *testing.T) {
	f := newMCPInstallFixture(t)
	path := filepath.Join(f.home, ".cursor", "mcp.json")
	before := `{"mcpServers":{"other":{"command":"/usr/bin/other","args":["x"],"env":{"K":"<v>&"}}},"theme":"dark"}`
	if err := os.WriteFile(path, []byte(before), 0o640); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(path, 0o640); err != nil {
		t.Fatal(err)
	}
	got, err := f.install(t, "--client", "cursor")
	if err != nil {
		t.Fatal(err)
	}
	if got["changed"] != true || got["access"] != "staged" || got["profile"] != "main" {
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
	if a := argsOf(entry); !equalStrings(a, []string{"--profile=main", "--staged", "mcp"}) {
		t.Errorf("args %q, want the staged default", a)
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
	got, err := f.install(t, "--client", "claude-desktop", "--access", "read-only")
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
	if a := argsOf(entry); !equalStrings(a, []string{"--profile=main", "mcp", "--read-only"}) {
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
	if a := argsOf(readMCPServers(t, path)["prosper202"]); !equalStrings(a, []string{"--profile=main", "--staged", "mcp"}) {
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

func TestMCPInstallUndoNamesTheChangedConfig(t *testing.T) {
	fixture := newMCPInstallFixture(t)
	path := filepath.Join(fixture.home, "cursor's other settings.json")
	result, err := fixture.install(t, "--client", "cursor", "--name", "another", "--config", path)
	if err != nil {
		t.Fatal(err)
	}
	resolved, err := filepath.EvalSymlinks(path)
	if err != nil {
		t.Fatal(err)
	}
	quoted := "'" + strings.ReplaceAll(resolved, "'", `'\''`) + "'"
	if got := result["undo"]; !strings.HasPrefix(fmt.Sprint(got), "p202 mcp uninstall --client cursor --name another --config "+quoted+" --expected-install ") {
		t.Errorf("undo = %q, want a command targeting %s", got, quoted)
	}
	if _, err := os.Stat(filepath.Join(fixture.home, ".cursor", "mcp.json")); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("the default config was changed")
	}
}

func TestMCPInstallPreservesADanglingLink(t *testing.T) {
	fixture := newMCPInstallFixture(t)
	path := filepath.Join(fixture.home, ".cursor", "mcp.json")
	target := filepath.Join(fixture.home, "missing.json")
	if err := os.Symlink(target, path); err != nil {
		t.Fatal(err)
	}
	if _, err := fixture.install(t, "--client", "cursor"); err == nil {
		t.Fatal("install unexpectedly accepted a dangling config link")
	}
	if got, err := os.Readlink(path); err != nil || got != target {
		t.Fatalf("link changed: %q, %v", got, err)
	}
}

func TestMCPConfigRejectsAnOutdatedSnapshot(t *testing.T) {
	path := filepath.Join(t.TempDir(), "mcp.json")
	if err := os.WriteFile(path, []byte(`{"mcpServers":{}}`), 0o600); err != nil {
		t.Fatal(err)
	}
	first, err := mcpReadConfig(path)
	if err != nil {
		t.Fatal(err)
	}
	other, err := mcpReadConfig(path)
	if err != nil {
		t.Fatal(err)
	}
	first.servers["first"] = json.RawMessage(`{"command":"/first","args":[]}`)
	firstBackup, err := first.write()
	if err != nil {
		t.Fatal(err)
	}
	other.servers["other"] = json.RawMessage(`{"command":"/other","args":[]}`)
	if _, err := other.write(); err == nil || !strings.Contains(err.Error(), "changed while") {
		t.Fatalf("writing an outdated snapshot: %v", err)
	}
	fresh, err := mcpReadConfig(path)
	if err != nil {
		t.Fatal(err)
	}
	fresh.servers["other"] = other.servers["other"]
	secondBackup, err := fresh.write()
	if err != nil {
		t.Fatal(err)
	}
	if len(readMCPServers(t, path)) != 2 || firstBackup == secondBackup {
		t.Fatal("retry lost a registration or reused a backup")
	}
	if len(readMCPServers(t, firstBackup)) != 0 || len(readMCPServers(t, secondBackup)) != 1 {
		t.Fatal("backups do not preserve both previous config versions")
	}
}

func TestMCPConfigPreservesBothFilesWhenItsLinkChanges(t *testing.T) {
	dir := t.TempDir()
	before := []byte(`{"mcpServers":{}}`)
	first := filepath.Join(dir, "first.json")
	second := filepath.Join(dir, "second.json")
	link := filepath.Join(dir, "settings.json")
	for _, path := range []string{first, second} {
		if err := os.WriteFile(path, before, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.Symlink(first, link); err != nil {
		t.Skipf("symlinks unavailable: %v", err)
	}
	file, err := mcpReadConfig(link)
	if err != nil {
		t.Fatal(err)
	}
	file.servers["new"] = json.RawMessage(`{"command":"/p202","args":[]}`)
	newLink := filepath.Join(dir, "new-settings-link")
	if err := os.Symlink(second, newLink); err != nil {
		t.Fatal(err)
	}
	if err := os.Rename(newLink, link); err != nil {
		t.Fatal(err)
	}
	if _, err := file.write(); err == nil || !strings.Contains(err.Error(), "changed which config file") {
		t.Fatalf("updating through a changed link: %v", err)
	}
	for _, path := range []string{first, second} {
		data, err := os.ReadFile(path)
		if err != nil || string(data) != string(before) {
			t.Fatalf("config %s should be unchanged", path)
		}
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
	if !strings.HasPrefix(fmt.Sprint(got["undo"]), "p202 mcp uninstall --client cursor --name prosper202-b --config ") {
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
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		conn, _, err := w.(http.Hijacker).Hijack()
		if err != nil {
			t.Error(err)
			return
		}
		if err := conn.Close(); err != nil {
			t.Error(err)
		}
	}))
	t.Cleanup(server.Close)
	writeTestConfigWithProfiles(t, f.home, "main", map[string]map[string]interface{}{
		"main": {"url": server.URL, "api_key": "key-main-0001"},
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

// The check follows redirects and a bound write never does, so a profile
// URL that redirects is refused at install and the direct URL is set up.
func TestMCPInstallRefusesAProfileThatRedirects(t *testing.T) {
	f := newMCPInstallFixture(t)
	caps := `{"data":{"features":{},"principal":{"user_id":7,"target_id":"` + strings.Repeat("a", 64) + `","roles":["admin"],"scopes":["*"]}}}`
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch path := r.URL.Path; {
		case strings.HasSuffix(path, "/versions"):
			fmt.Fprint(w, `{"data":{"current":"v3","supported":["v3"]}}`)
		case strings.HasPrefix(path, "/old/"):
			http.Redirect(w, r, "/new/"+strings.TrimPrefix(path, "/old/"), http.StatusTemporaryRedirect)
		case strings.HasSuffix(path, "/capabilities"):
			fmt.Fprint(w, caps)
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	t.Cleanup(server.Close)
	profile := func(path string) {
		writeTestConfigWithProfiles(t, f.home, "main", map[string]map[string]interface{}{
			"main": {"url": server.URL + path, "api_key": "key-main-0001"},
		})
	}
	profile("/old")
	_, err := f.install(t, "--client", "cursor")
	if err == nil || !strings.Contains(hintFor(err), "set-url") {
		t.Fatalf("redirecting profile: err %v hint %q", err, hintFor(err))
	}
	profile("/new")
	if got, err := f.install(t, "--client", "cursor"); err != nil || got["changed"] != true {
		t.Fatalf("direct profile: %v, %v", got, err)
	}
}

func TestMCPInstallClaudeCodeGoesThroughItsOwnCommand(t *testing.T) {
	f := newMCPInstallFixture(t)
	got, err := f.install(t, "--client", "claude-code")
	if err != nil {
		t.Fatal(err)
	}
	want := []string{"claude", "mcp", "add", "--scope", "user", "prosper202", "--", f.command, "--profile=main", "--staged", "mcp"}
	if len(f.calls) != 2 || f.calls[0][2] != "get" || !equalStrings(f.calls[1], want) {
		t.Fatalf("calls %q, want a get and then %q", f.calls, want)
	}
	if got["runs"] != strings.Join(want, " ") {
		t.Errorf("runs %v", got["runs"])
	}
	again, err := f.install(t, "--client", "claude-code")
	if err != nil || again["changed"] != false {
		t.Fatalf("the same setup again: %v, %v; want no change", again, err)
	}
	_, err = f.install(t, "--client", "claude-code", "--access", "full")
	if err == nil || !strings.Contains(err.Error(), "already has a server") || !strings.Contains(hintFor(err), "--name <other>") {
		t.Fatalf("existing name: %v (hint %q)", err, hintFor(err))
	}
	if _, err := f.install(t, "--client", "claude-code", "--access", "full", "--force"); err == nil || !strings.Contains(hintFor(err), "--name <other>") {
		t.Fatalf("a forced replacement must preserve the native entry: %v", err)
	}
	if a := f.servers["claude"]["prosper202"]; !equalStrings(a, []string{f.command, "--profile=main", "--staged", "mcp"}) {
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
	if _, err := f.install(t, "--client", "codex", "--access", "read-only"); err == nil || !strings.Contains(hintFor(err), "--force") {
		t.Fatalf("a different server of the same name: %v", err)
	}
	if a := f.servers["codex"]["prosper202"]; !equalStrings(a, []string{f.command, "--profile=main", "--staged", "mcp"}) {
		t.Errorf("Codex's server was replaced without --force: %q", a)
	}
	if _, err := f.install(t, "--client", "codex", "--access", "read-only", "--force"); err != nil {
		t.Fatal(err)
	}
	if a := f.servers["codex"]["prosper202"]; !equalStrings(a, []string{f.command, "--profile=main", "mcp", "--read-only"}) {
		t.Errorf("after --force %q", a)
	}
}

func TestMCPUninstallSaysWhenThereIsNothingToRemove(t *testing.T) {
	f := newMCPInstallFixture(t)
	for _, client := range []string{"codex", "claude-code", "cursor"} {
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
			t.Errorf("ran %q for a server the app does not have", call)
		}
	}
	if _, err := os.Stat(filepath.Join(f.home, ".cursor", "mcp.json")); !errors.Is(err, os.ErrNotExist) {
		t.Error("an uninstall with nothing to remove made the file")
	}
}

func TestMCPCodexInstallAndUninstallInspectTheGlobalRegistration(t *testing.T) {
	f := newMCPInstallFixture(t)
	project := t.TempDir()
	t.Chdir(project)
	f.projectServer = append([]string{f.command}, mcpServerArgs("main", "staged")...)
	f.servers["codex"]["prosper202"] = []string{"/unrelated-global-server"}

	_, _, err := executeCommand("mcp", "uninstall", "--client", "codex", "--json")
	if err == nil || len(f.servers["codex"]["prosper202"]) != 1 {
		t.Fatal("a matching project entry must not authorize removal of a different global entry")
	}
	delete(f.servers["codex"], "prosper202")
	installed, err := f.install(t, "--client", "codex")
	if err != nil || installed["changed"] != true {
		t.Fatalf("an existing project entry must not prevent global install: %v, %v", installed, err)
	}
	if _, _, err := executeCommand("mcp", "uninstall", "--client", "codex", "--json"); err != nil {
		t.Fatal(err)
	}
	if len(f.servers["codex"]) != 0 {
		t.Fatal("uninstall left the installed global server")
	}
	for i, directory := range f.directories {
		if directory == "" || directory == project {
			t.Errorf("Codex command %v used the project directory", f.calls[i])
		}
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
	for _, want := range []string{"Cursor is set up to use Prosper202 with staged access.", "Undo: p202 mcp uninstall --client cursor", "Then ask it:"} {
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
	old := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		switch r.URL.Path {
		case "/api/versions":
			fmt.Fprint(w, `{"data":{"current":"v3","supported":["v3"]}}`)
		case "/api/v3/capabilities":
			fmt.Fprint(w, `{"data":{"features":{"staged_writes":true}}}`)
		default:
			http.NotFound(w, r)
		}
	}))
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

func TestMCPUninstallLeavesAServerInstallDidNotSetUp(t *testing.T) {
	f := newMCPInstallFixture(t)
	path := filepath.Join(f.home, ".cursor", "mcp.json")
	if err := os.WriteFile(path, []byte(`{"mcpServers":{"prosper202":{"url":"https://example.test/mcp"}}}`), 0o600); err != nil {
		t.Fatal(err)
	}
	_, _, err := executeCommand("mcp", "uninstall", "--client", "cursor", "--json")
	if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "--force") {
		t.Fatalf("a hand-made server: %v (hint %q)", err, hintFor(err))
	}
	if _, ok := readMCPServers(t, path)["prosper202"]; !ok {
		t.Fatal("a refused uninstall removed the server")
	}
	if _, _, err := executeCommand("mcp", "uninstall", "--client", "cursor", "--force", "--json"); err != nil {
		t.Fatal(err)
	}
	if _, ok := readMCPServers(t, path)["prosper202"]; ok {
		t.Error("--force left the server")
	}

	for _, prog := range []string{"claude", "codex"} {
		f.servers[prog]["prosper202"] = []string{"/usr/bin/someone-else", "serve"}
		client := map[string]string{"claude": "claude-code", "codex": "codex"}[prog]
		_, _, err := executeCommand("mcp", "uninstall", "--client", client, "--json")
		if err == nil || !strings.Contains(hintFor(err), "--force") {
			t.Errorf("%s: another server: %v", prog, err)
		}
		if _, ok := f.servers[prog]["prosper202"]; !ok {
			t.Errorf("%s: a refused uninstall removed the server", prog)
		}
		if _, _, err := executeCommand("mcp", "uninstall", "--client", client, "--force", "--json"); err != nil {
			t.Errorf("%s: --force: %v", prog, err)
		}
		if _, ok := f.servers[prog]["prosper202"]; ok {
			t.Errorf("%s: --force left the server", prog)
		}
	}
}

func TestMCPLookupThatFailsIsNotNoServer(t *testing.T) {
	f := newMCPInstallFixture(t)
	f.servers["codex"]["prosper202"] = []string{"/usr/bin/someone-else", "serve"}
	f.fail["codex get"] = true
	_, err := f.install(t, "--client", "codex")
	if err == nil || !strings.Contains(err.Error(), "could not read") {
		t.Fatalf("install over a lookup that failed: %v", err)
	}
	if _, _, err := executeCommand("mcp", "uninstall", "--client", "codex", "--json"); err == nil || !strings.Contains(err.Error(), "could not read") {
		t.Fatalf("uninstall over a lookup that failed: %v", err)
	}
	for _, call := range f.calls {
		if call[2] == "add" || call[2] == "remove" {
			t.Errorf("ran %q after a lookup that failed", call)
		}
	}
	if a := f.servers["codex"]["prosper202"]; !equalStrings(a, []string{"/usr/bin/someone-else", "serve"}) {
		t.Errorf("the server changed: %q", a)
	}
}

func TestMCPInstallClaudeCodeForceKeepsWhatItCannotReplace(t *testing.T) {
	f := newMCPInstallFixture(t)
	old := []string{"/usr/bin/someone-else", "serve"}
	f.servers["claude"]["prosper202"] = old
	if _, err := f.install(t, "--client", "claude-code", "--force"); err == nil || !strings.Contains(hintFor(err), "--name <other>") {
		t.Fatalf("replacing a registration must fail with a new name as the alternative: %v", err)
	}
	for _, call := range f.calls {
		if call[2] != "get" {
			t.Errorf("ran %q while preserving an existing registration", call)
		}
	}
	f.fail["claude add"] = true
	if _, err := f.install(t, "--client", "claude-code", "--name", "second"); err == nil || !strings.Contains(err.Error(), "failed") {
		t.Fatalf("a failed add with another name must report failure: %v", err)
	}
	if got := f.servers["claude"]["prosper202"]; !equalStrings(got, old) {
		t.Errorf("the original registration changed: %q", got)
	}
}

func TestMCPUninstallVerifiesLocalExecutableAndArguments(t *testing.T) {
	f := newMCPInstallFixture(t)
	alias := filepath.Join(f.home, "p202-symlink")
	if err := os.Symlink(f.command, alias); err != nil {
		t.Fatal(err)
	}
	otherFolder := t.TempDir()
	other := filepath.Join(otherFolder, "p202")
	if err := os.WriteFile(other, []byte("fixture executable"), 0o700); err != nil {
		t.Fatal(err)
	}
	for _, tc := range []struct {
		name    string
		command string
		args    []string
		allowed bool
	}{
		{"local alias", alias, mcpServerArgs("main", "staged"), true},
		{"different binary with the same name", other, mcpServerArgs("main", "staged"), false},
		{"locally customized arguments", f.command, append(mcpServerArgs("main", "staged"), "--other-option"), false},
	} {
		t.Run(tc.name, func(t *testing.T) {
			for _, client := range []string{"cursor", "codex", "claude-code"} {
				path := filepath.Join(f.home, ".cursor", "mcp.json")
				program := map[string]string{"codex": "codex", "claude-code": "claude"}[client]
				if client == "cursor" {
					data, _ := json.Marshal(map[string]any{"mcpServers": map[string]mcpServerEntry{"prosper202": {Command: tc.command, Args: tc.args}}})
					if err := os.WriteFile(path, data, 0o600); err != nil {
						t.Fatal(err)
					}
				} else {
					f.servers[program]["prosper202"] = append([]string{tc.command}, tc.args...)
				}
				_, _, err := executeCommand("mcp", "uninstall", "--client", client, "--json")
				if (err == nil) != tc.allowed {
					t.Fatalf("%s: uninstall returned %v, want allowed=%v", client, err, tc.allowed)
				}
				present := false
				if client == "cursor" {
					_, present = readMCPServers(t, path)["prosper202"]
				} else {
					_, present = f.servers[program]["prosper202"]
				}
				if present == tc.allowed {
					t.Fatalf("%s: registration presence %v after uninstall, want %v", client, present, !tc.allowed)
				}
			}
		})
	}
}

func TestMCPInstallAndUninstallKeepPreviousArgumentsPrivate(t *testing.T) {
	f := newMCPInstallFixture(t)
	path := filepath.Join(f.home, ".cursor", "mcp.json")
	const privateValue = "fixture-private-argument"
	before := `{"mcpServers":{"prosper202":{"command":"/other-app","args":["` + privateValue + `"]}}}`
	for _, format := range []string{"--json", "--table"} {
		for _, action := range []string{"install", "uninstall"} {
			if err := os.WriteFile(path, []byte(before), 0o600); err != nil {
				t.Fatal(err)
			}
			f.servers["codex"]["prosper202"] = []string{"/other-app", privateValue}
			for _, client := range []string{"cursor", "codex"} {
				args := []string{"mcp", action, "--force", "--client", client, format}
				if action == "install" {
					args = append(args, "--command", f.command)
				}
				out, stderr, err := executeCommand(args...)
				if err != nil || strings.Contains(out+stderr, privateValue) {
					t.Errorf("%s %s %s must succeed without reporting the former arguments (err=%v)", client, action, format, err)
				}
			}
		}
	}
}

func TestMCPNativeFailuresKeepClientDiagnosticsPrivate(t *testing.T) {
	f := newMCPInstallFixture(t)
	const privateValue = "fixture-private-diagnostic"
	mcpInstallRun = func(string, string, string, ...string) ([]byte, []byte, error) {
		return []byte(privateValue), []byte(privateValue), errors.New(privateValue)
	}
	_, err := f.install(t, "--client", "codex")
	if err == nil || strings.Contains(err.Error()+hintFor(err), privateValue) {
		t.Fatal("expected an actionable error without the native client diagnostics")
	}
}

func TestMCPInstallUndoNamesTheFileAndTheServer(t *testing.T) {
	f := newMCPInstallFixture(t)
	path := filepath.Join(f.home, "elsewhere.json")
	got, err := f.install(t, "--client", "cursor", "--config", path, "--name", "p202-b")
	if err != nil {
		t.Fatal(err)
	}
	want := "p202 mcp uninstall --client cursor --name p202-b --config " + path + " --expected-install "
	if !strings.HasPrefix(fmt.Sprint(got["undo"]), want) {
		t.Errorf("undo %q, want %q", got["undo"], want)
	}
}

func TestMCPInstallClaudeDesktopFollowsXDGConfigHome(t *testing.T) {
	f := newMCPInstallFixture(t)
	f.xdg = filepath.Join(f.home, "xdg")
	if err := os.MkdirAll(filepath.Join(f.xdg, "Claude"), 0o700); err != nil {
		t.Fatal(err)
	}
	got, err := f.install(t, "--client", "claude-desktop")
	if err != nil {
		t.Fatal(err)
	}
	if want := filepath.Join(f.xdg, "Claude", "claude_desktop_config.json"); got["file"] != want {
		t.Errorf("file %v, want %s", got["file"], want)
	}
}
