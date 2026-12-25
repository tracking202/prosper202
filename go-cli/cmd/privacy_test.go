package cmd

import (
	"reflect"
	"strings"
	"testing"
)

const privacyCheck = `{"data":{"dry_run":true,"subject":"click_id","complete":true,
  "would_delete":{"clicks":3,"conversions":2,"customers":1,"identity_signals":2},"click_ids":[1,2,3],"customer_ids":[9],
  "kept":[{"what":"revenue events","count":2,"why":"the amounts stay in your totals"}],"note":"n"}}`

const privacyDone = `{"data":{"dry_run":false,"subject":"click_id","request_id":7,"complete":true,
  "deleted":{"clicks":3,"conversions":2,"customers":1,"identity_signals":2},"kept":[],"note":"n"}}`

func privacyServer(t *testing.T, write func() (int, string)) *[]updateRequest {
	return updateServer(t, func(r updateRequest) (int, string) {
		if r.dryRun() {
			return 200, privacyCheck
		}
		return write()
	})
}

func TestPrivacyDeleteChecksThenDeletesTheSamePerson(t *testing.T) {
	seen := privacyServer(t, func() (int, string) { return 200, privacyDone })
	_, stderr, err := executeCommand("privacy", "delete", "--email", " Ada@Example.com ", "--force")
	if err != nil {
		t.Fatalf("privacy delete: %v\n%s", err, stderr)
	}
	if len(*seen) != 2 || !(*seen)[0].dryRun() || (*seen)[1].dryRun() || (*seen)[1].Path != "/privacy/delete" {
		t.Fatalf("requests = %+v, want the check then the delete", *seen)
	}
	for _, r := range *seen {
		if len(r.Body) != 1 || r.Body["email_sha256"] != "b5fc85e55755f9e0d030a10ab4429b6b2944855f9a0d60077fe832becbc41d72" {
			t.Errorf("body = %v, want only the SHA-256 of ada@example.com", r.Body)
		}
	}
	if !strings.Contains(stderr, "Deleted 3 click(s), 2 conversion(s), 1 customer record(s)") || !strings.Contains(stderr, "Request 7") {
		t.Errorf("stderr: %s", stderr)
	}
}

func TestPrivacyDeleteDryRunAndNoAnswerDeleteNothing(t *testing.T) {
	for _, args := range [][]string{{"--dry-run"}, nil} {
		seen := privacyServer(t, func() (int, string) { return 200, privacyDone })
		_, stderr, err := executeCommand(append([]string{"privacy", "delete", "--click-id", "940001"}, args...)...)
		if (args == nil) != (err != nil) {
			t.Errorf("%v: err = %v", args, err)
		}
		if len(*seen) != 1 || !(*seen)[0].dryRun() || (*seen)[0].Body["click_id"] != float64(940001) {
			t.Errorf("%v: requests = %+v, want only the check", args, *seen)
		}
		if !strings.Contains(stderr, "Stays: 2 revenue events") {
			t.Errorf("%v: stderr = %s", args, stderr)
		}
	}
}

func TestPrivacyDeleteThatStopsPartWaySaysToRunItAgain(t *testing.T) {
	privacyServer(t, func() (int, string) { return 500, `{"message":"stopped","code":"write_committed"}` })
	_, _, err := executeCommand("privacy", "delete", "--click-id", "1", "--force")
	if err == nil || exitCodeForError(err) != ExitServer || !strings.Contains(hintFor(err), "Run the same command again") {
		t.Errorf("err = %v, hint = %q", err, hintFor(err))
	}
}

func TestPrivacyNamesOnePersonOrIsRefusedBeforeAnyRequest(t *testing.T) {
	for _, args := range [][]string{
		{}, {"--click-id", "1", "--visitor-id", strings.Repeat("a", 32)}, {"--click-id", "0"}, {"--click-id", "12abc"},
		{"--visitor-id", "abc"}, {"--email", "ada"}, {"--email-sha256", "ada@example.com"}, {"--request-id", "x"}, {"--click-id", ""},
	} {
		for _, sub := range []string{"export", "delete"} {
			seen := privacyServer(t, func() (int, string) { return 200, privacyDone })
			_, _, err := executeCommand(append([]string{"privacy", sub}, args...)...)
			if err == nil || exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
				t.Errorf("%s %v: err = %v (hint %q), want a validation error with a hint", sub, args, err, hintFor(err))
			}
			if len(*seen) != 0 {
				t.Errorf("%s %v sent %+v", sub, args, *seen)
			}
		}
	}
}

func TestPrivacyExportPrintsJSONAndRefusesAFlatFormat(t *testing.T) {
	answer := `{"data":{"request_id":3,"subject":"click_id","complete":true,"counts":{"clicks":1,"conversions":0,"customers":0},"clicks":[{"click_id":9007199254740993}]}}`
	seen := updateServer(t, func(updateRequest) (int, string) { return 200, answer })
	stdout, stderr, err := executeCommand("privacy", "export", "--visitor-id", strings.Repeat("AB", 16))
	if err != nil || !strings.Contains(stdout, "9007199254740993") || !strings.Contains(stderr, "Exported 1 click(s)") {
		t.Fatalf("err = %v\nstdout = %s\nstderr = %s", err, stdout, stderr)
	}
	if (*seen)[0].Path != "/privacy/export" || (*seen)[0].Body["visitor_id"] != strings.Repeat("ab", 16) {
		t.Errorf("request = %+v", (*seen)[0])
	}
	if _, _, err := executeCommand("privacy", "export", "--click-id", "1", "--csv"); err == nil || exitCodeForError(err) != ExitValidation {
		t.Errorf("--csv: %v", err)
	}
}

func TestPrivacySaysWhatWasLeftOutAndIncludesItOnlyWhenAsked(t *testing.T) {
	why := `"why":"unsigned. If they are the same person, send include_linked: true, or name the customer by email_sha256."`
	leftOut := `"left_out":[{"what":"customers","count":1,"ids":[9],` + why + `}],`
	for sub, answer := range map[string]string{
		"export": `{"data":{"request_id":3,"complete":true,` + leftOut + `"counts":{"clicks":1,"conversions":0,"customers":0}}}`,
		"delete": strings.Replace(privacyCheck, `"kept"`, leftOut+`"kept"`, 1),
	} {
		for _, linked := range []bool{false, true} {
			seen := updateServer(t, func(updateRequest) (int, string) { return 200, answer })
			args := []string{"privacy", sub, "--click-id", "1"}
			if sub == "delete" {
				args = append(args, "--dry-run")
			}
			if linked {
				args = append(args, "--include-linked")
			}
			_, stderr, err := executeCommand(args...)
			if err != nil || !strings.Contains(stderr, "Left out: 1 customers (unsigned. If they are the same person, use --include-linked, or name the customer by --email or --email-sha256.)") {
				t.Errorf("%s: err = %v, stderr = %s", sub, err, stderr)
			}
			if got, sent := (*seen)[0].Body["include_linked"]; sent != linked || (linked && got != true) {
				t.Errorf("%s linked=%v: body = %v", sub, linked, (*seen)[0].Body)
			}
		}
	}
}

func TestPrivacyDismissAsksThenNamesWhatWasNotWaiting(t *testing.T) {
	answer := `{"data":{"dismissed":[12],"not_waiting":[13],"note":"n"}}`
	seen := updateServer(t, func(updateRequest) (int, string) { return 200, answer })
	_, stderr, err := executeCommand("privacy", "dismiss", "12", "13", "--force")
	if err != nil || !strings.Contains(stderr, "Dismissed 1 request(s)") || !strings.Contains(stderr, "Request 13 is not waiting") {
		t.Errorf("err = %v, stderr = %s", err, stderr)
	}
	if len(*seen) != 1 || (*seen)[0].Path != "/privacy/requests/dismiss" || !reflect.DeepEqual((*seen)[0].Body["request_ids"], []interface{}{12.0, 13.0}) {
		t.Errorf("requests = %+v", *seen)
	}
	for _, args := range [][]string{{"12"}, {"12x", "--force"}, {"0", "--force"}, {"--force"}, {"012", "--force"}} {
		seen = updateServer(t, func(updateRequest) (int, string) { return 200, answer })
		if _, _, err := executeCommand(append([]string{"privacy", "dismiss"}, args...)...); err == nil || len(*seen) != 0 {
			t.Errorf("%v: err = %v, sent %+v", args, err, *seen)
		}
	}
	updateServer(t, func(updateRequest) (int, string) { return 200, `<html>` })
	if _, _, err := executeCommand("privacy", "dismiss", "12", "--force"); err == nil || exitCodeForError(err) != ExitServer {
		t.Errorf("another server's answer: %v", err)
	}
}
