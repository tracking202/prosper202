package cmd

import (
	"strings"
	"testing"
)

// The instructions name the questions these tools answer and the tools that
// answer each. A tool named there has to be one every server lists on
// connecting (full, read-only and proposing), and one that only reads, so the
// sentence never sends a model to a tool it cannot see or one that changes
// something.
func TestMCPInstructionsNameJobsTheServerAnswers(t *testing.T) {
	if !strings.Contains(mcpInstructions, mcpJobsLine()) {
		t.Fatal("the instructions do not carry the jobs line")
	}
	kinds := map[string]bool{}
	for _, s := range mcpToolSpecs {
		kinds[s.Name] = s.readOnly()
	}
	for _, policy := range []struct{ readOnly, staged bool }{{false, false}, {true, false}, {false, true}} {
		cat, err := buildMCPCatalog(rootCmd, policy.readOnly, policy.staged)
		if err != nil {
			t.Fatal(err)
		}
		listed := map[string]bool{}
		for _, tool := range cat.Tools {
			listed[tool.Name] = true
		}
		for _, job := range mcpJobs {
			if len(job.Tools) == 0 {
				t.Errorf("%q names no tool", job.Ask)
			}
			for _, name := range job.Tools {
				if !listed[name] {
					t.Errorf("read-only %v, staged %v: %q names %s, which the catalogue does not list", policy.readOnly, policy.staged, job.Ask, name)
				}
				if read, ok := kinds[name]; ok && !read {
					t.Errorf("%q names %s, which is not a read", job.Ask, name)
				}
			}
		}
	}
}

// Questions as a marketer words them, each held to the deferred tool that
// answers it: get_more_tools loads every match, so the tool has to be among
// them. These phrasings were written while choosing the tools' words, so they
// guard those words; they do not measure how well unseen questions are found.
func TestMCPDeferredToolsAreFoundByMarketersWords(t *testing.T) {
	tools, err := buildMCPDeferredTools(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	for ask, want := range map[string]string{
		"what is a customer worth over time":                 "ltv_cohort_curves",
		"how long until a customer pays back what they cost": "ltv_payback",
		"am i wasting money on ads":                          "report_waste",
		"how many of my clicks are bots":                     "report_bot_clicks",
		"are my sales reaching facebook":                     "destination_deliveries",
		"facebook reports more sales than i count":           "report_claims",
		"what should i be bidding per click":                 "report_bids",
	} {
		found := false
		for _, m := range mcpMatchDeferred(ask, mcpDeferredToolSpecs, tools) {
			found = found || m.Name == want
		}
		if !found {
			t.Errorf("get_more_tools %q does not find %s", ask, want)
		}
	}
}
