package cmd

import (
	"strings"
	"testing"
)

// ROTATOR-21: a local sync matches records by a natural key, so a key two
// records of one side hold is refused before anything is written, naming the
// key and the records (the server's SyncKeysAreUniqueTest holds the same).
func TestSyncRefusesAKeyTwoRecordsOfASideHoldBeforeAnyWrite(t *testing.T) {
	offer := func(id int, payout string) map[string]interface{} {
		return map[string]interface{}{"aff_campaign_id": id, "aff_campaign_name": "Offer", "aff_network_id": 10, "aff_campaign_payout": payout}
	}
	net := map[string]interface{}{"aff_network_id": 10, "aff_network_name": "Net A"}
	for _, tc := range []struct {
		name, side     string
		source, target []map[string]interface{}
	}{
		{"source", "the source holds 2 campaigns", []map[string]interface{}{offer(3, "1.00"), offer(4, "9.00")}, nil},
		{"target", "the target holds 2 campaigns", []map[string]interface{}{offer(3, "1.00")}, []map[string]interface{}{offer(3, "1.00"), offer(4, "9.00")}},
	} {
		t.Run(tc.name, func(t *testing.T) {
			source := newEntityDataServer(t, map[string][]map[string]interface{}{
				"aff-networks": {net},
				"campaigns":    tc.source,
			})
			defer source.Close()
			target, capture := newSyncServer(t, map[string][]map[string]interface{}{
				"aff-networks": {net},
				"campaigns":    tc.target,
			})
			defer target.Close()

			tmp := t.TempDir()
			setTestHome(t, tmp)
			writeTestConfigWithProfiles(t, tmp, "source", map[string]map[string]interface{}{
				"source": {"url": source.URL, "api_key": "source-key-123456"},
				"target": {"url": target.URL, "api_key": "target-key-123456"},
			})

			stdout, _, err := executeCommand("sync", "campaigns", "--from", "source", "--to", "target", "--force-update", "--json")
			if err == nil {
				t.Fatalf("sync ran; want a refusal. stdout:\n%s", stdout)
			}
			if exitCodeForError(err) != ExitValidation {
				t.Errorf("exit %d, want %d (validation)", exitCodeForError(err), ExitValidation)
			}
			for _, want := range []string{tc.side + ` with aff_campaign_name "Offer" (ids 3, 4)`, "Nothing was written"} {
				if !strings.Contains(err.Error(), want) {
					t.Errorf("error %q lacks %q", err, want)
				}
			}
			if !strings.Contains(hintFor(err), "rename") {
				t.Errorf("hint %q names no next step", hintFor(err))
			}
			if capture.PostCalls != 0 || capture.PutCalls != 0 {
				t.Errorf("wrote post=%d put=%d before refusing", capture.PostCalls, capture.PutCalls)
			}
			if stdout != "" {
				t.Errorf("stdout not empty on failure: %q", stdout)
			}
		})
	}
}

// A reference is carried by the referenced record's key, so a sync of
// trackers alone refuses two campaigns of one name, on the source or target.
func TestSyncRefusesAReferencedKeyThatIsNotUnique(t *testing.T) {
	data := map[string][]map[string]interface{}{
		"campaigns": {
			{"aff_campaign_id": 3, "aff_campaign_name": "Offer"},
			{"aff_campaign_id": 4, "aff_campaign_name": "Offer"},
		},
		"trackers": {{"tracker_id": 1, "tracker_id_public": "9", "aff_campaign_id": 4}},
	}
	lookups := buildEntityLookups(data)
	dups := duplicatedNaturalKeys([]string{"trackers"}, data, map[string][]map[string]interface{}{}, lookups, buildEntityLookups(nil))
	if len(dups) != 1 || dups[0].entity != "campaigns" || dups[0].side != "source" || strings.Join(dups[0].ids, ",") != "3,4" {
		t.Fatalf("got %+v, want the two source campaigns", dups)
	}
}

func TestSyncAJobRefusedForAKeyThatIsNotUniqueSaysWhatToDo(t *testing.T) {
	if hint := syncJobErrorHint("sync_key_not_unique"); !strings.Contains(hint, "rename") {
		t.Errorf("hint %q", hint)
	}
}

// ROTATOR-19: a tracker's public id is the t202id its links carry and part
// of the key a sync matches it by, so sync and import send it (the server's
// sync does); a target where another tracker holds it refuses it by name.
func TestSyncAndImportCarryATrackersPublicId(t *testing.T) {
	row := map[string]interface{}{"tracker_id": "1", "tracker_id_public": "555", "tracker_time": "9", "click_cpc": "0.10", "aff_campaign_id": nil}
	payload, err := buildSyncPayload("trackers", row, buildEntityLookups(nil), buildEntityLookups(nil))
	if err != nil {
		t.Fatal(err)
	}
	if payload["tracker_id_public"] != "555" {
		t.Errorf("sync payload %v lacks the public id", payload)
	}
	body := stripImmutableFields("trackers", row)
	if body["tracker_id_public"] != "555" {
		t.Errorf("import body %v lacks the public id", body)
	}
	for _, gone := range []string{"tracker_id", "tracker_time"} {
		if _, kept := body[gone]; kept {
			t.Errorf("import body carries %s", gone)
		}
	}
}

// ROTATOR-19: a tracker is its public id, so one whose cost changed is
// updated in place, not created again beside the target's.
func TestSyncUpdatesATrackerWhoseCostChanged(t *testing.T) {
	tracker := func(id int, cpc string) map[string]interface{} {
		return map[string]interface{}{"tracker_id": id, "tracker_id_public": "555", "aff_campaign_id": nil, "click_cpc": cpc, "click_cpa": nil, "click_cloaking": "-1"}
	}
	source := newEntityDataServer(t, map[string][]map[string]interface{}{"trackers": {tracker(1, "0.25")}})
	defer source.Close()
	target, capture := newSyncServer(t, map[string][]map[string]interface{}{"trackers": {tracker(71, "0.10")}})
	defer target.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfigWithProfiles(t, tmp, "source", map[string]map[string]interface{}{
		"source": {"url": source.URL, "api_key": "source-key-123456"},
		"target": {"url": target.URL, "api_key": "target-key-123456"},
	})

	if _, _, err := executeCommand("sync", "trackers", "--from", "source", "--to", "target", "--force-update", "--json"); err != nil {
		t.Fatal(err)
	}
	if capture.PostCalls != 0 || capture.PutCalls != 1 || capture.Writes[0].Path != "/api/v3/trackers/71" || capture.Writes[0].Body["click_cpc"] != "0.25" {
		t.Errorf("want one update of tracker 71 to 0.25, got %+v", capture.Writes)
	}
}
