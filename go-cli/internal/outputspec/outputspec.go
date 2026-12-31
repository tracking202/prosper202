// Package outputspec writes the output fields `p202 commands --json` lists:
// the keys of what each command prints, read from docs/openapi.yaml for the
// operation behind it (Commands), into cmd/output_fields_gen.go.
//
// Run `go generate ./...` from go-cli/ after a change to either.
// TestOutputFieldsMatchTheOpenAPIDocument holds the checked-in file to it.
package outputspec

import (
	"bytes"
	"errors"
	"fmt"
	"go/format"
	"regexp"
	"slices"
	"strings"

	"go.yaml.in/yaml/v3"
)

// Command is a command and where its answer is documented.
type Command struct {
	Path      string
	Operation string
	// Only keeps these of the operation's row fields, for a command that picks
	// from them; Omit leaves some out that the command never asks for.
	Only, Omit []string
	// Add are the fields the command computes. The document has no word on
	// them, so TestComputedOutputFieldsAreListed runs the command.
	Add []Field
	// Beside is which of the operation's keys beside data the command prints,
	// when that is not all of them.
	Beside []string
	// Note says when a flag or an argument gives another shape.
	Note string
}

// Field is one key of a row. A dot is a key of the object before it and []
// a list's items: touches[].position.
type Field struct {
	Name, Type  string
	Nullable    bool
	Description string
}

type output struct {
	Command
	rows   string
	fields []Field
	beside []string
}

// Generate is cmd/output_fields_gen.go for commands, from the OpenAPI
// document doc.
func Generate(doc []byte, commands []Command) ([]byte, error) {
	var root yaml.Node
	if err := yaml.Unmarshal(doc, &root); err != nil {
		return nil, fmt.Errorf("reading the OpenAPI document: %w", err)
	}
	if len(root.Content) != 1 {
		return nil, errors.New("the OpenAPI document is empty")
	}
	s := spec{root: root.Content[0]}
	var b bytes.Buffer
	b.WriteString("// Code generated from docs/openapi.yaml by go generate; DO NOT EDIT.\n\npackage cmd\n\n" +
		"var outputFieldsGen = map[string]commandOutput{\n")
	for _, c := range commands {
		out, err := s.output(c)
		if err != nil {
			return nil, fmt.Errorf("%s: %w", c.Path, err)
		}
		fmt.Fprintf(&b, "%q: {\nRows: %q,\n", c.Path, out.rows)
		if len(out.beside) > 0 {
			fmt.Fprintf(&b, "Beside: %#v,\n", out.beside)
		}
		if c.Note != "" {
			fmt.Fprintf(&b, "Note: %q,\n", c.Note)
		}
		b.WriteString("Fields: []outputField{\n")
		for _, f := range out.fields {
			fmt.Fprintf(&b, "{Name: %q, Type: %q", f.Name, f.Type)
			if f.Nullable {
				b.WriteString(", Nullable: true")
			}
			if f.Description != "" {
				fmt.Fprintf(&b, ", Description: %q", f.Description)
			}
			b.WriteString("},\n")
		}
		b.WriteString("},\n},\n")
	}
	b.WriteString("}\n")
	return format.Source(b.Bytes())
}

type spec struct{ root *yaml.Node }

// child is node's value for key, nil when it has none.
func child(node *yaml.Node, key string) *yaml.Node {
	if node == nil || node.Kind != yaml.MappingNode {
		return nil
	}
	for i := 0; i+1 < len(node.Content); i += 2 {
		if node.Content[i].Value == key {
			return node.Content[i+1]
		}
	}
	return nil
}

func text(node *yaml.Node, key string) string {
	if v := child(node, key); v != nil && v.Kind == yaml.ScalarNode {
		return v.Value
	}
	return ""
}

func (s spec) resolve(node *yaml.Node) (*yaml.Node, error) {
	for hops := 0; hops < 20; hops++ {
		if node == nil {
			return nil, errors.New("a schema is missing")
		}
		ref := text(node, "$ref")
		if ref == "" {
			return node, nil
		}
		node = s.root
		for _, part := range strings.Split(strings.TrimPrefix(ref, "#/"), "/") {
			if node = child(node, part); node == nil {
				return nil, fmt.Errorf("%s names nothing in the document", ref)
			}
		}
	}
	return nil, errors.New("a $ref leads back to itself")
}

// answer is the JSON schema of operation's success.
func (s spec) answer(operation string) (*yaml.Node, error) {
	paths := child(s.root, "paths")
	if paths == nil {
		return nil, errors.New("the document has no paths")
	}
	for i := 1; i < len(paths.Content); i += 2 {
		for j := 1; j < len(paths.Content[i].Content); j += 2 {
			op := paths.Content[i].Content[j]
			if text(op, "operationId") != operation {
				continue
			}
			for _, code := range []string{"200", "201"} {
				response := child(child(op, "responses"), code)
				if response == nil {
					continue
				}
				response, err := s.resolve(response)
				if err != nil {
					return nil, err
				}
				if schema := child(child(child(response, "content"), "application/json"), "schema"); schema != nil {
					return schema, nil
				}
			}
			return nil, fmt.Errorf("%s has no JSON answer in the document", operation)
		}
	}
	return nil, fmt.Errorf("the document has no operation %s", operation)
}

type property struct {
	name   string
	schema *yaml.Node
}

// properties are an object schema's keys in the document's order, with those
// of its allOf and, for rows that differ by a parameter, of each oneOf.
func (s spec) properties(node *yaml.Node) ([]property, error) {
	node, err := s.resolve(node)
	if err != nil {
		return nil, err
	}
	var out []property
	seen := map[string]bool{}
	add := func(p property) {
		if !seen[p.name] {
			seen[p.name] = true
			out = append(out, p)
		}
	}
	if props := child(node, "properties"); props != nil {
		for i := 0; i+1 < len(props.Content); i += 2 {
			add(property{props.Content[i].Value, props.Content[i+1]})
		}
	}
	for _, key := range []string{"allOf", "oneOf", "anyOf"} {
		parts := child(node, key)
		if parts == nil {
			continue
		}
		for _, part := range parts.Content {
			more, err := s.properties(part)
			if err != nil {
				return nil, err
			}
			for _, p := range more {
				add(p)
			}
		}
	}
	return out, nil
}

func (s spec) output(c Command) (output, error) {
	out := output{Command: c, beside: c.Beside}
	answer, err := s.answer(c.Operation)
	if err != nil {
		return out, err
	}
	top, err := s.properties(answer)
	if err != nil {
		return out, err
	}
	var data *yaml.Node
	for _, p := range top {
		if p.name == "data" {
			data = p.schema
		} else if c.Beside == nil {
			out.beside = append(out.beside, p.name)
		}
	}
	for _, name := range c.Beside {
		if !slices.ContainsFunc(top, func(p property) bool { return p.name == name }) {
			return out, fmt.Errorf("%s's answer has no %s beside its data", c.Operation, name)
		}
	}
	if data == nil {
		return out, fmt.Errorf("%s's answer has no data", c.Operation)
	}
	rows, err := s.resolve(data)
	if err != nil {
		return out, err
	}
	out.rows = "data"
	if text(rows, "type") == "array" {
		out.rows, rows = "data[]", child(rows, "items")
	}
	fields, err := s.fields(rows, "", nil)
	if err != nil {
		return out, err
	}
	if out.fields, err = choose(fields, c); err != nil {
		return out, err
	}
	have := map[string]bool{}
	for _, f := range out.fields {
		have[f.Name] = true
	}
	for _, f := range c.Add {
		if have[f.Name] {
			return out, fmt.Errorf("%s is both the document's and added by hand", f.Name)
		}
		have[f.Name] = true
		out.fields = append(out.fields, f)
	}
	if len(out.fields) == 0 {
		return out, fmt.Errorf("the rows of %s have no properties in the document", c.Operation)
	}
	return out, nil
}

// choose applies Only and Omit, and refuses a name the document no longer has.
func choose(fields []Field, c Command) ([]Field, error) {
	named := map[string]bool{}
	for _, n := range append(append([]string{}, c.Only...), c.Omit...) {
		named[n] = false
	}
	var out []Field
	for _, f := range fields {
		top, _, _ := strings.Cut(strings.TrimSuffix(f.Name, "[]"), ".")
		top = strings.TrimSuffix(top, "[]")
		_, listed := named[top]
		if listed {
			named[top] = true
		}
		if (c.Only != nil) == listed {
			out = append(out, f)
		}
	}
	for n, found := range named {
		if !found {
			return nil, fmt.Errorf("the rows of %s have no %s in the document", c.Operation, n)
		}
	}
	return out, nil
}

// fields lists an object's keys and, under each, the keys of the objects it
// holds. within is the schemas being read, so a tree lists its children once.
func (s spec) fields(node *yaml.Node, prefix string, within []*yaml.Node) ([]Field, error) {
	node, err := s.resolve(node)
	if err != nil {
		return nil, err
	}
	for _, w := range within {
		if w == node {
			return nil, nil
		}
	}
	within = append(within[:len(within):len(within)], node)
	props, err := s.properties(node)
	if err != nil {
		return nil, err
	}
	var out []Field
	for _, p := range props {
		schema, err := s.resolve(p.schema)
		if err != nil {
			return nil, fmt.Errorf("%s%s: %w", prefix, p.name, err)
		}
		f := Field{Name: prefix + p.name, Type: s.typeOf(schema), Nullable: text(schema, "nullable") == "true",
			Description: sentence(text(schema, "description"))}
		out = append(out, f)
		inner, at := schema, f.Name+"."
		if f.Type == "array" {
			inner, at = child(schema, "items"), f.Name+"[]."
			if inner == nil {
				continue
			}
		}
		more, err := s.fields(inner, at, within)
		if err != nil {
			return nil, err
		}
		out = append(out, more...)
	}
	return out, nil
}

func (s spec) typeOf(schema *yaml.Node) string {
	if t := text(schema, "type"); t != "" {
		return t
	}
	if child(schema, "properties") != nil || child(schema, "allOf") != nil {
		return "object"
	}
	return "any"
}

var sentenceEnd = regexp.MustCompile("\\. [A-Z`]")

// sentence is a description's first one, on one line.
func sentence(description string) string {
	d := strings.Join(strings.Fields(description), " ")
	if at := sentenceEnd.FindStringIndex(d); at != nil {
		d = d[:at[0]]
	}
	return strings.TrimSuffix(d, ".")
}
