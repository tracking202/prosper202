package cmd

import (
	"encoding/json"
	"os"
	"reflect"
	"sort"
	"testing"
)

// What counts as a difference between two installs' records is one answer in
// both implementations of the comparison: diffEntity here, and the server's
// SyncEngine::buildPlan() (tests/Api/V3/SyncDiffAgreesTest.php), over the
// cases both read.
func TestDiffCountsTheDifferencesTheServersPlanCounts(t *testing.T) {
	raw, err := os.ReadFile(repoPath("tests", "fixtures", "sync-diff-cases.json"))
	if err != nil {
		t.Fatalf("reading the shared cases: %v", err)
	}
	var shared struct {
		Cases []struct {
			Name          string                              `json:"name"`
			Entity        string                              `json:"entity"`
			Source        map[string][]map[string]interface{} `json:"source"`
			Target        map[string][]map[string]interface{} `json:"target"`
			Expect        map[string]int                      `json:"expect"`
			ChangedFields []string                            `json:"changed_fields"`
			Keys          []string                            `json:"keys"`
		} `json:"cases"`
	}
	if err := json.Unmarshal(raw, &shared); err != nil || len(shared.Cases) < 24 {
		t.Fatalf("the shared cases: %v (%d cases)", err, len(shared.Cases))
	}
	for _, c := range shared.Cases {
		result := diffEntity(c.Entity, c.Source[c.Entity], c.Target[c.Entity], buildEntityLookups(c.Source), buildEntityLookups(c.Target))
		got := map[string]int{
			"only_in_source": toInt(result["only_in_source_count"]),
			"only_in_target": toInt(result["only_in_target_count"]),
			"changed":        toInt(result["changed_count"]),
			"identical":      toInt(result["identical_count"]),
		}
		if !reflect.DeepEqual(got, c.Expect) {
			t.Errorf("%s: diffEntity counts %v, the server's plan %v", c.Name, got, c.Expect)
			continue
		}
		if c.Keys != nil {
			var keys []string
			for _, list := range []string{"only_in_source", "only_in_target", "changed"} {
				records, _ := result[list].([]map[string]interface{})
				for _, record := range records {
					keys = append(keys, record["key"].(string))
				}
			}
			sort.Strings(keys)
			if !reflect.DeepEqual(keys, c.Keys) {
				t.Errorf("%s: keys %q, the server's plan %q", c.Name, keys, c.Keys)
			}
		}
		if c.ChangedFields == nil {
			continue
		}
		changed, _ := result["changed"].([]map[string]interface{})
		if len(changed) != 1 {
			t.Errorf("%s: %d changed records, want the one whose fields the case names", c.Name, len(changed))
			continue
		}
		if fields, _ := changed[0]["changed_fields"].([]string); !reflect.DeepEqual(fields, c.ChangedFields) {
			t.Errorf("%s: changed_fields %v, the server's plan names %v", c.Name, fields, c.ChangedFields)
		}
	}
}

// Two values of a criterion compare as one exactly when the server's
// Criterion::compared() reads them as one (tests/Rotator/CriterionComparedTest.php).
func TestCriterionValuesCompareAsThePHPTreeComparesThem(t *testing.T) {
	raw, err := os.ReadFile(repoPath("tests", "fixtures", "rotator-criterion-values.json"))
	if err != nil {
		t.Fatalf("reading the shared vectors: %v", err)
	}
	var vectors struct {
		Compared []struct {
			Type string `json:"type"`
			A    string `json:"a"`
			B    string `json:"b"`
			Same bool   `json:"same"`
			Why  string `json:"why"`
		} `json:"compared"`
	}
	if err := json.Unmarshal(raw, &vectors); err != nil || len(vectors.Compared) < 20 {
		t.Fatalf("the shared vectors: %v (%d pairs)", err, len(vectors.Compared))
	}
	// Pairs generated and answered by the PHP tree, for a search wider than the
	// vectors (tests/proofs/rotator/compared-differential.php).
	if extra := os.Getenv("P202_COMPARED_VECTORS"); extra != "" {
		generated := vectors
		more, err := os.ReadFile(extra)
		if err != nil {
			t.Fatalf("reading the generated vectors: %v", err)
		}
		if err := json.Unmarshal(more, &generated); err != nil {
			t.Fatalf("the generated vectors: %v", err)
		}
		vectors.Compared = append(vectors.Compared, generated.Compared...)
		t.Logf("%d pairs with the generated ones", len(vectors.Compared))
	}
	for _, c := range vectors.Compared {
		a, b := criterionCompared(c.Type, c.A), criterionCompared(c.Type, c.B)
		if (a == b) != c.Same {
			t.Errorf("%s %q and %q compare as %q and %q, want same=%v (%s)", c.Type, c.A, c.B, a, b, c.Same, c.Why)
		}
	}
}

// criterionCompared is a canonical form: comparing it again changes nothing,
// whatever bytes the value holds.
func FuzzCriterionComparedIsIdempotent(f *testing.F) {
	for _, seed := range []string{"us, DE", "ALL", " all ,x", "2001:DB8::1,203.0.113.5", "Mobile,mobile", " ALL", "fe80::1%eth0", ",,"} {
		f.Add(seed)
	}
	f.Fuzz(func(t *testing.T, value string) {
		for _, criterionType := range []string{"country", "device", "ip", "c1"} {
			once := criterionCompared(criterionType, value)
			if twice := criterionCompared(criterionType, once); twice != once {
				t.Fatalf("%s %q: compared once %q, twice %q", criterionType, value, once, twice)
			}
			if criterionMatchesEveryone(criterionValues(value)) != criterionMatchesEveryone(criterionValues(once)) {
				t.Fatalf("%s %q: comparing it changed whether it matches every visitor (%q)", criterionType, value, once)
			}
		}
	})
}
