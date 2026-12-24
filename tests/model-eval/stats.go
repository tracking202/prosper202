package main

import (
	"fmt"
	"math"
)

// The unit is the case, not the attempt: attempts at one task are alike. Both
// sides ran the same cases, so each case gives one difference, after less
// before, and the bounds are the one-sided 95% t bounds on its mean.
const (
	minCases = 12
	// passMargin is the fall in pass rate the sample has to rule out before
	// the rate counts as held.
	passMargin = 0.10
	// callsPrecision: a sample that places the change in calls this closely
	// and shows no fall has answered; a wider one has not.
	callsPrecision = 0.5
)

type Interval struct{ Mean, Lo, Hi float64 }

func (i Interval) half() float64 { return (i.Hi - i.Lo) / 2 }

type SplitComparison struct {
	Split string
	Cases int // measured on both sides
	Pass  Interval
	Calls Interval
	// CallCases have an answer on both sides to count the calls of.
	CallCases int
}

// compareCells pairs the cases both cells measured.
func compareCells(split string, before, after *Cell) SplitComparison {
	out := SplitComparison{Split: split}
	if before == nil || after == nil {
		return out
	}
	earlier := map[string]CaseResult{}
	for _, c := range before.Cases {
		earlier[c.Key] = c
	}
	var pass, calls []float64
	pairs := 0
	for _, c := range after.Cases {
		b, ok := earlier[c.Key]
		if !ok {
			continue
		}
		pb, cb, nb := caseMeans(b)
		pa, ca, na := caseMeans(c)
		if nb == 0 || na == 0 {
			continue
		}
		pass = append(pass, pa-pb)
		pairs += min(na, nb)
		if cb != nil && ca != nil {
			calls = append(calls, *ca-*cb)
		}
	}
	out.Cases, out.CallCases = len(pass), len(calls)
	out.Pass, out.Calls = interval(pass), interval(calls)
	if pairs > 0 {
		// Cases that all came out the same have no spread, which is not
		// certainty: n attempts without a difference leave room for one in
		// 1-0.05^(1/n) of them.
		room := 1 - math.Pow(0.05, 1/float64(pairs))
		out.Pass.Lo = max(min(out.Pass.Lo, out.Pass.Mean-room), -1)
		out.Pass.Hi = min(max(out.Pass.Hi, out.Pass.Mean+room), 1)
	}
	return out
}

func caseMeans(c CaseResult) (passRate float64, calls *float64, measured int) {
	passed, answered, sum := 0, 0, 0
	for _, a := range c.Attempts {
		if !a.measured() {
			continue
		}
		measured++
		if a.passed() {
			passed++
		}
		if a.answered() {
			answered++
			sum += a.Calls
		}
	}
	if measured > 0 {
		passRate = float64(passed) / float64(measured)
	}
	if answered > 0 {
		m := float64(sum) / float64(answered)
		calls = &m
	}
	return passRate, calls, measured
}

func interval(d []float64) Interval {
	n := float64(len(d))
	if n == 0 {
		return Interval{}
	}
	mean := 0.0
	for _, v := range d {
		mean += v / n
	}
	if n < 2 {
		return Interval{mean, math.Inf(-1), math.Inf(1)}
	}
	variance := 0.0
	for _, v := range d {
		variance += (v - mean) * (v - mean) / (n - 1)
	}
	h := t95(n-1) * math.Sqrt(variance/n)
	return Interval{mean, mean - h, mean + h}
}

// t95 is the 95th percentile of Student's t, by the Cornish-Fisher expansion.
// It is within 0.001 from 11 degrees of freedom, the fewest that decide.
func t95(df float64) float64 {
	const z = 1.6448536269514722
	z3 := z * z * z
	z5 := z3 * z * z
	z7 := z5 * z * z
	return z + (z3+z)/(4*df) + (5*z5+16*z3+3*z)/(96*df*df) + (3*z7+19*z5+17*z3-15*z)/(384*df*df*df)
}

const (
	verdictKeep   = "KEEP"
	verdictRevert = "REVERT"
	verdictUnsure = "NOT ENOUGH DATA"
)

// Verdict is the rule for a help edit on one family: keep it only when, on
// both splits, the pass rate holds and the mean calls fall.
type Verdict struct {
	Verdict string
	Reasons []string
	Splits  []SplitComparison
}

func decide(splits []SplitComparison) Verdict {
	v := Verdict{Splits: splits}
	refuted, unsure := false, len(splits) == 0
	for _, s := range splits {
		say := func(format string, args ...any) {
			v.Reasons = append(v.Reasons, s.Split+": "+fmt.Sprintf(format, args...))
		}
		if s.Cases < minCases || s.CallCases < minCases {
			unsure = true
			say("%d cases were measured on both sides; the rule needs %d", min(s.Cases, s.CallCases), minCases)
			continue
		}
		switch p := s.Pass; {
		case p.Hi < 0:
			refuted = true
			say("the pass rate fell by %.0f points", -100*p.Mean)
		case p.Lo > -passMargin:
			say("the pass rate held: %+.0f points, and a fall of %.0f is ruled out", 100*p.Mean, 100*passMargin)
		default:
			unsure = true
			say("a fall of %.0f points in the pass rate cannot be ruled out", -100*p.Lo)
		}
		switch c := s.Calls; {
		case c.Hi < 0:
			say("the calls fell by %.2f a task", -c.Mean)
		case c.Lo >= 0 || c.half() <= callsPrecision:
			refuted = true
			say("no fall in the calls was shown (%+.2f a task, ±%.2f)", c.Mean, c.half())
		default:
			unsure = true
			say("the change in calls, %+.2f a task, is within the noise of ±%.2f", c.Mean, c.half())
		}
	}
	switch {
	case refuted:
		v.Verdict = verdictRevert
	case unsure:
		v.Verdict = verdictUnsure
	default:
		v.Verdict = verdictKeep
	}
	return v
}
