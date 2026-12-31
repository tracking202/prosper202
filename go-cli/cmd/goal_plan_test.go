package cmd

import (
	"encoding/json"
	"fmt"
	"strings"
	"testing"
)

func websiteFixture() string {
	steps := []string{`{"name":"Lead","conversion":true,"after":["Tour"],"trigger":{"event":"inquiry"}}`, `{"name":"Tour","trigger":{"event":"tour"}}`}
	for i := 1; i <= 28; i++ {
		steps = append(steps, fmt.Sprintf(`{"name":"Photo %d","trigger":{"event":"photo%d"}}`, i, i))
	}
	return `{"version":1,"campaign_id":7,"steps":[` + strings.Join(steps, ",") + `],"journeys":[{"visit_id":"lead","expect":1,"events":[{"event_id":"t","name":"tour"},{"event_id":"f","source":"server","saved":true,"name":"inquiry","occurred_at":5},{"event_id":"f","source":"server","saved":true,"name":"inquiry","occurred_at":5}]}]}`
}

func TestWebsitePlanCLIAndMCP(t *testing.T) {
	srv, seen := goalServer(t, 200, `{"data":{"passed":true,"changes":0}}`)
	pinFixture(t, srv.URL)
	plan := websiteFixture()
	for _, action := range []string{"preview", "apply", "apply"} {
		args := []string{"goal", "plan", action, "--plan", plan}
		extra := ""
		if action == "apply" {
			digest := strings.Repeat("a", 64)
			args = append(args, "--approval", digest)
			extra = `,"approval":"` + digest + `"`
		}
		if _, _, err := executeCommand(args...); err != nil {
			t.Fatal(err)
		}
		if _, _, err := mcpExecute(t, "mcp", "call", "goal_plan_"+action, "--input", `{"plan":`+plan+extra+"}"); err != nil {
			t.Fatal(err)
		}
	}
	if len(*seen) != 6 {
		t.Fatal(*seen)
	}
	for _, r := range *seen {
		if r.Method != "POST" || !strings.HasPrefix(r.Path, "/api/v3/goals/plan/") {
			t.Fatal(r)
		}
		payload, _ := json.Marshal(r.Body["plan"])
		var got struct {
			Steps    []any
			Journeys []any
		}
		if json.Unmarshal(payload, &got) != nil || len(got.Steps) != 30 || len(got.Journeys) != 1 {
			t.Fatal(string(payload))
		}
	}
	if _, _, err := executeCommand("goal", "plan", "apply", "--plan", plan); err == nil || len(*seen) != 6 {
		t.Fatal("applied without approval")
	}
}

func TestWebsitePlanRejectsDuplicateConversionBeforeSending(t *testing.T) {
	_, seen := goalServer(t, 200, `{"data":{"passed":true}}`)
	plan := strings.Replace(websiteFixture(), `"conversion":true`, `"conversion":false,"conversion":true`, 1)
	for _, action := range []string{"preview", "apply"} {
		args := []string{"goal", "plan", action, "--plan", plan}
		if action == "apply" {
			args = append(args, "--approval", strings.Repeat("a", 64))
		}
		_, _, err := executeCommand(args...)
		if err == nil || !strings.Contains(err.Error(), "plan.steps.0.conversion") || len(*seen) != 0 {
			t.Fatalf("%s: err=%v, sent %d requests", action, err, len(*seen))
		}
	}
}
