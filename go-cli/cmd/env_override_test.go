package cmd

import (
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"

	"p202/internal/api"
	configpkg "p202/internal/config"
)

// keyRecordingServer answers every request and records the keys it was sent.
func keyRecordingServer(t *testing.T) (*httptest.Server, *[]string) {
	t.Helper()
	var keys []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		keys = append(keys, strings.TrimPrefix(r.Header.Get("Authorization"), "Bearer "))
		_, _ = w.Write([]byte(`{"data":[],"pagination":{"total":0,"limit":50,"offset":0}}`))
	}))
	t.Cleanup(srv.Close)
	return srv, &keys
}

func onlyKey(t *testing.T, where string, got []string, want string) {
	t.Helper()
	if len(got) == 0 {
		t.Errorf("%s: no request arrived", where)
	}
	for _, k := range got {
		if k != want {
			t.Errorf("%s: was sent the key %q, want %q", where, k, want)
		}
	}
}

const savedKey, envKey = "saved-key-0123456789", "env-key-9876543210"

func TestEnvironmentOverridesTheActiveProfileForOneRun(t *testing.T) {
	saved, savedKeys := keyRecordingServer(t)
	other, otherKeys := keyRecordingServer(t)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, saved.URL, savedKey)
	before, err := os.ReadFile(configpkg.Path())
	if err != nil {
		t.Fatal(err)
	}
	reset := func() { *savedKeys, *otherKeys = nil, nil }

	t.Setenv(configpkg.APIKeyEnv, envKey)
	if _, _, err := executeCommand("campaign", "list"); err != nil {
		t.Fatal(err)
	}
	onlyKey(t, "the saved address with "+configpkg.APIKeyEnv, *savedKeys, envKey)

	reset()
	t.Setenv(configpkg.URLEnv, other.URL+"/")
	if _, _, err := executeCommand("campaign", "list"); err != nil {
		t.Fatal(err)
	}
	onlyKey(t, "both variables", *otherKeys, envKey)
	if len(*savedKeys) != 0 {
		t.Error("the saved address was still asked")
	}

	reset()
	if _, _, err := executeCommand("campaign", "list", "--profile", "default"); err != nil {
		t.Fatal(err)
	}
	onlyKey(t, "--profile over both variables", *savedKeys, savedKey)
	if len(*otherKeys) != 0 {
		t.Error("--profile did not outrank " + configpkg.URLEnv)
	}

	after, err := os.ReadFile(configpkg.Path())
	if err != nil || string(after) != string(before) {
		t.Errorf("the overrides were saved: %v", err)
	}
	// A write to the config changes only what it names.
	if _, _, err := executeCommand("config", "set-default", "report.period", "last7"); err != nil {
		t.Fatal(err)
	}
	if after, _ = os.ReadFile(configpkg.Path()); strings.Contains(string(after), envKey) || strings.Contains(string(after), other.URL) || !strings.Contains(string(after), savedKey) {
		t.Errorf("config set-default saved an override: %s", after)
	}
}

// The environment is not the user's word on who may have the saved key.
func TestEnvironmentURLNeverGetsTheSavedKey(t *testing.T) {
	saved, savedKeys := keyRecordingServer(t)
	other, otherKeys := keyRecordingServer(t)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, saved.URL, savedKey)

	for _, u := range []string{other.URL, saved.URL + "/elsewhere", strings.Replace(saved.URL, "127.0.0.1", "localhost", 1), strings.Replace(saved.URL, "http:", "https:", 1)} {
		t.Setenv(configpkg.URLEnv, u)
		for _, args := range [][]string{{"campaign", "list"}, {"whoami"}, {"report", "summary"}, {"config", "test"}} {
			_, _, err := executeCommand(args...)
			if !errors.Is(err, configpkg.ErrKeyWithheld) || exitCodeForError(err) != ExitValidation || api.ErrorCategory(err) != "validation" || !strings.Contains(hintFor(err), configpkg.APIKeyEnv) {
				t.Errorf("%s %v: %v (hint %q)", u, args, err, hintFor(err))
			}
			if err != nil && strings.Contains(err.Error()+hintFor(err), savedKey) {
				t.Errorf("%v prints the key", args)
			}
		}
		// A command that needs no key asks the address without one.
		_, _, _ = executeCommand("system", "health")
	}
	if len(*otherKeys) == 0 {
		t.Error("system health never reached the other address")
	}
	for _, k := range append(append([]string{}, *otherKeys...), *savedKeys...) {
		if strings.Contains(k, savedKey) {
			t.Error("the saved key was sent to an address from the environment")
		}
	}

	*savedKeys = nil
	t.Setenv(configpkg.URLEnv, strings.ToUpper(saved.URL[:4])+saved.URL[4:]+"/")
	if _, _, err := executeCommand("campaign", "list"); err != nil {
		t.Fatalf("the profile's own address: %v", err)
	}
	onlyKey(t, "the profile's own address", *savedKeys, savedKey)
}

func TestEnvironmentOverridesAreShownButNeverTheirKey(t *testing.T) {
	other, _ := keyRecordingServer(t)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, "https://saved.example", savedKey)
	t.Setenv(configpkg.URLEnv, other.URL)
	t.Setenv(configpkg.APIKeyEnv, envKey)

	stdout, stderr, err := executeCommand("config", "show")
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(stdout, "In use:      "+other.URL+" (from P202_URL), key from P202_API_KEY") || !strings.Contains(stderr, "P202_URL and P202_API_KEY") {
		t.Errorf("config show: %q / %q", stdout, stderr)
	}
	jsonShow := func(args ...string) map[string]interface{} {
		out, _, err := executeCommand(append([]string{"config", "show", "--json"}, args...)...)
		if err != nil {
			t.Fatal(err)
		}
		var m map[string]interface{}
		if err := json.Unmarshal([]byte(out), &m); err != nil {
			t.Fatal(err)
		}
		stdout += out
		return m
	}
	m := jsonShow()
	if m["url"] != "https://saved.example" || m["url_in_use"] != other.URL || m["url_source"] != configpkg.URLEnv || m["key_source"] != configpkg.APIKeyEnv {
		t.Errorf("config show --json: %v", m)
	}
	m = jsonShow("--profile", "default")
	if m["url_in_use"] != "https://saved.example" || m["url_source"] != "config" || m["key_source"] != "config" {
		t.Errorf("with --profile: %v", m)
	}
	for _, part := range []string{envKey, envKey[:4], envKey[len(envKey)-4:]} {
		if strings.Contains(stdout+stderr, part) {
			t.Errorf("config show prints %q of the environment's key", part)
		}
	}

	// A value that cannot be read stops the run, unquoted, rather than
	// falling back to the saved connection.
	for name, value := range map[string]string{configpkg.URLEnv: envKey, configpkg.APIKeyEnv: "has a space in it"} {
		t.Setenv(configpkg.URLEnv, other.URL)
		t.Setenv(configpkg.APIKeyEnv, envKey)
		t.Setenv(name, value)
		_, _, err := executeCommand("campaign", "list")
		var bad *configpkg.EnvError
		if !errors.As(err, &bad) || bad.Name != name || exitCodeForError(err) != ExitValidation || strings.Contains(err.Error(), value) {
			t.Errorf("%s unreadable: %v", name, err)
		}
		if m := jsonShow(); m["env_problem"] == nil {
			t.Errorf("%s unreadable: config show says nothing: %v", name, m)
		}
	}
}

func TestPinnedServersRefuseTheEnvironment(t *testing.T) {
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, "https://saved.example", savedKey)
	t.Setenv(configpkg.APIKeyEnv, envKey)
	if _, err := newMCPServerPolicy(true, false, ""); err == nil || !strings.Contains(err.Error(), configpkg.APIKeyEnv) || !strings.Contains(hintFor(err), "--profile") {
		t.Errorf("mcp serve: %v", err)
	}
	if p, err := newMCPServerPolicy(true, false, "default"); err != nil || p.profile != "default" {
		t.Errorf("mcp serve --profile: %v", err)
	}
	if _, _, err := executeCommand("mcp", "install", "--client", "claude-code", "--dry-run"); err == nil || !strings.Contains(err.Error(), configpkg.APIKeyEnv) {
		t.Errorf("mcp install: %v", err)
	}
}
