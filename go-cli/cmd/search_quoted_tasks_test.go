package cmd

import (
	"strings"
	"testing"
)

func TestSearchDoesNotTurnQuotedNamesIntoTasks(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, q := range []string{
		`rename campaign 4 to "Delete and Merge"`,
		`rename campaign 4 to “Delete then delete user 42”`,
		`rename campaign 4 to 'Delete and Merge'`,
		`show campaign named 'Spring and Fall'`,
		`rename campaign 4 to 'O'Neill and Sons'`,
		`rename campaign 4 to ‘Kay’s Trips and More’`,
		`rename campaign 4 to "Winter \"and\" Summer"`,
		`create campaign called "Blue, Green; Red. Plus Orange"`,
		`do not delete campaign named "Snow and Ice"`,
	} {
		a := searchJSON(t, q)
		if len(a.Steps) != 0 {
			t.Errorf("%q: split the quoted name into %d tasks", q, len(a.Steps))
		}
		if len(a.Results) != 0 && a.Results[0].Effect == effectDestructive && (a.GoodMatch || strings.HasPrefix(q, "rename ")) {
			t.Errorf("%q: endorsed %s", q, a.Results[0].Command)
		}
	}
	if a := searchJSON(t, `rename campaign 4 to "Delete and Merge"`, "--limit", "1"); len(a.Results) != 1 || a.Results[0].Command != "p202 campaign update" || a.GoodMatch {
		t.Errorf("expected a tentative campaign update, got %+v", a.Results)
	}
	if out, _, err := executeCommand("search", "--quiet", `rename campaign 4 to "Delete and Merge"`); err == nil || out != "" {
		t.Errorf("a weak rename printed %q, error %v", out, err)
	}
}

func TestSearchKeepsActionsOutsideQuotedNames(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, tc := range []struct{ first, separator, second, want string }{
		{`rename campaign 4 to "Delete and Merge"`, " then ", "list users", "p202 user list"},
		{`rename campaign 4 to "Delete then delete user 42"`, " then ", "list campaigns", "p202 campaign list"},
		{`rename campaign 4 to “Kay's Trips, Sales and More”`, ", ", "list users", "p202 user list"},
		{`rename campaign 4 to "Summer and Fall"`, " and ", "delete campaign 8", "p202 campaign delete"},
		{`rename campaign 4 to "Salt and Pepper"`, "; ", `rename campaign 5 to "Rock and Roll"`, "p202 campaign update"},
		{"list users", " then ", "delete user 42", "p202 user delete"},
	} {
		q := tc.first + tc.separator + tc.second
		a := searchJSON(t, q)
		if len(a.Steps) != 2 || a.Steps[0].Part != tc.first || a.Steps[1].Part != tc.second {
			t.Errorf("%q: expected the two original tasks, got %d", q, len(a.Steps))
			continue
		}
		first, second := a.Steps[0], a.Steps[1]
		if first.GoodMatch && len(first.Results) > 0 && first.Results[0].Effect == effectDestructive {
			t.Errorf("%q: name led to %s", q, first.Results[0].Command)
		}
		if len(second.Results) == 0 || second.Results[0].Command != tc.want {
			t.Errorf("%q: lost the separate %s request", q, tc.want)
		}
	}
}

func TestSearchKeepsAnUnresolvedRangeAfterAQuotedName(t *testing.T) {
	setTestHome(t, t.TempDir())
	setSearchClock(t, 2026, 12, 26)
	q := `clicks for campaign named "Snow and Ice" between December 1 and yesterday`
	a := searchJSON(t, q)
	if a.GoodMatch || len(a.Steps) != 0 || len(a.Results) == 0 || a.Results[0].Try != "" || !strings.Contains(a.Hint, "--time-from") {
		t.Errorf("lost the window: %d tasks, hint %q", len(a.Steps), a.Hint)
	}
	if out, _, err := executeCommand("search", "--quiet", q); err == nil || out != "" {
		t.Errorf("unresolved date range printed %q, error %v", out, err)
	}
}
