// Command gen writes cmd/output_fields_gen.go. `go generate ./...` runs it
// from cmd/.
package main

import (
	"fmt"
	"os"
	"path/filepath"

	"p202/internal/outputspec"
)

func main() {
	if err := run(); err != nil {
		fmt.Fprintln(os.Stderr, "output_fields_gen.go:", err)
		os.Exit(1)
	}
}

func run() error {
	doc, err := os.ReadFile(filepath.Join("..", "..", "docs", "openapi.yaml"))
	if err != nil {
		return err
	}
	src, err := outputspec.Generate(doc, outputspec.Commands)
	if err != nil {
		return err
	}
	return os.WriteFile("output_fields_gen.go", src, 0o644)
}
