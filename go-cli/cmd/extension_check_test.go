package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const checkedManifest = `{"id":"com.example.counter","version":"1.0.0","runtime":{"base_url":"https://counter.example.org","health_path":"/health"}}`

const checkedSecret = "whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY="

func healthService(t *testing.T, status int) string {
	t.Helper()
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(status) }))
	t.Cleanup(server.Close)
	return server.URL
}

// No install is configured: a publisher needs none.
func TestExtensionTestReportsWhatTheServiceDid(t *testing.T) {
	setTestHome(t, t.TempDir())
	path := extensionManifestFile(t, checkedManifest)
	out, _, err := executeCommand("extension", "test", path, "--service-url", healthService(t, 200), "--json")
	if err != nil {
		t.Fatalf("test: %v", err)
	}
	var answer struct {
		Data struct {
			ID       string `json:"id"`
			Version  string `json:"version"`
			Manifest string `json:"manifest_sha256"`
			Result   string `json:"result"`
			Passed   int    `json:"passed"`
			Failed   int    `json:"failed"`
			Skipped  int    `json:"skipped"`
			Checks   []struct{ Check, Result, Detail string }
		} `json:"data"`
	}
	if err := json.Unmarshal([]byte(out), &answer); err != nil {
		t.Fatalf("%v in %s", err, out)
	}
	d := answer.Data
	if d.ID != "com.example.counter" || d.Version != "1.0.0" || len(d.Manifest) != 64 || d.Result != "incomplete" ||
		d.Passed != 1 || d.Failed != 0 || d.Skipped != 1 || len(d.Checks) != 2 {
		t.Errorf("answer = %+v", d)
	}

	out, _, err = executeCommand("extension", "test", path, "--service-url", healthService(t, 503))
	if err == nil || exitCodeForError(err) != ExitPartialFailure || !strings.Contains(err.Error(), "1 of 2 checks failed") || hintFor(err) == "" {
		t.Errorf("a failed check: %v, hint %q", err, hintFor(err))
	}
	if !strings.Contains(out, "HTTP 503") {
		t.Errorf("the rows are not shown: %s", out)
	}
}

func TestExtensionTestRefusesWhatItCannotUseBeforeSending(t *testing.T) {
	setTestHome(t, t.TempDir())
	path := extensionManifestFile(t, checkedManifest)
	secret := filepath.Join(t.TempDir(), "secret")
	if err := os.WriteFile(secret, []byte(checkedSecret+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	for says, args := range map[string][]string{
		"--service-url http://counter.example.org": {path, "--service-url", "http://counter.example.org"},
		"--install-url":              {path, "--install-url", "https://track.example.org/202-account/"},
		"--with-hooks needs":         {path, "--with-hooks"},
		"begins with whsec_":         {path, "--signing-secret-file", path},
		"id is not one":              {extensionManifestFile(t, `{"id":"../users","runtime":{}}`)},
		"is not a manifest":          {extensionManifestFile(t, `{"id":"com.example.counter","events":"all"}`)},
		"runtime.base_url":           {extensionManifestFile(t, `{"id":"com.example.counter","runtime":{}}`)},
		"--staged cannot apply":      {path, "--staged"},
		"reading the signing secret": {path, "--signing-secret-file", secret + ".none"},
	} {
		out, _, err := executeCommand(append([]string{"extension", "test"}, args...)...)
		if err == nil || exitCodeForError(err) != ExitValidation || hintFor(err) == "" || out != "" {
			t.Errorf("%s: %v (exit %d, hint %q), printed %q", says, err, exitCodeForError(err), hintFor(err), out)
			continue
		}
		if says != "id is not one" && !strings.Contains(err.Error(), says) {
			t.Errorf("%v does not say %q", err, says)
		}
	}
	if _, _, err := executeCommand("extension", "test", path, "--signing-secret-file", secret, "--service-url", healthService(t, 200)); err != nil {
		t.Errorf("a good secret file: %v", err)
	}
}
