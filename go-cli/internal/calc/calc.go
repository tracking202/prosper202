// Package calc evaluates one arithmetic expression exactly. Every value is a
// rational number (math/big.Rat), so 0.1 + 0.2 is 0.3 and nothing is rounded
// until the result is written out.
package calc

import (
	"fmt"
	"math/big"
	"strings"
)

// Bounds on what is read. An expression this long or this deep is a mistake
// or an attack, and a figure of more digits is not one a report holds.
const (
	MaxExpression = 1000 // bytes
	MaxDepth      = 50   // parentheses, function calls and minus signs inside each other
	MaxDigits     = 30   // of a number written, and before the point of a result
	MaxDecimals   = 20   // a result is rounded to, or written in full with
	MaxName       = 64
)

// autoDecimals is how many decimals a result that never ends is rounded to
// when no number is asked for; a small one keeps autoFigures figures.
const (
	autoDecimals = 10
	autoFigures  = 10
)

// Functions are the names an expression can call, and no input can take.
var Functions = []string{"round", "min", "max", "sum", "avg"}

// Error is a refusal of the input: what is wrong, and what to do about it.
type Error struct {
	Message string
	Hint    string
}

func (e *Error) Error() string { return e.Message }

func refuse(hint, format string, args ...interface{}) *Error {
	return &Error{Message: fmt.Sprintf(format, args...), Hint: hint}
}

// Input is a named value of the expression.
type Input struct {
	Name  string
	Value *big.Rat
}

// Result is the value of an expression, as decimal text.
type Result struct {
	Value string
	// Rounded: Value is not the exact answer. Rounding says what rounded it.
	Rounded  bool
	Rounding string
}

// Evaluate works out expression with inputs. decimals is how many decimals to
// round the result to, half away from zero; nil gives it in full where it ends.
func Evaluate(expression string, inputs []Input, decimals *int) (Result, error) {
	if strings.TrimSpace(expression) == "" {
		return Result{}, refuse("Give one, for example `p202 calc '(revenue - cost) / cost * 100' --var revenue=1234.50 --var cost=980.10`.", "the expression is empty")
	}
	if len(expression) > MaxExpression {
		return Result{}, refuse("Work it out in steps, or name a repeated part with --var.", "the expression is %d characters; at most %d are read", len(expression), MaxExpression)
	}
	if decimals != nil && (*decimals < 0 || *decimals > MaxDecimals) {
		return Result{}, refuse("Leave it out for the exact result.", "a result is rounded to 0 to %d decimals, not %d", MaxDecimals, *decimals)
	}
	p := &parser{src: expression, values: map[string]*big.Rat{}, used: map[string]bool{}}
	for _, in := range inputs {
		if err := CheckName(in.Name); err != nil {
			return Result{}, err
		}
		if _, twice := p.values[in.Name]; twice {
			return Result{}, refuse("Give each input one value; use another name for the second.", "%s is given twice", in.Name)
		}
		p.values[in.Name] = in.Value
		p.names = append(p.names, in.Name)
	}
	if err := p.next(); err != nil {
		return Result{}, err
	}
	value, err := p.sum()
	if err != nil {
		return Result{}, err
	}
	if p.tok.kind != tokEnd {
		return Result{}, p.unexpected()
	}
	for _, name := range p.names {
		if !p.used[name] {
			return Result{}, refuse("Use it in the expression, or leave it out: an input nobody reads is usually a misspelled name.", "%s is given and the expression does not use it", name)
		}
	}
	return write(value, decimals, p.rounded)
}

// CheckName refuses a name an expression could not hold.
func CheckName(name string) error {
	ok := name != "" && len(name) <= MaxName && isLetter(name[0])
	for i := 0; ok && i < len(name); i++ {
		ok = isLetter(name[i]) || isDigit(name[i])
	}
	if !ok {
		return refuse(fmt.Sprintf("Use letters, digits and underscores, starting with a letter, at most %d: cost, revenue_a.", MaxName), "%q is not a name an expression can use", clip(name))
	}
	if isFunction(name) {
		return refuse("Give the input another name.", "%s is a function, so an input cannot have that name", name)
	}
	return nil
}

func isFunction(name string) bool {
	for _, f := range Functions {
		if f == name {
			return true
		}
	}
	return false
}

// ParseNumber reads one plain decimal number: an optional minus sign, digits
// and at most one point.
func ParseNumber(text string) (*big.Rat, error) {
	digits, negative := strings.CutPrefix(text, "-")
	if digits == "" || (!isDigit(digits[0]) && digits[0] != '.') || numberEnd(digits, 0) != len(digits) {
		return nil, notANumber(text)
	}
	value, err := parseDigits(digits)
	if err != nil {
		return nil, err
	}
	if negative {
		value.Neg(value)
	}
	return value, nil
}

const plainNumber = "Write it as digits with a point for decimals: 1234.50, without a thousands separator, a currency sign, a percent sign or an exponent."

func notANumber(text string) *Error {
	return refuse(plainNumber, "%q is not a plain number", clip(text))
}

// numberEnd is where the run of characters that reads as one number stops:
// digits and points, letters and underscores stuck to them (12abc, 1_000,
// 1e5), and a comma with three digits after it (1,234).
func numberEnd(s string, i int) int {
	for i < len(s) {
		switch {
		case isDigit(s[i]), isLetter(s[i]), s[i] == '.':
			i++
		case s[i] == ',' && i+3 < len(s) && isDigit(s[i+1]) && isDigit(s[i+2]) && isDigit(s[i+3]) && (i+4 == len(s) || !isDigit(s[i+4])):
			i += 4
		default:
			return i
		}
	}
	return i
}

func parseDigits(text string) (*big.Rat, error) {
	if strings.Contains(text, ",") {
		return nil, refuse("Write it without the comma (1234.50). Between a function's arguments, put a space after the comma: sum(1, 234).", "%q has a thousands separator", clip(text))
	}
	whole, fraction, point := strings.Cut(text, ".")
	for _, part := range []string{whole, fraction} {
		for i := 0; i < len(part); i++ {
			if !isDigit(part[i]) {
				return nil, notANumber(text)
			}
		}
	}
	if point && fraction == "" || whole == "" && !point {
		return nil, notANumber(text)
	}
	if len(whole)+len(fraction) > MaxDigits {
		return nil, refuse("Check the figure; a report's own numbers are far shorter.", "%q has %d digits; at most %d are read", clip(text), len(whole)+len(fraction), MaxDigits)
	}
	value, ok := new(big.Rat).SetString(text)
	if !ok {
		return nil, notANumber(text)
	}
	return value, nil
}

type tokenKind int

const (
	tokEnd tokenKind = iota
	tokNumber
	tokName
	tokSymbol
)

type token struct {
	kind tokenKind
	text string
	at   int // byte offset
}

type parser struct {
	src     string
	pos     int
	tok     token
	names   []string
	values  map[string]*big.Rat
	used    map[string]bool
	depth   int
	rounded bool // a round() changed a value
}

// next reads the next token into p.tok.
func (p *parser) next() error {
	for p.pos < len(p.src) && strings.IndexByte(" \t\r\n", p.src[p.pos]) >= 0 {
		p.pos++
	}
	start := p.pos
	if start == len(p.src) {
		p.tok = token{kind: tokEnd, at: start}
		return nil
	}
	c := p.src[start]
	switch {
	case isDigit(c) || c == '.':
		p.pos = numberEnd(p.src, start)
		p.tok = token{tokNumber, p.src[start:p.pos], start}
	case isLetter(c):
		for p.pos < len(p.src) && (isLetter(p.src[p.pos]) || isDigit(p.src[p.pos])) {
			p.pos++
		}
		p.tok = token{tokName, p.src[start:p.pos], start}
	case strings.IndexByte("+-*/(),", c) >= 0:
		p.pos++
		p.tok = token{tokSymbol, string(c), start}
	default:
		shown := string([]rune(p.src[start:])[:1])
		hint := "An expression holds numbers, the names given with --var, + - * / ( ) and " + strings.Join(Functions, ", ") + "."
		switch shown {
		case "%":
			hint = "For a percentage, multiply by 100: `p202 calc 'part / whole * 100' --var part=3 --var whole=8`."
		case "^":
			hint = "There is no power; write the multiplication out: a * a."
		case "$", "€", "£":
			hint = plainNumber
		case "−", "–", "×", "÷":
			hint = "Use the plain signs - * and /."
		}
		return refuse(hint, "%q at character %d is not part of an expression", shown, start+1)
	}
	return nil
}

func (p *parser) is(symbol string) bool { return p.tok.kind == tokSymbol && p.tok.text == symbol }

// unexpected is the refusal of the token at hand where it cannot stand.
func (p *parser) unexpected() *Error {
	switch {
	case p.tok.kind == tokEnd:
		return refuse("Finish it: a value is missing after the last sign, or a ) for an open (.", "the expression ends too soon")
	case p.is(","):
		return refuse("A comma only separates a function's arguments: max(a, b). Write 1234.50 without a thousands separator.", "a comma at character %d is outside a function's arguments", p.tok.at+1)
	case p.is(")"):
		return refuse("Check that each ) has its (, and that a value stands before it.", "a ) at character %d has nothing to close", p.tok.at+1)
	case p.tok.kind == tokNumber, p.tok.kind == tokName, p.is("("):
		return refuse("Put + - * or / between two values; multiplication is always written: 2 * (a + b).", "%q at character %d follows a value with no sign between them", clip(p.tok.text), p.tok.at+1)
	}
	return refuse("A sign goes between two values; only - can stand before one.", "%q at character %d has no value before it", p.tok.text, p.tok.at+1)
}

func (p *parser) enter() error {
	p.depth++
	if p.depth > MaxDepth {
		return refuse("Work it out in steps, or name an inner part with --var.", "the expression nests more than %d deep", MaxDepth)
	}
	return nil
}

func (p *parser) sum() (*big.Rat, error) {
	left, err := p.product()
	for err == nil && (p.is("+") || p.is("-")) {
		minus := p.is("-")
		if err = p.next(); err != nil {
			break
		}
		var right *big.Rat
		if right, err = p.product(); err != nil {
			break
		}
		if minus {
			left = new(big.Rat).Sub(left, right)
		} else {
			left = new(big.Rat).Add(left, right)
		}
	}
	return left, err
}

func (p *parser) product() (*big.Rat, error) {
	left, err := p.value()
	for err == nil && (p.is("*") || p.is("/")) {
		divide, at := p.is("/"), p.tok.at
		if err = p.next(); err != nil {
			break
		}
		from := p.tok.at
		var right *big.Rat
		if right, err = p.value(); err != nil {
			break
		}
		if !divide {
			left = new(big.Rat).Mul(left, right)
			continue
		}
		if right.Sign() == 0 {
			divisor := strings.TrimSpace(p.src[from:p.tok.at])
			return nil, refuse("There is no such figure: say it is undefined (no clicks, no cost, no sales), not 0.", "division by zero at character %d: the divisor, %s, is 0", at+1, clip(divisor))
		}
		left = new(big.Rat).Quo(left, right)
	}
	return left, err
}

func (p *parser) value() (*big.Rat, error) {
	tok := p.tok
	switch {
	case tok.kind == tokNumber:
		v, err := parseDigits(tok.text)
		if err != nil {
			return nil, err
		}
		return v, p.next()
	case tok.kind == tokName:
		if err := p.next(); err != nil {
			return nil, err
		}
		if p.is("(") {
			return p.call(tok)
		}
		v, ok := p.values[tok.text]
		if !ok {
			return nil, p.unknownName(tok)
		}
		p.used[tok.text] = true
		return v, nil
	case p.is("-"):
		if err := p.enter(); err != nil {
			return nil, err
		}
		defer func() { p.depth-- }()
		if err := p.next(); err != nil {
			return nil, err
		}
		v, err := p.value()
		if err != nil {
			return nil, err
		}
		return new(big.Rat).Neg(v), nil
	case p.is("("):
		if err := p.enter(); err != nil {
			return nil, err
		}
		defer func() { p.depth-- }()
		if err := p.next(); err != nil {
			return nil, err
		}
		v, err := p.sum()
		if err != nil {
			return nil, err
		}
		if !p.is(")") {
			return nil, p.unexpected()
		}
		return v, p.next()
	case p.is(")"), p.tok.kind == tokEnd:
		return nil, refuse("A value is missing: a number, a name given with --var, or a function.", "a value is missing at character %d", tok.at+1)
	}
	return nil, p.unexpected()
}

func (p *parser) unknownName(tok token) error {
	if isFunction(tok.text) {
		return refuse("Give its values in parentheses: "+tok.text+"(a, b).", "%s at character %d is a function without its arguments", tok.text, tok.at+1)
	}
	hint := "Give it a value: --var " + clip(tok.text) + "=<number>."
	if len(p.names) > 0 {
		hint += " Given: " + strings.Join(p.names, ", ") + "."
	}
	return refuse(hint, "%q at character %d has no value", clip(tok.text), tok.at+1)
}

// call works out a function; p.tok is its opening parenthesis.
func (p *parser) call(name token) (*big.Rat, error) {
	if !isFunction(name.text) {
		return nil, refuse("The functions are "+strings.Join(Functions, ", ")+". To multiply, write the sign: a * (b + c).", "%q at character %d is not a function", clip(name.text), name.at+1)
	}
	if err := p.enter(); err != nil {
		return nil, err
	}
	defer func() { p.depth-- }()
	var args []*big.Rat
	for {
		if err := p.next(); err != nil { // past the ( or the comma
			return nil, err
		}
		v, err := p.sum()
		if err != nil {
			return nil, err
		}
		args = append(args, v)
		if !p.is(",") {
			break
		}
	}
	if !p.is(")") {
		return nil, p.unexpected()
	}
	if err := p.next(); err != nil {
		return nil, err
	}
	if name.text == "round" {
		return p.round(args)
	}
	total := new(big.Rat)
	low, high := args[0], args[0]
	for _, v := range args {
		total.Add(total, v)
		if v.Cmp(low) < 0 {
			low = v
		}
		if v.Cmp(high) > 0 {
			high = v
		}
	}
	switch name.text {
	case "min":
		return low, nil
	case "max":
		return high, nil
	case "avg":
		return total.Quo(total, new(big.Rat).SetInt64(int64(len(args)))), nil
	}
	return total, nil
}

func (p *parser) round(args []*big.Rat) (*big.Rat, error) {
	places := 0
	if len(args) > 2 {
		return nil, refuse("round(value) or round(value, decimals).", "round takes a value and how many decimals to keep, not %d values", len(args))
	}
	if len(args) == 2 {
		if !args[1].IsInt() || args[1].Sign() < 0 || args[1].Cmp(new(big.Rat).SetInt64(MaxDecimals)) > 0 {
			return nil, refuse("round(value, 2) keeps two decimals.", "round keeps a whole number of decimals from 0 to %d", MaxDecimals)
		}
		places = int(args[1].Num().Int64())
	}
	rounded, ok := new(big.Rat).SetString(args[0].FloatString(places))
	if !ok {
		return nil, refuse("Leave round() out and use --round.", "the value could not be rounded")
	}
	if rounded.Cmp(args[0]) != 0 {
		p.rounded = true
	}
	return rounded, nil
}

// write is value as decimal text: rounded to decimals when they are asked
// for, else in full when it ends within MaxDecimals, else rounded.
func write(value *big.Rat, decimals *int, roundedInside bool) (Result, error) {
	limit := new(big.Rat).SetInt(new(big.Int).Exp(big.NewInt(10), big.NewInt(MaxDigits), nil))
	size := new(big.Rat).Abs(value)
	if size.Cmp(limit) >= 0 {
		return Result{}, refuse("Check the inputs and the signs; a report's own numbers are far shorter.", "the result has more than %d digits before the point", MaxDigits)
	}
	var places int
	if decimals != nil {
		places = *decimals
	} else if size.Sign() > 0 && size.Cmp(new(big.Rat).Inv(limit)) < 0 {
		return Result{}, refuse("Check the inputs and the signs, or give --round.", "the result is not 0 and starts after more than %d decimals", MaxDigits)
	} else {
		n, exact := value.FloatPrec()
		if !exact || n > MaxDecimals {
			n = autoDecimals
			// A small figure keeps its leading figures: 0.00000000001 is not 0.
			floor := new(big.Rat).SetFrac(big.NewInt(1), new(big.Int).Exp(big.NewInt(10), big.NewInt(int64(autoDecimals-autoFigures+1)), nil))
			for scaled := new(big.Rat).Set(size); scaled.Cmp(floor) < 0; n++ {
				scaled.Mul(scaled, new(big.Rat).SetInt64(10))
			}
		}
		places = n
	}
	// FloatString rounds half away from zero.
	text := value.FloatString(places)
	written, ok := new(big.Rat).SetString(text)
	if !ok {
		return Result{}, refuse("Try --round 2.", "the result could not be written")
	}
	if written.Sign() == 0 {
		text = strings.TrimPrefix(text, "-")
	}
	out := Result{Value: text}
	var how []string
	if roundedInside {
		how = append(how, "by round() inside the expression")
	}
	if written.Cmp(value) != 0 {
		how = append(how, fmt.Sprintf("to %d decimals", places))
	}
	if len(how) > 0 {
		out.Rounded = true
		out.Rounding = strings.Join(how, ", then ") + ", half away from zero"
	}
	return out, nil
}

func isDigit(c byte) bool { return c >= '0' && c <= '9' }

func isLetter(c byte) bool {
	return c == '_' || c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z'
}

// clip shortens text quoted back in a refusal.
func clip(s string) string {
	if r := []rune(s); len(r) > 40 {
		return string(r[:40]) + "…"
	}
	return s
}
