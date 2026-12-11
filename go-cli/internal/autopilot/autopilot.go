// Package autopilot suggests next week's budget, targeting and landing-page
// moves per traffic source account from what Prosper202's reports show. It
// is the reference optimizer (Beat the AI's autopilot.js, autopilot-1.0)
// fed with report data instead of the game's observer:
//
//   - late sales: chain-ladder development factors learned from the
//     conversion ledger's click and sale times, pooled with a generic prior
//   - value per click: a Gamma-Poisson posterior per source with an
//     empirical-Bayes prior pooled across sources, older weeks discounted
//   - price curve: cost per click against weekly spend, a power law whose
//     exponent is shrunk toward a shared one and a generic prior
//   - segments: each shrunk toward its source, spread learned per
//     dimension; a change is suggested only when Monte Carlo says it raises
//     expected profit with high probability
//   - landing pages: the Bayesian expected-loss stopping rule
//   - budget: greedy equal-marginal-return allocation over posterior
//     samples, within guardrails on growth and restarts
//
// It reads nothing itself and calls nothing: Suggest is a pure function of
// its Input, and the same Input (seed included) gives the same Output.
package autopilot

import (
	"errors"
	"fmt"
	"math"
	"sort"
)

// Version names the model; it is part of the seed, as AP_VERSION is.
const Version = "autopilot-1.0"

// Config holds the reference optimizer's generic defaults (DEFAULTS).
type Config struct {
	Samples    int
	Forget     float64 // a week-old click counts this much as this week's
	LagP0      float64 // before data: share of sales on the click day
	LagMean    float64 // and the mean delay, in days, of the rest
	LagMaxAge  int     // days after which a cohort is taken as complete
	LagWeight  float64 // the prior is worth this many sales
	RoasMean   float64 // before data a paid source returns this per dollar
	RoasCV     float64
	RoasWeight float64 // dollars of spend the prior is worth
	RoasPseudo float64 // sources' worth of spread
	ElMean     float64 // cost per click grows like spend^θ
	ElSD       float64
	ElSpread   float64
	ElNoise    float64
	SegDef     float64 // how much segments differ from their source (log sd)
	SegMin     float64
	SegMax     float64
	SegWeight  float64
	LPSpread   float64 // landing pages rarely change conversion by more than this
	BotPrior   float64 // clicks of weight for a segment's bot share prior
	Dispersion float64 // prior overdispersion of daily sales
	MaxUp      float64 // guardrail: at most this many times last week's budget
	Restart    float64 // guardrail: a paused source restarts at most at this
	MinLive    float64 // smallest weekly budget worth running
	ChangeConf float64 // a segment change needs this chance of helping
	MinGain    float64 // and at least this expected weekly gain
	MaxBlocks  int     // segment changes per source per week
	MaxBoosts  int
	LPLoss     float64   // stop a split test once picking wrong costs under this share of sales
	UpLevels   []float64 // a bid-up multiplies a segment's spend by these
	PayoutK    float64   // sales of weight pulling a source's value per sale to the account's
}

// Defaults are the reference optimizer's, with its guardrails.
func Defaults() Config {
	return Config{
		Samples: 300, Forget: 0.8,
		LagP0: 0.6, LagMean: 4, LagMaxAge: 30, LagWeight: 8,
		RoasMean: 0.9, RoasCV: 0.5, RoasWeight: 600, RoasPseudo: 4,
		ElMean: 0.35, ElSD: 0.15, ElSpread: 0.15, ElNoise: 0.08,
		SegDef: 0.4, SegMin: 0.12, SegMax: 1.0, SegWeight: 20,
		LPSpread: 0.3, BotPrior: 20, Dispersion: 1.5,
		MaxUp: 2, Restart: 300, MinLive: 100,
		ChangeConf: 0.8, MinGain: 5, MaxBlocks: 2, MaxBoosts: 2,
		LPLoss: 0.01, UpLevels: []float64{1, 1.5, 2}, PayoutK: 5,
	}
}

// Day is one source's figures for one day, by click day.
type Day struct {
	Clicks  float64
	Bots    float64 // clicks filtered as bots
	Sales   float64
	Revenue float64
	Cost    float64
}

// Row is one segment of a breakdown (a country, a device type, an hour).
type Row struct {
	ID      string
	Name    string
	Clicks  float64
	Bots    float64
	Sales   float64
	Revenue float64
	Cost    float64
	Other   bool // the rows a breakdown did not list, summed: never a candidate
}

// Dimension is one breakdown of a source over the window.
type Dimension struct {
	Name string // as the input names it (country, hour, ...)
	Rows []Row
}

// Source is one traffic source account over the window.
type Source struct {
	ID    string
	Name  string
	Days  []Day // Input.Days of them, oldest first
	Dims  []Dimension
	Pages []Row // its landing pages, most clicks first
}

// LagPair is one sale, in the account's calendar days: Cohort is how many
// days before the window's last day its click's day was, Lag how many days
// after the click's day the sale's day was.
type LagPair struct{ Cohort, Lag int }

// Input is everything Suggest reads.
type Input struct {
	Days       int // the window, a whole number of weeks, ending at the last whole day
	Sources    []Source
	Lag        []LagPair
	LagCohorts int     // cohorts 0..LagCohorts-1 hold every sale of their clicks
	ReadAge    float64 // days from the end of the window's last day to when its sales were read
	Pool       float64 // the weekly budget to share; 0 keeps last week's total
	Step       float64
	Payout     float64 // value of a sale; 0 learns it from revenue per sale
	Seed       string
}

// Move is one suggestion.
type Move struct {
	Source       string   `json:"source_id"`
	SourceName   string   `json:"source"`
	Kind         string   `json:"kind"`  // raise, cut, keep, pause, restart, block, bid_up, pick_page, split_test
	Where        string   `json:"where"` // ad_platform or prosper202_or_ad_platform
	Dimension    string   `json:"dimension,omitempty"`
	Segment      string   `json:"segment,omitempty"`
	From         float64  `json:"from"`
	To           float64  `json:"to"`
	ChanceOfGain float64  `json:"chance_of_gain"`
	ExpectedGain float64  `json:"expected_weekly_gain"`
	ROI          float64  `json:"roi"`
	Evidence     Evidence `json:"evidence"`
	Reason       string   `json:"reason"`
	Guardrail    string   `json:"guardrail,omitempty"`
	// PairedWith names the sources whose raise a cut or pause pays for: the
	// cut loses money on its own and is to be made only together with them.
	// ChanceOfGain and ExpectedGain stay this move's own, as on every move;
	// the Pair figures are this cut with its share of those raises.
	PairedWith       []string `json:"paired_with,omitempty"`
	PairChanceOfGain *float64 `json:"pair_chance_of_gain,omitempty"`
	PairExpectedGain *float64 `json:"pair_expected_weekly_gain,omitempty"`
}

// Evidence is what a move rests on, in the window.
type Evidence struct {
	Clicks   float64 `json:"clicks"`
	Sales    float64 `json:"sales"`
	Cost     float64 `json:"cost"`
	Revenue  float64 `json:"revenue"`
	BotShare float64 `json:"bot_share"`
}

// Learned is the account-wide model, so a reviewer can see it, not just the moves.
type Learned struct {
	SameDayShare         float64   `json:"same_day_sale_share"`
	SalesLanded          []float64 `json:"share_of_sales_landed_by_day"` // index a: share of a click day's sales in by the end of the a-th day after it
	LagEvidence          float64   `json:"lag_evidence_sales"`
	LagMostlyPrior       bool      `json:"lag_mostly_prior"`
	Theta                float64   `json:"price_elasticity"`
	PriceRisePerDoubling float64   `json:"cpc_rise_per_spend_doubling"`
	ROASCentre           float64   `json:"roas_centre"`
	Dispersion           float64   `json:"daily_sales_dispersion"`
	Payout               float64   `json:"value_per_sale"`
}

// Skipped is a source the model could not plan: why, with its figures.
type Skipped struct {
	Source     string   `json:"source_id"`
	SourceName string   `json:"source"`
	Why        string   `json:"why"`
	Evidence   Evidence `json:"evidence"`
}

// Output is Suggest's answer.
type Output struct {
	Moves   []Move    `json:"moves"`
	Skipped []Skipped `json:"skipped"`
	Learned Learned   `json:"learned"`
	Pool    float64   `json:"weekly_pool"`
	Planned float64   `json:"weekly_planned"`
	Seed    string    `json:"seed"`
}

func sum(a []float64) float64 {
	s := 0.0
	for _, x := range a {
		s += x
	}
	return s
}

func mean(a []float64) float64 {
	if len(a) == 0 {
		return 0
	}
	return sum(a) / float64(len(a))
}

func clamp(x, lo, hi float64) float64 { return math.Max(lo, math.Min(hi, x)) }

/* ---------- late sales ---------- */

type lagModel struct {
	F        []float64 // F[a]: share of a click day's sales in by the end of the a-th day after it; F[A] = 1
	evidence float64
}

// at is F at a fractional age, in days after the end of the click's day.
func (l lagModel) at(age float64) float64 {
	A := len(l.F) - 1
	if age >= float64(A) {
		return 1
	}
	if age <= 0 {
		return l.F[0]
	}
	a := int(age)
	return l.F[a] + (age-float64(a))*(l.F[a+1]-l.F[a])
}

// ageOf is how long after the end of window day d its sales were read.
func ageOf(in Input, d int) float64 { return float64(in.Days-1-d) + in.ReadAge }

// learnLag is learnLag() pooled across sources: the ledger's sales do not
// say which traffic source account their click came from.
func learnLag(in Input, C Config) lagModel {
	A := C.LagMaxAge
	f := func(x float64) float64 { return C.LagP0 + (1-C.LagP0)*(1-math.Exp(-x/C.LagMean)) }
	F0 := func(a int) float64 { return math.Min(1, f(float64(a))/f(float64(A))) }
	f0 := make([]float64, A)
	for a := range f0 {
		f0[a] = F0(a+1) / F0(a)
	}
	// counts[k][l]: sales of cohort k that came l days after the click.
	counts := make([][]float64, in.LagCohorts)
	for k := range counts {
		counts[k] = make([]float64, k+1)
	}
	for _, p := range in.Lag {
		if p.Cohort < 0 || p.Cohort >= in.LagCohorts {
			continue
		}
		l := min(max(p.Lag, 0), p.Cohort)
		counts[p.Cohort][l]++
	}
	n, dn := make([]float64, A), make([]float64, A)
	for _, c := range counts {
		row := make([]float64, len(c))
		acc := 0.0
		for a, x := range c {
			acc += x
			row[a] = acc
		}
		for a := 0; a+1 < len(row) && a < A; a++ {
			n[a] += row[a+1]
			dn[a] += row[a]
		}
	}
	w0 := C.LagWeight
	F := make([]float64, A+1)
	F[A] = 1
	for a := A - 1; a >= 0; a-- {
		F[a] = F[a+1] / clamp((n[a]+w0*f0[a])/(dn[a]+w0), 0.5, 3)
	}
	return lagModel{F: F, evidence: sum(dn)}
}

/* ---------- what each source has done ---------- */

type week struct{ clicks, cost, humans, F float64 }

type stats struct {
	X, E, cost, clicks, bots, sales, revenue float64
	weeks                                    []week
	Fbar                                     float64 // window-wide share of sales already in, per click
}

func sourceStats(in Input, lag lagModel, s Source, C Config) stats {
	W := in.Days / 7
	st := stats{weeks: make([]week, W)}
	Fc := 0.0
	for d, day := range s.Days {
		w := d / 7
		F := lag.at(ageOf(in, d))
		wt := math.Pow(C.Forget, float64(W-1-w))
		st.X += wt * day.Sales
		st.E += wt * day.Clicks * F
		st.cost += day.Cost
		st.clicks += day.Clicks
		st.bots += day.Bots
		st.sales += day.Sales
		st.revenue += day.Revenue
		Fc += day.Clicks * F
		wk := &st.weeks[w]
		wk.clicks += day.Clicks
		wk.cost += day.Cost
		wk.humans += day.Clicks - day.Bots
		wk.F += day.Clicks * F
	}
	st.X = math.Max(0, st.X)
	st.Fbar = 1
	if st.clicks > 0 {
		st.Fbar = Fc / st.clicks
	}
	return st
}

/* ---------- price against spend ---------- */

type elFit struct{ m, s float64 }

func learnElasticity(all []stats, C Config) (float64, []elFit) {
	type fit struct{ b, v float64 }
	fits := make([]*fit, len(all))
	for si, st := range all {
		var xs, ys []float64
		for _, W := range st.weeks {
			if W.clicks > 20 && W.cost > 0 {
				xs = append(xs, math.Log(W.cost))
				ys = append(ys, math.Log(W.cost/W.clicks))
			}
		}
		if len(xs) < 2 {
			continue
		}
		mx, my := mean(xs), mean(ys)
		sxx, sxy := 0.0, 0.0
		for i := range xs {
			sxx += (xs[i] - mx) * (xs[i] - mx)
			sxy += (xs[i] - mx) * (ys[i] - my)
		}
		if sxx < 0.01 {
			continue
		}
		fits[si] = &fit{b: sxy / sxx, v: C.ElNoise * C.ElNoise / sxx}
	}
	prec, acc := 1/(C.ElSD*C.ElSD), C.ElMean/(C.ElSD*C.ElSD)
	for _, f := range fits {
		if f != nil {
			p := 1 / (f.v + C.ElSpread*C.ElSpread)
			prec += p
			acc += p * f.b
		}
	}
	sm, sv := acc/prec, 1/prec
	per := make([]elFit, len(all))
	for si, f := range fits {
		pv := sv + C.ElSpread*C.ElSpread
		if f == nil {
			per[si] = elFit{m: sm, s: math.Sqrt(pv)}
			continue
		}
		p := 1/pv + 1/f.v
		per[si] = elFit{m: (sm/pv + f.b/f.v) / p, s: math.Sqrt(1 / p)}
	}
	return sm, per
}

/* ---------- posterior per source ---------- */

type posterior struct {
	rho, th, tx, mult []float64
	cpc, Bref, Bmax   float64
	payout            float64
}

func (P *posterior) priceMult(b float64, j int) float64 {
	return math.Pow(math.Max(1, math.Min(b, P.Bmax)/P.Bref), P.th[j]) * math.Pow(math.Max(1, b/P.Bmax), P.tx[j])
}

func (P *posterior) profit(b float64, j int) float64 {
	if b <= 0 {
		return 0
	}
	return b * (P.rho[j]*P.payout*P.mult[j]/(P.cpc*P.priceMult(b, j)) - 1)
}

/* ---------- segments ---------- */

type segModel struct {
	rows  []Row
	n     []float64   // natural share of each row's clicks
	vs    [][]float64 // per sample, each row's value per paid click relative to its source
	eff   []float64
	conv  []float64
	label string
}

// dimValue is value per dollar of one dimension's targeting, relative
// units: Σ spend share × clicks per dollar (pressure^-θ) × value per click.
func dimValue(n, lam, v []float64, theta float64) float64 {
	S := 0.0
	for i := range n {
		S += n[i] * lam[i]
	}
	if S <= 0 {
		return 0
	}
	u := 0.0
	for i := range n {
		if !(lam[i] > 0) || !(n[i] > 0) {
			continue
		}
		s, p := n[i]*lam[i]/S, lam[i]/S
		u += s * math.Pow(p, -theta) * v[i]
	}
	return u
}

func segEff(r Row, Fbar float64) float64 { return math.Max(0, r.Clicks-r.Bots) * Fbar }

/* ---------- the weekly decision ---------- */

// Suggest is the reference optimizer's decide() on report data. It refuses
// an Input it cannot plan rather than answer from part of it.
func Suggest(in Input, C Config) (Output, error) {
	if err := check(in, C); err != nil {
		return Output{}, err
	}
	R := newRNG(Version + "|" + in.Seed)
	N := C.Samples
	step := in.Step
	lag := learnLag(in, C)
	S := len(in.Sources)
	all := make([]stats, S)
	for si, s := range in.Sources {
		all[si] = sourceStats(in, lag, s, C)
	}
	out := Output{Seed: in.Seed, Moves: []Move{}, Skipped: []Skipped{}}
	ev := func(st stats) Evidence {
		e := Evidence{Clicks: st.clicks, Sales: st.sales, Cost: round2(st.cost), Revenue: round2(st.revenue)}
		if st.clicks > 0 {
			e.BotShare = round3(st.bots / st.clicks)
		}
		return e
	}

	// Value of a sale: the account's revenue per sale, each source's pulled toward it.
	totSales, totRev := 0.0, 0.0
	for _, st := range all {
		totSales += st.sales
		totRev += st.revenue
	}
	account := in.Payout
	if account <= 0 && totSales > 0 {
		account = totRev / totSales
	}
	payout := make([]float64, S)
	for si, st := range all {
		switch {
		case in.Payout > 0:
			payout[si] = in.Payout
		case account > 0:
			payout[si] = (st.revenue + C.PayoutK*account) / (st.sales + C.PayoutK)
		}
	}

	// The last week each source bought clicks in, at what price and spend.
	type last struct {
		cpc, budget float64
		ok          bool
	}
	lastCpc := make([]last, S)
	for si, st := range all {
		for w := len(st.weeks) - 1; w >= 0; w-- {
			if W := st.weeks[w]; W.clicks > 0 && W.cost > 0 {
				lastCpc[si] = last{cpc: W.cost / W.clicks, budget: W.cost, ok: true}
				break
			}
		}
	}
	W := in.Days / 7
	before := make([]float64, S)
	for si, st := range all {
		before[si] = round2(st.weeks[W-1].cost) // summed from cents: 299.99999999999994 is 300
	}

	modelled := make([]bool, S)
	for si, s := range in.Sources {
		st := all[si]
		switch {
		case !lastCpc[si].ok:
			out.Skipped = append(out.Skipped, Skipped{Source: s.ID, SourceName: s.Name, Evidence: ev(st),
				Why: "no cost is recorded for its clicks, so nothing says what its traffic costs; record it (the tracker's CPC or the spend ledger) to plan its budget"})
		case payout[si] <= 0:
			why := "no sale in the window on any source, so there is no value per sale to plan on; pass a payout"
			switch {
			case totSales > 0 && account <= 0:
				why = "the window's sales carry no revenue (or refunds outweigh it), so there is no value per sale to plan on; pass a payout"
			case account > 0:
				why = "its refunds outweigh its revenue, so its value per sale is not above 0; pass a payout"
			}
			out.Skipped = append(out.Skipped, Skipped{Source: s.ID, SourceName: s.Name, Evidence: ev(st), Why: why})
		default:
			modelled[si] = true
		}
	}

	// Account-wide return pooled with the generic prior: the centre each source is shrunk toward.
	revAcc, costAcc := 0.0, 0.0
	for si, st := range all {
		if modelled[si] {
			revAcc += st.X * payout[si]
			costAcc += st.E * lastCpc[si].cpc
		}
	}
	roasPool := (revAcc + C.RoasWeight*C.RoasMean) / (costAcc + C.RoasWeight)
	type raw struct{ r, v float64 }
	var raws []raw
	for si, st := range all {
		if modelled[si] && st.E > 0 {
			raws = append(raws, raw{r: math.Log((st.X + 0.5) / st.E * payout[si] / lastCpc[si].cpc), v: C.Dispersion / (st.X + 0.5)})
		}
	}
	tau2 := C.RoasCV * C.RoasCV
	if len(raws) >= 3 {
		mu, ss, sv := math.Log(roasPool), 0.0, 0.0
		for _, q := range raws {
			ss += (q.r - mu) * (q.r - mu)
			sv += q.v
		}
		mom := (ss - sv) / float64(len(raws))
		tau2 = (float64(len(raws))*math.Max(0.02, mom) + C.RoasPseudo*C.RoasCV*C.RoasCV) / (float64(len(raws)) + C.RoasPseudo)
	}
	a0 := 1 / tau2

	// Overdispersion of daily sales, pooled across sources.
	dnum, dd := 0.0, 0.0
	for si, st := range all {
		if !modelled[si] || st.E <= 0 || st.X <= 0 {
			continue
		}
		rate := st.X / st.E
		for d, day := range in.Sources[si].Days {
			if day.Clicks <= 0 {
				continue
			}
			mu := rate * day.Clicks * math.Min(1, lag.at(ageOf(in, d)))
			if mu < 0.5 {
				continue
			}
			dnum += (day.Sales - mu) * (day.Sales - mu) / mu
			dd++
		}
	}
	phiD := 1.0
	if dd > 10 {
		phiD = dnum / dd
	}
	phiD = clamp(phiD, 1, 4)
	phiW := math.Min(1, dd/40)
	phiDisp := phiW*phiD + (1-phiW)*C.Dispersion

	thetaShared, el := learnElasticity(all, C)
	post := make([]*posterior, S)
	for si, st := range all {
		if !modelled[si] {
			continue
		}
		lc := lastCpc[si]
		m0 := roasPool * lc.cpc / payout[si]
		a, b := a0+st.X/phiDisp, a0/m0+st.E/phiDisp
		P := &posterior{cpc: lc.cpc, payout: payout[si], mult: make([]float64, N)}
		e := el[si]
		for j := 0; j < N; j++ {
			P.rho = append(P.rho, R.gamma(a)/b)
			P.th = append(P.th, math.Max(0, e.m+e.s*R.normal()))
			P.tx = append(P.tx, math.Max(0, math.Max(e.m, C.ElMean)+C.ElSD*R.normal()))
			P.mult[j] = 1
		}
		Bmax := math.Max(lc.budget, 1)
		for _, W := range st.weeks {
			Bmax = math.Max(Bmax, W.cost)
		}
		P.Bref, P.Bmax = math.Max(step, lc.budget), math.Max(step, Bmax)
		post[si] = P
	}

	// Segment models: spread per dimension pooled across sources, then each source's samples.
	spread := map[string]float64{}
	var dimOrder []string
	for _, s := range in.Sources {
		for _, d := range s.Dims {
			if _, ok := spread[d.Name]; !ok {
				spread[d.Name] = 0
				dimOrder = append(dimOrder, d.Name)
			}
		}
	}
	for _, dim := range dimOrder {
		num, den := 0.0, 0.0
		for si, s := range in.Sources {
			d := dimensionOf(s, dim)
			if d == nil || !modelled[si] {
				continue
			}
			var eff, ens []float64
			for _, r := range d.Rows {
				if r.Other {
					continue
				}
				eff = append(eff, segEff(r, all[si].Fbar))
				ens = append(ens, math.Max(0, r.Sales))
			}
			tot, te := sum(ens), sum(eff)
			if te <= 0 || tot <= 0 {
				continue
			}
			for k := range eff {
				ek := eff[k] * tot / te
				if ek <= 0 {
					continue
				}
				num += (ens[k]-ek)*(ens[k]-ek) - ek
				den += ek * ek
			}
		}
		r := C.SegDef * C.SegDef
		if den > 0 {
			r = num / den
		}
		k := math.Min(1, den/(den+C.SegWeight*10))
		spread[dim] = clamp(math.Sqrt(math.Max(0, k*r+(1-k)*C.SegDef*C.SegDef)), C.SegMin, C.SegMax)
	}
	models := make([][]*segModel, S)
	for si, s := range in.Sources {
		if post[si] == nil {
			continue
		}
		for _, d := range s.Dims {
			md := &segModel{rows: d.Rows, label: d.Name}
			clicks, bots, tc, te := 0.0, 0.0, 0.0, 0.0
			for _, r := range d.Rows {
				clicks += r.Clicks
				bots += r.Bots
				e := segEff(r, all[si].Fbar)
				md.eff = append(md.eff, e)
				md.conv = append(md.conv, math.Max(0, r.Sales))
				te += e
				tc += math.Max(0, r.Sales)
			}
			for _, r := range d.Rows {
				md.n = append(md.n, r.Clicks/math.Max(1e-9, clicks))
			}
			srcBot := bots / math.Max(1, clicks)
			h := (tc + 1) / (te + 1/math.Max(1e-6, (tc+1)/math.Max(1, te)))
			alpha := 1 / (spread[d.Name] * spread[d.Name])
			for j := 0; j < N; j++ {
				v := make([]float64, len(d.Rows))
				for i, r := range d.Rows {
					m := R.gamma(alpha+md.conv[i]) / (alpha + md.eff[i]*h)
					bot := (r.Bots + C.BotPrior*srcBot) / (r.Clicks + C.BotPrior)
					v[i] = (1 - bot) * m
				}
				md.vs = append(md.vs, v)
			}
			models[si] = append(models[si], md)
		}
	}

	// Landing pages: the expected-loss rule on lag-adjusted human conversion rates.
	lpm := make([][]float64, S)
	for si, s := range in.Sources {
		P := post[si]
		if P == nil {
			continue
		}
		lpm[si] = ones(N)
		pages := livePages(s.Pages)
		if len(pages) < 2 || before[si] <= 0 {
			continue
		}
		A, B := pages[0], pages[1]
		eff := []float64{segEff(A, all[si].Fbar), segEff(B, all[si].Fbar)}
		conv := []float64{math.Max(0, A.Sales), math.Max(0, B.Sales)}
		h := (sum(conv) + 1) / (sum(eff) + 1/math.Max(1e-6, (sum(conv)+1)/math.Max(1, sum(eff))))
		al := 1 / (C.LPSpread * C.LPSpread)
		va, vb := make([]float64, N), make([]float64, N)
		for j := 0; j < N; j++ {
			va[j] = R.gamma(al+conv[0]) / (al + eff[0]*h)
			vb[j] = R.gamma(al+conv[1]) / (al + eff[1]*h)
		}
		pB, loss := 0.0, 0.0
		for j := 0; j < N; j++ {
			if vb[j] > va[j] {
				pB++
			}
		}
		pB /= float64(N)
		best, other, vBest, vOther := A, B, va, vb
		if pB >= 0.5 {
			best, other, vBest, vOther = B, A, vb, va
		}
		for j := 0; j < N; j++ {
			loss += math.Max(0, vOther[j]-vBest[j]) / vBest[j]
		}
		loss /= float64(N)
		sure := math.Max(pB, 1-pB)
		lift := mean(vBest)/mean(vOther) - 1
		pageEv := Evidence{Clicks: A.Clicks + B.Clicks, Sales: A.Sales + B.Sales, Cost: round2(A.Cost + B.Cost), Revenue: round2(A.Revenue + B.Revenue)}
		if pageEv.Clicks > 0 {
			pageEv.BotShare = round3((A.Bots + B.Bots) / pageEv.Clicks)
		}
		share := round3(best.Clicks / (A.Clicks + B.Clicks))
		mv := Move{Source: s.ID, SourceName: s.Name, Where: "prosper202_or_ad_platform", Dimension: "landing_page",
			From: share, To: share, ChanceOfGain: round3(sure), Evidence: pageEv}
		if loss < C.LPLoss {
			// Every sample's value moves from the current mix to the better page.
			// Only the two busiest pages are compared: the rest keep their traffic.
			mix, live := A.Clicks+B.Clicks, 0.0
			for _, p := range pages {
				live += p.Clicks
			}
			frac := mix / live
			gain := make([]float64, N)
			gains := 0.0
			for j := 0; j < N; j++ {
				cur := (A.Clicks*va[j] + B.Clicks*vb[j]) / mix
				lpm[si][j] = 1 + (vBest[j]/cur-1)*frac
				// At this week's budget, revenue moves by the pick's multiplier.
				gain[j] = before[si] * P.rho[j] * P.payout / (P.cpc * P.priceMult(before[si], j)) * (lpm[si][j] - 1)
				if gain[j] > 0 {
					gains++
				}
			}
			mv.ExpectedGain, mv.ChanceOfGain = round2(mean(gain)), round3(gains/float64(N))
			mv.Kind, mv.Segment, mv.From, mv.To = "pick_page", best.Name, round3(best.Clicks/live), round3(frac)
			send := "send all of its landing-page traffic to " + best.Name
			if len(pages) > 2 {
				send = "send " + other.Name + "'s landing-page traffic to " + best.Name + " (its two busiest pages; the other " +
					fmt.Sprint(len(pages)-2) + " were not compared and keep theirs)"
			}
			mv.Reason = send + ": about " + pct(lift) + " more sales per visitor than " +
				other.Name + ", " + pct(sure) + " sure; picking wrong would cost under " + pct(C.LPLoss) + " of sales"
		} else {
			mv.Kind, mv.Segment = "split_test", best.Name+" vs "+other.Name
			mv.Reason = "keep splitting " + best.Name + " and " + other.Name + ": " + best.Name + " leads, " + pct(sure) +
				" sure, but picking now could cost " + pct(loss) + " of sales"
		}
		out.Moves = append(out.Moves, mv)
	}

	// Segment changes, one at a time, each kept only if Monte Carlo says it raises profit with high probability.
	for si, s := range in.Sources {
		P := post[si]
		if P == nil || len(models[si]) == 0 || before[si] <= 0 {
			if P != nil {
				copy(P.mult, lpm[si])
			}
			continue
		}
		B := P.Bref
		type state struct{ off, up []int }
		cur := make([]state, len(models[si]))
		lamOf := func(md *segModel, x state) []float64 {
			lam := make([]float64, len(md.rows))
			for i := range lam {
				lam[i] = C.UpLevels[x.up[i]]
				if x.off[i] == 1 {
					lam[i] = 0
				}
			}
			return lam
		}
		Ufor := func(md *segModel, x state) []float64 {
			lam := lamOf(md, x)
			u := make([]float64, N)
			for j := range u {
				u[j] = dimValue(md.n, lam, md.vs[j], P.th[j])
			}
			return u
		}
		Uc, Ux := make([][]float64, len(models[si])), make([][]float64, len(models[si]))
		for k, md := range models[si] {
			cur[k] = state{off: make([]int, len(md.rows)), up: make([]int, len(md.rows))}
			Uc[k] = Ufor(md, cur[k])
			Ux[k] = append([]float64{}, Uc[k]...)
		}
		vpd := make([]float64, N)
		for j := range vpd {
			vpd[j] = P.rho[j] * P.payout / P.cpc * lpm[si][j]
		}
		ratioX := func() []float64 {
			r := ones(N)
			for k := range models[si] {
				for j := 0; j < N; j++ {
					if Uc[k][j] > 0 {
						r[j] *= Ux[k][j] / Uc[k][j]
					}
				}
			}
			return r
		}
		blocks, boosts := 0, 0
		for round := 0; round < C.MaxBlocks+C.MaxBoosts; round++ {
			rx := ratioX()
			type cand struct {
				k, i   int
				kind   string
				x      state
				Uy     []float64
				eg, pg float64
			}
			var bestC *cand
			for k, md := range models[si] {
				offs := 0
				for _, o := range cur[k].off {
					offs += o
				}
				for i, r := range md.rows {
					if r.Other || r.Clicks <= 0 || cur[k].off[i] == 1 {
						continue
					}
					var kinds []string
					if blocks < C.MaxBlocks && len(md.rows)-offs > 1 {
						kinds = append(kinds, "block")
					}
					if boosts < C.MaxBoosts && cur[k].up[i] < len(C.UpLevels)-1 {
						kinds = append(kinds, "bid_up")
					}
					for _, kind := range kinds {
						y := state{off: append([]int{}, cur[k].off...), up: append([]int{}, cur[k].up...)}
						if kind == "block" {
							y.off[i], y.up[i] = 1, 0
						} else {
							y.up[i]++
						}
						Uy := Ufor(md, y)
						gains := make([]float64, N)
						for j := 0; j < N; j++ {
							base := B * (vpd[j]*rx[j] - 1)
							g := -base
							if Ux[k][j] > 0 {
								g = B*vpd[j]*rx[j]*Uy[j]/Ux[k][j] - B - base
							}
							gains[j] = g
						}
						eg, pg := mean(gains), 0.0
						for _, g := range gains {
							if g > 0 {
								pg++
							}
						}
						pg /= float64(N)
						if pg >= C.ChangeConf && eg > math.Max(C.MinGain, 0.01*B) && (bestC == nil || eg > bestC.eg) {
							bestC = &cand{k: k, i: i, kind: kind, x: y, Uy: Uy, eg: eg, pg: pg}
						}
					}
				}
			}
			if bestC == nil {
				break
			}
			md, i := models[si][bestC.k], bestC.i
			r := md.rows[i]
			lamC := lamOf(md, state{off: make([]int, len(md.rows)), up: make([]int, len(md.rows))})
			segROI := make([]float64, N)
			for j := 0; j < N; j++ {
				segROI[j] = P.rho[j]*P.payout/P.cpc*md.vs[j][i]/dimValue(md.n, lamC, md.vs[j], 0) - 1
			}
			roi := mean(segROI)
			sev := Evidence{Clicks: r.Clicks, Sales: r.Sales, Cost: round2(r.Cost), Revenue: round2(r.Revenue)}
			if r.Clicks > 0 {
				sev.BotShare = round3(r.Bots / r.Clicks)
			}
			mv := Move{Source: s.ID, SourceName: s.Name, Where: "ad_platform", Dimension: md.label, Segment: r.Name,
				From: C.UpLevels[cur[bestC.k].up[i]], ChanceOfGain: round3(bestC.pg), ExpectedGain: round2(bestC.eg), ROI: round3(roi), Evidence: sev}
			if bestC.kind == "block" {
				blocks++
				mv.Kind, mv.To = "block", 0
				mv.Reason = "exclude " + r.Name + " (" + md.label + "): about " + pctSigned(roi) + " ROI there"
			} else {
				boosts++
				mv.Kind, mv.To = "bid_up", C.UpLevels[bestC.x.up[i]]
				mv.Reason = "bid " + r.Name + " (" + md.label + ") up to about " + num(mv.To) + "× its usual spend: about " + pctSigned(roi) + " ROI there"
			}
			out.Moves = append(out.Moves, mv)
			cur[bestC.k] = bestC.x
			Ux[bestC.k] = bestC.Uy
		}
		rf := ratioX()
		for j := 0; j < N; j++ {
			P.mult[j] = lpm[si][j] * rf[j]
		}
	}

	// Budget: equal marginal return across sources over posterior samples, within the guardrails.
	expProfit := func(P *posterior, b float64) float64 {
		s := 0.0
		for j := 0; j < N; j++ {
			s += P.profit(b, j)
		}
		return s / float64(N)
	}
	chanceProfitable := func(P *posterior, b float64) float64 {
		n := 0.0
		for j := 0; j < N; j++ {
			if P.profit(b, j) > 0 {
				n++
			}
		}
		return n / float64(N)
	}
	pool := in.Pool

	if pool <= 0 {
		// Only what the plan moves: a skipped source keeps spending its own budget.
		pool = 0
		for si := range in.Sources {
			if modelled[si] {
				pool += before[si]
			}
		}
	}
	out.Pool = round2(pool)
	capOf := make([]float64, S)
	guard := make([]string, S)
	floorStep := func(x float64) float64 { return math.Floor(x/step+1e-9) * step }
	minLive := math.Ceil(C.MinLive/step-1e-9) * step // the smallest budget the steps reach that runs
	for si := range in.Sources {
		if before[si] > 0 {
			capOf[si], guard[si] = floorStep(before[si]*C.MaxUp), "at most "+num(C.MaxUp)+"× last week's budget"
			if capOf[si] < minLive {
				// 2× a small week is under the minimum, which would pause it whatever it earns.
				capOf[si], guard[si] = minLive, "at most the "+money(minLive)+" a week a source needs to run, since "+num(C.MaxUp)+"× last week's budget is under it"
			}
		} else {
			capOf[si], guard[si] = floorStep(C.Restart), "a paused source restarts at "+money(C.Restart)+" a week at most"
		}
	}
	// A source that is profitable with high probability keeps what it spent,
	// less only a cut that pays for itself on its own (its price per click
	// falls by more than its sales do): it is never paused or cut to feed
	// another, since each line is made by hand, one at a time, and a cut made
	// without its raise loses money. Only a weekly budget under what those
	// sources spent cuts them, and then the plan starts every source from 0.
	floor := make([]float64, S)
	for si := range in.Sources {
		b0 := before[si]
		if post[si] == nil || b0 <= 0 || chanceProfitable(post[si], b0) < C.ChangeConf {
			continue
		}
		floor[si] = b0
		for b := minLive; b < b0-1e-9; b += step {
			if expProfit(post[si], b) > expProfit(post[si], floor[si]) {
				floor[si] = b
			}
		}
	}
	if sum(floor) > pool+1e-6 {
		floor = make([]float64, S)
	}
	alloc := append([]float64{}, floor...)
	used := sum(floor)
	for si := range in.Sources {
		// A profitable source under the minimum is raised to it when the
		// money not held by a floor covers it, and kept where it is otherwise.
		if f := floor[si]; f > 0 && f < minLive && used+minLive-f <= pool+1e-6 && expProfit(post[si], minLive) > expProfit(post[si], f) {
			alloc[si] = minLive
			used += minLive - f
		}
	}
	// Each round funds the move that earns most per dollar. A source with
	// nothing goes straight to the minimum, weighed as one move: grown a step
	// at a time it could stop under the minimum and be paused, leaving its
	// money idle while another source could have used it.
	fill := func() {
		for {
			best, bestRate, bestTo := -1, 0.0, 0.0
			for si := range in.Sources {
				if post[si] == nil || (floor[si] > 0 && alloc[si] < minLive) {
					continue
				}
				to := alloc[si] + step
				if alloc[si] == 0 {
					to = math.Max(step, minLive)
				}
				if to > capOf[si]+1e-9 || used+to-alloc[si] > pool+1e-6 {
					continue
				}
				if rate := (expProfit(post[si], to) - expProfit(post[si], alloc[si])) / (to - alloc[si]); rate > bestRate {
					best, bestRate, bestTo = si, rate, to
				}
			}
			if best < 0 {
				return
			}
			used += bestTo - alloc[best]
			alloc[best] = bestTo
		}
	}
	fill()
	// The rounds compare a step with the average of a whole jump to the
	// minimum, so a source can be left at 0 once less than the minimum
	// remains. Fund its jump with the steps that earn least elsewhere
	// (never below a source's floor or the minimum) when that earns more.
	for si := range in.Sources {
		if post[si] == nil || alloc[si] != 0 || capOf[si] < minLive || chanceProfitable(post[si], minLive) < C.ChangeConf {
			continue
		}
		trial := append([]float64{}, alloc...)
		free, lost := pool-used, 0.0
		for free < minLive-1e-6 {
			r, rLoss := -1, 0.0
			for o := range in.Sources {
				if o == si || post[o] == nil || trial[o]-step < math.Max(floor[o], minLive)-1e-9 {
					continue
				}
				if l := expProfit(post[o], trial[o]) - expProfit(post[o], trial[o]-step); r < 0 || l < rLoss {
					r, rLoss = o, l
				}
			}
			if r < 0 {
				break
			}
			trial[r] -= step
			free += step
			lost += rLoss
		}
		if free >= minLive-1e-6 && expProfit(post[si], minLive) > lost {
			trial[si] = minLive
			alloc = trial
			used = pool - free + minLive
		}
	}
	fill()
	for si, b := range alloc {
		if b > 0 && b < C.MinLive && b != floor[si] {
			used -= b
			alloc[si] = 0
		}
	}

	// Within one step of last week is no change worth making, where last week
	// ran at the minimum and the pool still holds it.
	final := append([]float64{}, alloc...)
	for si := range in.Sources {
		b0, b1 := before[si], final[si]
		if post[si] == nil || b1 <= 0 || b0 < C.MinLive || b0 == b1 || math.Abs(b1-b0) >= step {
			continue
		}
		if used+(b0-b1) > pool+1e-6 {
			// The pool is spent: a whole step comes out of the largest raise
			// that can spare one, rather than cutting a source by less than
			// a step to fund it; what the step holds over stays idle.
			from := -1
			for r := range in.Sources {
				if r != si && final[r]-before[r] >= step-1e-9 && final[r]-step >= minLive && (from < 0 || final[r]-before[r] > final[from]-before[from]) {
					from = r
				}
			}
			if b1 > b0 || from < 0 {
				continue
			}
			final[from] -= step
			used -= step - (b0 - b1)
			final[si] = b0
			continue
		}
		used += b0 - b1
		final[si] = b0
	}

	ownGain := func(si int) float64 {
		g := 0.0
		for j := 0; j < N; j++ {
			g += post[si].profit(final[si], j) - post[si].profit(before[si], j)
		}
		return g / float64(N)
	}
	var receivers []int
	raised, spent := 0.0, 0.0
	for si := range in.Sources {
		if post[si] != nil {
			spent += before[si]
		}
	}
	for si := range in.Sources {
		if post[si] != nil && final[si] > before[si] {
			receivers = append(receivers, si)
			raised += final[si] - before[si]
		}
	}
	// pair is a cut with its share of the raises it pays for, per sample.
	pair := func(si int) (chance, gain float64) {
		share := math.Min(1, (before[si]-final[si])/raised)
		for j := 0; j < N; j++ {
			g := post[si].profit(final[si], j) - post[si].profit(before[si], j)
			for _, r := range receivers {
				g += share * (post[r].profit(final[r], j) - post[r].profit(before[r], j))
			}
			gain += g
			if g > 0 {
				chance++
			}
		}
		return chance / float64(N), gain / float64(N)
	}
	findReceivers := func() {
		receivers, raised = nil, 0
		for si := range in.Sources {
			if post[si] != nil && final[si] > before[si] {
				receivers = append(receivers, si)
				raised += final[si] - before[si]
			}
		}
	}
	// A cut that pays for a raise is made only when the two together gain
	// with high probability; otherwise the source keeps its week and the
	// raises get less, out of whatever the pool has idle first.
	// A raise gives back down to last week's budget, or to the
	// minimum when last week's was under it, except for a source
	// whose floor is a week it ran under the minimum.
	lbOf := func(o int) float64 {
		if before[o] == 0 || floor[o] > 0 && floor[o] == before[o] {
			// A restart gives back to not restarting at all.
			return before[o]
		}
		return math.Max(before[o], minLive)
	}
	for again := true; again; {
		again = false
		for si := range in.Sources {
			if post[si] == nil || final[si] >= before[si] || ownGain(si) > 0 {
				continue
			}
			if pc, pg := pair(si); pc >= C.ChangeConf && pg > 0 {
				continue
			}
			need := before[si] - final[si]
			idle := math.Max(0, pool-sum(final))
			give := make([]float64, S)
			got := math.Min(idle, need)
			for got < need-1e-9 {
				r := -1
				for _, o := range receivers {
					if lb := lbOf(o); final[o]-give[o] > lb+1e-9 && (r < 0 || final[o]-give[o]-lb > final[r]-give[r]-lbOf(r)) {
						r = o
					}
				}
				if r < 0 {
					break
				}
				// Whole steps only, so the raise still ends on its grid.
				take := math.Min(math.Ceil((need-got)/step-1e-9)*step, final[r]-give[r]-lbOf(r))
				if lbOf(r) < minLive {
					// Under the minimum only last week's own budget is a
					// budget: give all of the raise back, the excess idle.
					take = final[r] - give[r] - lbOf(r)
				}
				give[r] += take
				got += take
			}
			if got < need-1e-9 {
				continue
			}
			for o := range give {
				final[o] -= give[o]
			}
			final[si] = before[si]
			findReceivers()
			again = true
			break
		}
	}
	budgetMoves := []Move{}
	for si, s := range in.Sources {
		P := post[si]
		if P == nil {
			continue
		}
		b0, b1 := before[si], final[si]
		if b0 == 0 && b1 == 0 {
			continue
		}
		at := b1
		if at == 0 {
			at = b0
		}
		gains, rois := make([]float64, N), make([]float64, N)
		pPos := 0.0
		for j := 0; j < N; j++ {
			gains[j] = P.profit(b1, j) - P.profit(b0, j)
			rois[j] = P.profit(at, j) / at
			if P.profit(at, j) > 0 {
				pPos++
			}
		}
		pPos /= float64(N)
		pg := 0.0
		for _, g := range gains {
			if g > 0 {
				pg++
			}
		}
		pg /= float64(N)
		roi := mean(rois)
		mv := Move{Source: s.ID, SourceName: s.Name, Where: "ad_platform", From: round2(b0), To: round2(b1),
			ChanceOfGain: round3(pg), ExpectedGain: round2(mean(gains)), ROI: round3(roi), Evidence: ev(all[si])}
		ownLoss := mean(gains)
		switch {
		case b1 == 0 && b0 < C.MinLive && ownLoss <= 0 && chanceProfitable(P, C.MinLive) < C.ChangeConf:
			mv.Kind = "pause"
			mv.Reason = "pause it: it ran at " + money(b0) + " a week, under the " + money(C.MinLive) +
				" a source needs to run, and the model is not sure enough of it to raise it there: about " + pctSigned(roi) +
				" ROI, " + pct(pPos) + " chance it's profitable, so on its own this costs about " + money(-ownLoss) + " a week"
		case b1 < b0 && ownLoss <= 0:
			// It loses money on its own: it is made for the pool's sake, to
			// fit a budget under last week's spend or to pay for a raise.
			what := "cut it to " + money(b1) + " a week"
			mv.Kind = "cut"
			if b1 == 0 {
				what, mv.Kind = "pause it", "pause"
			}
			cost := "it makes about " + pctSigned(roi) + " ROI, so on its own this costs about " + money(-ownLoss) + " a week"
			pc, pe := 0.0, 0.0
			if len(receivers) > 0 {
				pc, pe = pair(si)
				pc, pe = round3(pc), round2(pe)
			}
			if len(receivers) == 0 || pc < C.ChangeConf || pe <= 0 {
				// Not a pair worth making: under a budget below last week's
				// spend the cut is the budget's. On a pool that holds last
				// week's spend the source was kept, above, wherever the pool
				// or the raises could give its money back.
				if spent > pool+1e-6 {
					mv.Reason = what + " to keep within the " + money(pool) + " weekly budget, under last week's " + money(spent) +
						" spend: " + cost + "; the plan cuts where cutting costs least"
				} else {
					mv.Reason = what + ": the " + money(pool) + " weekly budget goes where each dollar earns most, and the raises " +
						"the plan makes could not give its money back without leaving a source under the minimum: " + cost
				}
				break
			}
			names := make([]string, 0, len(receivers))
			for _, r := range receivers {
				mv.PairedWith = append(mv.PairedWith, in.Sources[r].ID)
				names = append(names, in.Sources[r].Name)
			}
			mv.PairChanceOfGain, mv.PairExpectedGain = &pc, &pe
			together := "; make it only together with that raise: the two together are about " + moneySigned(pe) +
				" a week, " + pct(pc) + " chance of gain"
			if spent > pool+1e-6 {
				mv.Reason = what + " to keep within the " + money(pool) + " weekly budget, under last week's " + money(spent) +
					" spend, and to pay for raising " + joinNames(names) + ", where the money earns more: " + cost + together
			} else {
				mv.Reason = what + " to move " + money(b0-b1) + " of the " + money(pool) + " weekly budget to " + joinNames(names) +
					", where it earns more: " + cost + together
			}
		case b1 == 0:
			mv.Kind = "pause"
			mv.Reason = "pause it: about " + pctSigned(roi) + " ROI once late sales are estimated, " + pct(1-pPos) + " chance it loses money"
		case b0 == 0:
			mv.Kind = "restart"
			mv.Reason = "restart it at " + money(b1) + " a week: the evidence now points to about " + pctSigned(roi) + " ROI"
		case b1 > b0:
			mv.Kind = "raise"
			mv.Reason = "raise it to " + money(b1) + " a week: about " + pctSigned(roi) + " ROI, " + pct(pPos) + " chance it's profitable at this spend"
		case b1 < b0:
			mv.Kind = "cut"
			mv.Reason = "cut it to " + money(b1) + " a week: about " + pctSigned(roi) + " ROI, and its price per click climbs as spend rises"
		default:
			mv.Kind = "keep"
			mv.Reason = "keep it at " + money(b1) + " a week: about " + pctSigned(roi) + " ROI"
			if pool <= spent+1e-6 && b1+step <= capOf[si] && expProfit(P, b1+step) > expProfit(P, b1) && chanceProfitable(P, b1+step) >= C.ChangeConf {
				mv.Reason += "; a larger weekly budget would let the plan raise it"
			}
		}
		if b1 > 0 && b1 >= capOf[si] && b1 > b0 {
			mv.Guardrail = guard[si]
		}
		budgetMoves = append(budgetMoves, mv)
	}
	out.Planned = round2(sum(final))
	// A source with no budget next week has no segment or page to change.
	kept := budgetMoves
	for _, mv := range out.Moves {
		if si := sourceIndex(in, mv.Source); si >= 0 && post[si] != nil && final[si] == 0 {
			continue
		}
		kept = append(kept, mv)
	}
	out.Moves = kept
	sort.SliceStable(out.Moves, func(a, b int) bool { return kindRank(out.Moves[a].Kind) < kindRank(out.Moves[b].Kind) })

	landed := make([]float64, len(lag.F)) // the whole horizon, to the day by which every sale is in
	for a := range landed {
		landed[a] = round3(lag.at(float64(a)))
	}
	out.Learned = Learned{
		SameDayShare: round3(lag.at(0)), SalesLanded: landed, LagEvidence: lag.evidence, LagMostlyPrior: lag.evidence < 30,
		Theta: round3(thetaShared), PriceRisePerDoubling: round3(math.Pow(2, thetaShared) - 1),
		ROASCentre: round3(roasPool), Dispersion: round3(phiDisp), Payout: round2(account),
	}
	return out, nil
}

// check refuses an Input whose window or step the model cannot plan on.
func check(in Input, C Config) error {
	if in.Days < 7 || in.Days%7 != 0 {
		return fmt.Errorf("the window is %d days; it must be a whole number of weeks", in.Days)
	}
	for _, s := range in.Sources {
		if len(s.Days) != in.Days {
			return fmt.Errorf("source %s has %d days of figures for a %d-day window", s.ID, len(s.Days), in.Days)
		}
	}
	if !(in.Step > 0) || in.Step > C.MinLive {
		return fmt.Errorf("the step is %v; it must be above 0 and at most the %s minimum budget", in.Step, money(C.MinLive))
	}
	if in.Pool > 0 && in.Pool < C.MinLive {
		return fmt.Errorf("the weekly budget is %v; it must be at least the %s a source needs to run, or 0 for last week's spend", in.Pool, money(C.MinLive))
	}
	if math.IsNaN(in.ReadAge) || in.ReadAge < 0 {
		return errors.New("the read age must be 0 or more days")
	}
	return nil
}

func sourceIndex(in Input, id string) int {
	for si, s := range in.Sources {
		if s.ID == id {
			return si
		}
	}
	return -1
}

// kindRank orders moves budget first, then pages, then segments, keeping each source's order.
func kindRank(k string) int {
	switch k {
	case "pause", "restart", "raise", "cut", "keep":
		return 0
	case "pick_page", "split_test":
		return 1
	}
	return 2
}

func dimensionOf(s Source, name string) *Dimension {
	for i := range s.Dims {
		if s.Dims[i].Name == name {
			return &s.Dims[i]
		}
	}
	return nil
}

// livePages are the pages with human clicks, most clicks first.
func livePages(rows []Row) []Row {
	var out []Row
	for _, r := range rows {
		if !r.Other && r.Clicks-r.Bots > 0 {
			out = append(out, r)
		}
	}
	sort.SliceStable(out, func(a, b int) bool { return out[a].Clicks > out[b].Clicks })
	return out
}

func ones(n int) []float64 {
	o := make([]float64, n)
	for i := range o {
		o[i] = 1
	}
	return o
}
