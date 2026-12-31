package cmd

import (
	"os"
	"regexp"
	"strings"
	"testing"

	"p202/internal/api"
)

const integrationsJSON = `{"data":[
 {"key":"zaxaa","kind":"integration","name":"Zaxaa","direction":"in","status":"failing","detail":"The newest ZPN was refused: bad hash",
  "last_in_at":1793000000,"last_out_at":null,"recent":{"tries":8,"failed":5,"error_rate":0.625,"since":1792000000},
  "secret":{"stored":true,"does":"verifies"},"test":{"sends":null},"log":null,"settings":"x"},
 {"key":"webhook-3","kind":"webhook","name":"Webhook to https://hooks.example","direction":"out","status":"waiting","detail":"Nothing has been sent yet.",
  "last_in_at":null,"last_out_at":null,"recent":null,"secret":null,"test":{"sends":"one test event to its address"},"log":null,"settings":"x"}],
 "unread":["destination"]}`

func TestIntegrationListShowsHealthAndWhatWasNotRead(t *testing.T) {
	_, seen := goalServer(t, 200, integrationsJSON)
	out, _, err := executeCommand("--table", "--wide", "integration", "list")
	if err != nil {
		t.Fatalf("integration list: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "GET" || !strings.HasSuffix((*seen)[0].Path, "/integrations") {
		t.Fatalf("requests = %+v, want one GET /integrations", *seen)
	}
	for _, want := range []string{"zaxaa", "failing", "5 of 8", "bad hash", "webhook-3", "Not read just now, so not listed: destination"} {
		if !strings.Contains(out, want) {
			t.Errorf("output should show %q:\n%s", want, out)
		}
	}
	out, _, err = executeCommand("--json", "integration", "list")
	if err != nil || !strings.Contains(out, `"error_rate"`) || !strings.Contains(out, `"unread"`) {
		t.Errorf("--json should pass the answer through: %v\n%s", err, out)
	}
}

func TestIntegrationTestPostsOnceAndSaysHowItWent(t *testing.T) {
	_, seen := goalServer(t, 200, `{"data":{"key":"webhook-3","name":"Webhook to https://hooks.example","sends":"one test event to its address","passed":false,
		"steps":[{"step":"Send a test event","ok":false,"detail":"Its address answered HTTP 500: boom"},{"step":"Find its click","ok":null,"detail":"No clicks yet."}]}}`)
	out, _, err := executeCommand("--table", "--wide", "integration", "test", "webhook-3")
	if err != nil {
		t.Fatalf("integration test: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "POST" || !strings.HasSuffix((*seen)[0].Path, "/integrations/webhook-3/test") {
		t.Fatalf("requests = %+v, want one POST /integrations/webhook-3/test", *seen)
	}
	for _, want := range []string{"failed", "HTTP 500", "not made", "the test did not pass. This test sends one test event to its address."} {
		if !strings.Contains(out, want) {
			t.Errorf("output should show %q:\n%s", want, out)
		}
	}
}

// Looking at a connection never sends: only `test` posts.
func TestIntegrationGetOnlyReads(t *testing.T) {
	_, seen := goalServer(t, 200, `{"data":{"key":"postbacks","events":[]}}`)
	if _, _, err := executeCommand("integration", "get", "postbacks", "--json"); err != nil {
		t.Fatalf("integration get: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "GET" || !strings.HasSuffix((*seen)[0].Path, "/integrations/postbacks") {
		t.Fatalf("requests = %+v, want one GET /integrations/postbacks", *seen)
	}
}

func TestIntegrationRefusesBadInputBeforeSending(t *testing.T) {
	_, seen := goalServer(t, 200, integrationsJSON)
	t.Cleanup(func() { api.SetStagedMode(false) })
	for _, args := range [][]string{
		{"integration", "get", "../users"},
		{"integration", "test", "Webhook 3"},
		{"integration", "test", "webhook-3/test"},
		{"--staged", "integration", "test", "webhook-3"},
		{"delivery", "list", "--endpoint-id", "3"},
		{"delivery", "list", "--channel", "postback", "--endpoint-id", "3"},
		{"delivery", "list", "--channel", "slack", "--endpoint-id", "3"},
		{"delivery", "list", "--channel", "webhook", "--endpoint-id", "x"},
	} {
		_, _, err := executeCommand(args...)
		if err == nil {
			t.Errorf("%v should be refused", args)
			continue
		}
		if code := exitCodeForError(err); code != ExitValidation || hintFor(err) == "" {
			t.Errorf("%v: exit code %d, hint %q; want validation and a next step", args, code, hintFor(err))
		}
	}
	if len(*seen) != 0 {
		t.Errorf("a refused command should send nothing, sent %+v", *seen)
	}
}

func TestIntegrationAnswersNameTheNextStep(t *testing.T) {
	for status, want := range map[int]string{403: "integrations:write", 404: "p202 integration list", 422: "p202 integration get"} {
		goalServer(t, status, `{"error":true,"message":"no","status":422,"field_errors":{"key":"it has no test"}}`)
		if _, _, err := executeCommand("integration", "test", "app-4"); err == nil || !strings.Contains(hintFor(err), want) {
			t.Errorf("%d: got %v, hint %q; want it to name %q", status, err, hintFor(err), want)
		}
	}
}

// Every status the server answers is explained in the list's help.
func TestIntegrationListExplainsEveryStatus(t *testing.T) {
	health, err := os.ReadFile(repoPath("202-config", "Integrations", "Health.php"))
	if err != nil {
		t.Fatal(err)
	}
	found := regexp.MustCompile(`public const [A-Z_]+ = '([a-z_]+)';`).FindAllStringSubmatch(string(health), -1)
	if len(found) != 7 {
		t.Fatalf("read %d statuses in Health.php, want 7", len(found))
	}
	for _, m := range found {
		if !strings.Contains(integrationListCmd.Long, m[1]) {
			t.Errorf("integration list's help does not say what %s means", m[1])
		}
	}
}
