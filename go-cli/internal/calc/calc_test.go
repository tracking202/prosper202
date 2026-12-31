package calc

import (
	"errors"
	"strings"
	"testing"
)

func inputs(t *testing.T, pairs ...string) []Input {
	t.Helper()
	var out []Input
	for i := 0; i < len(pairs); i += 2 {
		v, err := ParseNumber(pairs[i+1])
		if err != nil {
			t.Fatalf("ParseNumber(%q): %v", pairs[i+1], err)
		}
		out = append(out, Input{Name: pairs[i], Value: v})
	}
	return out
}

func places(n int) *int { return &n }

func TestEvaluate(t *testing.T) {
	for _, c := range []struct {
		expression string
		vars       []string
		decimals   *int
		want       string
		rounded    bool
	}{
		{"0.1 + 0.2", nil, nil, "0.3", false},
		{"0.1 * 3 - 0.3", nil, nil, "0", false},
		{"1.1 * 1.1", nil, nil, "1.21", false},
		{"2 + 3 * 4", nil, nil, "14", false},
		{"(2 + 3) * 4", nil, nil, "20", false},
		{"10 - 4 - 3", nil, nil, "3", false},
		{"100 / 10 / 2", nil, nil, "5", false},
		{"-2 * -3", nil, nil, "6", false},
		{"2 - -3", nil, nil, "5", false},
		{"-(1 + 2)", nil, nil, "-3", false},
		{"--5", nil, nil, "5", false},
		{".5 + 007", nil, nil, "7.5", false},
		{"a - b", []string{"a", "1", "b", "-2"}, nil, "3", false},
		// A named value is a value, not text pasted in: 10 / (2 + 3), never 10 / 2 + 3.
		{"(revenue - cost) / cost * 100", []string{"revenue", "1234.50", "cost", "980.10"}, places(2), "25.96", true},
		{"70 / 2342 * 100", nil, places(2), "2.99", true},
		{"1 / 3", nil, nil, "0.3333333333", true},
		{"2 / 3", nil, nil, "0.6666666667", true},
		{"1 / 3000000", nil, nil, "0.0000003333333333", true},
		{"1 / 8", nil, nil, "0.125", false},
		{"25", nil, places(2), "25.00", false},
		{"2.5", nil, places(0), "3", true},
		{"-2.5", nil, places(0), "-3", true},
		{"1.005", nil, places(2), "1.01", true}, // a binary float gives 1.00
		{"0 - 0.004", nil, places(2), "0.00", true},
		{"round(2 / 3, 2) * 3", nil, nil, "2.01", true},
		{"round(2.50, 1)", nil, nil, "2.5", false},
		{"round(2.5)", nil, nil, "3", true},
		{"min(3, 1.5, 2) + max(3, 1.5, 2)", nil, nil, "4.5", false},
		{"sum(1, 234)", nil, nil, "235", false},
		{"avg(1, 2, 4)", nil, places(3), "2.333", true},
		{"max(a, max(a, 1))", []string{"a", "7"}, nil, "7", false},
		// An argument used again keeps its value.
		{"sum(a, a) + a", []string{"a", "2"}, nil, "6", false},
		{"avg(a, a) - a", []string{"a", "2"}, nil, "0", false},
		{"999999999999999999999999999999 + 0", nil, nil, "999999999999999999999999999999", false},
		{" 1\t+\n2 ", nil, nil, "3", false},
	} {
		got, err := Evaluate(c.expression, inputs(t, c.vars...), c.decimals)
		if err != nil {
			t.Errorf("%s: %v", c.expression, err)
			continue
		}
		if got.Value != c.want || got.Rounded != c.rounded || got.Rounded != (got.Rounding != "") {
			t.Errorf("%s = %+v, want %s rounded %v", c.expression, got, c.want, c.rounded)
		}
	}
}

// Each refusal is by the check it names: the message is that check's own.
func TestEvaluateRefuses(t *testing.T) {
	deep := strings.Repeat("(", MaxDepth) + "1" + strings.Repeat(")", MaxDepth)
	if _, err := Evaluate(deep, nil, nil); err != nil {
		t.Errorf("%d deep: %v", MaxDepth, err)
	}
	longest := strings.Repeat("1+", (MaxExpression-1)/2) + "1"
	if _, err := Evaluate(longest, nil, nil); err != nil {
		t.Errorf("%d characters: %v", len(longest), err)
	}
	for _, c := range []struct {
		expression string
		vars       []string
		decimals   *int
		want       string
	}{
		{"1 / 0", nil, nil, "division by zero"},
		{"a / (b - b)", []string{"a", "1", "b", "2"}, nil, "division by zero at character 3: the divisor, (b - b), is 0"},
		{"a + x", []string{"a", "1"}, nil, `"x" at character 5 has no value`},
		{"a", []string{"a", "1", "b", "2"}, nil, "b is given and the expression does not use it"},
		{"a", []string{"a", "1", "a", "2"}, nil, "a is given twice"},
		{"a", []string{"a b", "1"}, nil, "is not a name"},
		{"a", []string{"1a", "1"}, nil, "is not a name"},
		{"a", []string{"", "1"}, nil, "is not a name"},
		{"a", []string{strings.Repeat("a", MaxName+1), "1"}, nil, "is not a name"},
		{"max(max, 1)", []string{"max", "1"}, nil, "max is a function"},
		{"", nil, nil, "the expression is empty"},
		{"  ", nil, nil, "the expression is empty"},
		{longest + "+1", nil, nil, "at most 1000 are read"},
		{"(" + deep + ")", nil, nil, "nests more than 50 deep"},
		{strings.Repeat("-", MaxDepth+1) + "1", nil, nil, "nests more than 50 deep"},
		{strings.Repeat("max(", MaxDepth+1) + "1", nil, nil, "nests more than 50 deep"},
		{"1,234.50 * 2", nil, nil, `"1,234.50" has a thousands separator`},
		{"sum(1,234)", nil, nil, `"1,234" has a thousands separator`},
		{"1.2.3", nil, nil, "is not a plain number"},
		{"1.", nil, nil, "is not a plain number"},
		{".", nil, nil, "is not a plain number"},
		{"1e5", nil, nil, "is not a plain number"},
		{"0x10", nil, nil, "is not a plain number"},
		{"1_000", nil, nil, "is not a plain number"},
		{"12abc", nil, nil, "is not a plain number"},
		{strings.Repeat("9", MaxDigits+1), nil, nil, "has 31 digits"},
		{"0." + strings.Repeat("1", MaxDigits), nil, nil, "has 31 digits"},
		{"100000000000000000000 * 100000000000000000000", nil, nil, "more than 30 digits before the point"},
		{"1 / 100000000000000000000 / 100000000000000000000", nil, nil, "starts after more than 30 decimals"},
		{"5%", nil, nil, `"%" at character 2 is not part`},
		{"2 ^ 3", nil, nil, `"^" at character 3 is not part`},
		{"$5", nil, nil, `"$" at character 1 is not part`},
		{"5 − 3", nil, nil, `"−" at character 3 is not part`},
		{"2(3)", nil, nil, "follows a value with no sign"},
		{"2 3", nil, nil, "follows a value with no sign"},
		{"max(1 2)", nil, nil, "follows a value with no sign"},
		{"(1 + 2", nil, nil, "ends too soon"},
		{"max(1, 2", nil, nil, "ends too soon"},
		{"1 + 2)", nil, nil, "has nothing to close"},
		{"1 +", nil, nil, "a value is missing"},
		{"()", nil, nil, "a value is missing"},
		{"sum()", nil, nil, "a value is missing"},
		{"sum(1, )", nil, nil, "a value is missing"},
		{"* 2", nil, nil, "has no value before it"},
		{"+2", nil, nil, "has no value before it"},
		{"1, 2", nil, nil, "outside a function's arguments"},
		{"(1, 2)", nil, nil, "outside a function's arguments"},
		{"sum", nil, nil, "a function without its arguments"},
		{"foo(1)", nil, nil, `"foo" at character 1 is not a function`},
		{"round(1, 2, 3)", nil, nil, "round takes a value"},
		{"round(1, 0.5)", nil, nil, "round keeps a whole number"},
		{"round(1, -1)", nil, nil, "round keeps a whole number"},
		{"round(1, 21)", nil, nil, "round keeps a whole number"},
		{"1", nil, places(-1), "0 to 20 decimals"},
		{"1", nil, places(21), "0 to 20 decimals"},
	} {
		got, err := Evaluate(c.expression, inputs(t, c.vars...), c.decimals)
		var refused *Error
		if !errors.As(err, &refused) {
			t.Errorf("%.40s = %+v, %v; want a refusal", c.expression, got, err)
			continue
		}
		if !strings.Contains(refused.Message, c.want) || refused.Hint == "" {
			t.Errorf("%.40s: %q (hint %q), want %q and a hint", c.expression, refused.Message, refused.Hint, c.want)
		}
	}
}

func TestParseNumber(t *testing.T) {
	for text, want := range map[string]string{"980.10": "980.1", "-5": "-5", "0": "0", ".5": "0.5", "007": "7"} {
		v, err := ParseNumber(text)
		if err != nil || v.RatString() != mustRat(t, want) {
			t.Errorf("ParseNumber(%q) = %v, %v", text, v, err)
		}
	}
	for _, bad := range []string{"", "-", "--5", "+5", " 5", "5 ", "$5", "5%", "1,234.50", "12,50", "1e5", "0x1f", "1/2", "NaN", "Inf", "٣", "1_000", "5.", "a"} {
		if v, err := ParseNumber(bad); err == nil {
			t.Errorf("ParseNumber(%q) = %v, want a refusal", bad, v)
		}
	}
}

func mustRat(t *testing.T, text string) string {
	t.Helper()
	v, err := ParseNumber(text)
	if err != nil {
		t.Fatal(err)
	}
	return v.RatString()
}
