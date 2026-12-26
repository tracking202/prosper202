package cmd

import "testing"

// These commands were present in the default JSON results of 1.9.81
// (cef7014a3). Keep the relevant command discoverable, even when search
// should withhold confidence, change the order or ask for a selection.
func TestSearchPreservesCommandDiscovery(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, tc := range []struct{ query, command string }{
		// A value or filter can look like a malformed record number.
		{"update campaign 4 payout to 12.50", "p202 campaign update"},
		{"update campaign 4 payout to 5", "p202 campaign update"},
		{"update tracker 4 cpc to 0.25", "p202 tracker update"},
		{"update tracker 4 cpc to 0", "p202 tracker update"},
		{"update goal 4 value to 0.25", "p202 goal update"},
		{"show campaigns with 0 clicks", "p202 campaign list"},
		{"delete campaigns with 0 clicks", "p202 campaign delete"},
		{"delete trackers with cpc 0.25", "p202 tracker delete"},
		{"show clicks from 12/25", "p202 click list"},
		{"show clicks from 192.0.2.4", "p202 click list"},
		{"remove the click filter for 192.0.2.4", "p202 click-filter list remove"},
		{"delete click filter 192.0.2.4", "p202 click-filter list remove"},
		{"remove click filter for 2001:db8::1", "p202 click-filter list remove"},

		// Dates, amounts and names can immediately follow a resource or ID.
		{"show clicks 2026-12-01 to 2026-12-25", "p202 click list"},
		{"list conversions 2026-12-01", "p202 conversion list"},
		{"list clicks 12/25", "p202 click list"},
		{"profit by campaign 12/1", "p202 report breakdown"},
		{"breakdown by campaign 12/1-12/25", "p202 report breakdown"},
		{"revenue by landing page 12/1/2026", "p202 report breakdown"},
		{"show stats by campaign 12/1 to 12/25", "p202 report breakdown"},
		{"show stats by campaign 12/1 and 12/2", "p202 report breakdown"},
		{"list conversions for campaign 4 12/1", "p202 conversion list"},
		{"show me clicks for campaign 4 11/3", "p202 click list"},
		{"show clicks for tracker 4 12/1-12/25", "p202 click list"},
		{"list clicks for campaign ID 4 12/1", "p202 click list"},
		{"show report for campaign 4 12/1", "p202 report breakdown"},
		{"show campaign 12/1 report", "p202 report breakdown"},
		{"show campaign 12/25 stats", "p202 report breakdown"},
		{"clicks for campaign 4 12/25", "p202 click list"},
		{"list clicks under campaign 4 12/1", "p202 click list"},
		{"show clicks for landing page 7 12/1", "p202 click list"},
		{"show clicks for campaign 4, 2026-12-01", "p202 click list"},
		{"export clicks for campaign 4, 2026-12-01 to 2026-12-25", "p202 click list"},
		{"show clicks for campaign 4, 12/25", "p202 click list"},
		{"report for tracker 9, 12/1", "p202 tracker get"},
		{"list conversions 12-1", "p202 conversion list"},
		{"analyze campaign 4 12/1 to 12/25", "p202 report breakdown"},
		{"forecast campaign 4 12/1 to 12/25", "p202 campaign get"},
		{"compare campaign 4 and campaign 5 12/1", "p202 campaign get"},
		{"reevaluate goal 6 12/1 to 12/25", "p202 goal reevaluate"},
		{"update cpc for campaign 4 2026-12-01 to 2026-12-25", "p202 click update-cpc"},
		{"update cpc for campaign 4, 12/1 to 12/25", "p202 click update-cpc"},
		{"record a conversion for click 5 2026-12-01", "p202 conversion create"},
		{"record a conversion for click 5, 12/25", "p202 conversion create"},
		{"record a conversion 12/1 for click 5", "p202 conversion create"},
		{"add a 12.50 conversion 12/1/2026 to click 5", "p202 conversion create"},
		{"refund conversion 7 12/1", "p202 conversion shopify-refunds record"},
		{"add a 12.50 conversion to click 5 12/1 to 12/25", "p202 conversion create"},
		{"import spend for ppc account 3 2026-12-01", "p202 spend import"},
		{"upload spend for ppc account 3 12/1", "p202 spend import"},
		{"show campaign 12/1 and 12/2 report", "p202 report crosstab"},
		{"show campaign 4 and 2026-12-01 clicks", "p202 click list"},
		{"show campaign 4 and 12/1 conversions", "p202 conversion list"},
		{"show campaign 4 2026-12-01", "p202 campaign get"},
		{"top 10 campaigns 2026-12", "p202 report breakdown"},
		{"export clicks 2026-12-01 to 2026-12-02", "p202 click list"},
		{"record a conversion 12.50 for click 5", "p202 conversion create"},
		{"record 49.99 purchase for customer 3", "p202 ltv revenue record"},
		{"send event 12.50", "p202 event send"},
		{"create campaign 2.0", "p202 campaign create"},
		{"set campaign 4: 12.50 payout", "p202 campaign update"},
		{"set cpc of tracker 4 0.25", "p202 tracker update"},
		{"change goal 4 0.25 value", "p202 goal update"},

		// An assignment changes the record that owns the field.
		{"update tracker 4 campaign to 7", "p202 tracker update"},
		{"update tracker 4 landing page to 7", "p202 tracker update"},
		{"update tracker 4 rotator to 7", "p202 tracker update"},
		{"update landing page 4 link to https://example.com/a", "p202 landing-page update"},
		{"update campaign 4's link", "p202 campaign update"},

		// Keep the action on the named child or relationship.
		{"delete conversions of campaign 4", "p202 conversion delete"},
		{"delete rules of rotator 5", "p202 rotator rule-delete"},
		{"remove rules attached to rotator 3", "p202 rotator rule-delete"},
		{"delete fields that belong to customer 3", "p202 ltv fields delete"},
		{"delete webhooks belonging to customer 3", "p202 ltv webhooks delete"},
		{"delete customer 3's webhooks", "p202 ltv webhooks delete"},
		{"delete all clicks belonging to campaign 3", "p202 click delete"},
		{"delete text ads linked to landing page 3", "p202 text-ad delete"},
		{"remove landing pages tied to campaign 3", "p202 landing-page delete"},
		{"delete campaigns in goal 5", "p202 goal campaign remove"},
		{"remove goal 3's campaigns", "p202 goal campaign remove"},
		{"remove campaign 5 from goal 3", "p202 goal campaign remove"},
		{"update all links on landing pages", "p202 tracker bulk-urls"},
		{"revoke keys for user 4", "p202 user apikey delete"},
		{"revoke the user role for the key account", "p202 user role remove"},

		// An unresolved selection can still identify a command.
		{"delete all trackers", "p202 tracker delete"},
		{"delete every saved postback", "p202 conversion saved-postback delete"},
		{"delete inactive webhooks", "p202 ltv webhooks delete"},
		{"delete two text ads", "p202 text-ad delete"},
		{"delete all test clicks", "p202 click delete"},
		{"erase all personal data of customer 12", "p202 ltv customer erase"},
		{"update every goal", "p202 goal update"},
		{"change two trackers", "p202 tracker update"},
		{"delete trackers, not campaigns", "p202 tracker delete"},
		{"discard the staged changes", "p202 change discard"},
		{"apply staged changes 3 and 4", "p202 change apply"},
		{"discard change chg_12", "p202 change discard"},
		{"apply changes staged by user 4", "p202 change apply"},
		{"apply all changes but not chg_4", "p202 change apply"},

		// Another verb can be part of a name or a separate task.
		{`rename campaign 4 to "Delete and Merge"`, "p202 campaign update"},
		{"update campaign 4 payout to 12.50 then list users", "p202 campaign update"},
		{"list campaigns then update tracker 4 cpc to 0.25", "p202 tracker update"},
		{"delete campaign 7 and list trackers", "p202 tracker list"},
		{"list campaigns then delete the first one", "p202 campaign delete"},
	} {
		t.Run(tc.query, func(t *testing.T) {
			a := searchJSON(t, tc.query)
			if rankOf(a, tc.command) != 0 {
				return
			}
			// A read followed by a change lists the change in its own step.
			for _, step := range a.Steps {
				for _, result := range step.Results {
					if result.Command == tc.command {
						return
					}
				}
			}
			t.Errorf("missing %q from the results and steps for %q", tc.command, tc.query)
		})
	}
}
