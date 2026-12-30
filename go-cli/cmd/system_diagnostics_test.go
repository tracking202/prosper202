package cmd

import (
	"encoding/json"
	"strings"
	"testing"
)

const diagnosticsAnswer = `{"data":{"about":{"format":1,"leaves_out":"keys"},"could_not_read":[],"php":{"version":"8.3.6"},"address":{"opened_at":"https://a.example/x?<b>"}}}`

func TestSystemDiagnosticsPrintsTheFileItself(t *testing.T) {
	seen := updateServer(t, func(updateRequest) (int, string) { return 200, diagnosticsAnswer })
	for _, agent := range []string{"", "1"} {
		t.Setenv("CLAUDECODE", agent)
		out, errOut, err := executeCommand("system", "diagnostics")
		if err != nil {
			t.Fatal(err)
		}
		var file map[string]map[string]interface{}
		if err := json.Unmarshal([]byte(strings.Replace(out, `"could_not_read": [],`, "", 1)), &file); err != nil {
			t.Fatalf("stdout is not a JSON file: %v in %q", err, out)
		}
		if file["php"]["version"] != "8.3.6" || file["address"]["opened_at"] != "https://a.example/x?<b>" || !strings.Contains(out, "\n  \"php\": {") {
			t.Errorf("stdout = %q", out)
		}
		if errOut != "" {
			t.Errorf("stderr = %q", errOut)
		}
	}
	if (*seen)[0].Method != "GET" || (*seen)[0].Path != "/system/diagnostics" || (*seen)[0].Query != "" {
		t.Errorf("request = %+v", (*seen)[0])
	}
	out, _, err := executeCommand("system", "diagnostics", "--json")
	var answer struct {
		Data map[string]json.RawMessage `json:"data"`
	}
	if err != nil || json.Unmarshal([]byte(out), &answer) != nil || len(answer.Data) != 4 {
		t.Errorf("--json: %q, %v", out, err)
	}
}

func TestSystemDiagnosticsNamesWhatWasNotRead(t *testing.T) {
	updateServer(t, func(updateRequest) (int, string) {
		return 200, `{"data":{"about":{"format":1},"could_not_read":["cron","geoip"],"cron":null,"geoip":null}}`
	})
	out, errOut, err := executeCommand("system", "diagnostics")
	if err != nil || !strings.HasPrefix(out, "{") || !strings.Contains(errOut, "not read: cron, geoip") {
		t.Errorf("stdout %q, stderr %q, %v", out, errOut, err)
	}
}

func TestSystemDiagnosticsRefusesAnotherAnswer(t *testing.T) {
	for _, body := range []string{`{"data":{}}`, `{"data":null}`, `{}`, `{"data":[]}`, `<html>`} {
		updateServer(t, func(updateRequest) (int, string) { return 200, body })
		out, _, err := executeCommand("system", "diagnostics")
		if code := exitCodeForError(err); code != ExitServer || out != "" || hintFor(err) == "" {
			t.Errorf("%s: exit %d, stdout %q, hint %q", body, code, out, hintFor(err))
		}
	}
	updateServer(t, func(updateRequest) (int, string) { return 404, `{"error":true,"status":404,"message":"Not found"}` })
	if _, _, err := executeCommand("system", "diagnostics"); !strings.Contains(hintFor(err), "1.9.84") {
		t.Errorf("a server without the endpoint: hint %q", hintFor(err))
	}
	updateServer(t, func(updateRequest) (int, string) {
		return 403, `{"error":true,"status":403,"message":"Admin access required."}`
	})
	if _, _, err := executeCommand("system", "diagnostics"); exitCodeForError(err) != ExitAuth || hintFor(err) == "" {
		t.Errorf("a key that is not an admin's: exit %d, hint %q", exitCodeForError(err), hintFor(err))
	}
}
