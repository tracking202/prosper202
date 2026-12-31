package main

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

const (
	splitTuning  = "tuning"
	splitHeldOut = "held-out"

	armHelp = "help" // the p202 under test and nothing else
	armBase = "base" // the p202 of the commit it is compared with
	armDocs = "docs" // the p202 under test, with the files shipped for agents
)

// Arm is one way to put the task to the model.
type Arm struct {
	Name   string
	Bin    string // the p202 the model may ask for help
	System string
}

type Plan struct {
	Runner  string // the p202 that runs and grades
	Arms    []Arm
	Splits  map[string][]evalCase
	Repeat  int
	CapUSD  float64
	Commit  string
	TempDir string
	Self    string // this program, which is also the agent
}

func (p Plan) splits() []string {
	var names []string
	for _, name := range []string{splitTuning, splitHeldOut} {
		if len(p.Splits[name]) > 0 {
			names = append(names, name)
		}
	}
	return names
}

// run measures every family, side by side, and says what is missing.
func (p Plan) run(ctx context.Context, families []*Family, notRun []string, log func(string, ...any)) *Results {
	r := &Results{Version: resultsVersion, StartedAt: time.Now().UTC(), Commit: p.Commit, CapUSD: p.CapUSD, Repeat: p.Repeat, NotRun: notRun}
	r.Families = make([]FamilyResult, len(families))
	problems := make([][]string, len(families))
	var wg sync.WaitGroup
	for i, f := range families {
		wg.Go(func() { r.Families[i], problems[i] = p.runFamily(ctx, i, f, log) })
	}
	wg.Wait()
	if len(families) > 0 {
		r.SpentUSD = families[0].Budget.Spent()
	}
	for i, f := range r.Families {
		for _, why := range append(problems[i], unfinished(f)...) {
			r.NotFinished = append(r.NotFinished, f.Family+": "+why)
		}
	}
	if len(families) == 0 {
		r.NotFinished = append(r.NotFinished, "no model was run")
	}
	r.Finished = len(r.NotFinished) == 0
	return r
}

func (p Plan) runFamily(ctx context.Context, n int, f *Family, log func(string, ...any)) (FamilyResult, []string) {
	out := FamilyResult{Family: f.Name, Model: f.Model}
	for _, arm := range p.Arms {
		for _, split := range p.splits() {
			cell := Cell{Arm: arm.Name, Split: split}
			for _, c := range p.Splits[split] {
				cr := CaseResult{Key: c.Key, MaxCalls: c.MaxCalls}
				if split != splitHeldOut {
					cr.ID = c.ID
				}
				cell.Cases = append(cell.Cases, cr)
			}
			out.Cells = append(out.Cells, cell)
		}
	}
	var problems []string
	// A round is every arm on every split, once: a run that stops early has
	// lost repeats of all of them and not all of the last. The arms take
	// turns at going first.
	for round := range p.Repeat {
		for _, split := range p.splits() {
			for i := range p.Arms {
				arm := p.Arms[(i+round)%len(p.Arms)]
				cell := out.cell(arm.Name, split)
				if f.Stopped() != "" {
					cell.addOutcome(outcomeNotRun)
					continue
				}
				if err := p.runCell(ctx, fmt.Sprintf("%d-%d-%s-%s", n, round, arm.Name, split), f, arm, cell); err != nil {
					cell.addOutcome(outcomeNotRun)
					problems = append(problems, fmt.Sprintf("%s, %s split, round %d: %s", arm.Name, split, round+1, err))
				}
				t := cell.totals()
				log("%s: %s, %s split, round %d of %d: %d of %d attempts measured, $%.4f of the run's $%.2f spent",
					f.Name, arm.Name, split, round+1, p.Repeat, t.Measured, t.Planned, f.Budget.Spent(), f.Budget.cap)
			}
		}
	}
	for _, c := range out.Cells {
		out.SpentUSD += c.CostUSD
	}
	out.Stopped = f.Stopped()
	f.mu.Lock()
	out.Unpriced = f.unpriced
	f.mu.Unlock()
	return out, problems
}

// runCell runs each case once and adds the attempts to the cell.
func (p Plan) runCell(ctx context.Context, name string, f *Family, arm Arm, cell *Cell) error {
	dir := filepath.Join(p.TempDir, name)
	home := filepath.Join(dir, "home")
	if err := os.MkdirAll(home, 0o700); err != nil {
		return fmt.Errorf("making its directory: %w", err)
	}
	cases := p.Splits[cell.Split]
	caseFile := filepath.Join(dir, "cases.json")
	if err := writeCases(caseFile, cases); err != nil {
		return err
	}
	broker := newBroker(ctx, f, arm.System)
	socket := filepath.Join(dir, "s")
	closeBroker, err := broker.serve(socket)
	if err != nil {
		return err
	}
	defer func() {
		closeBroker()
		u, cost, bad := broker.totals()
		cell.Usage, cell.CostUSD, cell.BadCalls = cell.Usage.add(u), cell.CostUSD+cost, cell.BadCalls+bad
	}()

	cmd := exec.Command(p.Runner, "eval", "run", "--mode", "help-only", "--cases", caseFile, "--repeat", "1",
		"--timeout", fmt.Sprint(int(f.Limits.Attempt.Seconds())+60), "--p202-bin", arm.Bin,
		"--agent-cmd", shellQuote(p.Self)+" agent "+shellQuote(socket), "--json")
	// Nothing of this process's environment but what a program needs to start:
	// it holds the keys.
	cmd.Env = []string{"HOME=" + home, "TMPDIR=" + p.TempDir, "LANG=C.UTF-8", "PATH=" + os.Getenv("PATH")}
	var stdout, stderr bytes.Buffer
	cmd.Stdout, cmd.Stderr = &stdout, &stderr
	err = cmd.Run()
	var exit *exec.ExitError
	// 5 is "cases failed", which is what is being measured.
	if err != nil && (!errors.As(err, &exit) || exit.ExitCode() != 5) {
		if cell.Split == splitHeldOut {
			return fmt.Errorf("`p202 eval run` failed: %w (what it said names a held-out task and is not shown)", err)
		}
		return fmt.Errorf("`p202 eval run` failed: %w: %s", err, lastLine(stderr.String()))
	}
	return cell.addAttempts(stdout.Bytes(), cases, cell.Split != splitHeldOut)
}

// maxUnmeasured is the share of attempts a finished run may be without.
const maxUnmeasured = 0.10

func unfinished(f FamilyResult) []string {
	if f.Stopped != "" {
		return []string{f.Stopped}
	}
	planned, missing := 0, 0
	for _, c := range f.Cells {
		t := c.totals()
		planned += t.Planned
		missing += t.Planned - t.Measured
	}
	if float64(missing) > maxUnmeasured*float64(planned) {
		return []string{fmt.Sprintf("%d of %d attempts gave nothing to measure", missing, planned)}
	}
	return nil
}

func lastLine(s string) string {
	lines := strings.Split(strings.TrimSpace(s), "\n")
	last := lines[len(lines)-1]
	if len(last) > 500 {
		last = last[:500]
	}
	return last
}

func shellQuote(s string) string { return "'" + strings.ReplaceAll(s, "'", `'\''`) + "'" }
