package cmd

import (
	"crypto/ed25519"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
)

const extensionTestManifest = "{\n  \"id\": \"com.example.analytics\",\n  \"version\": \"1.0.0\"\n}\n"

func extensionManifestFile(t *testing.T, text string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "manifest.json")
	if err := os.WriteFile(path, []byte(text), 0o600); err != nil {
		t.Fatal(err)
	}
	return path
}

// The signature is over the file's bytes, so the manifest goes as its text,
// never as an object JSON would write again.
func TestExtensionInstallSendsTheManifestsExactText(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"POST extensions": `{"data":{"id":"com.example.analytics"}}`})
	path := extensionManifestFile(t, extensionTestManifest)
	if _, _, err := executeCommand("extension", "install", path, "--grant", "reports:read, conversions:read", "--acknowledge-unsigned"); err != nil {
		t.Fatalf("install: %v", err)
	}
	body := (*seen)[0].Body
	if body["manifest"] != extensionTestManifest || body["acknowledge_unsigned"] != true {
		t.Errorf("body = %+v", body)
	}
	if got, _ := json.Marshal(body["grant"]); string(got) != `["reports:read","conversions:read"]` {
		t.Errorf("grant = %s", got)
	}
	if _, sent := body["signature"]; sent {
		t.Error("a manifest with no .sig file was sent with a signature")
	}
}

func TestExtensionKeygenAndSignMakeASignatureInstallSends(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"POST extensions": `{"data":{"id":"com.example.analytics"}}`})
	path := extensionManifestFile(t, extensionTestManifest)
	key := filepath.Join(t.TempDir(), "signing.key")
	out, _, err := executeCommand("extension", "keygen", "--key-file", key, "--json")
	if err != nil {
		t.Fatalf("keygen: %v", err)
	}
	var made struct {
		Data struct{ Fingerprint string } `json:"data"`
	}
	fingerprint := regexp.MustCompile(`ed25519:[0-9a-f]{64}`).FindString(out)
	if err := json.Unmarshal([]byte(out), &made); err != nil || made.Data.Fingerprint != fingerprint || fingerprint == "" {
		t.Fatalf("keygen printed %s (%v)", out, err)
	}
	if info, err := os.Stat(key); err != nil || info.Mode().Perm() != 0o600 {
		t.Errorf("the private key is readable by others: %v %v", info, err)
	}
	if _, _, err := executeCommand("extension", "keygen", "--key-file", key); err == nil || exitCodeForError(err) != ExitValidation {
		t.Errorf("keygen over a key: %v, want a refusal", err)
	}
	if out, _, err = executeCommand("extension", "sign", path, "--key-file", key); err != nil || !strings.Contains(out, "ed25519") {
		t.Fatalf("sign: %v %s", err, out)
	}
	if _, _, err := executeCommand("extension", "install", path, "--trust-publisher-key", fingerprint); err != nil {
		t.Fatalf("install: %v", err)
	}
	body := (*seen)[0].Body
	public, err := base64.StdEncoding.DecodeString(body["public_key"].(string))
	if err != nil {
		t.Fatal(err)
	}
	signature, err := base64.StdEncoding.DecodeString(body["signature"].(string))
	if err != nil || !ed25519.Verify(public, []byte(extensionTestManifest), signature) {
		t.Errorf("the signature sent does not verify (%v)", err)
	}
	if extensionFingerprint(public) != fingerprint || body["trust_publisher_key"] != fingerprint {
		t.Errorf("fingerprint %s, sent %v", fingerprint, body["trust_publisher_key"])
	}
}

func TestExtensionActsNameTheExtension(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{
		"POST extensions/com.example.analytics/activate":           `{"data":{"credentials":{}}}`,
		"POST extensions/com.example.analytics/deactivate":         `{"data":{}}`,
		"POST extensions/com.example.analytics/rollback":           `{"data":{}}`,
		"POST extensions/com.example.analytics/rotate-credentials": `{"data":{}}`,
		"POST extensions/com.example.analytics/health-check":       `{"data":{}}`,
		"POST extensions/com.example.analytics/upgrade":            `{"data":{}}`,
		"DELETE extensions/com.example.analytics":                  `{"data":{"uninstalled":true}}`,
	})
	id := "com.example.analytics"
	for _, args := range [][]string{
		{"activate", id}, {"deactivate", id, "--force"}, {"rollback", id, "--force"}, {"rotate-credentials", id, "--force"},
		{"health-check", id}, {"upgrade", extensionManifestFile(t, extensionTestManifest)}, {"uninstall", id, "--force", "--ignore-service"},
	} {
		if _, _, err := executeCommand(append([]string{"extension"}, args...)...); err != nil {
			t.Errorf("%q: %v", args, err)
		}
	}
	if len(*seen) != 7 {
		t.Fatalf("%d requests, want 7", len(*seen))
	}
	if got := reviewBody(t, (*seen)[6]); got != `{"force":true}` {
		t.Errorf("uninstall --ignore-service sent %s", got)
	}
}

func TestExtensionUninstallPreviewsAndAsks(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"DELETE extensions/com.example.analytics": `{"data":{"id":"com.example.analytics"}}`})
	if _, _, err := executeCommand("extension", "uninstall", "com.example.analytics", "--dry-run"); err != nil {
		t.Fatal(err)
	}
	if (*seen)[0].Query != "dry_run=1" {
		t.Errorf("--dry-run sent ?%s", (*seen)[0].Query)
	}
	for _, act := range []string{"uninstall", "deactivate", "rollback", "rotate-credentials"} {
		if _, _, err := executeCommand("extension", act, "com.example.analytics"); err == nil || !strings.Contains(hintFor(err), "--force") {
			t.Errorf("%s with nobody to answer: %v (hint %q)", act, err, hintFor(err))
		}
	}
	if len(*seen) != 1 {
		t.Errorf("an unanswered question sent %+v", (*seen)[1:])
	}
}

func TestExtensionSettingsAreSentAsTheirKind(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{
		"GET extensions/com.example.analytics":          `{"data":{"manifest":{"settings":[{"name":"region","kind":"choice"},{"name":"days","kind":"integer"},{"name":"on","kind":"boolean"},{"name":"token","kind":"secret"}]}}}`,
		"PUT extensions/com.example.analytics/settings": `{"data":{}}`,
	})
	token := filepath.Join(t.TempDir(), "token")
	if err := os.WriteFile(token, []byte("s3cret\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, _, err := executeCommand("extension", "settings", "com.example.analytics", "--set", "days=7", "--set", "on=false",
		"--set-file", "token="+token, "--clear", "region"); err != nil {
		t.Fatal(err)
	}
	if got := reviewBody(t, (*seen)[1]); got != `{"settings":{"days":7,"on":false,"region":null,"token":"s3cret"}}` {
		t.Errorf("sent %s", got)
	}
	for _, c := range []struct{ value, want string }{{"token=x", "is a secret"}, {"days=7x", "whole number"}, {"on=yes", "true or false"}} {
		_, _, err := executeCommand("extension", "settings", "com.example.analytics", "--set", c.value)
		if err == nil || !strings.Contains(err.Error(), c.want) || exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("--set %s: %v, want %q", c.value, err, c.want)
		}
		if err != nil && strings.Contains(err.Error(), "token=x") {
			t.Error("the refusal repeats the secret")
		}
	}
}

func TestExtensionRefusesBadInputBeforeSending(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{})
	manifest := extensionManifestFile(t, extensionTestManifest)
	bad := extensionManifestFile(t, "not json")
	badSig := extensionManifestFile(t, extensionTestManifest)
	if err := os.WriteFile(badSig+".sig", []byte(`{"signature":"x"}`), 0o600); err != nil {
		t.Fatal(err)
	}
	cases := []struct {
		args []string
		want string
	}{
		{[]string{"extension", "get", "Analytics"}, "is not an extension's id"},
		{[]string{"extension", "activate", "../users"}, "is not an extension's id"},
		{[]string{"extension", "install", "/no/such/file"}, "reading the manifest"},
		{[]string{"extension", "install", bad}, "is not a JSON manifest"},
		{[]string{"extension", "validate", badSig}, "is not a signature file"},
		{[]string{"extension", "validate", manifest, "--signature-file", "/no/such/file"}, "reading the signature"},
		{[]string{"extension", "install", manifest, "--grant", "reports:read,,x:read"}, "empty permission"},
		{[]string{"extension", "settings", "com.example.analytics"}, "nothing to change"},
		{[]string{"extension", "settings", "com.example.analytics", "--set", "region"}, "must be name=value"},
		{[]string{"extension", "settings", "com.example.analytics", "--set", "a=1", "--clear", "a"}, "given twice"},
		{[]string{"extension", "keygen"}, "--key-file is required"},
		{[]string{"extension", "sign", manifest}, "--key-file is required"},
		{[]string{"--staged", "extension", "activate", "com.example.analytics"}, "--staged cannot apply"},
		{[]string{"--staged", "extension", "settings", "com.example.analytics", "--clear", "a"}, "--staged cannot apply"},
		{[]string{"--staged", "extension", "rotate-credentials", "com.example.analytics"}, "--staged cannot apply"},
	}
	for _, c := range cases {
		_, _, err := executeCommand(c.args...)
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%q: err %v, want %q", c.args, err, c.want)
			continue
		}
		if exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("%q: exit %d hint %q, want a validation error with a hint", c.args, exitCodeForError(err), hintFor(err))
		}
	}
	if len(*seen) != 0 {
		t.Errorf("refused commands sent %+v", *seen)
	}
}

func TestExtensionAPIFailuresCarryTheirHint(t *testing.T) {
	manifest := extensionManifestFile(t, extensionTestManifest)
	for _, c := range []struct {
		status int
		body   string
		hint   string
	}{
		{404, `{"message":"No such extension"}`, "`p202 extension list`"},
		{409, `{"message":"It is already installed"}`, "`p202 extension get <id>`"},
		{503, `{"message":"The service did not finish"}`, "Nothing was changed"},
		{422, `{"message":"x","field_errors":{"acknowledge_unsigned":"is required"}}`, "--acknowledge-unsigned"},
		{422, `{"message":"x","field_errors":{"trust_publisher_key":"is required"}}`, "--trust-publisher-key"},
		{422, `{"message":"x","field_errors":{"grant.0":"is not asked for"}}`, "Pass --grant"},
		{422, `{"message":"x","field_errors":{"manifest.version":"is wrong"}}`, "extension validate"},
	} {
		srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
			w.WriteHeader(c.status)
			w.Write([]byte(c.body))
		}))
		tmp := t.TempDir()
		setTestHome(t, tmp)
		writeTestConfig(t, tmp, srv.URL, "test-key")
		_, _, err := executeCommand("extension", "install", manifest)
		srv.Close()
		if err == nil || !strings.Contains(hintFor(err), c.hint) {
			t.Errorf("%d %s: hint %q, want %q", c.status, c.body, hintFor(err), c.hint)
		}
	}
}
