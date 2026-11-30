package cmd

import (
	"errors"
	"fmt"
	"go/ast"
	"go/parser"
	"go/token"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"

	"github.com/spf13/cobra"
	"github.com/spf13/pflag"

	"p202/internal/api"
)

// The exit code is a function of the error's category, and the two never
// disagree in one envelope (documentation/invariants/api.md, API-22).
// exitCodeForError reads a CLIError's own ExitCode field before the category,
// so the rule rests on every CLIError being built with the pair below.
var exitCodeOfCategory = map[string]string{
	"validation":      "ExitValidation",
	"auth":            "ExitAuth",
	"network":         "ExitNetwork",
	"server":          "ExitServer",
	"partial_failure": "ExitPartialFailure",
	"licence":         "ExitLicence",
	"rate_limited":    "ExitRateLimited",
}

var exitCodeValues = map[string]int{
	"ExitValidation": ExitValidation, "ExitAuth": ExitAuth, "ExitNetwork": ExitNetwork, "ExitServer": ExitServer,
	"ExitPartialFailure": ExitPartialFailure, "ExitLicence": ExitLicence, "ExitRateLimited": ExitRateLimited,
}

// Every `CLIError{...}` literal in the package names a category of the table
// and that category's exit code, each as a literal a reader can check.
func TestEveryCLIErrorLiteralPairsItsCategoryWithItsExitCode(t *testing.T) {
	files, err := filepath.Glob("*.go")
	if err != nil {
		t.Fatal(err)
	}
	fset := token.NewFileSet()
	literals := 0
	for _, name := range files {
		if strings.HasSuffix(name, "_test.go") {
			continue
		}
		src, err := os.ReadFile(name)
		if err != nil {
			t.Fatal(err)
		}
		file, err := parser.ParseFile(fset, name, src, 0)
		if err != nil {
			t.Fatal(err)
		}
		ast.Inspect(file, func(n ast.Node) bool {
			lit, ok := n.(*ast.CompositeLit)
			if !ok {
				return true
			}
			if ident, ok := lit.Type.(*ast.Ident); !ok || ident.Name != "CLIError" {
				return true
			}
			literals++
			at := fset.Position(lit.Pos())
			category, code := "", ""
			for _, elt := range lit.Elts {
				kv, ok := elt.(*ast.KeyValueExpr)
				if !ok {
					t.Errorf("%s: a CLIError built without field names", at)
					return true
				}
				switch kv.Key.(*ast.Ident).Name {
				case "Category":
					if basic, ok := kv.Value.(*ast.BasicLit); ok {
						category, _ = strconv.Unquote(basic.Value)
					}
				case "ExitCode":
					if ident, ok := kv.Value.(*ast.Ident); ok {
						code = ident.Name
					}
				}
			}
			want, known := exitCodeOfCategory[category]
			switch {
			case !known:
				t.Errorf("%s: category %q is not a literal of the taxonomy", at, category)
			case code != want:
				t.Errorf("%s: category %q with exit code %q, want %s", at, category, code, want)
			}
			return true
		})
	}
	if literals < 15 {
		t.Fatalf("found %d CLIError literals; the scan no longer reads them", literals)
	}
}

// Every category, carried by each kind of error and under every wrapping the
// commands use, exits with its own code, and the envelope's exit_code is the
// code of the envelope's category.
func TestTheEnvelopesExitCodeIsItsCategorys(t *testing.T) {
	statuses := map[int]string{400: "validation", 401: "auth", 402: "server", 403: "auth", 404: "validation", 409: "validation",
		422: "validation", 429: "rate_limited", 500: "server", 502: "server", 503: "server"}
	var cases []error
	for category, name := range exitCodeOfCategory {
		cases = append(cases,
			&CLIError{Category: category, Message: "m", ExitCode: exitCodeValues[name]},
			&api.RequestError{Kind: category, Err: errors.New("m")},
			&api.APIError{Status: 418, Category: category, Message: "m"},
		)
	}
	for status := range statuses {
		cases = append(cases, &api.APIError{Status: status, Message: "m"})
	}
	cases = append(cases, errors.New("plain"), validationError("bad"), partialFailureError("some"))
	wraps := []func(error) error{
		func(e error) error { return e },
		func(e error) error { return fmt.Errorf("fetching: %w", e) },
		func(e error) error { return withHint(e, "try again") },
		func(e error) error { return fmt.Errorf("outer: %w", withHint(fmt.Errorf("inner: %w", e), "hint")) },
	}
	for _, base := range cases {
		for i, wrap := range wraps {
			err := wrap(base)
			env := errorEnvelope(err)["error"].(map[string]interface{})
			category := env["category"].(string)
			want, known := exitCodeOfCategory[category]
			if !known {
				t.Errorf("%T (wrap %d): category %q is not in the taxonomy", base, i, category)
				continue
			}
			if env["exit_code"] != exitCodeValues[want] || exitCodeForError(err) != exitCodeValues[want] {
				t.Errorf("%T %v (wrap %d): category %q exits %v, want %d", base, base, i, category, env["exit_code"], exitCodeValues[want])
			}
		}
	}
	for status, category := range statuses {
		if got := api.ErrorCategory(&api.APIError{Status: status}); got != category {
			t.Errorf("HTTP %d is category %q, want %q", status, got, category)
		}
	}
}

// Every flag of every command is registered in kebab-case, and its
// snake_case spelling (and any mix of the two) names that same flag
// (API-23).
func TestEverySpellingOfAFlagNamesTheOneFlag(t *testing.T) {
	flags := 0
	walkCommands(rootCmd, func(c *cobra.Command) {
		for _, set := range []*pflag.FlagSet{c.Flags(), c.PersistentFlags()} {
			set.VisitAll(func(f *pflag.Flag) {
				flags++
				if strings.Contains(f.Name, "_") {
					t.Errorf("%s --%s is registered with an underscore", c.CommandPath(), f.Name)
				}
				parts := strings.Split(f.Name, "-")
				// Every way to write each separator: 2^(parts-1) spellings.
				for mask := 0; mask < 1<<(len(parts)-1); mask++ {
					spelling := parts[0]
					for i, part := range parts[1:] {
						sep := "-"
						if mask&(1<<i) != 0 {
							sep = "_"
						}
						spelling += sep + part
					}
					if got := set.Lookup(spelling); got != f {
						t.Errorf("%s --%s does not name --%s", c.CommandPath(), spelling, f.Name)
					}
				}
			})
		}
	})
	if flags < 500 {
		t.Fatalf("walked %d flags; the command tree was not read", flags)
	}
}
