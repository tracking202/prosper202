package cmd

import "testing"

// The date window selects past clicks. The campaign narrows that window
// via --aff-campaign-id, even when the user omits "from".
func TestSearchClickCostRangeBeforeCampaign(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, window := range []string{
		"2026-12-01 to 2026-12-25", "12/1 to 12/25", "12-1 to 12-25", "12/01/2026 to 12/25/2026",
	} {
		for _, prefix := range []string{"", "from "} {
			q := "update cpc " + prefix + window + " for campaign 4"
			t.Run(q, func(t *testing.T) {
				a := searchJSON(t, q, "--limit", "1")
				if rankOf(a, "p202 click update-cpc") != 1 || !a.GoodMatch || a.Results[0].Try != "" {
					t.Errorf("want click update-cpc without invented arguments, got %+v", a)
				}
			})
		}
	}
	for q, want := range map[string]string{
		"update cpc for campaign 4 from 2026-12-01 to 2026-12-25": "click update-cpc",
		"update click cost 12/1 to 12/25 for campaign 4":          "click update-cpc",
		"update tracker 4 cpc to 0.25":                            "tracker update",
		"update campaign 4 payout to 12.50":                       "campaign update",
		"update tracker 4 campaign to 12":                         "tracker update",
	} {
		t.Run(q, func(t *testing.T) {
			if a := searchJSON(t, q); rankOf(a, "p202 "+want) != 1 {
				t.Errorf("want %s first, got %v", want, commandsOf(a.Results))
			}
		})
	}
	// The filter accepts only one ID. A list must not confirm a write.
	checkChildSearch(t, "update cpc 12/1 to 12/25 for campaign 4 and 5",
		"p202 click update-cpc", "p202 campaign update", false)
}
