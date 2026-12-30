package forecast

import (
	"go/ast"
	"go/parser"
	"go/token"
	"strconv"
	"testing"
)

// TestCoherentNamesItsPerClickRate holds the name of the driver leads are composed from. It is leads ÷ clicks, so it
// is click_conv_rate, as `p202 report breakeven` names that rate; conv_rate is the reports' leads ÷ click-throughs.
func TestCoherentNamesItsPerClickRate(t *testing.T) {
	f, err := parser.ParseFile(token.NewFileSet(), "coherent.go", nil, 0)
	if err != nil {
		t.Fatal(err)
	}
	names := map[string]bool{}
	ast.Inspect(f, func(n ast.Node) bool {
		if lit, ok := n.(*ast.BasicLit); ok && lit.Kind == token.STRING {
			if s, err := strconv.Unquote(lit.Value); err == nil {
				names[s] = true
			}
		}
		return true
	})
	if names["conv_rate"] {
		t.Error("coherent.go names a series conv_rate: its rate is leads ÷ clicks, click_conv_rate")
	}
	if !names["click_conv_rate"] {
		t.Error("coherent.go names no series click_conv_rate, the leads ÷ clicks driver")
	}
}
