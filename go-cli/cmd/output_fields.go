package cmd

import (
	"strings"

	"github.com/spf13/cobra"
)

//go:generate go run ../internal/outputspec/gen

// commandOutput is what a command prints under --json: outputFieldsGen, from
// docs/openapi.yaml and the map in internal/outputspec/commands.go.
type commandOutput struct {
	Rows   string        // where the fields are: data[] for a list, data for one object
	Beside []string      // the answer's other keys
	Note   string        // when a flag or an argument gives another shape
	Fields []outputField // in the document's order
}

// outputField is one key of a row. touches[].position is position in each
// item of touches.
type outputField struct {
	Name        string `json:"name"`
	Type        string `json:"type"`
	Nullable    bool   `json:"nullable,omitempty"`
	Description string `json:"description,omitempty"`
}

// longWithoutOutput is the Long help addOutputHelp found. The command tree
// has the fields as output_fields, and `p202 search` ranks what a command is
// for: a field called compare_roi is not the command for "compare".
var longWithoutOutput = map[*cobra.Command]string{}

// addOutputHelp ends the command's Long help with an Output line naming what
// it prints, from the table `commands --json` lists.
func addOutputHelp(cmds ...*cobra.Command) {
	for _, c := range cmds {
		longWithoutOutput[c] = c.Long
		long := c.Long
		if long == "" {
			long = c.Short + "."
		}
		c.Long = strings.TrimRight(long, "\n") + "\n\n" + outputLine(c.CommandPath())
	}
}

func outputLine(path string) string {
	out, ok := outputFieldsGen[path]
	if !ok {
		panic("no output fields for " + path + " in internal/outputspec/commands.go")
	}
	words := strings.Fields("Output: " + out.Rows + " with " + strings.Join(fieldNames(out.Fields), ", ") + ".")
	if len(out.Beside) > 0 {
		words = append(words, strings.Fields("Beside it: "+strings.Join(out.Beside, ", ")+".")...)
	}
	words = append(words, strings.Fields(out.Note)...)
	// The command line is one word, so it is not broken over two lines.
	words = append(words, "`p202 commands --json "+strings.TrimPrefix(path, "p202 ")+"`", "says", "what", "each", "one", "is.")
	return wrapWords(words, 110)
}

// fieldNames are the fields as a sentence lists them, an object's own in
// brackets after it: touches (position, click_id).
func fieldNames(fields []outputField) []string {
	var names []string
	for i := 0; i < len(fields); {
		name := fields[i].Name
		j := i + 1
		var inner []outputField
		for ; j < len(fields); j++ {
			rest, ok := strings.CutPrefix(fields[j].Name, name)
			if !ok {
				break
			}
			if rest, ok = strings.CutPrefix(strings.TrimPrefix(rest, "[]"), "."); !ok {
				break
			}
			inner = append(inner, outputField{Name: rest})
		}
		if len(inner) > 0 {
			name += " (" + strings.Join(fieldNames(inner), ", ") + ")"
		}
		names = append(names, name)
		i = j
	}
	return names
}

func wrapWords(words []string, width int) string {
	var b strings.Builder
	line := 0
	for _, w := range words {
		switch {
		case line == 0:
		case line+1+len(w) > width:
			b.WriteByte('\n')
			line = 0
		default:
			b.WriteByte(' ')
			line++
		}
		b.WriteString(w)
		line += len(w)
	}
	return b.String()
}
