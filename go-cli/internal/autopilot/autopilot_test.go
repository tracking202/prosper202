package autopilot

import (
	"encoding/json"
	"fmt"
	"math"
	"reflect"
	"strings"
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

func mustSuggest(t *testing.T, in Input) Output {
	t.Helper()
	out, err := Suggest(in, Defaults())
	if err != nil {
		t.Fatal(err)
	}
	return out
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
	out := mustSuggest(t, baseInput())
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
	a, _ := json.Marshal(mustSuggest(t, baseInput()))
	b, _ := json.Marshal(mustSuggest(t, baseInput()))
	if string(a) != string(b) {
		t.Fatalf("two runs differ:\n%s\n%s", a, b)
	}
	in := baseInput()
	in.Seed = "other"
	c := mustSuggest(t, in)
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
	out := mustSuggest(t, in)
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
	out := mustSuggest(t, in)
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
	out := mustSuggest(t, in)
	if m := moveOf(out, "1", "pick_page"); m == nil || m.Segment != "Page B" || m.ChanceOfGain < 0.99 || m.ExpectedGain <= 0 {
		t.Fatalf("pick: %+v, want Page B, with what it gains at this week's budget", m)
	}
	in.Sources[0].Pages = []Row{
		{ID: "7", Name: "Page A", Clicks: 1400, Sales: 69},
		{ID: "8", Name: "Page B", Clicks: 1400, Sales: 71},
	}
	out = mustSuggest(t, in)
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

// weekly builds a source's days from its spend in each week, at cpc, with
// sales per click cr and $30 a sale.
func weekly(weekCost []float64, cpc, cr float64) []Day {
	var out []Day
	for _, wc := range weekCost {
		for d := 0; d < 7; d++ {
			c := wc / 7
			clicks := math.Round(c / cpc)
			s := math.Round(clicks * cr)
			out = append(out, Day{Clicks: clicks, Sales: s, Revenue: 30 * s, Cost: c})
		}
	}
	return out
}

func isBudget(m Move) bool {
	switch m.Kind {
	case "raise", "cut", "keep", "pause", "restart":
		return true
	}
	return false
}

func TestSuggestRaisesASmallWinnerToTheMinimumRatherThanPausingIt(t *testing.T) {
	in := Input{Days: 28, Step: 25, Seed: "e", Payout: 30, Pool: 1000}
	in.Sources = []Source{{ID: "1", Name: "SmallWinner", Days: weekly([]float64{45, 45, 45, 45}, 0.5, 0.05)}}
	out := mustSuggest(t, in)
	m := moveOf(out, "1", "raise")
	if m == nil || m.From != 45 || m.To != 100 || m.Guardrail == "" {
		t.Fatalf("small winner: %+v, want raised from $45 to the $100 minimum with the guardrail named (moves %+v)", m, out.Moves)
	}
}

// TestSuggestPlansWhatItMoves holds every plan to its pool and its minimum:
// the budgets it suggests add up to what it says it planned, within the pool,
// and none is live under $100. Keeping a source at last week's spend is the
// shape that broke both.
func TestSuggestPlansWhatItMoves(t *testing.T) {
	checked := 0
	for _, pool := range []float64{300, 400, 500, 600, 700} {
		for _, cr := range []float64{0.015, 0.02, 0.025, 0.03, 0.035, 0.04, 0.045, 0.06} {
			for _, b0 := range []float64{45, 90, 105, 110, 115, 120, 140, 160, 190} {
				in := Input{Days: 28, Step: 25, Seed: "e", Payout: 30, Pool: pool}
				in.Sources = []Source{{ID: "1", Name: "A", Days: weekly([]float64{b0, b0, b0, b0}, 0.5, cr)},
					{ID: "2", Name: "Big", Days: weekly([]float64{480, 480, 480, 480}, 0.5, 0.05)}}
				out := mustSuggest(t, in)
				total := 0.0
				for _, m := range out.Moves {
					if !isBudget(m) {
						continue
					}
					total += m.To
					if m.To > 0 && m.To < 100 {
						t.Errorf("pool %v cr %v b0 %v: %s left at %v, under the $100 minimum", pool, cr, b0, m.SourceName, m.To)
					}
				}
				if math.Abs(total-out.Planned) > 0.005 || out.Planned > out.Pool+1e-9 {
					t.Errorf("pool %v cr %v b0 %v: budgets add to %v, planned %v, pool %v", pool, cr, b0, total, out.Planned, out.Pool)
				}
				checked++
			}
		}
	}
	if checked != 360 {
		t.Fatalf("checked %d plans", checked)
	}
}

func TestSuggestKeepsASourceThatWouldMoveLessThanAStep(t *testing.T) {
	in := baseInput()
	in.Pool = 100000
	// A source whose model budget lands within a step of last week's spend is
	// kept where it is; one under the minimum is not kept there.
	found := false
	for _, b0 := range []float64{105, 110, 120, 140, 160, 200, 260} {
		for _, cr := range []float64{0.008, 0.009, 0.01, 0.011, 0.012, 0.014} {
			in := Input{Days: 28, Step: 25, Seed: "e", Payout: 30, Pool: 100000}
			in.Sources = []Source{{ID: "1", Name: "A", Days: weekly([]float64{b0, b0, b0, b0}, 0.5, cr)}}
			if m := moveOf(mustSuggest(t, in), "1", "keep"); m != nil {
				found = true
				if m.To != m.From || m.To < 100 {
					t.Errorf("keep %+v, want To = From at $100 or more", m)
				}
			}
		}
	}
	if !found {
		t.Fatal("no source was kept: the case is not exercised")
	}
}

func TestSuggestCapsAtTwiceASpendSummedFromCents(t *testing.T) {
	// Seven days of cents that make $300 a week, whose float sum is 299.99999999999994.
	cents := []float64{46.93, 49.86, 44.61, 46.97, 44.17, 30.06, 37.4}
	s := 0.0
	for _, c := range cents {
		s += c
	}
	if s >= 300 {
		t.Fatalf("the float sum is %v: the case is not exercised", s)
	}
	var ds []Day
	for w := 0; w < 4; w++ {
		for _, c := range cents {
			ds = append(ds, Day{Clicks: math.Round(c * 2), Sales: math.Round(c * 0.12), Revenue: 30 * math.Round(c*0.12), Cost: c})
		}
	}
	in := Input{Days: 28, Step: 25, Seed: "e", Payout: 30, Pool: 5000}
	in.Sources = []Source{{ID: "1", Name: "Three00", Days: ds}}
	if m := moveOf(mustSuggest(t, in), "1", "raise"); m == nil || m.From != 300 || m.To != 600 {
		t.Fatalf("raise %+v, want from $300 to $600", m)
	}
}

func TestASecondBidUpStartsWhereTheFirstEnds(t *testing.T) {
	in := Input{Days: 28, Step: 25, Seed: "e", Payout: 30, Pool: 2000}
	in.Sources = []Source{{ID: "1", Name: "A", Days: weekly([]float64{350, 350, 350, 350}, 0.5, 0.05),
		Dims: []Dimension{{Name: "country", Rows: []Row{{Name: "US", Clicks: 1400, Sales: 140}, {Name: "DE", Clicks: 1400, Sales: 70}}}}}}
	var ups []Move
	for _, m := range mustSuggest(t, in).Moves {
		if m.Kind == "bid_up" {
			ups = append(ups, m)
		}
	}
	if len(ups) != 2 {
		t.Fatalf("bid-ups %+v, want two steps on US", ups)
	}
	if ups[0].From != 1 || ups[1].From != ups[0].To || ups[1].To <= ups[1].From {
		t.Errorf("bid-ups %v→%v then %v→%v, want the second to start where the first ends", ups[0].From, ups[0].To, ups[1].From, ups[1].To)
	}
}

func TestSuggestMovesNothingElseOnASourceItPauses(t *testing.T) {
	in := Input{Days: 28, Step: 25, Seed: "e", Payout: 30}
	in.Sources = []Source{{ID: "1", Name: "Loser", Days: weekly([]float64{300, 300, 300, 300}, 0.5, 0.003),
		Dims:  []Dimension{{Name: "country", Rows: []Row{{Name: "US", Clicks: 1200, Sales: 7}, {Name: "DE", Clicks: 1200, Sales: 0}}}},
		Pages: []Row{{ID: "7", Name: "A", Clicks: 1200, Sales: 1}, {ID: "8", Name: "B", Clicks: 1200, Sales: 6}}},
		{ID: "2", Name: "Big", Days: weekly([]float64{480, 480, 480, 480}, 0.5, 0.05)}}
	out := mustSuggest(t, in)
	if moveOf(out, "1", "pause") == nil {
		t.Fatalf("the loser was not paused: %+v", out.Moves)
	}
	for _, m := range out.Moves {
		if m.Source == "1" && m.Kind != "pause" {
			t.Errorf("a paused source also got %s %s", m.Kind, m.Segment)
		}
	}
}

func TestSuggestSaysWhyItCouldNotValueASource(t *testing.T) {
	in := Input{Days: 28, Step: 25, Seed: "e"}
	in.Sources = []Source{{ID: "1", Name: "NoSales", Days: weekly([]float64{300, 300, 300, 300}, 0.5, 0)}}
	if out := mustSuggest(t, in); len(out.Skipped) != 1 || !strings.Contains(out.Skipped[0].Why, "no sale in the window") {
		t.Errorf("no sales: %+v", out.Skipped)
	}
	in.Sources[0].Days = weekly([]float64{300, 300, 300, 300}, 0.5, 0.05)
	for i := range in.Sources[0].Days {
		in.Sources[0].Days[i].Revenue = 0
	}
	if out := mustSuggest(t, in); len(out.Skipped) != 1 || !strings.Contains(out.Skipped[0].Why, "carry no revenue") {
		t.Errorf("sales without revenue: %+v", out.Skipped)
	}
	refunds := weekly([]float64{300, 300, 300, 300}, 0.5, 0.05)
	for i := range refunds {
		refunds[i].Revenue = -10
	}
	in.Sources = []Source{{ID: "1", Name: "Refunds", Days: refunds}, {ID: "2", Name: "Good", Days: weekly([]float64{300, 300, 300, 300}, 0.5, 0.05)}}
	out := mustSuggest(t, in)
	if len(out.Skipped) != 1 || out.Skipped[0].Source != "1" || !strings.Contains(out.Skipped[0].Why, "refunds outweigh its revenue") {
		t.Errorf("refunds: %+v", out.Skipped)
	}
}

func TestSuggestRefusesWhatItCannotPlan(t *testing.T) {
	cases := map[string]func(*Input){
		"no days":            func(in *Input) { in.Days = 0 },
		"not whole weeks":    func(in *Input) { in.Days = 30 },
		"a short source":     func(in *Input) { in.Sources[0].Days = in.Sources[0].Days[:21] },
		"no step":            func(in *Input) { in.Step = 0 },
		"a step over $100":   func(in *Input) { in.Step = 400 },
		"a negative read":    func(in *Input) { in.ReadAge = -1 },
		"a read age not a #": func(in *Input) { in.ReadAge = math.NaN() },
		"a pool under $100":  func(in *Input) { in.Pool = 50 },
	}
	for name, mutate := range cases {
		in := baseInput()
		mutate(&in)
		if _, err := Suggest(in, Defaults()); err == nil {
			t.Errorf("%s: no error", name)
		}
	}
	in := baseInput()
	in.Step = 100
	if _, err := Suggest(in, Defaults()); err != nil {
		t.Errorf("a $100 step: %v", err)
	}
	in = baseInput()
	in.Pool = 100
	if _, err := Suggest(in, Defaults()); err != nil {
		t.Errorf("a $100 pool: %v", err)
	}
}

func TestSuggestWithNoSourcesAnswersEmptyLists(t *testing.T) {
	in := baseInput()
	in.Sources = nil
	b, err := json.Marshal(mustSuggest(t, in))
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{`"moves":[]`, `"skipped":[]`} {
		if !strings.Contains(string(b), want) {
			t.Errorf("%s has no %s", b, want)
		}
	}
}

func TestLateSalesAreReadAtTheirAgeAndTheCurveRunsToItsEnd(t *testing.T) {
	l := lagModel{F: []float64{0.5, 0.7, 0.9, 1}}
	for _, c := range []struct{ age, want float64 }{{-1, 0.5}, {0, 0.5}, {0.5, 0.6}, {1.25, 0.75}, {2.5, 0.95}, {3, 1}, {9, 1}} {
		if got := l.at(c.age); math.Abs(got-c.want) > 1e-12 {
			t.Errorf("at(%v) = %v, want %v", c.age, got, c.want)
		}
	}
	in := baseInput()
	in.ReadAge = 0.75
	if a := ageOf(in, in.Days-1); a != 0.75 {
		t.Errorf("the last day's age is %v, want the read age", a)
	}
	if a := ageOf(in, 0); a != 27.75 {
		t.Errorf("the first day's age is %v, want 27.75", a)
	}
	out := mustSuggest(t, in)
	landed := out.Learned.SalesLanded
	if len(landed) != Defaults().LagMaxAge+1 || landed[len(landed)-1] != 1 {
		t.Errorf("share landed %v: want one entry a day to day %d, ending at 1", landed, Defaults().LagMaxAge)
	}
}

func TestTheCapIsAWholeNumberOfStepsWhenTheDivisionFallsShort(t *testing.T) {
	// 2 × $82.82 is 164 steps of $1.01, and 165.64 / 1.01 is 163.99999999999997 in floats.
	in := Input{Days: 28, Step: 1.01, Seed: "e", Payout: 30, Pool: 5000}
	in.Sources = []Source{{ID: "1", Name: "Winner", Days: weekly([]float64{82.82, 82.82, 82.82, 82.82}, 0.5, 0.05)}}
	if m := moveOf(mustSuggest(t, in), "1", "raise"); m == nil || m.From != 82.82 || m.To != 165.64 {
		t.Fatalf("raise %+v, want from $82.82 to $165.64", m)
	}
}

// A skipped source keeps spending its own budget, so the default pool is last week's spend on the sources the plan moves.
func TestThePoolHoldsOnlyWhatThePlanMoves(t *testing.T) {
	refunds := weekly([]float64{300, 300, 300, 300}, 0.5, 0.05)
	for i := range refunds {
		refunds[i].Revenue = -10
	}
	in := Input{Days: 28, Step: 25, Seed: "e", Sources: []Source{
		{ID: "1", Name: "Refunds", Days: refunds},
		{ID: "2", Name: "Good", Days: weekly([]float64{300, 300, 300, 300}, 0.5, 0.05)},
	}}
	out := mustSuggest(t, in)
	if len(out.Skipped) != 1 || out.Skipped[0].Source != "1" {
		t.Fatalf("skipped %+v, want source 1", out.Skipped)
	}
	if out.Pool != 300 || out.Planned > 300 {
		t.Errorf("pool %v, planned %v: want a pool of the planned source's $300, not the skipped source's too", out.Pool, out.Planned)
	}
}

// A pick compares the two busiest pages; a third page keeps its traffic and is not counted as moved.
func TestAPickMovesOnlyThePagesItCompared(t *testing.T) {
	in := baseInput()
	in.Sources = in.Sources[:1]
	two := []Row{{ID: "7", Name: "Page A", Clicks: 1400, Sales: 20}, {ID: "8", Name: "Page B", Clicks: 1400, Sales: 120}}
	in.Sources[0].Pages = two
	m2 := moveOf(mustSuggest(t, in), "1", "pick_page")
	in.Sources[0].Pages = append(append([]Row{}, two...), Row{ID: "9", Name: "Page C", Clicks: 1200, Sales: 100})
	m3 := moveOf(mustSuggest(t, in), "1", "pick_page")
	if m2 == nil || m3 == nil {
		t.Fatalf("picks: two pages %+v, three pages %+v", m2, m3)
	}
	if !strings.Contains(m2.Reason, "send all of its") || m2.From != 0.5 || m2.To != 1 {
		t.Errorf("two pages: %q from %v to %v", m2.Reason, m2.From, m2.To)
	}
	if m3.Segment != "Page B" || strings.Contains(m3.Reason, "send all of its") || !strings.Contains(m3.Reason, "send Page A's landing-page traffic to Page B") ||
		!strings.Contains(m3.Reason, "the other 1 were not compared") || m3.From != 0.35 || m3.To != 0.7 {
		t.Errorf("three pages: %q from %v to %v, want Page A's traffic to Page B, 0.35 to 0.7", m3.Reason, m3.From, m3.To)
	}
	if m3.ExpectedGain <= 0 || m3.ExpectedGain > m2.ExpectedGain*0.75 {
		t.Errorf("gain with a third page %v, without %v: want about 0.7 of it", m3.ExpectedGain, m2.ExpectedGain)
	}
}

// profitableSets are accounts whose every source is clearly profitable: on
// the default pool (last week's spend) none of them may be paused, or cut for
// another source's sake.
func profitableSets() map[string][]Source {
	return map[string][]Source{
		"big and small": {
			{ID: "1", Name: "Big", Days: weekly([]float64{700, 700, 700, 700}, 0.5, 0.05)},
			{ID: "2", Name: "Small", Days: weekly([]float64{140, 140, 140, 140}, 0.5, 0.02)},
		},
		"three": {
			{ID: "1", Name: "A", Days: weekly([]float64{500, 500, 500, 500}, 0.5, 0.06)},
			{ID: "2", Name: "B", Days: weekly([]float64{210, 210, 210, 210}, 0.5, 0.045)},
			{ID: "3", Name: "C", Days: weekly([]float64{140, 140, 140, 140}, 0.5, 0.03)},
		},
	}
}

func TestTheDefaultPoolNeverPausesOrCutsAProfitableSourceToFeedAnother(t *testing.T) {
	for name, sources := range profitableSets() {
		for _, seed := range []string{"a", "b", "c"} {
			in := Input{Days: 28, Step: 25, Seed: seed, Payout: 30, Sources: sources}
			out := mustSuggest(t, in)
			for _, m := range out.Moves {
				if m.Kind == "pause" {
					t.Errorf("%s seed %s: paused %s (%v→%v, roi %v): %s", name, seed, m.SourceName, m.From, m.To, m.ROI, m.Reason)
				}
				if m.Kind == "cut" && (m.ExpectedGain <= 0 || m.ChanceOfGain < 0.5 || len(m.PairedWith) > 0) {
					t.Errorf("%s seed %s: cut %s %v→%v for another source (gain %v, chance %v): %s", name, seed, m.SourceName, m.From, m.To, m.ExpectedGain, m.ChanceOfGain, m.Reason)
				}
			}
		}
	}
}

// TestACutSaysWhatItIs holds every cut and pause, on any pool, to one of two
// shapes: it gains on its own (its chance and gain say so, its reason is the
// source's ROI), or it loses on its own and is made for the pool's sake — to
// fit a budget under last week's spend, or to pay for a raise, which it names,
// with the pair's chance and gain when nothing else forces it.
func TestACutSaysWhatItIs(t *testing.T) {
	names := map[string]string{"1": "A", "2": "B", "3": "C"}
	checked, paired := 0, 0
	for _, pool := range []float64{0, 100, 400, 600, 850, 1200} {
		for _, crB := range []float64{0.004, 0.012, 0.018, 0.03} {
			for _, bC := range []float64{45, 140, 300} {
				for _, seed := range []string{"a", "b"} {
					in := Input{Days: 28, Step: 25, Seed: seed, Payout: 30, Pool: pool, Sources: []Source{
						{ID: "1", Name: "A", Days: weekly([]float64{500, 500, 500, 500}, 0.5, 0.06)},
						{ID: "2", Name: "B", Days: weekly([]float64{210, 210, 210, 210}, 0.5, crB)},
						{ID: "3", Name: "C", Days: weekly([]float64{bC, bC, bC, bC}, 0.5, 0.03)},
					}}
					out := mustSuggest(t, in)
					for _, m := range out.Moves {
						if m.Kind != "cut" && m.Kind != "pause" {
							continue
						}
						checked++
						where := func(f string, a ...interface{}) {
							t.Errorf("pool %v crB %v C %v seed %s, %s %s %v→%v (chance %v, gain %v, paired %v): "+f+"\n  %s",
								append([]interface{}{pool, crB, bC, seed, m.Kind, m.SourceName, m.From, m.To, m.ChanceOfGain, m.ExpectedGain, m.PairedWith}, append(a, m.Reason)...)...)
						}
						forPool := strings.Contains(m.Reason, "weekly budget")
						if strings.Contains(m.Reason, "needs to run") {
							if m.Kind != "pause" || m.From >= 100 {
								where("only a source that ran under $100 is paused for the minimum")
							}
							continue
						}
						if !forPool {
							if m.ExpectedGain <= 0 || m.ChanceOfGain < 0.5 || len(m.PairedWith) > 0 {
								where("a cut for its own sake must gain on its own")
							}
							if m.Kind == "pause" && m.ROI >= 0 {
								where("a pause of a source that makes money must say what it is for")
							}
							continue
						}
						for _, id := range m.PairedWith {
							paired++
							if !strings.Contains(m.Reason, names[id]) || !strings.Contains(m.Reason, "together") {
								where("the reason must name the raise %s it pays for and say to make them together", names[id])
							}
						}
						if pool == 0 && crB == 0.03 && bC >= 140 {
							where("on the default pool, A, B and C all make money with high probability")
						}
						if (len(m.PairedWith) > 0) != (m.PairChanceOfGain != nil && m.PairExpectedGain != nil) {
							where("the pair's figures come with paired_with and only with it")
						}
						if m.ExpectedGain > 0 {
							where("chance_of_gain and expected_weekly_gain are the cut's own, and it loses on its own")
						}
						if out.Pool >= spend(in) && (len(m.PairedWith) == 0 || *m.PairExpectedGain <= 0 || *m.PairChanceOfGain < Defaults().ChangeConf) {
							where("a reallocation within the pool must gain with its raise")
						}
						if strings.Contains(m.Reason, "chance it loses money") {
							where("a cut for the pool's sake must not read as a loser's")
						}
					}
				}
			}
		}
	}
	if checked < 20 || paired < 5 {
		t.Fatalf("checked %d cuts, %d paired: the cases are not exercised", checked, paired)
	}
}

func spend(in Input) float64 {
	s := 0.0
	for _, src := range in.Sources {
		for _, d := range src.Days[len(src.Days)-7:] {
			s += d.Cost
		}
	}
	return s
}

// TestASmallUncertainSourceIsPausedForTheMinimumAndSaysSo: a source that ran
// under $100 and that the model is not sure enough of to raise is paused for
// the minimum, and says so; on the default pool nothing but a keep at last
// week's spend is live under $100, and nothing that makes money is paused or
// cut without saying what for.
func TestASmallUncertainSourceIsPausedForTheMinimumAndSaysSo(t *testing.T) {
	minimum := 0
	for _, pool := range []float64{0, 1000} {
		for _, b0 := range []float64{45, 90, 120} {
			for _, perWeek := range []int{1, 2, 3, 4, 6} {
				for _, withBig := range []bool{false, true} {
					in := Input{Days: 28, Step: 25, Seed: "a", Payout: 30, Pool: pool,
						Sources: []Source{{ID: "1", Name: "Small", Days: sparse(b0, perWeek)}}}
					if withBig {
						// Big at its cap already: it has no room to take Small's money.
						in.Sources = append(in.Sources, Source{ID: "2", Name: "Big", Days: weekly([]float64{200, 200, 200, 600}, 0.5, 0.05)})
					}
					for _, m := range mustSuggest(t, in).Moves {
						if !isBudget(m) {
							continue
						}
						what := func(f string) {
							t.Errorf("pool %v b0 %v sales %v big %v: %s %s %v→%v roi %v: %s\n  %s", pool, b0, perWeek, withBig, m.Kind, m.SourceName, m.From, m.To, m.ROI, f, m.Reason)
						}
						if pool == 0 && m.To > 0 && m.To < 100 && !(m.Kind == "keep" && m.To == m.From) {
							what("only a keep at last week's spend may be under $100")
						}
						if (m.Kind == "pause" || m.Kind == "cut") && m.ROI > 0 && len(m.PairedWith) == 0 &&
							!strings.Contains(m.Reason, "weekly budget") && !strings.Contains(m.Reason, "needs to run") {
							what("a cut of a source that makes money must say what it is for")
						}
						if strings.Contains(m.Reason, "needs to run") {
							minimum++
						}
					}
				}
			}
		}
	}
	if minimum == 0 {
		t.Fatal("no source was paused for the minimum: the case is not exercised")
	}
}

// sparse is four weeks of b0 a week at $0.50 a click with perWeek $30 sales a week.
func sparse(b0 float64, perWeek int) []Day {
	out := make([]Day, 28)
	for d := range out {
		out[d] = Day{Clicks: math.Round(b0 / 7 / 0.5), Cost: b0 / 7}
		if d%7 < perWeek {
			out[d].Sales, out[d].Revenue = 1, 30
		}
	}
	return out
}

// TestASmallWinnerIsRaisedOutOfAPoolAboveLastWeek: a pool above last week's
// spend has room for a small profitable source's $100 minimum, so it is raised
// there rather than paused for the minimum with the pool left idle.
func TestASmallWinnerIsRaisedOutOfAPoolAboveLastWeek(t *testing.T) {
	for _, pool := range []float64{600, 700, 900} {
		in := Input{Days: 28, Step: 25, Seed: "a", Payout: 30, Pool: pool, Sources: []Source{
			{ID: "1", Name: "A", Days: weekly([]float64{500, 500, 500, 500}, 0.5, 0.06)},
			{ID: "2", Name: "B", Days: weekly([]float64{60, 60, 60, 60}, 0.5, 0.03)},
		}}
		out := mustSuggest(t, in)
		if m := moveOf(out, "2", "raise"); m == nil || m.To != 100 {
			t.Errorf("pool %v: B %+v, want raised to the $100 minimum (moves %+v)", pool, m, out.Moves)
		}
		if out.Pool-out.Planned >= 25 && moveOf(out, "1", "raise") != nil && moveOf(out, "1", "raise").Guardrail == "" {
			t.Errorf("pool %v: planned %v, leaving a step or more idle while A could take it", pool, out.Planned)
		}
	}
}

// TestACutPaysForARaiseOnlyWhenThePairGains sweeps a big source beside a
// small one across pools near last week's spend: a cut or pause paired with
// a raise is suggested only when the two together gain with high probability,
// and a small source the model is sure of is never paused to feed the big one.
func TestACutPaysForARaiseOnlyWhenThePairGains(t *testing.T) {
	conf := Defaults().ChangeConf
	paired := 0
	for _, pool := range []float64{540, 560, 580, 600, 620, 660} {
		for _, acr := range []float64{0.012, 0.016, 0.02, 0.03, 0.06} {
			for _, bsp := range []float64{30, 60, 90} {
				for _, bcr := range []float64{0.03, 0.05, 0.08} {
					for _, seed := range []string{"a", "b"} {
						in := Input{Days: 28, Step: 25, Seed: seed, Payout: 30, Pool: pool, Sources: []Source{
							{ID: "1", Name: "A", Days: weekly([]float64{500, 500, 500, 500}, 0.5, acr)},
							{ID: "2", Name: "B", Days: weekly([]float64{bsp, bsp, bsp, bsp}, 0.5, bcr)},
						}}
						for _, m := range mustSuggest(t, in).Moves {
							if len(m.PairedWith) > 0 {
								paired++
								if *m.PairChanceOfGain < conf || *m.PairExpectedGain <= 0 {
									t.Errorf("pool %v acr %v B $%v cr %v seed %s: %s %s %v→%v paired %v at %v chance, %v a week: %s",
										pool, acr, bsp, bcr, seed, m.Kind, m.SourceName, m.From, m.To, m.PairedWith, *m.PairChanceOfGain, *m.PairExpectedGain, m.Reason)
								}
							}
							if m.To == 0 && m.ROI > 0.5 && !strings.Contains(m.Reason, "keep within") && !strings.Contains(m.Reason, "needs to run") {
								t.Errorf("pool %v acr %v B $%v cr %v seed %s: %s paused at %v ROI: %s", pool, acr, bsp, bcr, seed, m.SourceName, m.ROI, m.Reason)
							}
						}
					}
				}
			}
		}
	}
	t.Logf("%d paired moves", paired)
}

// ownLossUnpaired reports each cut or pause that loses money on its own with
// no raise named, on a pool that holds last week's spend: such a source keeps
// its week instead.
func ownLossUnpaired(t *testing.T, label string, in Input) {
	t.Helper()
	out := mustSuggest(t, in)
	for _, m := range out.Moves {
		if (m.Kind == "raise" || m.Kind == "cut" || m.Kind == "restart") && m.To > 0 && m.To < 100 && m.To != m.From {
			t.Errorf("%s: %s %s %v→%v is a new budget under $100: %s", label, m.Kind, m.SourceName, m.From, m.To, m.Reason)
		}
		if (m.Kind == "raise" || m.Kind == "cut" || m.Kind == "restart") && m.To > 0 && m.To != 100 {
			// The grid runs from last week, or from the minimum for a
			// source that ran under it.
			if k := (m.To - math.Max(m.From, 100)) / in.Step; math.Abs(k-math.Round(k)) > 1e-6 {
				t.Errorf("%s: %s %s %v→%v is off the $%v step grid: %s", label, m.Kind, m.SourceName, m.From, m.To, in.Step, m.Reason)
			}
		}
	}
	if out.Pool < spend(in)-1e-6 {
		return
	}
	for _, m := range out.Moves {
		if (m.Kind == "cut" || m.Kind == "pause") && m.ExpectedGain <= 0 && len(m.PairedWith) == 0 && !strings.Contains(m.Reason, "needs to run") {
			t.Errorf("%s: %s %s %v→%v loses %v a week on its own, unpaired, on a pool of %v holding last week's %v: %s",
				label, m.Kind, m.SourceName, m.From, m.To, m.ExpectedGain, out.Pool, spend(in), m.Reason)
		}
	}
}

// A raise of a source that ran under $100 can be given back down to what it
// ran at, so the cut that would fund it is not made.
func TestACutIsNotMadeForARaiseThatCanGiveItsMoneyBack(t *testing.T) {
	src := func(a, acr, b, bcr, c, ccr float64) []Source {
		return []Source{
			{ID: "1", Name: "A", Days: weekly([]float64{a, a, a, a}, 0.5, acr)},
			{ID: "2", Name: "B", Days: weekly([]float64{b, b, b, b}, 0.5, bcr)},
			{ID: "3", Name: "C", Days: weekly([]float64{c, c, c, c}, 0.5, ccr)},
		}
	}
	for name, s := range map[string][]Source{
		"B cut for C":        src(300, 0.02, 210, 0.014, 90, 0.03),
		"B paused (cr .016)": src(900, 0.03, 210, 0.016, 60, 0.03),
		"B paused (cr .02)":  src(900, 0.03, 210, 0.02, 60, 0.03),
	} {
		ownLossUnpaired(t, name, Input{Days: 28, Step: 25, Seed: "a", Payout: 30, Sources: s})
	}
}

// TestNoUnpairedOwnLossCutOnAPoolThatHoldsLastWeek: on a pool of at least
// last week's spend a source is cut at its own loss only to pay for a raise
// it names, with a source under $100 among them.
func TestNoUnpairedOwnLossCutOnAPoolThatHoldsLastWeek(t *testing.T) {
	for _, a := range []float64{300, 900} {
		for _, b := range []float64{120, 210} {
			for _, bcr := range []float64{0.012, 0.014, 0.016, 0.02} {
				for _, c := range []float64{45, 60, 90, 140} {
					for _, mult := range []float64{0, 1, 1.2, 1.5} {
						for _, seed := range []string{"a", "b"} {
							in := Input{Days: 28, Step: 25, Seed: seed, Payout: 30, Sources: []Source{
								{ID: "1", Name: "A", Days: weekly([]float64{a, a, a, a}, 0.5, 0.03)},
								{ID: "2", Name: "B", Days: weekly([]float64{b, b, b, b}, 0.5, bcr)},
								{ID: "3", Name: "C", Days: weekly([]float64{c, c, c, c}, 0.5, 0.03)},
							}}
							in.Pool = math.Ceil(mult * spend(in))
							ownLossUnpaired(t, fmt.Sprintf("A %v B %v cr %v C %v pool x%v seed %s", a, b, bcr, c, mult, seed), in)
						}
					}
				}
			}
		}
	}
}

// A restart gives its money back, down to not restarting, before a cut at
// a source's own loss pays for it; on the default pool too.
func TestARestartIsNotFundedByAnUnpairedCut(t *testing.T) {
	steady := func(id, name string) Source {
		return Source{ID: id, Name: name, Days: weekly([]float64{210, 210, 210, 210}, 0.5, 0.016)}
	}
	for _, seed := range []string{"2776", "a", "b"} {
		paused := Source{ID: "1", Name: "A", Days: weekly([]float64{900, 900, 900, 0}, 0.5, 0.02)}
		ownLossUnpaired(t, "two steady, seed "+seed, Input{Days: 28, Step: 25, Seed: seed, Payout: 30,
			Sources: []Source{paused, steady("2", "B"), steady("3", "C")}})
		ownLossUnpaired(t, "one steady, seed "+seed, Input{Days: 28, Step: 25, Seed: seed, Payout: 30,
			Sources: []Source{paused, steady("2", "B")}})
	}
}

// threeSources is A and C at cr 0.03 beside B, which ran $200 a week for three
// weeks and nothing last week; the pool is mult × last week's spend.
func threeSources(a, acr, c, mult float64, bDays []Day) Input {
	in := Input{Days: 28, Step: 25, Seed: "a", Payout: 30, Sources: []Source{
		{ID: "1", Name: "A", Days: weekly([]float64{a, a, a, a}, 0.5, acr)},
		{ID: "3", Name: "C", Days: weekly([]float64{c, c, c, c}, 0.5, 0.03)},
		{ID: "2", Name: "B", Days: bDays},
	}}
	in.Pool = math.Ceil(mult * spend(in))
	return in
}

func pausedLastWeek(cr float64) []Day {
	return append(weekly([]float64{200, 200, 200}, 0.5, cr), make([]Day, 7)...)
}

// Under a budget below last week's spend, the plan's other branches each
// decide one move; each case below is one of them.
func TestTheBudgetBranchesEachDecideTheirMove(t *testing.T) {
	// C ($90, sure of at $100) paused by a budget under last week's spend
	// says it is the budget's, not that the model is unsure of it.
	in := threeSources(300, 0.03, 90, 0.8, pausedLastWeek(0.012))
	if m := moveOf(mustSuggest(t, in), "3", "pause"); m == nil || !strings.Contains(m.Reason, "weekly budget") || strings.Contains(m.Reason, "not sure") {
		t.Errorf("C: %+v, want paused for the weekly budget", m)
	}
	// At 0.9× last week's spend the rounds leave under $100 for C, and its
	// jump to the minimum is funded out of A's least-earning steps.
	in = threeSources(300, 0.03, 90, 0.9, pausedLastWeek(0.012))
	if m := moveOf(mustSuggest(t, in), "3", "raise"); m == nil || m.To != 100 {
		t.Errorf("C: %+v, want raised to $100 out of A's steps", m)
	}
	// C, within a step of last week, keeps $140: the difference comes out of
	// a raise rather than a cut of $15.
	in = threeSources(500, 0.02, 140, 0.8, pausedLastWeek(0.03))
	out := mustSuggest(t, in)
	if m := moveOf(out, "3", "keep"); m == nil || m.To != 140 {
		t.Errorf("C: %+v, want kept at $140 (moves %+v)", m, out.Moves)
	}
}

// With no room above last week's spend, a source the plan would raise if it
// could says so; with room, it is raised instead.
func TestAKeepSaysWhenALargerBudgetWouldRaiseIt(t *testing.T) {
	for _, mult := range []float64{0, 1} {
		in := threeSources(300, 0.02, 60, mult, weekly([]float64{210, 210, 210, 210}, 0.5, 0.012))
		m := moveOf(mustSuggest(t, in), "1", "keep")
		if m == nil || !strings.HasSuffix(m.Reason, "a larger weekly budget would let the plan raise it") {
			t.Errorf("pool x%v: A %+v, want kept with the larger-budget hint", mult, m)
		}
	}
}
