package autopilot

import (
	"fmt"
	"math"
	"strconv"
	"strings"
)

func round2(x float64) float64 { return math.Round(x*100) / 100 }
func round3(x float64) float64 { return math.Round(x*1000) / 1000 }

// money is a whole-dollar amount, as the reference optimizer writes it.
func money(x float64) string {
	s := strconv.FormatFloat(math.Round(math.Abs(x)), 'f', 0, 64)
	for i := len(s) - 3; i > 0; i -= 3 {
		s = s[:i] + "," + s[i:]
	}
	if x < 0 {
		return "−$" + s
	}
	return "$" + s
}

func pctSigned(x float64) string {
	sign := "+"
	if x < 0 {
		sign = "−"
	}
	return fmt.Sprintf("%s%d%%", sign, int(math.Round(math.Abs(x)*100)))
}

func pct(x float64) string { return fmt.Sprintf("%d%%", int(math.Round(x*100))) }

func num(x float64) string { return strconv.FormatFloat(x, 'f', -1, 64) }

func moneySigned(x float64) string {
	if x < 0 {
		return money(x)
	}
	return "+" + money(x)
}

// joinNames is "A", "A and B", "A, B and C".
func joinNames(names []string) string {
	switch len(names) {
	case 0:
		return ""
	case 1:
		return names[0]
	}
	return strings.Join(names[:len(names)-1], ", ") + " and " + names[len(names)-1]
}
