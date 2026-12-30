package cmd

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const licenceFile = `{"p202_licence":1,"entitlement":"head.SECRETBODY.sig","key_document":"k","revocations":null}`

func TestLicenceInstallSendsTheFileAndNeverPrintsIt(t *testing.T) {
	seen := updateServer(t, func(updateRequest) (int, string) {
		return 200, `{"data":{"message":"The licence is installed.","state":"licensed","headline":"ClickServer Pro, licensed until 1 May 2027."}}`
	})
	path := filepath.Join(t.TempDir(), "licence.json")
	if err := os.WriteFile(path, []byte(licenceFile), 0o600); err != nil {
		t.Fatal(err)
	}
	stdout, stderr, err := executeCommand("system", "licence", "install", "--file", path)
	if err != nil {
		t.Fatal(err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "POST" || (*seen)[0].Path != "/system/licence" {
		t.Fatalf("requests = %+v, want one POST /system/licence", *seen)
	}
	body := (*seen)[0].Body
	if body["entitlement"] != "head.SECRETBODY.sig" || body["p202_licence"] != float64(1) || len(body) != 4 {
		t.Errorf("body = %+v, want the file as it is", body)
	}
	if strings.Contains(stdout+stderr, "SECRETBODY") {
		t.Errorf("the licence was printed: %s%s", stdout, stderr)
	}
	if !strings.Contains(stdout+stderr, "licensed until 1 May 2027") {
		t.Errorf("output does not say what was installed: %s%s", stdout, stderr)
	}
}

func TestLicenceInstallRefusesWhatIsNoLicenceFileBeforeAnyRequest(t *testing.T) {
	dir := t.TempDir()
	write := func(name, text string) string {
		path := filepath.Join(dir, name)
		if err := os.WriteFile(path, []byte(text), 0o600); err != nil {
			t.Fatal(err)
		}
		return path
	}
	for name, args := range map[string][]string{
		"no --file":     {},
		"missing file":  {"--file", filepath.Join(dir, "none.json")},
		"a bare token":  {"--file", write("token", "head.SECRETBODY.sig")},
		"another JSON":  {"--file", write("other", `{"entitlement":"head.SECRETBODY.sig"}`)},
		"far too long":  {"--file", write("long", `{"p202_licence":1,"x":"`+strings.Repeat("x", licenceFileMax)+`"}`)},
		"a cut-off one": {"--file", write("cut", licenceFile[:40])},
	} {
		t.Run(name, func(t *testing.T) {
			seen := updateServer(t, func(updateRequest) (int, string) { return 200, `{"data":{}}` })
			_, _, err := executeCommand(append([]string{"system", "licence", "install"}, args...)...)
			assertValidationError(t, err)
			if !strings.Contains(hintFor(err), "--file") || strings.Contains(err.Error(), "SECRETBODY") || len(*seen) != 0 {
				t.Errorf("error %q, hint %q, sent %+v", err, hintFor(err), *seen)
			}
		})
	}
}

func TestLicenceRefusalsSayWhatToDo(t *testing.T) {
	for _, c := range []struct {
		status, exit int
		hint         string
	}{
		{404, ExitValidation, "upgrade Prosper202 to 1.9.83"},
		{409, ExitValidation, "`p202 system licence show`"},
		{422, ExitValidation, "for this install"},
		{503, ExitServer, "`p202 system licence install --file licence.json`"},
	} {
		updateServer(t, func(updateRequest) (int, string) {
			return c.status, `{"error":true,"message":"No."}`
		})
		_, _, err := executeCommand("system", "licence", "renew")
		if code := exitCodeForError(err); code != c.exit || !strings.Contains(hintFor(err), c.hint) {
			t.Errorf("%d: exit %d, hint %q", c.status, code, hintFor(err))
		}
	}
	updateServer(t, func(updateRequest) (int, string) { return 200, `{"data":{}}` })
	if _, _, err := executeCommand("system", "licence", "renew"); exitCodeForError(err) != ExitServer {
		t.Errorf("an answer without data.message is the server's failure, got %v", err)
	}
}
