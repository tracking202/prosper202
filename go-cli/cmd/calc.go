package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math/big"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"github.com/spf13/cobra"

	"p202/internal/calc"
	"p202/internal/output"
)

// calcPickMaxBytes bounds the JSON --pick reads from stdin.
const calcPickMaxBytes = 16 << 20

// calcExpressionPattern is what the MCP tool takes as an expression; the
// parser reads what is in it.
var calcExpressionPattern = regexp.MustCompile(`^.{1,1000}$`)

// calcInput is one named value, as the answer shows it.
type calcInput struct {
	Name  string
	Value json.Number
	From  string // the path it was read at (--pick)
}

const calcExample = "`p202 calc '(revenue - cost) / cost * 100' --var revenue=1234.50 --var cost=980.10 --round 2`"

var calcCmd = &cobra.Command{
	Use:   "calc <expression>",
	Short: "Work out an arithmetic expression exactly, showing its inputs (offline)",
	Long: "Works out one expression with + - * / ( ), a minus sign, and round(x, decimals), min, max, sum and avg.\n" +
		"The arithmetic is exact: 0.1 + 0.2 is 0.3. The answer repeats the expression and the inputs and says\n" +
		"whether the result was rounded, so anyone can check it or run it again. It needs no install.\n\n" +
		"Name each input with --var. --pick reads one out of JSON piped in: a path of keys and row numbers\n" +
		"(the first row is 0), such as data.0.total_cost. An input nothing uses is refused.\n\n" +
		"A result that never ends (1 / 3) is rounded to 10 decimals or more; --round sets how many. Rounding is\n" +
		"half away from zero. An expression that starts with - goes in parentheses. No dates, no time zones and\n" +
		"no currency conversion.",
	Example: "  p202 calc '(revenue - cost) / cost * 100' --var revenue=1234.50 --var cost=980.10 --round 2\n" +
		"  p202 report breakdown --breakdown keyword --json | p202 calc 'a / b' --pick a=data.0.total_clicks --pick b=data.1.total_clicks",
	Args: func(cmd *cobra.Command, args []string) error {
		switch {
		case len(args) == 0:
			return validationError("an expression is needed").WithHint("For example %s.", calcExample)
		case len(args) > 1:
			return validationError("the expression came as %d words", len(args)).
				WithHint("Quote it, so the shell passes it whole: %s.", calcExample)
		}
		return nil
	},
	RunE: func(cmd *cobra.Command, args []string) error {
		vars, _ := cmd.Flags().GetStringArray("var")
		picks, _ := cmd.Flags().GetStringArray("pick")
		var shown []calcInput
		var inputs []calc.Input
		for _, given := range vars {
			name, text, ok := strings.Cut(given, "=")
			if !ok {
				return validationError("--var %q has no value", given).WithHint("Write it as name=number: --var cost=980.10.")
			}
			name, text = strings.TrimSpace(name), strings.TrimSpace(text)
			value, err := calc.ParseNumber(text)
			if err != nil {
				return calcRefusal("--var "+name+": ", err)
			}
			shown = append(shown, calcInput{Name: name, Value: calcNumber(text)})
			inputs = append(inputs, calc.Input{Name: name, Value: value})
		}
		if len(picks) > 0 {
			doc, err := readCalcDocument()
			if err != nil {
				return err
			}
			for _, given := range picks {
				name, path, ok := strings.Cut(given, "=")
				name, path = strings.TrimSpace(name), strings.TrimSpace(path)
				if !ok || path == "" {
					return validationError("--pick %q has no path", given).WithHint("Write it as name=path: --pick cost=data.0.total_cost.")
				}
				text, value, err := calcPick(doc, path)
				if err != nil {
					return err
				}
				shown = append(shown, calcInput{Name: name, Value: calcNumber(text), From: path})
				inputs = append(inputs, calc.Input{Name: name, Value: value})
			}
		}
		var decimals *int
		if cmd.Flags().Changed("round") {
			n, _ := cmd.Flags().GetInt("round")
			decimals = &n
		}
		result, err := calc.Evaluate(args[0], inputs, decimals)
		if err != nil {
			return calcRefusal("", err)
		}
		return printCalc(args[0], shown, result)
	},
}

// calcRefusal is a refusal of internal/calc as this CLI reports one.
func calcRefusal(prefix string, err error) error {
	var refused *calc.Error
	if errors.As(err, &refused) {
		return validationError("%s%s", prefix, refused.Message).WithHint("%s", refused.Hint)
	}
	return err
}

// calcNumber is a number the calculator read, spelled as JSON allows: 007 and
// .5 are numbers to a person and not to a JSON parser.
func calcNumber(text string) json.Number {
	digits, negative := strings.CutPrefix(text, "-")
	digits = strings.TrimLeft(digits, "0")
	if digits == "" || digits[0] == '.' || digits[0] == 'e' || digits[0] == 'E' {
		digits = "0" + digits
	}
	if negative {
		digits = "-" + digits
	}
	return json.Number(digits)
}

func readCalcDocument() (interface{}, error) {
	const pipe = "Pipe a report's JSON in: `p202 report summary --json | p202 calc 'net / cost' --pick net=data.total_net --pick cost=data.total_cost`."
	if isTerminal(os.Stdin) {
		return nil, validationError("--pick reads JSON piped in, and nothing is piped").WithHint(pipe)
	}
	raw, err := io.ReadAll(io.LimitReader(os.Stdin, calcPickMaxBytes+1))
	if err != nil {
		return nil, withHint(fmt.Errorf("reading the JSON piped in: %w", err), pipe)
	}
	switch {
	case len(raw) > calcPickMaxBytes:
		return nil, validationError("the JSON piped in is over %d bytes", calcPickMaxBytes).WithHint("Narrow the report with a filter or --limit.")
	case strings.TrimSpace(string(raw)) == "":
		return nil, validationError("--pick reads JSON piped in, and nothing came").
			WithHint("The command before the pipe printed no answer: run it alone and read its error.")
	}
	var doc interface{}
	if err := decodeOneJSON(raw, &doc); err != nil {
		return nil, validationError("what was piped in is not one JSON document: %s", err).
			WithHint("Give the report --json, not --ndjson, --csv or a table.")
	}
	dup, err := jsonDuplicateKey(raw, "")
	if err != nil {
		return nil, validationError("what was piped in is not one JSON document: %s", err).WithHint("Give the report --json.")
	}
	if dup != "" {
		return nil, validationError("the JSON piped in gives %s twice", dup).WithHint("Only one of the two could be read: remove the other.")
	}
	return doc, nil
}

// calcPick reads the number at path: keys and row numbers with points between.
func calcPick(doc interface{}, path string) (string, *big.Rat, error) {
	at := doc
	walked := "the document"
	for _, step := range strings.Split(path, ".") {
		switch v := at.(type) {
		case map[string]interface{}:
			next, ok := v[step]
			if !ok {
				return "", nil, validationError("--pick %s: %s has no %q", path, walked, step).
					WithHint("Its keys: %s.", strings.Join(calcKeys(v), ", "))
			}
			at = next
		case []interface{}:
			i, err := strconv.Atoi(step)
			if err != nil || i < 0 || i >= len(v) || strconv.Itoa(i) != step {
				if len(v) == 0 {
					return "", nil, validationError("--pick %s: %s has no rows", path, walked).
						WithHint("The report answered none: say so, or widen its period or filters.")
				}
				return "", nil, validationError("--pick %s: %s has rows 0 to %d, not %q", path, walked, len(v)-1, step).
					WithHint("Name a row by its place in the answer; the first is 0.")
			}
			at = v[i]
		default:
			return "", nil, validationError("--pick %s: %s is a single value, with no %q in it", path, walked, step).
				WithHint("End the path at the value: --pick name=data.0.total_cost.")
		}
		if walked == "the document" {
			walked = step
		} else {
			walked += "." + step
		}
	}
	var text string
	switch v := at.(type) {
	case json.Number:
		text = v.String()
	case string:
		text = v
	case nil:
		return "", nil, validationError("--pick %s: the value is null", path).
			WithHint("The report has no figure there (nothing to divide by, or hidden from this key's role): say so, do not count it as 0.")
	default:
		return "", nil, validationError("--pick %s: the value is not a number", path).
			WithHint("Point it at one figure, such as data.0.total_cost.")
	}
	plain, err := calcPlainNumber(text)
	if err != nil {
		return "", nil, calcRefusal("--pick "+path+": ", err)
	}
	value, err := calc.ParseNumber(plain)
	if err != nil {
		return "", nil, calcRefusal("--pick "+path+": ", err)
	}
	return plain, value, nil
}

// calcPlainNumber writes a JSON number with an exponent (1.0e-5, as PHP
// spells a small float) as plain digits; anything else is as it was.
func calcPlainNumber(text string) (string, error) {
	mantissa, exponent, ok := strings.Cut(strings.ToLower(text), "e")
	if !ok {
		return text, nil
	}
	shift, err := strconv.Atoi(exponent)
	if err != nil || shift < -calc.MaxDigits || shift > calc.MaxDigits {
		return "", &calc.Error{Message: fmt.Sprintf("%q is out of range", text), Hint: "Check the figure; a report's own numbers are far smaller."}
	}
	value, err := calc.ParseNumber(mantissa)
	if err != nil {
		return "", err
	}
	power := new(big.Rat).SetInt(new(big.Int).Exp(big.NewInt(10), big.NewInt(int64(max(shift, -shift))), nil))
	if shift < 0 {
		power.Inv(power)
	}
	value.Mul(value, power)
	places, _ := value.FloatPrec()
	return value.FloatString(places), nil
}

// calcKeys lists an object's keys for a refusal, sorted, the first twenty.
func calcKeys(v map[string]interface{}) []string {
	keys := make([]string, 0, len(v))
	for k := range v {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	if len(keys) > 20 {
		keys = append(keys[:20:20], fmt.Sprintf("and %d more", len(keys)-20))
	}
	return keys
}

func printCalc(expression string, inputs []calcInput, result calc.Result) error {
	switch {
	case quietOutput:
		fmt.Println(result.Value)
		return nil
	case setupMachineOutput():
		// Maps, not structs: --csv writes a nested value as JSON only for these.
		listed := make([]any, 0, len(inputs))
		for _, in := range inputs {
			row := map[string]any{"name": in.Name, "value": in.Value}
			if in.From != "" {
				row["from"] = in.From
			}
			listed = append(listed, row)
		}
		data := map[string]any{
			"expression": expression,
			"inputs":     listed,
			"result":     json.Number(result.Value),
			"rounded":    result.Rounded,
		}
		if result.Rounded {
			data["rounding"] = result.Rounding
		}
		return output.RenderExactObject(map[string]any{"data": data}, renderOpts())
	}
	line := result.Value
	if result.Rounded {
		line += "  (rounded " + result.Rounding + ")"
	}
	fmt.Println(line)
	fmt.Println("  = " + strings.Join(strings.Fields(expression), " "))
	for _, in := range inputs {
		line := "  " + in.Name + " = " + in.Value.String()
		if in.From != "" {
			line += "  (" + in.From + ")"
		}
		fmt.Println(line)
	}
	return nil
}

func init() {
	calcCmd.Flags().StringArray("var", nil, "An input as name=number, such as cost=980.10; repeat for each")
	calcCmd.Flags().StringArray("pick", nil, "An input as name=path, read from the JSON piped in, such as cost=data.0.total_cost; repeat for each")
	calcCmd.Flags().Int("round", 0, "Round the result to this many decimals (0 to 20)")
	calcCmd.SetFlagErrorFunc(func(cmd *cobra.Command, err error) error {
		if strings.HasPrefix(err.Error(), "unknown shorthand flag") {
			return withHint(err, "An expression that starts with - reads as a flag: put it in parentheses, `p202 calc '(-a + b)' --var a=1 --var b=2`.")
		}
		return err
	})
	rootCmd.AddCommand(calcCmd)
}
