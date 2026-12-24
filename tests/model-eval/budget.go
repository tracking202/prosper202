package main

import (
	"fmt"
	"strconv"
	"strings"
	"sync"
)

// Prices are US dollars per million tokens. CacheWrite is the price of a
// prompt token written to the provider's cache.
type Prices struct {
	Input, Output, CacheRead, CacheWrite float64
}

// ParsePrices reads "input,output,cache read,cache write".
func ParsePrices(s string) (Prices, error) {
	parts := strings.Split(s, ",")
	if len(parts) != 4 {
		return Prices{}, fmt.Errorf("prices %q: want four numbers, dollars per million tokens: input,output,cache read,cache write", s)
	}
	var v [4]float64
	for i, p := range parts {
		f, err := strconv.ParseFloat(strings.TrimSpace(p), 64)
		// Not f <= 0 alone: NaN fails no comparison.
		if err != nil || !(f > 0 && f < 10000) {
			return Prices{}, fmt.Errorf("prices %q: %q is not a price above 0; a call without a price cannot be counted against the cap", s, p)
		}
		v[i] = f
	}
	return Prices{Input: v[0], Output: v[1], CacheRead: v[2], CacheWrite: v[3]}, nil
}

// Usage is what one call was billed for. Input leaves out the cached tokens.
type Usage struct {
	Input      int64 `json:"input_tokens"`
	CacheRead  int64 `json:"cache_read_tokens"`
	CacheWrite int64 `json:"cache_write_tokens"`
	Output     int64 `json:"output_tokens"`
}

func (u Usage) add(v Usage) Usage {
	return Usage{u.Input + v.Input, u.CacheRead + v.CacheRead, u.CacheWrite + v.CacheWrite, u.Output + v.Output}
}

// Prompt is every token the model read.
func (u Usage) Prompt() int64 { return u.Input + u.CacheRead + u.CacheWrite }

func (p Prices) cost(u Usage) float64 {
	return (float64(u.Input)*p.Input + float64(u.CacheRead)*p.CacheRead +
		float64(u.CacheWrite)*p.CacheWrite + float64(u.Output)*p.Output) / 1e6
}

// worst is the most a call can cost: every prompt token at the dearer of the
// input and cache write prices, and the longest reply it may write.
func (p Prices) worst(promptTokens, maxOutput int64) float64 {
	return (float64(promptTokens)*max(p.Input, p.CacheWrite) + float64(maxOutput)*p.Output) / 1e6
}

// Budget holds a run to its dollars. A call reserves the most it can
// cost before it is sent, so the cap is never passed, and what is left over
// comes back when the provider says what it used.
type Budget struct {
	mu       sync.Mutex
	cap      float64
	spent    float64
	reserved float64
}

func (b *Budget) reserve(worst float64) bool {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.spent+b.reserved+worst > b.cap {
		return false
	}
	b.reserved += worst
	return true
}

func (b *Budget) settle(worst, actual float64) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.reserved -= worst
	b.spent += actual
}

// Spent is the dollars counted so far.
func (b *Budget) Spent() float64 {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.spent
}
