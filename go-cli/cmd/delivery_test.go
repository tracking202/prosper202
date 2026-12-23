package cmd

import (
	"strings"
	"testing"
)

const deliveriesJSON = `{"data":[{"channel":"postback","delivery_id":42,"endpoint_id":7,"endpoint":"https://net.example","event":"reached",
 "conversion_id":9,"status":"failed","attempts":21,"max_attempts":21,"next_attempt_at":null,"last_status_code":null,
 "reason":"https://net.example answered 500","created_at":1793000000,"settled_at":null,"can_replay":true}],
 "next_before":"postback-42.webhook-9","channels":["webhook","postback","destination"]}`

func TestDeliveryListSendsTheFiltersAndNamesTheNextPage(t *testing.T) {
	_, seen := goalServer(t, 200, deliveriesJSON)
	out, _, err := executeCommand("--table", "--wide", "delivery", "list", "--status", "failed", "--channel", "postback",
		"--limit", "1", "--before", "postback-50")
	if err != nil {
		t.Fatalf("delivery list: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "GET" || !strings.HasSuffix((*seen)[0].Path, "/deliveries") {
		t.Fatalf("requests = %+v, want one GET /deliveries", *seen)
	}
	for _, want := range []string{"status=failed", "channel=postback", "limit=1", "before=postback-50"} {
		if !strings.Contains((*seen)[0].Query, want) {
			t.Errorf("query %q should carry %s", (*seen)[0].Query, want)
		}
	}
	for _, want := range []string{"https://net.example answered 500", "--before postback-42.webhook-9"} {
		if !strings.Contains(out, want) {
			t.Errorf("output should show %q:\n%s", want, out)
		}
	}
}

func TestDeliveryReplayPostsToTheChannelsDelivery(t *testing.T) {
	_, seen := goalServer(t, 200, `{"data":{"channel":"webhook","delivery_id":42,"status":"pending"}}`)
	if _, _, err := executeCommand("delivery", "replay", "webhook", "42"); err != nil {
		t.Fatalf("delivery replay: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "POST" || !strings.HasSuffix((*seen)[0].Path, "/deliveries/webhook/42/replay") {
		t.Fatalf("requests = %+v, want one POST /deliveries/webhook/42/replay", *seen)
	}
}

func TestDeliveryRefusesBadInputBeforeSending(t *testing.T) {
	_, seen := goalServer(t, 200, deliveriesJSON)
	for _, args := range [][]string{
		{"delivery", "list", "--limit", "0"},
		{"delivery", "list", "--before", "42"},
		{"delivery", "list", "--channel", "email"},
		{"delivery", "replay", "email", "42"},
		{"delivery", "replay", "webhook", "2x"},
	} {
		_, _, err := executeCommand(args...)
		if err == nil {
			t.Errorf("%v should be refused", args)
			continue
		}
		if code := exitCodeForError(err); code != ExitValidation {
			t.Errorf("%v: exit code = %d, want validation", args, code)
		}
		if hintFor(err) == "" && !strings.Contains(err.Error(), "destination") {
			t.Errorf("%v: %q names no next step", args, err)
		}
	}
	if len(*seen) != 0 {
		t.Errorf("a refused command should send nothing, sent %+v", *seen)
	}
}

func TestDeliveryReplayRefusedByTheInstallNamesTheNextStep(t *testing.T) {
	goalServer(t, 409, `{"error":true,"message":"Not sent again: its webhook is dead","status":409}`)
	_, _, err := executeCommand("delivery", "replay", "webhook", "42")
	if err == nil || !strings.Contains(hintFor(err), "p202 ltv webhooks revive") {
		t.Fatalf("a 409 should name the revive, got %v / %q", err, hintFor(err))
	}
}
