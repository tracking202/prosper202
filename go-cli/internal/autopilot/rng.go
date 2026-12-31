package autopilot

import "math"

// rng is the reference optimizer's seeded generator (autopilot.js rng()):
// an FNV-1a hash of the seed, a mulberry32 stream, Box-Muller normals and
// Marsaglia-Tsang gammas, so one seed draws the same samples in both.
type rng struct{ a uint32 }

func fnv1a(s string) uint32 {
	h := uint32(2166136261)
	for _, r := range s {
		// charCodeAt reads UTF-16 code units; a rune above the BMP is two.
		if r >= 0x10000 {
			r -= 0x10000
			for _, unit := range []rune{0xD800 + (r >> 10), 0xDC00 + (r & 0x3FF)} {
				h ^= uint32(unit)
				h *= 16777619
			}
			continue
		}
		h ^= uint32(r)
		h *= 16777619
	}
	return h
}

func newRNG(seed string) *rng { return &rng{a: fnv1a(seed)} }

func (g *rng) u() float64 {
	g.a += 0x6D2B79F5
	a := g.a
	t := (a ^ (a >> 15)) * (1 | a)
	t = (t + (t^(t>>7))*(61|t)) ^ t
	return float64(t^(t>>14)) / 4294967296
}

func (g *rng) normal() float64 {
	x, y := 0.0, 0.0
	for x == 0 {
		x = g.u()
	}
	for y == 0 {
		y = g.u()
	}
	return math.Sqrt(-2*math.Log(x)) * math.Cos(2*math.Pi*y)
}

// gamma draws from Gamma(k, 1).
func (g *rng) gamma(k float64) float64 {
	if k < 1 {
		u := g.gamma(k + 1)
		v := g.u()
		if v == 0 {
			v = 1e-12
		}
		return u * math.Pow(v, 1/k)
	}
	d := k - 1.0/3
	c := 1 / math.Sqrt(9*d)
	for {
		var x, v float64
		for {
			x = g.normal()
			v = 1 + c*x
			if v > 0 {
				break
			}
		}
		v = v * v * v
		w := g.u()
		if w < 1-0.0331*x*x*x*x || math.Log(w) < 0.5*x*x+d*(1-v+math.Log(v)) {
			return d * v
		}
	}
}
