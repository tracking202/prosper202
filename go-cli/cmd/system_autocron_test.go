package cmd

import (
	"strings"
	"testing"

	"p202/internal/api"
)

func TestSystemAutocronSendsTheSwitch(t *testing.T) {
	for _, c := range []struct {
		args   []string
		method string
		body   map[string]interface{}
		said   string
	}{
		{[]string{"show"}, "GET", nil, ""},
		{[]string{"enable"}, "PUT", map[string]interface{}{"enabled": true}, "AutoCron is on."},
		{[]string{"enable", "--no-own-cron-job"}, "PUT", map[string]interface{}{"enabled": true, "no_own_cron_job": true}, "AutoCron is on."},
		{[]string{"disable"}, "PUT", map[string]interface{}{"enabled": false}, "AutoCron is off."},
	} {
		t.Run(strings.Join(c.args, " "), func(t *testing.T) {
			seen := updateServer(t, func(updateRequest) (int, string) {
				return 200, `{"data":{"enabled":true,"cron_last_ran_at":null,"cron_last_ran_seconds_ago":null,"own_cron_job_ran_recently":null,"warning":"the key was not kept"}}`
			})
			stdout, stderr, err := executeCommand(append([]string{"system", "autocron"}, c.args...)...)
			if err != nil {
				t.Fatal(err)
			}
			if len(*seen) != 1 || (*seen)[0].Method != c.method || (*seen)[0].Path != "/system/autocron" {
				t.Fatalf("requests = %+v, want %s /system/autocron", *seen, c.method)
			}
			if got := (*seen)[0].Body; len(got) != len(c.body) || got["enabled"] != c.body["enabled"] || got["no_own_cron_job"] != c.body["no_own_cron_job"] {
				t.Errorf("body = %v, want %v", got, c.body)
			}
			if !strings.Contains(stdout+stderr, c.said) || !strings.Contains(stdout, "the key was not kept") {
				t.Errorf("stdout %q, stderr %q: want %q and the server's warning", stdout, stderr, c.said)
			}
		})
	}
}

// Every way the switch stops names its own next step; the 409's class-wide
// hint ("a matching record already exists") is wrong for all of them.
func TestSystemAutocronFailuresNameTheirNextStep(t *testing.T) {
	refusal := func(status, reason string) string {
		return `{"error":true,"status":` + status + `,"message":"refused","details":{"reason":"` + reason + `","enabled":false}}`
	}
	for _, c := range []struct {
		name   string
		status int
		body   string
		exit   int
		hint   string
	}{
		{"a recent run", 409, refusal("409", "cron_ran_recently"), ExitValidation, "--no-own-cron-job"},
		{"another save", 409, refusal("409", "settings_busy"), ExitValidation, "again in a few minutes"},
		{"a local address", 409, refusal("409", "address_refused"), ExitValidation, "202-cronjobs/index.php every minute"},
		{"a damaged key", 409, refusal("409", "switch_off_key_damaged"), ExitValidation, "`p202 system autocron enable` to get a new switch-off key"},
		{"no proof", 409, refusal("409", "switch_off_key_refused"), ExitValidation, "autocron-proof.php"},
		{"turned away", 503, refusal("503", "turned_away"), ExitServer, "again in a few minutes"},
		{"an unread key", 503, refusal("503", "switch_off_key_unreadable"), ExitServer, "again in a few minutes"},
		{"an unread address", 503, refusal("503", "address_unreadable"), ExitServer, "again in a few minutes"},
		{"no answer", 503, refusal("503", "no_answer"), ExitServer, "my.tracking202.com"},
		{"half done", 500, `{"error":true,"status":500,"code":"write_committed","message":"half"}`, ExitServer, "the service takes a repeat"},
		{"an old server", 404, `{"error":true,"status":404,"message":"Not found"}`, ExitValidation, "new in Prosper202 1.9.82"},
		{"not an admin", 403, `{"error":true,"status":403,"message":"Admin access required."}`, ExitAuth, "`p202 user role assign <user_id> 2`"},
	} {
		t.Run(c.name, func(t *testing.T) {
			updateServer(t, func(updateRequest) (int, string) { return c.status, c.body })
			stdout, _, err := executeCommand("system", "autocron", "enable")
			if code := exitCodeForError(err); code != c.exit || !strings.Contains(hintFor(err), c.hint) || stdout != "" {
				t.Errorf("exit %d want %d, hint %q want %q, stdout %q", code, c.exit, hintFor(err), c.hint, stdout)
			}
		})
	}
}

func TestSystemAutocronRefusesStagedBeforeAnyRequest(t *testing.T) {
	t.Cleanup(func() { api.SetStagedMode(false) })
	for _, verb := range []string{"enable", "disable"} {
		seen := updateServer(t, func(updateRequest) (int, string) { return 200, `{"data":{}}` })
		_, _, err := executeCommand("--staged", "system", "autocron", verb)
		assertValidationError(t, err)
		if !strings.Contains(err.Error(), "--staged cannot apply") || len(*seen) != 0 {
			t.Errorf("%s: error %q, sent %+v", verb, err, *seen)
		}
	}
}
