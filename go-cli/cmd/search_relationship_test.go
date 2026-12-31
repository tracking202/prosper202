package cmd

import "testing"

// The destination is a field of a routing rule, and a subscription
// changes customers through its own upsert. Neither edits the destination.
func TestSearchRelationshipAssignments(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, tc := range []struct{ owner, field, command string }{
		{"goal", "campaign", "goal campaign set"},
		{"rule", "campaign", "rotator rule-update"},
		{"rule", "landing page", "rotator rule-update"},
		{"subscription", "customer", "ltv subscription upsert"},
	} {
		for _, q := range []string{
			"update " + tc.owner + " 6 " + tc.field + " to 3",
			"change " + tc.owner + " 6’s " + tc.field + " to 3",
			"update the " + tc.field + " of " + tc.owner + " 6 to 3",
			"set " + tc.field + " 3 for " + tc.owner + " 6",
		} {
			t.Run(q, func(t *testing.T) {
				a := searchJSON(t, q, "--limit", "1")
				if len(a.Results) != 1 || a.Results[0].Command != "p202 "+tc.command || a.Results[0].Try != "" {
					t.Errorf("want %s for %q, got %+v", tc.command, q, a.Results)
				}
			})
		}
	}
	for q, want := range map[string]string{
		"update goal 6 campaign to 12":                "goal campaign set",
		"update rule 6 link to https://example.com/a": "rotator rule-update",
		"update rotator rule 6 campaign to 3":         "rotator rule-update",
		"update subscription sub_123 customer to 3":   "ltv subscription upsert",
		"update ltv subscription 6 customer ID to 3":  "ltv subscription upsert",
		"update goal 6":                          "goal update",
		"update customer 3":                      "ltv customer update",
		"update campaign 3":                      "campaign update",
		"update rotator 3 default campaign to 6": "rotator update",
	} {
		t.Run(q, func(t *testing.T) {
			a := searchJSON(t, q)
			if rankOf(a, "p202 "+want) != 1 {
				t.Errorf("want %s first, got %v", want, commandsOf(a.Results))
			}
		})
	}
}

// A relationship can identify a command without supplying its complete
// selection. Never turn a missing scope or a malformed value into a write.
func TestSearchIncompleteRelationshipAssignments(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"update rule 6 campaign to 3",
		"update rotator rule 6 landing page to 3",
		"update subscription 6 customer to 3",
		"change subscription 6 customer to 0",
		"change goal 6 campaign to 0",
		"update goal 6 campaign to 3.5",
		"update goal 6 campaign to 3 and 4",
	} {
		t.Run(q, func(t *testing.T) {
			if a := searchJSON(t, q); a.GoodMatch || len(a.Results) == 0 || a.Results[0].Try != "" {
				t.Errorf("expected tentative discovery, got %v", commandsOf(a.Results))
			}
			if out, _, err := executeCommand("search", "--quiet", q); err == nil || out != "" {
				t.Errorf("quiet accepted %q", out)
			}
			for _, r := range mcpCLIOnly(tree, q) {
				if r.Effect != effectRead {
					t.Errorf("MCP offered %s", r.Command)
				}
			}
		})
	}
}
