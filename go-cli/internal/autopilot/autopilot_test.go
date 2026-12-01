package autopilot

import (
	"encoding/json"
	"math"
	"reflect"
	"testing"
)

// TestRNGDrawsWhatTheReferenceDraws holds the generator to autopilot.js's:
// the values below are node's, for the same seed (with a two-byte and an
// astral character, which charCodeAt reads as one and two code units).
func TestRNGDrawsWhatTheReferenceDraws(t *testing.T) {
	seed := "autopilot-1.0|2026-11-30é😀"
	if got := fnv1a(seed); got != 4183347397 {
		t.Fatalf("hash = %d, want 4183347397", got)
	}
	g := newRNG(seed)
	got := []float64{g.u(), g.u(), g.u(), g.normal(), g.gamma(0.4), g.gamma(3.7), g.gamma(120.5), g.u()}
	want := []float64{0.014569583116099238, 0.3779381471686065, 0.8003144953399897, -0.3478464623861441,
		0.13381699487535773, 6.269112548318588, 114.3738277451703, 0.9675350713077933}
	for i := range want {
		if math.Abs(got[i]-want[i]) > 1e-12*math.Max(1, math.Abs(want[i])) {
			t.Errorf("draw %d = %v, want %v", i, got[i], want[i])
		}
	}
}

// days builds 28 days of one source: clicks a day at cpc, sales per click,
// revenue per sale, bots per click.
func days(clicks, cpc, cr, value, bot float64) []Day {
	out := make([]Day, 28)
	for d := range out {
		sales := math.Round(clicks * cr)
		out[d] = Day{Clicks: clicks, Bots: math.Round(clicks * bot), Sales: sales, Revenue: sales * value, Cost: clicks * cpc}
	}
	return out
}

func baseInput() Input {
	return Input{
		Days: 28, Step: 25, Seed: "test", LagCohorts: 28,
		Sources: []Source{
			{ID: "1", Name: "Winner", Days: days(100, 0.5, 0.05, 30, 0.02)}, // $50 a day for $150 a day
			{ID: "2", Name: "Loser", Days: days(100, 0.5, 0.005, 30, 0.02)}, // $50 a day for $15 a day
			{ID: "3", Name: "NoCost", Days: days(50, 0, 0.02, 30, 0)},
		},
	}
}

func moveOf(out Output, source, kind string) *Move {
	for i := range out.Moves {
		if out.Moves[i].Source == source && out.Moves[i].Kind == kind {
			return &out.Moves[i]
		}
	}
	return nil
}

func TestSuggestRaisesTheWinnerPausesTheLoserAndSkipsWhatHasNoCost(t *testing.T) {
	out := Suggest(baseInput(), Defaults())
	raise := moveOf(out, "1", "raise")
	if raise == nil {
		t.Fatalf("no raise for the winner: %+v", out.Moves)
	}
	if raise.From != 350 || raise.To > 700 || raise.To <= 350 {
		t.Errorf("raise from %v to %v, want from 350 to at most 700 (2x)", raise.From, raise.To)
	}
	if raise.ChanceOfGain < 0.9 || raise.Evidence.Sales != 140 || raise.Evidence.Clicks != 2800 {
		t.Errorf("raise evidence %+v, chance %v", raise.Evidence, raise.ChanceOfGain)
	}
	if moveOf(out, "2", "pause") == nil && moveOf(out, "2", "cut") == nil {
		t.Errorf("the loser was neither paused nor cut: %+v", out.Moves)
	}
	if len(out.Skipped) != 1 || out.Skipped[0].Source != "3" {
		t.Errorf("skipped %+v, want only source 3 (no cost)", out.Skipped)
	}
	if out.Planned > out.Pool {
		t.Errorf("planned %v over the pool %v", out.Planned, out.Pool)
	}
}

func TestSuggestIsTheSameForTheSameInputAndSeed(t *testing.T) {
	a, _ := json.Marshal(Suggest(baseInput(), Defaults()))
	b, _ := json.Marshal(Suggest(baseInput(), Defaults()))
	if string(a) != string(b) {
		t.Fatalf("two runs differ:\n%s\n%s", a, b)
	}
	in := baseInput()
	in.Seed = "other"
	c := Suggest(in, Defaults())
	if reflect.DeepEqual(c.Seed, "test") {
		t.Fatal("the seed was not carried")
	}
}

func TestSuggestHoldsTheGuardrails(t *testing.T) {
	in := baseInput()
	in.Pool = 100000 // money is no limit: only the guardrails hold the winner back
	// A paused source that sold well in the earlier weeks.
	paused := days(100, 0.5, 0.06, 30, 0)
	for d := 21; d < 28; d++ {
		paused[d] = Day{}
	}
	in.Sources = append(in.Sources, Source{ID: "4", Name: "Paused", Days: paused})
	out := Suggest(in, Defaults())
	if m := moveOf(out, "1", "raise"); m == nil || m.To != 700 || m.Guardrail == "" {
		t.Errorf("winner: %+v, want raised to exactly 2x (700) with the guardrail named", m)
	}
	if m := moveOf(out, "4", "restart"); m == nil || m.To > 300 || m.To < 100 {
		t.Errorf("paused source: %+v, want a restart between $100 and $300", m)
	}
	for _, m := range out.Moves {
		if m.Kind == "raise" || m.Kind == "restart" || m.Kind == "keep" || m.Kind == "cut" {
			if m.To > 0 && m.To < 100 {
				t.Errorf("%s left at %v, under the $100 minimum", m.SourceName, m.To)
			}
		}
	}
}

func TestSuggestBlocksASegmentThatOnlyLoses(t *testing.T) {
	in := baseInput()
	in.Sources = in.Sources[:1]
	// 2800 clicks, 140 sales: one country takes 30% of the clicks and sells nothing.
	in.Sources[0].Dims = []Dimension{{Name: "country", Rows: []Row{
		{ID: "1", Name: "United States", Clicks: 1960, Sales: 140, Revenue: 4200},
		{ID: "2", Name: "Elsewhere", Clicks: 840, Bots: 300, Sales: 0},
	}}}
	out := Suggest(in, Defaults())
	m := moveOf(out, "1", "block")
	if m == nil || m.Segment != "Elsewhere" || m.Dimension != "country" || m.ChanceOfGain < 0.8 || m.ExpectedGain <= 5 {
		t.Fatalf("block: %+v, want Elsewhere blocked with a chance of at least 0.8 and a gain over $5", m)
	}
	if m.Evidence.Clicks != 840 || m.Evidence.BotShare != round3(300.0/840) {
		t.Errorf("evidence %+v", m.Evidence)
	}
	blocks := 0
	for _, mv := range out.Moves {
		if mv.Kind == "block" {
			blocks++
		}
	}
	if blocks > 2 {
		t.Errorf("%d blocks for one source, at most 2", blocks)
	}
}

func TestSuggestPicksAPageOnlyWhenTheLossIsSmall(t *testing.T) {
	in := baseInput()
	in.Sources = in.Sources[:1]
	in.Sources[0].Pages = []Row{
		{ID: "7", Name: "Page A", Clicks: 1400, Sales: 20},
		{ID: "8", Name: "Page B", Clicks: 1400, Sales: 120},
	}
	out := Suggest(in, Defaults())
	if m := moveOf(out, "1", "pick_page"); m == nil || m.Segment != "Page B" || m.ChanceOfGain < 0.99 || m.ExpectedGain <= 0 {
		t.Fatalf("pick: %+v, want Page B, with what it gains at this week's budget", m)
	}
	in.Sources[0].Pages = []Row{
		{ID: "7", Name: "Page A", Clicks: 1400, Sales: 69},
		{ID: "8", Name: "Page B", Clicks: 1400, Sales: 71},
	}
	out = Suggest(in, Defaults())
	if m := moveOf(out, "1", "split_test"); m == nil {
		t.Fatalf("no split_test for two pages that sell alike: %+v", out.Moves)
	}
}

func TestLagIsLearnedFromCohorts(t *testing.T) {
	in := Input{Days: 28, LagCohorts: 28}
	// Every sale arrives two days after its click.
	for k := 2; k < 28; k++ {
		for n := 0; n < 20; n++ {
			in.Lag = append(in.Lag, LagPair{Cohort: k, Lag: 2})
		}
	}
	l := learnLag(in, Defaults())
	// A development factor is held to 3 at most, so day 1 shows a third of day 2.
	if l.at(1) > 0.35 || l.at(0) > l.at(1) || l.at(2) < 0.99 {
		t.Errorf("F = %v, want at most a third by day 1 and nearly all by day 2", l.F[:4])
	}
	empty := learnLag(Input{Days: 28}, Defaults())
	if math.Abs(empty.at(0)-0.6/(0.6+0.4*(1-math.Exp(-30.0/4)))) > 1e-9 {
		t.Errorf("with no sales F(0) = %v, want the prior's", empty.at(0))
	}
}
