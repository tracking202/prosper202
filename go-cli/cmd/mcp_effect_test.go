//go:build !js

package cmd

import (
	"context"
	"encoding/json"
	"os"
	osexec "os/exec"
	"strings"
	"testing"
	"time"

	"github.com/modelcontextprotocol/go-sdk/mcp"
)

// get_more_tools on SR6K's read request, over stdio. Before, it loaded 55
// tools in match order, with next_offer_impression (a write) third and
// offer_pools_apply ninth, and said nothing of the two commands that read a
// customer, which no tool runs.
func TestMCPGetMoreToolsPutsReadsFirstForAReadTask(t *testing.T) {
	fake := &mcpFakeInstall{}
	srv := fake.server(t)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	t.Setenv(mcpTestChildEnv, "1")
	exe, err := os.Executable()
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 60*time.Second)
	defer cancel()
	client := mcp.NewClient(&mcp.Implementation{Name: "p202-test", Version: "1"}, nil)
	session, err := client.Connect(ctx, &mcp.CommandTransport{Command: osexec.Command(exe, "mcp")}, nil)
	if err != nil {
		t.Fatal(err)
	}
	defer session.Close()

	type answer struct {
		Intent searchIntent `json:"intent"`
		Tools  []struct {
			Name   string        `json:"name"`
			Effect commandEffect `json:"effect"`
		} `json:"tools"`
		CLI  []mcpCLICommand `json:"cli"`
		Note string          `json:"note"`
	}
	ask := func(task string) answer {
		t.Helper()
		res, err := session.CallTool(ctx, &mcp.CallToolParams{Name: mcpGetMoreTools, Arguments: map[string]any{"task": task}})
		if err != nil || res.IsError {
			t.Fatalf("get_more_tools %q: %v %s", task, err, mcpResultText(res))
		}
		var a answer
		if err := json.Unmarshal([]byte(mcpResultText(res)), &a); err != nil {
			t.Fatalf("get_more_tools %q answered %s (%v)", task, mcpResultText(res), err)
		}
		return a
	}

	// Several clients can ask a fresh server at once. Check every reply,
	// then exercise the same session again after all four have returned.
	type reply struct {
		result *mcp.CallToolResult
		err    error
	}
	ready := make(chan struct{})
	replies := make(chan reply, 4)
	for range cap(replies) {
		go func() {
			<-ready
			result, err := session.CallTool(ctx, &mcp.CallToolParams{
				Name: mcpGetMoreTools, Arguments: map[string]any{"task": sr6kReadRequest},
			})
			replies <- reply{result, err}
		}()
	}
	close(ready)
	for range cap(replies) {
		r := <-replies
		if r.err != nil || r.result == nil || r.result.IsError {
			t.Fatalf("concurrent tool discovery failed: %v", r.err)
		}
		var got answer
		if err := json.Unmarshal([]byte(mcpResultText(r.result)), &got); err != nil || got.Intent != intentRead || len(got.CLI) != 2 {
			t.Fatalf("concurrent discovery result: %+v (%v)", got, err)
		}
	}

	a := ask(sr6kReadRequest)
	if a.Intent != intentRead || len(a.Tools) < 10 {
		t.Fatalf("intent %q, %d tools", a.Intent, len(a.Tools))
	}
	changes, writes := "", 0
	for _, tool := range a.Tools {
		switch {
		case tool.Effect != effectRead && tool.Effect != effectWrite && tool.Effect != effectDestructive:
			t.Errorf("%s has effect %q", tool.Name, tool.Effect)
		case tool.Effect != effectRead:
			changes = tool.Name
			writes++
		case changes != "":
			t.Errorf("%s (read) is below %s, which changes data", tool.Name, changes)
		}
	}
	if writes == 0 {
		t.Error("no tool that writes matched, so the order was not tested")
	}
	if len(a.CLI) != 2 || a.CLI[0].Command != "p202 ltv customers" || a.CLI[1].Command != "p202 ltv engagement" || a.CLI[0].Effect != effectRead {
		t.Errorf("cli = %+v, want the customer and engagement reads", a.CLI)
	}
	if !strings.Contains(a.Note, "No tool runs the commands under cli") {
		t.Errorf("note = %q", a.Note)
	}

	// Check the setup request through the actual MCP session. Matching
	// "p202 mcp install" in CLI search would say nothing about these tools.
	setup := ask(sr6kCompoundRequest)
	tools := map[string]commandEffect{}
	for _, tool := range setup.Tools {
		tools[tool.Name] = tool.Effect
	}
	if setup.Intent != intentChange || tools["goal_create"] != effectWrite || tools["goal_list"] != effectRead {
		t.Errorf("setup intent %q, goal tools: %v", setup.Intent, tools)
	}
	lines := map[string]commandEffect{}
	for _, c := range setup.CLI {
		lines[c.Command] = c.Effect
		if c.Try != "" {
			lines[c.Try] = c.Effect
		}
	}
	if lines["p202 event send"] != effectWrite || lines["p202 conversion pixel --type universal"] != effectWrite {
		t.Errorf("setup CLI alternatives: %+v", setup.CLI)
	}

	foundTracker := false
	for _, line := range ask("list campaigns then create one tracker for each of them").CLI {
		foundTracker = foundTracker || line.Command == "p202 tracker create"
	}
	if !foundTracker {
		t.Error("lost the explicitly named tracker when the campaigns are referenced")
	}

	for _, quantity := range []string{"one", "a"} {
		found := false
		for _, line := range ask("list campaigns then send " + quantity + " named event").CLI {
			found = found || line.Command == "p202 event send"
		}
		if !found {
			t.Errorf("lost event send after %q", quantity)
		}
	}

	for task, target := range map[string]string{
		"remove user roles 12,13 please":                         "",
		"remove user roles 12 and 13 for me":                     "",
		"delete user apikeys 12,13 kindly":                       "",
		"delete customers 12,13 thanks":                          "p202 ltv customer erase",
		"delete customers 1 and 2":                               "p202 ltv customer erase",
		"delete customer by id":                                  "p202 ltv customer erase",
		"please delete all customers":                            "",
		"delete all customers please":                            "",
		"delete one customer please":                             "p202 ltv customer erase",
		"delete all customers":                                   "",
		"delete all of the customers":                            "",
		"delete both of the customers":                           "",
		"delete two of our companies":                            "",
		"delete one of the customers":                            "p202 ltv customer erase",
		"show customers then delete one of them":                 "p202 ltv customer erase",
		"show customers then show the first one then delete it":  "p202 ltv customer erase",
		"list customers then delete the first":                   "p202 ltv customer erase",
		"show customers then delete the first two":               "",
		"show customers then delete it":                          "",
		"delete a customer then list webhooks":                   "p202 ltv customer erase",
		"list webhooks then delete a customer":                   "p202 ltv customer erase",
		"delete customers then list webhooks":                    "",
		"list webhooks then delete customers":                    "",
		"delete a company then list webhooks":                    "p202 ltv company delete",
		"delete companies then list webhooks":                    "",
		"delete a customer":                                      "p202 ltv customer erase",
		"delete customers":                                       "p202 ltv customer erase",
		"list customers then show their aliases then delete one": "",
		"list customers then show their fields then delete one":  "",
		"list customers then delete it":                          "",
		"list customers then delete the first and last":          "",
		"list customers then delete the first and the last":      "",
		"list customers then delete the oldest and newest":       "",
		"list users then delete the second and the next":         "",
		"list customers then delete the first and the last one":  "",
		"list customers then delete the first and most recent":   "",
		"list customers then delete the first and second":        "",
		"list users then delete the first and the second":        "",
		"list customers then delete the first one":               "p202 ltv customer erase",
		"list campaigns then delete the first 3":                 "",
		"list customers then delete two":                         "",
		"list campaigns then delete the first two":               "",
		"list campaigns then delete the last twelve":             "",
		"list campaigns then delete all":                         "",
		"list products then show one then delete it":             "",
		"list campaigns then delete all of them":                 "",
		"list users then reset one":                              "",
		"list campaigns then reset it":                           "",
		"list customers then reset one":                          "",
		"list customer aliases then delete one":                  "",
		"list products then create one":                          "p202 ltv product upsert",
		"list products then update one":                          "p202 ltv product update",
		"list campaigns then update it":                          "p202 campaign update",
		"list campaigns then show the last one then delete it":   "p202 campaign delete",
		"list users then show the first one then delete it":      "p202 user delete",
		"list users then show the last two then delete it":       "",
		"list campaigns then delete one customer":                "p202 ltv customer erase",
		"list products then delete one customer":                 "p202 ltv customer erase",
		"list campaigns then delete one product":                 "p202 ltv product delete",
		"list campaigns then remove a customer alias":            "p202 ltv customer alias remove",
		"list campaigns then remove a customer":                  "p202 ltv customer erase",
		"list users then delete one campaign":                    "p202 campaign delete",
		"list customers and delete one":                          "p202 ltv customer erase",
		"list products and delete one":                           "p202 ltv product delete",
		"list campaigns then delete one":                         "p202 campaign delete",
		"list users then delete it":                              "",
		"show account health and delete it":                      "",
	} {
		got := ask(task)
		found := false
		for _, line := range got.CLI {
			if line.Effect != effectRead && line.Command != target {
				t.Errorf("%s: suggested %s", task, line.Command)
			}
			found = found || line.Command == target
		}
		if (target == "p202 ltv customer erase" || (target != "" && strings.Contains(task, "webhooks"))) && !found {
			t.Errorf("%s: missing %s from CLI alternatives", task, target)
		}
		if target == "p202 ltv product delete" && !found {
			t.Errorf("%s: missing product deletion from CLI alternatives", task)
		}
	}

	// A task a tool does names no CLI command.
	if a = ask("why did a conversion not reach Google Ads"); len(a.CLI) != 0 || a.Tools[0].Name != "destination_deliveries" || strings.Contains(a.Note, "cli") {
		t.Errorf("a delivery's task: first %s, cli %+v, note %q", a.Tools[0].Name, a.CLI, a.Note)
	}
}

// A destructive tool comes last unless the task names its act.
func TestMCPDeferredToolsAreOrderedByEffect(t *testing.T) {
	tools, err := buildMCPDeferredTools(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	order := func(task string) []string {
		var names []string
		for _, tool := range mcpOrderByEffect(mcpMatchDeferred(task, mcpDeferredToolSpecs, tools), askOf(task, intentUnstated)) {
			names = append(names, tool.Name)
		}
		return names
	}
	position := func(names []string, name string) int {
		for i, n := range names {
			if n == name {
				return i
			}
		}
		t.Fatalf("%s is not among %v", name, names)
		return -1
	}
	// "pixel" matches the tool that removes one as well as the one that adds.
	names := order("traffic source account pixel")
	matched := mcpMatchDeferred("traffic source account pixel", mcpDeferredToolSpecs, tools)
	if position(names, "ppc_account_pixel_delete") != len(names)-1 || matched[len(matched)-1].Name == "ppc_account_pixel_delete" {
		t.Errorf("unnamed: %v (match order ended with %s)", names, matched[len(matched)-1].Name)
	}
	names = order("remove a pixel from a traffic source account")
	if matched = mcpMatchDeferred("remove a pixel from a traffic source account", mcpDeferredToolSpecs, tools); names[0] != matched[0].Name || names[0] != "ppc_account_pixel_delete" {
		t.Errorf("named: %v, match order began with %s", names, matched[0].Name)
	}
	for _, s := range mcpAllToolSpecs() {
		if mcpToolEffect(s.Name) == "" {
			t.Errorf("%s has no effect", s.Name)
		}
	}
}
