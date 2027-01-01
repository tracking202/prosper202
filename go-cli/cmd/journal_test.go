package cmd

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestJournalCreateSendsTheFieldsGiven(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"POST reports/journal": `{"data":{"id":3}}`})
	_, _, err := executeCommand("journal", "create", "--kind", "experiment", "--title", "Shorter headline", "--hypothesis", "It lifts CTR",
		"--metric", "ctr", "--expected", "+10%", "--horizon-days", "14", "--tags", "creative,pt", "--revenue", "-12.50", "--currency", "USD",
		"--occurred-at", "2026-12-01", "--idempotency-key", "k1")
	if err != nil {
		t.Fatal(err)
	}
	want := `{"currency":"USD","expected":"+10%","horizon_days":14,"hypothesis":"It lifts CTR","kind":"experiment","metric":"ctr",` +
		`"occurred_at":"2026-12-01","revenue":-12.5,"tags":["creative","pt"],"title":"Shorter headline"}`
	if len(*seen) != 1 || reviewBody(t, (*seen)[0]) != want {
		t.Errorf("sent %+v, want %s", *seen, want)
	}
}

func TestJournalRefusesBeforeAnyRequest(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{})
	for want, args := range map[string][]string{
		"--kind is required":                   {"create", "--title", "x"},
		"--title is required":                  {"create", "--kind", "note"},
		"an experiment needs --hypothesis":     {"create", "--kind", "experiment", "--title", "x"},
		"--horizon-days must be a whole":       {"create", "--kind", "note", "--title", "x", "--horizon-days", "2w"},
		"--revenue must be a number":           {"update", "3", "--revenue", "12 USD"},
		"no fields specified":                  {"update", "3"},
		"is not a field that can be empty":     {"update", "3", "--clear", "title"},
		"contradict each other":                {"update", "3", "--clear", "revenue", "--revenue", "4"},
		"--limit must be a whole number":       {"list", "--limit", "501"},
		"invalid ID":                           {"get", "x"},
		"--offset must be a whole number, 0 o": {"list", "--offset", "-1"},
	} {
		_, _, err := executeCommand(append([]string{"journal"}, args...)...)
		if err == nil || !strings.Contains(err.Error(), want) || exitCodeForError(err) != ExitValidation {
			t.Errorf("%v: %v, want %q", args, err, want)
		}
	}
	if len(*seen) != 0 {
		t.Errorf("sent %+v", *seen)
	}
}

func TestJournalUpdateClearsAField(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"PUT reports/journal/3": `{"data":{"id":3}}`})
	if _, _, err := executeCommand("journal", "update", "3", "--status", "completed", "--clear", "revenue,related-id"); err != nil {
		t.Fatal(err)
	}
	if got := reviewBody(t, (*seen)[0]); got != `{"related_id":null,"revenue":null,"status":"completed"}` {
		t.Errorf("sent %s", got)
	}
}

func TestJournalListSendsItsFilters(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"GET reports/journal": `{"data":[]}`})
	if _, _, err := executeCommand("journal", "list", "--status", "proposed", "--query", "budget lisbon", "--time-from", "2026-12-01", "--confirm-due"); err != nil {
		t.Fatal(err)
	}
	if q := (*seen)[0].Query; q != "confirm_due=1&q=budget+lisbon&status=proposed&time_from=2026-12-01" {
		t.Errorf("query %s", q)
	}
}

func TestJournalExportJoinsThePages(t *testing.T) {
	pages := []string{`{"data":[{"id":1},{"id":2}],"export":{"next_after_id":2}}`, `{"data":[{"id":3}],"export":{"next_after_id":null}}`}
	seen := pageByPageServer(t, "reports/journal/export", pages)
	file := filepath.Join(t.TempDir(), "journal.json")
	if _, _, err := executeCommand("journal", "export", "--output", file); err != nil {
		t.Fatal(err)
	}
	raw, err := os.ReadFile(file)
	if err != nil {
		t.Fatal(err)
	}
	var doc struct {
		Format  string                   `json:"format"`
		Entries []map[string]interface{} `json:"entries"`
	}
	if err := json.Unmarshal(raw, &doc); err != nil || doc.Format != "prosper202-agent-journal" || len(doc.Entries) != 3 {
		t.Errorf("wrote %s (%v)", raw, err)
	}
	if strings.Join(*seen, " ") != "after_id=0 after_id=2" {
		t.Errorf("asked %v", *seen)
	}

	pageByPageServer(t, "reports/journal/export", []string{pages[0], pages[0]})
	stdout, _, err := executeCommand("journal", "export")
	if err == nil || !strings.Contains(err.Error(), "the same page") || stdout != "" {
		t.Errorf("a page answered twice: %v, stdout %q", err, stdout)
	}
}
