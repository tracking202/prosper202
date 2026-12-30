package main

import (
	"encoding/json"
	"fmt"
	"os"
	"time"
)

const resultsVersion = 1

// Results is one run, as the artifact keeps it for the next run to compare
// with. The held-out split has figures only: no id, answer or note.
type Results struct {
	Version     int            `json:"version"`
	StartedAt   time.Time      `json:"started_at"`
	Commit      string         `json:"commit,omitempty"`
	Finished    bool           `json:"finished"`
	NotFinished []string       `json:"not_finished,omitempty"`
	CapUSD      float64        `json:"cap_usd"`
	SpentUSD    float64        `json:"spent_usd"`
	Repeat      int            `json:"repeat"`
	Families    []FamilyResult `json:"families"`
	NotRun      []string       `json:"families_not_run,omitempty"`
}

type FamilyResult struct {
	Family   string  `json:"family"`
	Model    string  `json:"model"`
	SpentUSD float64 `json:"spent_usd"`
	// Unpriced calls came back without usage figures and are counted at the
	// most they can have cost.
	Unpriced int    `json:"calls_without_usage"`
	Stopped  string `json:"stopped,omitempty"`
	Cells    []Cell `json:"cells"`
}

// Cell is one arm on one split.
type Cell struct {
	Arm      string       `json:"arm"`
	Split    string       `json:"split"`
	Usage    Usage        `json:"usage"`
	CostUSD  float64      `json:"cost_usd"`
	BadCalls int          `json:"unusable_tool_calls"`
	Cases    []CaseResult `json:"cases"`
}

type CaseResult struct {
	Key      string    `json:"key"`
	ID       string    `json:"id,omitempty"`
	MaxCalls int       `json:"max_calls,omitempty"`
	Attempts []Attempt `json:"attempts"`
}

type Attempt struct {
	// Outcome is pass, fail, or why there is no answer to grade.
	Outcome   string   `json:"outcome"`
	Calls     int      `json:"calls"`
	OverMax   bool     `json:"over_max_calls"`
	Refused   int      `json:"refused"`
	HelpBytes int64    `json:"help_bytes"`
	Commands  []string `json:"commands,omitempty"`
	None      string   `json:"none,omitempty"`
	Failures  []string `json:"failures,omitempty"`
	Friction  []string `json:"friction,omitempty"`
}

func (a Attempt) passed() bool   { return a.Outcome == "pass" }
func (a Attempt) answered() bool { return a.Outcome == "pass" || a.Outcome == "fail" }

// measured says whether the attempt says anything about the help.
func (a Attempt) measured() bool { return a.answered() || measuredFailure(a.Outcome) }

// CellTotals are a cell's figures. Rates and means are nil without anything
// to take them of.
type CellTotals struct {
	Planned, Measured, Passed, Slow, Refused int
	PassRate, MeanCalls, MeanHelp            *float64
	Unmeasured                               map[string]int
}

func (c Cell) totals() CellTotals {
	t := CellTotals{Unmeasured: map[string]int{}}
	answered, calls, help := 0, 0, int64(0)
	for _, cr := range c.Cases {
		for _, a := range cr.Attempts {
			t.Planned++
			if !a.measured() {
				t.Unmeasured[a.Outcome]++
				continue
			}
			t.Measured++
			t.Refused += a.Refused
			if a.passed() {
				t.Passed++
			}
			if a.answered() {
				answered++
				calls += a.Calls
				help += a.HelpBytes
			}
			if a.OverMax {
				t.Slow++
			}
		}
	}
	if t.Measured > 0 {
		v := float64(t.Passed) / float64(t.Measured)
		t.PassRate = &v
	}
	if answered > 0 {
		c, h := float64(calls)/float64(answered), float64(help)/float64(answered)
		t.MeanCalls, t.MeanHelp = &c, &h
	}
	return t
}

func (f FamilyResult) cell(arm, split string) *Cell {
	for i := range f.Cells {
		if f.Cells[i].Arm == arm && f.Cells[i].Split == split {
			return &f.Cells[i]
		}
	}
	return nil
}

// evalOutput is what `p202 eval run --mode help-only --json` prints.
type evalOutput struct {
	Data []struct {
		ID       string `json:"id"`
		Attempts []struct {
			Status    string   `json:"status"`
			Failures  []string `json:"failures"`
			Commands  []string `json:"commands"`
			None      string   `json:"none"`
			Friction  []string `json:"friction"`
			Calls     int      `json:"calls"`
			Refused   int      `json:"refused"`
			HelpBytes int64    `json:"help_bytes"`
			OverMax   bool     `json:"over_max_calls"`
		} `json:"attempts"`
	} `json:"data"`
}

// addAttempts takes one `p202 eval run` over all of the cell's cases, one
// attempt each. text is whether answers and notes are kept.
func (c *Cell) addAttempts(raw []byte, cases []evalCase, text bool) error {
	var out evalOutput
	if err := json.Unmarshal(raw, &out); err != nil {
		return fmt.Errorf("reading the results: %w", err)
	}
	if len(out.Data) != len(cases) {
		return fmt.Errorf("the results hold %d cases of %d", len(out.Data), len(cases))
	}
	attempts := make([]Attempt, len(cases))
	for i, d := range out.Data {
		if d.ID != cases[i].ID || len(d.Attempts) != 1 {
			return fmt.Errorf("result %d is not the one attempt on case %d", i, i)
		}
		in := d.Attempts[0]
		a := Attempt{Outcome: in.Status, Calls: in.Calls, OverMax: in.OverMax, Refused: in.Refused, HelpBytes: in.HelpBytes}
		if in.Status != "pass" && in.Status != "fail" {
			a.Outcome = outcomeCrash
			if len(in.Failures) > 0 {
				if m := agentFailure.FindStringSubmatch(in.Failures[0]); m != nil {
					a.Outcome = m[1]
				}
			}
		}
		if text {
			a.Commands, a.None, a.Failures, a.Friction = in.Commands, in.None, in.Failures, in.Friction
		}
		attempts[i] = a
	}
	for i, a := range attempts {
		c.Cases[i].Attempts = append(c.Cases[i].Attempts, a)
	}
	return nil
}

func (c *Cell) addOutcome(outcome string) {
	for i := range c.Cases {
		c.Cases[i].Attempts = append(c.Cases[i].Attempts, Attempt{Outcome: outcome})
	}
}

func readResults(path string) (*Results, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return nil, fmt.Errorf("reading the results: %w", err)
	}
	var r Results
	if err := json.Unmarshal(raw, &r); err != nil {
		return nil, fmt.Errorf("reading %s: %w", path, err)
	}
	if r.Version != resultsVersion {
		return nil, fmt.Errorf("%s has results version %d; this reads %d", path, r.Version, resultsVersion)
	}
	return &r, nil
}
