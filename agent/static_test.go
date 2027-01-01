package main

import (
	"go/ast"
	"go/parser"
	"go/token"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"testing"

	"p202-agent/internal/helper"
)

// What the agent ships may start a program in two places and listen in none.
// Every use of the packages that can do either is held to this list by name.
func TestTheAgentListensNowhereAndStartsProgramsInTwoPlaces(t *testing.T) {
	watched := map[string][]string{
		"os/exec":                    {"agent.go", "internal/helper/runner.go"},
		"net":                        {},
		"net/http/httptest":          {},
		"net/rpc":                    {},
		"plugin":                     {},
		"unsafe":                     {},
		"C":                          {},
		"p202-agent/internal/helper": {"agent.go", "main.go"},
	}
	forbidden := map[string][]string{
		"net/http": {"ListenAndServe", "ListenAndServeTLS", "Serve", "ServeTLS", "Server"},
		"os":       {"StartProcess"},
		"syscall":  {"Exec", "ForkExec", "StartProcess", "Socket", "Bind", "Listen", "Syscall", "RawSyscall", "Syscall6", "RawSyscall6"},
	}
	starts := map[string]int{}
	files := 0
	err := filepath.WalkDir(".", func(path string, _ fs.DirEntry, err error) error {
		if err != nil || !strings.HasSuffix(path, ".go") || strings.HasSuffix(path, "_test.go") || strings.HasPrefix(path, "internal/fakeplane/") {
			return err
		}
		files++
		tree, err := parser.ParseFile(token.NewFileSet(), path, nil, 0)
		if err != nil {
			return err
		}
		names := map[string]string{}
		for _, spec := range tree.Imports {
			imported := strings.Trim(spec.Path.Value, `"`)
			if allowed, ok := watched[imported]; ok && !slices.Contains(allowed, path) {
				t.Errorf("%s imports %s", path, imported)
			}
			if spec.Name != nil {
				t.Errorf("%s gives %s another name, which this test does not follow", path, imported)
			}
			names[imported[strings.LastIndex(imported, "/")+1:]] = imported
		}
		ast.Inspect(tree, func(node ast.Node) bool {
			selector, ok := node.(*ast.SelectorExpr)
			if !ok {
				return true
			}
			if root, ok := selector.X.(*ast.Ident); ok {
				if slices.Contains(forbidden[names[root.Name]], selector.Sel.Name) {
					t.Errorf("%s uses %s.%s", path, root.Name, selector.Sel.Name)
				}
				if names[root.Name] == "os/exec" && strings.HasPrefix(selector.Sel.Name, "Command") {
					starts[path]++
				}
			}
			return true
		})
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	if files < 10 || len(starts) != 2 || starts["agent.go"] != 1 || starts["internal/helper/runner.go"] != 1 {
		t.Errorf("%d files; programs are started at %v", files, starts)
	}
}

// The helper makes the user bin/p202-install would have made.
func TestThePrivilegesAreTheInstallers(t *testing.T) {
	source, err := os.ReadFile("../202-config/Install/AdminProvisioner.php")
	if err != nil {
		t.Fatal(err)
	}
	list := regexp.MustCompile(`(?s)PRIVILEGES = \[(.*?)\]`).FindSubmatch(source)
	if list == nil {
		t.Fatal("AdminProvisioner::PRIVILEGES was not found")
	}
	var names []string
	for _, name := range regexp.MustCompile(`'([A-Z ]+)'`).FindAllSubmatch(list[1], -1) {
		names = append(names, string(name[1]))
	}
	if got := strings.Join(names, ", "); got != helper.Privileges {
		t.Errorf("the installer grants %q, the helper %q", got, helper.Privileges)
	}
}
