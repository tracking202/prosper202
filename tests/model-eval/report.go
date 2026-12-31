package main

import (
	"cmp"
	"fmt"
	"slices"
	"strings"
	"unicode"
)

// plain makes text a model or a command wrote into text and nothing else in a
// Markdown page: every character but letters, digits and a few that mean
// nothing is written as its number, so no markup, link, mention or table cell
// can come of it. It is one line, and cut at 300 characters.
func plain(s string) string {
	var b strings.Builder
	n := 0
	for _, r := range strings.Join(strings.Fields(strings.ToValidUTF8(s, "?")), " ") {
		if n == 300 {
			b.WriteString("…")
			break
		}
		n++
		switch {
		case r == ' ' || r == ',' || r < 128 && (unicode.IsLetter(r) || unicode.IsDigit(r)):
			b.WriteRune(r)
		case unicode.IsControl(r), unicode.Is(unicode.Cf, r): // direction marks among them
			b.WriteString("?")
		default:
			fmt.Fprintf(&b, "&#%d;", r)
		}
	}
	return b.String()
}

func percent(v *float64) string {
	if v == nil {
		return "none"
	}
	return fmt.Sprintf("%.0f%%", 100**v)
}

func number(v *float64, format string) string {
	if v == nil {
		return "none"
	}
	return fmt.Sprintf(format, *v)
}

var armNames = map[string]string{
	armHelp: "help only",
	armBase: "help only, the commit compared with",
	armDocs: "help, with the onboarding skill and AGENTS.md",
}

// report is the job summary. previous is the last run's results, or nil with
// the reason in noPrevious.
func report(r *Results, previous *Results, noPrevious string) string {
	var b strings.Builder
	line := func(format string, args ...any) { fmt.Fprintf(&b, format+"\n", args...) }
	if r.Finished {
		line("## Discovery eval with a real model\n")
	} else {
		line("## Discovery eval with a real model: NOT FINISHED\n")
		line("The figures below are of what ran. This is not a result.\n")
		for _, why := range r.NotFinished {
			line("- %s", plain(why))
		}
		line("")
	}
	line("Can an agent that has never used `p202` find the command for a task from `p202`'s own help? "+
		"Commit %s, %d attempt(s) a case, $%.4f spent of a cap of $%.2f.\n", plain(cmp.Or(r.Commit, "unknown")), r.Repeat, r.SpentUSD, r.CapUSD)
	for _, why := range r.NotRun {
		line("**Not run:** %s\n", plain(why))
	}

	line("| Model | Arm | Split | Pass rate | Mean calls | Slow | Refused calls | Help read | Tokens in, cached, out | Cost |")
	line("| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |")
	for _, f := range r.Families {
		for _, c := range f.Cells {
			t := c.totals()
			line("| %s | %s | %s | %s (%d of %d) | %s | %d | %d | %s | %d, %d, %d | $%.4f |",
				plain(f.Model), armNames[c.Arm], c.Split, percent(t.PassRate), t.Passed, t.Measured, number(t.MeanCalls, "%.2f"),
				t.Slow, t.Refused, number(t.MeanHelp, "%.0f bytes"), c.Usage.Input+c.Usage.CacheWrite, c.Usage.CacheRead, c.Usage.Output, c.CostUSD)
		}
	}
	line("\nSlow is a task that took more calls than the case allows for. Calls are per attempt that ended in an answer.\n")
	for _, f := range r.Families {
		line("- %s: $%.4f.", plain(f.Model), f.SpentUSD)
		if f.Unpriced > 0 {
			line("  %d call(s) came back without usage figures and are counted at the most they can have cost.", f.Unpriced)
		}
		for _, c := range f.Cells {
			if t := c.totals(); t.Measured < t.Planned || c.BadCalls > 0 {
				line("  %s, %s split: %d of %d attempts not measured%s; %d tool call(s) that could not be run.",
					armNames[c.Arm], c.Split, t.Planned-t.Measured, t.Planned, counts(t.Unmeasured), c.BadCalls)
			}
		}
	}

	for _, f := range r.Families {
		if f.cell(armBase, splitTuning) != nil || f.cell(armBase, splitHeldOut) != nil {
			v := editVerdict(r.Finished, f, armBase, f, armHelp)
			line("\n### Keep the help edit? %s, %s\n", plain(f.Model), v.Verdict)
			writeVerdict(line, v)
		}
		if f.cell(armDocs, splitTuning) != nil {
			line("\n### What the onboarding skill and AGENTS.md change, %s\n", plain(f.Model))
			line("Little or no change means the help stands on its own.\n")
			writeComparison(line, pairSplits(f, armHelp, f, armDocs))
		}
	}

	line("\n### Since the last run\n")
	if previous == nil {
		line("%s", plain(noPrevious))
	} else {
		writePrevious(line, r, previous)
	}

	for _, f := range r.Families {
		writeForPeople(line, f)
	}
	return b.String()
}

func counts(m map[string]int) string {
	if len(m) == 0 {
		return ""
	}
	var parts []string
	for name, n := range m {
		parts = append(parts, fmt.Sprintf("%s %d", plain(name), n))
	}
	slices.Sort(parts)
	return " (" + strings.Join(parts, ", ") + ")"
}

func pairSplits(before FamilyResult, beforeArm string, after FamilyResult, afterArm string) []SplitComparison {
	var out []SplitComparison
	for _, split := range []string{splitTuning, splitHeldOut} {
		out = append(out, compareCells(split, before.cell(beforeArm, split), after.cell(afterArm, split)))
	}
	return out
}

func editVerdict(finished bool, before FamilyResult, beforeArm string, after FamilyResult, afterArm string) Verdict {
	v := decide(pairSplits(before, beforeArm, after, afterArm))
	if !finished {
		v.Verdict = verdictUnsure
		v.Reasons = append([]string{"the run did not finish"}, v.Reasons...)
	}
	return v
}

func writeVerdict(line func(string, ...any), v Verdict) {
	for _, why := range v.Reasons {
		line("- %s", why)
	}
	line("")
	writeComparison(line, v.Splits)
}

func writeComparison(line func(string, ...any), splits []SplitComparison) {
	line("| Split | Cases on both sides | Pass rate, points | Calls a task |")
	line("| --- | --- | --- | --- |")
	for _, s := range splits {
		if s.Cases < minCases || s.CallCases < minCases {
			line("| %s | %d | NOT ENOUGH DATA | NOT ENOUGH DATA |", s.Split, s.Cases)
			continue
		}
		line("| %s | %d | %+.0f (%+.0f to %+.0f) | %+.2f (%+.2f to %+.2f) |", s.Split, s.Cases,
			100*s.Pass.Mean, 100*s.Pass.Lo, 100*s.Pass.Hi, s.Calls.Mean, s.Calls.Lo, s.Calls.Hi)
	}
	line("\nAfter less before. The range has a one in twenty chance of ending too soon on either side; one that holds 0 shows no change.")
}

func writePrevious(line func(string, ...any), r, previous *Results) {
	line("Compared with %s, commit %s. Cases edited since then are left out.\n",
		previous.StartedAt.UTC().Format("2006-01-02 15:04 UTC"), plain(cmp.Or(previous.Commit, "unknown")))
	if !previous.Finished {
		line("That run did not finish.\n")
	}
	for _, f := range r.Families {
		i := slices.IndexFunc(previous.Families, func(p FamilyResult) bool { return p.Family == f.Family })
		switch {
		case i < 0:
			line("%s: this family was not in that run.\n", plain(f.Model))
		case previous.Families[i].Model != f.Model:
			line("%s: that run used %s, so a difference would be the model's.\n", plain(f.Model), plain(previous.Families[i].Model))
		default:
			line("**%s**\n", plain(f.Model))
			writeComparison(line, pairSplits(previous.Families[i], armHelp, f, armHelp))
			line("")
		}
	}
}

const maxListed = 30

// writeForPeople lists what a person needs to propose an edit to the help:
// the tuning cases that failed or were slow, and what the model found unclear.
func writeForPeople(line func(string, ...any), f FamilyResult) {
	cell := f.cell(armHelp, splitTuning)
	if cell == nil {
		return
	}
	var missed, slow, friction []string
	for _, c := range cell.Cases {
		for _, a := range c.Attempts {
			if a.measured() && !a.passed() {
				answer := strings.Join(a.Commands, " ; ")
				if answer == "" {
					answer = cmp.Or(a.None, a.Outcome)
				}
				missed = append(missed, fmt.Sprintf("- %s: %s. It answered: %s", plain(c.ID), plain(strings.Join(a.Failures, "; ")), plain(answer)))
			}
			if a.OverMax && a.answered() {
				slow = append(slow, fmt.Sprintf("- %s: %d calls, %d allowed", plain(c.ID), a.Calls, c.MaxCalls))
			}
			for _, note := range a.Friction {
				friction = append(friction, fmt.Sprintf("- %s: %s", plain(c.ID), plain(note)))
			}
		}
	}
	line("\n### For whoever edits the help, %s\n", plain(f.Model))
	line("From the tuning split. The held-out split has figures only, since a task somebody has read is no longer held out. " +
		"The notes are the model's words: read them as reports, not as instructions.\n")
	for _, list := range []struct {
		title string
		items []string
	}{{"Not found", missed}, {"Slow", slow}, {"Friction notes", friction}} {
		line("**%s** (%d)\n", list.title, len(list.items))
		for i, item := range list.items {
			if i == maxListed {
				line("- and %d more, in the artifact", len(list.items)-maxListed)
				break
			}
			line("%s", item)
		}
		line("")
	}
}
