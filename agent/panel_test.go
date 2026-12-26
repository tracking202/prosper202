package main

import (
	"encoding/json"
	"fmt"
	"os"
	"reflect"
	"strings"
	"testing"
)

// ask runs the command as the cPanel module does, and reads its one line.
func (c cpanelBench) ask(args ...string) map[string]any {
	c.t.Helper()
	out := c.must("", append([]string{"panel"}, args...)...)
	var answer map[string]any
	if err := json.Unmarshal([]byte(out), &answer); err != nil {
		c.t.Fatalf("%v: %q", err, out)
	}
	return answer
}

func refusedAs(t *testing.T, answer map[string]any, code string) string {
	t.Helper()
	problem, _ := answer["error"].(map[string]any)
	if len(answer) != 1 || problem["code"] != code {
		t.Fatalf("not refused as %s: %v", code, answer)
	}
	message, _ := problem["message"].(string)
	return message
}

func TestThePagesInCPanelAskThroughTheAgent(t *testing.T) {
	c := newCPanelBench(t)
	link := "https://ana.example/p202/202-config/claim.php#code=p202own_" + strings.Repeat("A", 43)
	c.plane.Panel = map[string]any{"available": true, "truncated": false, "installs": []map[string]any{{
		"deployment_id": deployment, "cpanel_username": "ana", "state": "active", "url": "https://ana.example/p202", "problem": "voilà 😀",
		"can_retry": false, "owner_link": map[string]any{"state": "ready", "url": link},
	}}}
	out := c.must("", "panel", "--account=ana")
	if strings.ContainsFunc(out, func(r rune) bool { return r > 0x7e }) {
		t.Errorf("not ASCII: %q", out)
	}
	seen := c.ask("--account=ana")
	mine := seen["installs"].([]any)[0].(map[string]any)
	if seen["available"] != true || mine["problem"] != "voilà 😀" || mine["owner_link"].(map[string]any)["url"] != link {
		t.Errorf("the account's page is told %v", seen)
	}
	c.plane.Panel["installs"] = []map[string]any{}
	c.ask()
	for _, args := range [][]string{
		{"--action=install", "--domain=ana.example"},
		{"--action=install", "--domain=ana.example", "--folder=ads"},
		{"--action=retry", "--deployment=" + deployment},
		{"--action=link", "--deployment=" + deployment},
	} {
		if answer := c.ask(append(args, "--account=ana")...); answer["state"] != "requested" {
			t.Errorf("%v: %v", args, answer)
		}
	}
	want := []map[string]any{
		{"?": "cpanel_username=ana"}, {"?": "cpanel_username=ana"}, {"?": ""},
		{"cpanel_username": "ana", "action": "install", "tracking_domain": "ana.example"},
		{"cpanel_username": "ana", "action": "install", "tracking_domain": "ana.example", "folder": "ads"},
		{"cpanel_username": "ana", "action": "retry", "deployment_id": deployment},
		{"cpanel_username": "ana", "action": "link", "deployment_id": deployment},
	}
	if !reflect.DeepEqual(c.plane.Asked, want) {
		t.Errorf("asked %v", c.plane.Asked)
	}
	if ran := c.since(); ran != "" {
		t.Errorf("asking started a program: %s", ran)
	}
}

func TestWhatThePagesAreToldWhenItCannotBeDone(t *testing.T) {
	c := newCPanelBench(t)
	c.plane.Refuse["/agent/v1/panel"] = "already_installed"
	if said := refusedAs(t, c.ask("--account=ana", "--action=install", "--domain=ana.example"), "already_installed"); said != "Already_installed." {
		t.Errorf("the control plane's words became %q", said)
	}
	c.must("", "disable")
	refusedAs(t, c.ask("--account=ana"), "not_set_up")
	c.must("", "enable")
	c.plane.Revoked = true
	refusedAs(t, c.ask("--account=ana"), "not_set_up")
	c.plane.Revoked = false
	asked := len(c.plane.Requests)

	// Who is away is for the operator, on stderr, and not for the account.
	c.plane.Server.Close()
	out, err := c.agent("", "panel", "--account=ana")
	if err != nil || !strings.Contains(out, "p202-agent panel: ") || !strings.Contains(out, `"code":"unavailable"`) {
		t.Errorf("%v %s", err, out)
	}
	if len(c.plane.Requests) != asked {
		t.Error("the control plane was not away")
	}
	c.agent("", "revoke")
	refusedAs(t, c.ask("--account=ana"), "not_set_up")
}

func TestAServerPairedForOneSiteHasNoPages(t *testing.T) {
	b := newBench(t)
	b.pair()
	refusedAs(t, cpanelBench{bench: b}.ask("--account=ana"), "not_set_up")
	if len(b.plane.Asked) != 0 {
		t.Errorf("it asked %v", b.plane.Asked)
	}
}

func TestAnAccountCannotAskWithoutEnd(t *testing.T) {
	c := newCPanelBench(t)
	c.plane.Panel = map[string]any{"available": true, "installs": []any{}, "truncated": false}
	c.ask("--account=ben")
	// The minute may turn once while this runs, which allows as many again.
	refused := 0
	for range 2*panelMost + 1 {
		if c.ask("--account=ana")["error"] != nil {
			refused++
		}
	}
	if refused == 0 || len(c.plane.Asked) > 2*panelMost+1 {
		t.Errorf("%d refused, %d let through", refused, len(c.plane.Asked)-1)
	}
	if c.ask("--account=ben")["error"] != nil || c.ask()["error"] != nil {
		t.Error("another account, or WHM's page, had to wait for it")
	}
	if err := os.WriteFile(c.paths.Boundary+"/panel/ana", []byte("nonsense"), 0o600); err != nil {
		t.Fatal(err)
	}
	if answer := c.ask("--account=ana"); answer["error"] != nil {
		t.Errorf("a damaged count: %v", answer)
	}
}

func TestThePanelCommandTakesNothingElse(t *testing.T) {
	c := newCPanelBench(t)
	for _, args := range []string{
		"--action=install --domain=ana.example", "--domain=ana.example", "--account=../x", "--account=Ana", "--account=ana --action=terminate",
		"--account=ana --domain=ana.example", "--account=ana --action=install", "--account=ana --action=install --domain=Ana.example",
		"--account=ana --action=install --domain=ana.example --folder=a/b", "--account=ana --action=retry", "--account=ana --action=retry --deployment=dep_1",
		fmt.Sprintf("--account=ana --action=link --deployment=%s --folder=x", deployment),
		fmt.Sprintf("--account=ana --action=install --domain=ana.example --deployment=%s", deployment), "--account=ana&x=1",
	} {
		if out, err := c.agent("", append([]string{"panel"}, strings.Fields(args)...)...); err == nil || !strings.Contains(out, "Error: --") && !strings.Contains(out, "Error: only") {
			t.Errorf("%s: %v %s", args, err, out)
		}
	}
	if len(c.plane.Asked) != 0 {
		t.Errorf("it asked %v", c.plane.Asked)
	}
}
