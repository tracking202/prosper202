//go:build !js

package cmd

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"p202/internal/shell"
)

func (f *mcpInstallFixture) removeCalls() int {
	n := 0
	for _, call := range f.calls {
		if len(call) > 2 && call[2] == "remove" {
			n++
		}
	}
	return n
}

// An entry with the install's command and arguments plus settings of its
// own is not the install's: neither uninstall nor a plain install touches it.
func TestMCPUninstallKeepsAFileEntryWithItsOwnSettings(t *testing.T) {
	f := newMCPInstallFixture(t)
	path := filepath.Join(f.home, ".cursor", "mcp.json")
	if _, err := f.install(t, "--client", "cursor"); err != nil {
		t.Fatal(err)
	}
	servers := readMCPServers(t, path)
	entry := servers["prosper202"]
	entry["env"] = map[string]string{"P202_NOTE": "kept"}
	data, _ := json.Marshal(map[string]interface{}{"mcpServers": servers})
	if err := os.WriteFile(path, data, 0o600); err != nil {
		t.Fatal(err)
	}
	if _, _, err := executeCommand("mcp", "uninstall", "--client", "cursor", "--json"); err == nil || !strings.Contains(err.Error(), "could not be verified") {
		t.Fatalf("uninstall of a customized entry: %v", err)
	}
	if _, err := f.install(t, "--client", "cursor"); err == nil || !strings.Contains(err.Error(), "already has a different server") {
		t.Fatalf("install over a customized entry: %v", err)
	}
	if now, _ := os.ReadFile(path); !bytes.Equal(now, data) {
		t.Errorf("the file changed:\n%s", now)
	}
}

func TestMCPUninstallKeepsANativeEntryWithItsOwnSettings(t *testing.T) {
	f := newMCPInstallFixture(t)
	if _, err := f.install(t, "--client", "codex"); err != nil {
		t.Fatal(err)
	}
	if _, err := f.install(t, "--client", "claude-code"); err != nil {
		t.Fatal(err)
	}
	cmdline := f.servers["codex"]["prosper202"]
	f.got["codex prosper202"], _ = json.Marshal(map[string]interface{}{"name": "prosper202", "enabled": true, "transport": map[string]interface{}{
		"type": "stdio", "command": cmdline[0], "args": cmdline[1:], "env": map[string]string{"P202_NOTE": "kept"}, "cwd": nil}})
	f.got["claude prosper202"] = []byte("prosper202:\n  Scope: User config (available in all your projects)\n  Status: ✓ Connected\n  Type: stdio\n" +
		"  Command: " + cmdline[0] + "\n  Args: " + strings.Join(cmdline[1:], " ") + "\n  Environment:\n    P202_NOTE=kept\n")
	for _, client := range []string{"codex", "claude-code"} {
		if _, _, err := executeCommand("mcp", "uninstall", "--client", client, "--json"); err == nil || !strings.Contains(err.Error(), "could not be verified") {
			t.Errorf("%s: uninstall of a customized entry: %v", client, err)
		}
	}
	if n := f.removeCalls(); n != 0 {
		t.Errorf("ran %d removes: %q", n, f.calls)
	}
}

// Claude Code shows one registration by name; uninstall removes from user
// scope. A shown entry in another scope is never answered with a user-scope
// remove, --force or not.
func TestMCPUninstallLeavesAnotherClaudeScopeEvenForced(t *testing.T) {
	f := newMCPInstallFixture(t)
	if _, err := f.install(t, "--client", "claude-code"); err != nil {
		t.Fatal(err)
	}
	cmdline := f.servers["claude"]["prosper202"]
	f.got["claude prosper202"] = []byte("prosper202:\n  Scope: Project config (shared via .mcp.json)\n  Status: ✓ Connected\n  Type: stdio\n" +
		"  Command: " + cmdline[0] + "\n  Args: " + strings.Join(cmdline[1:], " ") + "\n")
	for _, force := range []bool{false, true} {
		args := []string{"mcp", "uninstall", "--client", "claude-code", "--json"}
		if force {
			args = append(args, "--force")
		}
		if _, _, err := executeCommand(args...); err == nil || !strings.Contains(err.Error(), "not in its user scope") {
			t.Errorf("force=%v: %v", force, err)
		}
	}
	if n := f.removeCalls(); n != 0 {
		t.Errorf("ran %d removes: %q", n, f.calls)
	}
}

func TestMCPInstallDoesNotShowTheAddressCredentials(t *testing.T) {
	f := newMCPInstallFixture(t)
	withSecrets := strings.Replace(f.url, "http://", "http://p202user:url-secret-1@", 1)
	writeTestConfigWithProfiles(t, f.home, "main", map[string]map[string]interface{}{
		"main": {"url": withSecrets, "api_key": "key-main-0001"},
	})
	host := strings.TrimPrefix(f.url, "http://")
	for _, args := range [][]string{
		{"mcp", "install", "--client", "cursor", "--command", f.command, "--dry-run", "--json"},
		{"mcp", "install", "--client", "cursor", "--command", f.command, "--dry-run"},
	} {
		stdout, stderr, err := executeCommand(args...)
		if err != nil {
			t.Fatalf("%q: %v", args, err)
		}
		if strings.Contains(stdout+stderr, "url-secret") || strings.Contains(stdout+stderr, "p202user") {
			t.Errorf("%q shows the address's credentials:\n%s", args, stdout)
		}
		if !strings.Contains(stdout, host) {
			t.Errorf("%q does not name the install %s:\n%s", args, host, stdout)
		}
	}
}

func TestMCPShownAddressDropsWhatAURLCarriesSecretly(t *testing.T) {
	for in, want := range map[string]string{
		"https://u:p@track.example.com/p202/?token=t#f": "https://track.example.com/p202",
		"https://track.example.com/":                    "https://track.example.com",
		"not a url":                                     "the install",
	} {
		if got := mcpShownAddress(in); got != want {
			t.Errorf("mcpShownAddress(%q) = %q, want %q", in, got, want)
		}
	}
}

func TestMCPUninstallRefusesStaged(t *testing.T) {
	f := newMCPInstallFixture(t)
	path := filepath.Join(f.home, ".cursor", "mcp.json")
	if _, err := f.install(t, "--client", "cursor"); err != nil {
		t.Fatal(err)
	}
	if _, err := f.install(t, "--client", "codex"); err != nil {
		t.Fatal(err)
	}
	before, _ := os.ReadFile(path)
	for _, client := range []string{"cursor", "codex"} {
		_, _, err := executeCommand("--staged", "mcp", "uninstall", "--client", client, "--json")
		if err == nil || !strings.Contains(err.Error(), "--staged cannot stage") || !strings.Contains(hintFor(err), "--dry-run") {
			t.Errorf("%s: %v (hint %q)", client, err, hintFor(err))
		}
	}
	if after, _ := os.ReadFile(path); !bytes.Equal(before, after) {
		t.Error("a staged uninstall changed the file")
	}
	if n := f.removeCalls(); n != 0 {
		t.Errorf("a staged uninstall ran %d removes", n)
	}
}

// Undo is offered only for a change it takes back: not for a preview or a
// no-op, and a replacement is restored rather than uninstalled.
func TestMCPInstallOffersUndoOnlyForWhatItChanged(t *testing.T) {
	f := newMCPInstallFixture(t)
	got, err := f.install(t, "--client", "codex", "--dry-run")
	if err != nil {
		t.Fatal(err)
	}
	if _, ok := got["undo"]; ok {
		t.Errorf("a preview offers undo %v", got["undo"])
	}
	if got, err = f.install(t, "--client", "codex"); err != nil || !strings.HasPrefix(fmt.Sprint(got["undo"]), "p202 mcp uninstall --client codex --expected-install ") {
		t.Fatalf("first install: %v %v", got["undo"], err)
	}
	if got, err = f.install(t, "--client", "codex"); err != nil || got["undo"] != nil {
		t.Errorf("no-op: undo %v, err %v", got["undo"], err)
	}
	got, err = f.install(t, "--client", "codex", "--access", "full", "--dry-run", "--force")
	if err != nil || got["undo"] != nil || got["restore"] != nil {
		t.Errorf("replacement preview: undo %v restore %v err %v", got["undo"], got["restore"], err)
	}
	got, err = f.install(t, "--client", "codex", "--access", "full", "--force")
	if err != nil || got["undo"] != nil || !strings.Contains(got["restore"].(string), "no copy") {
		t.Errorf("native replacement: undo %v restore %v err %v", got["undo"], got["restore"], err)
	}

	if _, err := f.install(t, "--client", "cursor"); err != nil {
		t.Fatal(err)
	}
	got, err = f.install(t, "--client", "cursor", "--access", "full", "--force")
	if err != nil || got["undo"] != nil {
		t.Fatalf("file replacement: undo %v err %v", got["undo"], err)
	}
	backup, _ := got["backup"].(string)
	if restore, _ := got["restore"].(string); backup == "" || !strings.Contains(restore, backup) {
		t.Errorf("restore %q does not name the copy %q", restore, backup)
	}
	stdout, _, err := executeCommand("mcp", "install", "--client", "cursor", "--name", "another", "--command", f.command, "--dry-run")
	if err != nil || strings.Contains(stdout, "Undo:") || !strings.Contains(stdout, "Dry run:") {
		t.Errorf("text preview offers undo (%v):\n%s", err, stdout)
	}
}

func TestMCPInstallRefusesACommandThatCannotRun(t *testing.T) {
	f := newMCPInstallFixture(t)
	plain := filepath.Join(f.home, "bin", "p202-copy")
	if err := os.WriteFile(plain, []byte("#!/bin/sh\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	_, _, err := executeCommand("mcp", "install", "--client", "cursor", "--command", plain, "--json")
	if err == nil || !strings.Contains(err.Error(), "not executable") || hintFor(err) == "" {
		t.Fatalf("got %v", err)
	}
	if _, err := os.Stat(filepath.Join(f.home, ".cursor", "mcp.json")); err == nil {
		t.Error("the file was written")
	}
}

func TestMCPInstallCodexVerifiesTheGlobalUserEntry(t *testing.T) {
	for _, scope := range []string{"default", "CODEX_HOME"} {
		t.Run(scope, func(t *testing.T) {
			f := newMCPInstallFixture(t)
			mcpCodexReadUser = mcpReadCodexUser
			t.Setenv("CODEX_HOME", "")
			home := filepath.Join(f.home, ".codex")
			if scope == "CODEX_HOME" {
				home = t.TempDir()
				t.Setenv("CODEX_HOME", home)
			}
			if err := os.MkdirAll(home, 0o700); err != nil {
				t.Fatal(err)
			}
			path := filepath.Join(home, "config.toml")
			args := mcpServerArgs("main", "staged")
			encoded, err := json.Marshal(args)
			if err != nil {
				t.Fatal(err)
			}
			fields := fmt.Sprintf("command = %q\nargs = %s\n", f.command, encoded)
			f.servers["codex"]["prosper202"] = append([]string{f.command}, args...)
			fixtures := []struct {
				name, data string
			}{
				{"required ignored by native read", "[mcp_servers.\"prosper202\"]\n" + fields + "required = true\n"},
				{"dotted approval policy", `mcp_servers."prosper202".command = ` + fmt.Sprintf("%q\n", f.command) +
					fmt.Sprintf("mcp_servers.prosper202.args = %s\n", encoded) +
					"mcp_servers.prosper202.default_tools_approval_mode = 'prompt'\n"},
				{"inline table options", fmt.Sprintf("mcp_servers = { prosper202 = { command = %q, args = %s, required = true } }\n", f.command, encoded)},
			}
			for _, tc := range fixtures {
				t.Run(tc.name, func(t *testing.T) {
					f.calls = nil
					if err := os.WriteFile(path, []byte(tc.data), 0o600); err != nil {
						t.Fatal(err)
					}
					if _, err := f.install(t, "--client", "codex"); err == nil || !strings.Contains(hintFor(err), "--force") {
						t.Fatalf("install accepted a customized user registration: %v", err)
					}
					_, _, err := executeCommand("mcp", "uninstall", "--client", "codex")
					if err == nil || !strings.Contains(hintFor(err), "--force") {
						t.Fatalf("uninstall accepted a customized user registration: %v", err)
					}
					after, err := os.ReadFile(path)
					if err != nil || string(after) != tc.data || len(f.calls) != 2 || f.calls[0][2] != "get" || f.calls[1][2] != "get" {
						t.Fatalf("customized registration changed or reached a native write: %v (%v)", f.calls, err)
					}
				})
			}
			if err := os.WriteFile(path, []byte("[mcp_servers.prosper202]\n"+fields+"enabled = true\nrequired = false\nenv = {}\nenv_vars = []\n"), 0o600); err != nil {
				t.Fatal(err)
			}
			if got, err := f.install(t, "--client", "codex"); err != nil || got["changed"] != false || got["scope"] != "global" {
				t.Fatalf("user registration with standard defaults was not treated as identical: %v, %v", got, err)
			}
			out, _, err := executeCommand("mcp", "uninstall", "--client", "codex", "--table")
			if err != nil || !strings.Contains(out, "from Codex's global user config") {
				t.Fatalf("uninstall of the owned user registration: %q (%v)", out, err)
			}
			if _, ok := f.servers["codex"]["prosper202"]; ok {
				t.Fatal("owned registration was not removed via the native client")
			}
		})
	}
}

func TestMCPInstallCodexDoesNotMistakeEffectiveScopeForGlobal(t *testing.T) {
	f := newMCPInstallFixture(t)
	mcpCodexReadUser = mcpReadCodexUser
	home := t.TempDir()
	t.Setenv("CODEX_HOME", home)
	path := filepath.Join(home, "config.toml")
	args := mcpServerArgs("main", "staged")
	f.servers["codex"]["prosper202"] = append([]string{f.command}, args...)
	base := "[mcp_servers.other]\ncommand = 'unrelated'\n"
	if err := os.WriteFile(path, []byte(base), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := f.install(t, "--client", "codex", "--force"); err == nil || !strings.Contains(hintFor(err), "--name <other>") {
		t.Fatalf("global install shadowed project-only registration: %v", err)
	}
	out, _, err := executeCommand("mcp", "uninstall", "--client", "codex", "--force", "--table")
	if err != nil || !strings.Contains(out, "no global user server") {
		t.Fatalf("uninstall should leave project-only registration alone: %s (%v)", out, err)
	}
	if len(f.calls) != 2 || f.calls[0][2] != "get" || f.calls[1][2] != "get" {
		t.Fatalf("project-only registration reached a native write: %v", f.calls)
	}
	after, err := os.ReadFile(path)
	if err != nil || string(after) != base {
		t.Fatalf("global user config changed: %v", err)
	}

	// A matching project registration must not authorize removing a global
	// entry with the same name and completely different settings.
	if err := os.WriteFile(path, []byte(base+"\n[mcp_servers.prosper202]\ncommand = 'different-global-server'\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	_, _, err = executeCommand("mcp", "uninstall", "--client", "codex")
	if err == nil || len(f.calls) != 3 || f.calls[2][2] != "get" {
		t.Fatalf("project scope authorized global removal: %v (%v)", f.calls, err)
	}
}

func TestMCPUninstallCodexRefusesUnreadableGlobalConfig(t *testing.T) {
	f := newMCPInstallFixture(t)
	mcpCodexReadUser = mcpReadCodexUser
	home := t.TempDir()
	t.Setenv("CODEX_HOME", home)
	f.servers["codex"]["prosper202"] = append([]string{f.command}, mcpServerArgs("main", "staged")...)
	const private = "fixture-private"
	if err := os.WriteFile(filepath.Join(home, "config.toml"), []byte("broken = ["+private+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	out, stderr, err := executeCommand("mcp", "uninstall", "--client", "codex", "--force")
	if err == nil || !strings.Contains(err.Error(), "could not inspect") || strings.Contains(out+stderr+err.Error(), private) || len(f.calls) != 1 || f.calls[0][2] != "get" {
		t.Fatalf("expected private-safe refusal from global config inspection, got %q, %q, %v, calls=%v", out, stderr, err, f.calls)
	}
}

func TestMCPClaudeHealthIssueDoesNotObscureOwnedRegistration(t *testing.T) {
	f := newMCPInstallFixture(t)
	args := mcpServerArgs("main", "staged")
	f.servers["claude"]["prosper202"] = append([]string{f.command}, args...)
	f.got["claude prosper202"] = []byte("prosper202:\n  Scope: User config (available in all your projects)\n" +
		"  Status: ✘ Failed to connect\n  Issue: CONNECTION_CLOSED: Connection closed\n" +
		"  Type: stdio\n  Command: " + f.command + "\n  Args: " + strings.Join(args, " ") + "\n")
	const recovery = "Run `claude mcp get prosper202` and verify that the server connects."
	if got, err := f.install(t, "--client", "claude-code"); err != nil || got["changed"] != false ||
		!strings.Contains(fmt.Sprint(got["warning"]), "not connected") || got["next"] != recovery ||
		got["ask"] != nil || strings.Contains(fmt.Sprint(got), "CONNECTION_CLOSED") {
		t.Fatalf("health information should be separate from the existing registration: %v, %v", got, err)
	}
	out, _, err := executeCommand("mcp", "install", "--client", "claude-code", "--command", f.command)
	if err != nil || !strings.Contains(out, recovery) || strings.Contains(out, "Then ask it") ||
		strings.Contains(out, "CONNECTION_CLOSED") {
		t.Fatalf("expected a safe connection recovery step, got %q, %v", out, err)
	}
	if _, _, err := executeCommand("mcp", "uninstall", "--client", "claude-code"); err != nil || f.removeCalls() != 1 {
		t.Fatalf("could not uninstall a registration with a failed health check: %v (%v)", err, f.calls)
	}
}

func emittedMCPUndo(t *testing.T, result map[string]interface{}) []string {
	t.Helper()
	line, ok := result["undo"].(string)
	if !ok {
		t.Fatalf("no Undo returned: %v", result)
	}
	words, err := shell.TokenizeLine(line)
	if err != nil || len(words) < 2 || words[0] != "p202" {
		t.Fatalf("invalid Undo %q: %v", line, err)
	}
	return words[1:]
}

func TestMCPGeneratedUndoPreservesAReplacement(t *testing.T) {
	for _, client := range []string{"codex", "cursor"} {
		t.Run(client, func(t *testing.T) {
			for _, change := range []struct {
				name string
				args []string
			}{
				{"profile", []string{"--profile", "client-b"}},
				{"access", []string{"--access", "full"}},
			} {
				t.Run(change.name, func(t *testing.T) {
					f := newMCPInstallFixture(t)
					first, err := f.install(t, "--client", client)
					if err != nil {
						t.Fatal(err)
					}
					undo := emittedMCPUndo(t, first)
					replacement, err := f.install(t, append([]string{"--client", client, "--force"}, change.args...)...)
					if err != nil || replacement["changed"] != true || replacement["undo"] != nil {
						t.Fatalf("replacement: %v (%v)", replacement, err)
					}
					_, _, err = executeCommand(undo...)
					if err == nil || !strings.Contains(err.Error(), "Undo no longer matches") {
						t.Fatalf("stale Undo got %v", err)
					}
					if f.removeCalls() != 0 {
						t.Fatalf("stale Undo ran a native removal: %v", f.calls)
					}
					repeated, err := f.install(t, append([]string{"--client", client}, change.args...)...)
					if err != nil || repeated["changed"] != false {
						t.Fatalf("replacement did not survive Undo: %v (%v)", repeated, err)
					}
				})
			}
		})
	}
}

func TestMCPGeneratedUndoRemovesItsUnchangedRegistration(t *testing.T) {
	for _, client := range []string{"codex", "claude-code", "cursor", "claude-desktop"} {
		t.Run(client, func(t *testing.T) {
			f := newMCPInstallFixture(t)
			first, err := f.install(t, "--client", client)
			if err != nil {
				t.Fatal(err)
			}
			undo := emittedMCPUndo(t, first)
			if file, _ := first["file"].(string); file != "" {
				i := indexOf(undo, "--config")
				if i < 0 || undo[i+1] != file {
					t.Fatalf("Undo does not pin the installed file %q: %v", file, undo)
				}
			}
			out, _, err := executeCommand(append(undo, "--json")...)
			if err != nil || !strings.Contains(out, `"changed": true`) {
				t.Fatalf("unchanged registration: %q (%v)", out, err)
			}
			out, _, err = executeCommand(append(undo, "--json")...)
			if err != nil || !strings.Contains(out, `"changed": false`) {
				t.Fatalf("replayed Undo of absent entry: %q (%v)", out, err)
			}
		})
	}
}

func TestMCPGeneratedUndoRefusesConfigThatNowPointsElsewhere(t *testing.T) {
	f := newMCPInstallFixture(t)
	old := filepath.Join(f.home, ".cursor", "mcp.json")
	got, err := f.install(t, "--client", "cursor")
	if err != nil {
		t.Fatal(err)
	}
	undo := emittedMCPUndo(t, got)
	other := filepath.Join(f.home, "another.json")
	before, err := os.ReadFile(old)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.Rename(old, other); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(other, old); err != nil {
		t.Fatal(err)
	}
	_, _, err = executeCommand(undo...)
	if err == nil || !strings.Contains(err.Error(), "Undo no longer matches") {
		t.Fatalf("retargeted Undo got %v", err)
	}
	after, err := os.ReadFile(other)
	if err != nil || !bytes.Equal(before, after) {
		t.Fatalf("retargeted file changed: %v", err)
	}
}

func TestMCPGeneratedUndoRefusesChangedExecutablePath(t *testing.T) {
	f := newMCPInstallFixture(t)
	first, err := f.install(t, "--client", "codex")
	if err != nil {
		t.Fatal(err)
	}
	undo := emittedMCPUndo(t, first)
	alias := filepath.Join(f.home, "other-p202-path")
	if err := os.Symlink(f.command, alias); err != nil {
		t.Fatal(err)
	}
	result, err := f.install(t, "--client", "codex", "--force", "--command", alias)
	if err != nil || result["changed"] != true {
		t.Fatalf("install via another path to this p202: %v (%v)", result, err)
	}
	_, _, err = executeCommand(undo...)
	if err == nil || !strings.Contains(err.Error(), "Undo no longer matches") || f.removeCalls() != 0 {
		t.Fatalf("Undo accepted a changed launcher path: %v (%v)", err, f.calls)
	}
}

func TestMCPInstallUndoNeedsTheInstallingExecutable(t *testing.T) {
	for _, client := range []string{"codex", "cursor"} {
		t.Run(client, func(t *testing.T) {
			f := newMCPInstallFixture(t)
			other := filepath.Join(f.home, "other-p202")
			if err := os.WriteFile(other, []byte("#!/bin/sh\n"), 0o700); err != nil {
				t.Fatal(err)
			}
			result, err := f.install(t, "--client", client, "--command", other)
			if err != nil || result["changed"] != true || result["undo"] != nil {
				t.Fatalf("installation with a distinct executable: %v (%v)", result, err)
			}
		})
	}
}

func TestMCPGeneratedUndoChecksClientNameAndForce(t *testing.T) {
	f := newMCPInstallFixture(t)
	first, err := f.install(t, "--client", "codex")
	if err != nil {
		t.Fatal(err)
	}
	undo := emittedMCPUndo(t, first)
	if _, err := f.install(t, "--client", "codex", "--name", "elsewhere"); err != nil {
		t.Fatal(err)
	}
	if _, err := f.install(t, "--client", "claude-code"); err != nil {
		t.Fatal(err)
	}
	for _, extra := range [][]string{{"--client", "claude-code"}, {"--name", "elsewhere"}} {
		_, _, err := executeCommand(append(append([]string{}, undo...), extra...)...)
		if err == nil || !strings.Contains(err.Error(), "Undo no longer matches") {
			t.Fatalf("retargeted Undo %v got %v", extra, err)
		}
	}
	f.calls = nil
	if _, _, err := executeCommand(append(undo, "--force")...); err == nil || !strings.Contains(err.Error(), "cannot use --force") {
		t.Fatalf("forced Undo got %v", err)
	}
	if len(f.calls) != 0 {
		t.Fatalf("forced Undo reached the client: %v", f.calls)
	}
}

func TestMCPInstallRedactsFailedProfileConnectionInTextAndJSON(t *testing.T) {
	f := newMCPInstallFixture(t)
	failedServer := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	failedServer.Close()
	const username = "fixture-network-user"
	const secret = "fixture-network-secret"
	const query = "fixture-network-query"
	target := strings.Replace(failedServer.URL, "://", "://"+username+":"+secret+"@", 1) + "?token=" + query
	writeTestConfigWithProfiles(t, f.home, "main", map[string]map[string]interface{}{
		"main": {"url": target, "api_key": "key-main-0001"},
	})

	for _, mode := range []string{"text", "json"} {
		t.Run(mode, func(t *testing.T) {
			args := []string{"mcp", "install", "--client", "cursor", "--command", f.command}
			if mode == "json" {
				args = append(args, "--json")
			}
			out, stderr, err := executeCommand(args...)
			if err == nil || exitCodeForError(err) != ExitNetwork || !strings.Contains(err.Error(), "could not connect") {
				t.Fatalf("expected safe network failure: %v", err)
			}
			envelope, jsonErr := json.Marshal(errorEnvelope(err))
			if jsonErr != nil {
				t.Fatal(jsonErr)
			}
			visible := out + stderr + err.Error() + string(envelope)
			for _, value := range []string{username, secret, query} {
				if strings.Contains(visible, value) {
					t.Error("the failed connection exposed a saved URL detail")
				}
			}
		})
	}
}

func TestMCPInstallUsesTheFilesystemParentAfterASymlink(t *testing.T) {
	f := newMCPInstallFixture(t)
	root := filepath.Join(f.home, "configs")
	intended := filepath.Join(root, "actual")
	for _, dir := range []string{root, intended, filepath.Join(intended, "child")} {
		if err := os.Mkdir(dir, 0o700); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.Symlink(filepath.Join(intended, "child"), filepath.Join(root, "link")); err != nil {
		t.Fatal(err)
	}
	wrong := filepath.Join(root, "cursor.json")
	original := []byte("{\"mcpServers\":{}}\n")
	if err := os.WriteFile(wrong, original, 0o600); err != nil {
		t.Fatal(err)
	}
	ambiguous := root + "/link/../cursor.json"
	if _, err := f.install(t, "--client", "cursor", "--config", ambiguous); err != nil {
		t.Fatal(err)
	}
	if got := readMCPServers(t, filepath.Join(intended, "cursor.json")); got["prosper202"] == nil {
		t.Fatal("the actual parent did not receive the registration")
	}
	if _, _, err := executeCommand("mcp", "uninstall", "--client", "cursor", "--config", ambiguous); err != nil {
		t.Fatal(err)
	}
	if got := readMCPServers(t, filepath.Join(intended, "cursor.json")); got["prosper202"] != nil {
		t.Fatal("the intended registration was not removed")
	}
	raw, err := os.ReadFile(wrong)
	if err != nil || string(raw) != string(original) {
		t.Fatalf("the unrelated config changed: %v", err)
	}
}

func TestMCPGeneratedCodexUndoStaysInItsOriginalHome(t *testing.T) {
	f := newMCPInstallFixture(t)
	mcpCodexReadUser = mcpReadCodexUser
	original := filepath.Join(f.home, "codex-original")
	other := filepath.Join(f.home, "codex-other")
	for _, home := range []string{original, other} {
		if err := os.Mkdir(home, 0o700); err != nil {
			t.Fatal(err)
		}
	}
	alias := filepath.Join(f.home, "codex-alias")
	if err := os.Symlink(original, alias); err != nil {
		t.Fatal(err)
	}
	t.Setenv("CODEX_HOME", alias)
	run := mcpInstallRun
	var removes []string
	mcpInstallRun = func(program, directory, home string, args ...string) ([]byte, []byte, error) {
		if home != original && home != other {
			return nil, nil, errors.New("fake received an unresolved home")
		}
		if args[1] == "remove" {
			removes = append(removes, home)
			if home != original {
				return nil, nil, errors.New("fake refused an unexpected home")
			}
			if err := os.Remove(filepath.Join(home, "config.toml")); err != nil {
				return nil, nil, err
			}
		}
		return run(program, directory, home, args...)
	}
	installed, err := f.install(t, "--client", "codex")
	if err != nil {
		t.Fatal(err)
	}
	undo := emittedMCPUndo(t, installed)
	args, err := json.Marshal(mcpServerArgs("main", "staged"))
	if err != nil {
		t.Fatal(err)
	}
	config := []byte(fmt.Sprintf("[mcp_servers.prosper202]\ncommand = %q\nargs = %s\n", f.command, args))
	for _, home := range []string{original, other} {
		if err := os.WriteFile(filepath.Join(home, "config.toml"), config, 0o600); err != nil {
			t.Fatal(err)
		}
	}

	t.Setenv("CODEX_HOME", other)
	if _, _, err := executeCommand(undo...); err == nil || !strings.Contains(err.Error(), "Undo no longer matches") || len(removes) != 0 {
		t.Fatalf("Undo for a different home returned %v and reached these removals: %v", err, removes)
	}
	t.Setenv("CODEX_HOME", original)
	if _, _, err := executeCommand(undo...); err != nil || len(removes) != 1 || removes[0] != original {
		t.Fatalf("Undo for the original home returned %v with removals %v", err, removes)
	}
	if _, err := os.Stat(filepath.Join(original, "config.toml")); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("original fake registration still exists: %v", err)
	}
	if after, err := os.ReadFile(filepath.Join(other, "config.toml")); err != nil || !bytes.Equal(after, config) {
		t.Fatalf("other fake registration changed: %v", err)
	}
}
