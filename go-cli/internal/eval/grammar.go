package eval

import (
	"encoding/json"
	"fmt"
	"maps"
	"slices"
	"strconv"
	"strings"
)

// Grammar is the binary's own command tree (`p202 commands --json`): what an
// agent's command line is read against, so a command or flag that does not
// exist is not credited as the one the case asked for.
type Grammar struct {
	GlobalFlags []GrammarFlag    `json:"global_flags"`
	Commands    []GrammarCommand `json:"commands"`

	children map[string]map[string]*GrammarCommand // parent path -> name or alias -> command
}

type GrammarCommand struct {
	Path     string        `json:"path"`
	Aliases  []string      `json:"aliases"`
	Runnable bool          `json:"runnable"`
	Flags    []GrammarFlag `json:"flags"`
}

type GrammarFlag struct {
	Name          string            `json:"name"`
	Shorthand     string            `json:"shorthand"`
	Type          string            `json:"type"`
	AllowedValues []string          `json:"allowed_values"`
	ValueAliases  map[string]string `json:"value_aliases"`
	Persistent    bool              `json:"persistent"`
}

// ParseGrammar reads the output of `p202 commands --json`.
func ParseGrammar(raw []byte) (*Grammar, error) {
	var g Grammar
	if err := json.Unmarshal(raw, &g); err != nil {
		return nil, fmt.Errorf("the command tree is not JSON: %w", err)
	}
	if len(g.Commands) == 0 {
		return nil, fmt.Errorf("the command tree lists no commands")
	}
	g.children = map[string]map[string]*GrammarCommand{}
	for i := range g.Commands {
		c := &g.Commands[i]
		cut := strings.LastIndex(c.Path, " ")
		if cut < 0 {
			return nil, fmt.Errorf("the command tree names %q, which is not a p202 command", c.Path)
		}
		parent, name := c.Path[:cut], c.Path[cut+1:]
		if g.children[parent] == nil {
			g.children[parent] = map[string]*GrammarCommand{}
		}
		for _, n := range append([]string{name}, c.Aliases...) {
			g.children[parent][n] = c
		}
	}
	return &g, nil
}

const grammarRoot = "p202"

func (g *Grammar) child(parent *GrammarCommand, name string) *GrammarCommand {
	path := grammarRoot
	if parent != nil {
		path = parent.Path
	}
	return g.children[path][name]
}

// normalizeFlag spells a flag as help shows it; the CLI takes _ for -.
func normalizeFlag(name string) string { return strings.ReplaceAll(name, "_", "-") }

var helpFlag = &GrammarFlag{Name: "help", Shorthand: "h", Type: "bool"}

// flag finds a flag of cmd: its own, a persistent one of a command above it,
// or a global one.
func (g *Grammar) flag(cmd *GrammarCommand, match func(GrammarFlag) bool) *GrammarFlag {
	if match(*helpFlag) {
		return helpFlag
	}
	if cmd != nil {
		for i := range cmd.Flags {
			if match(cmd.Flags[i]) {
				return &cmd.Flags[i]
			}
		}
		for i := range g.Commands {
			above := &g.Commands[i]
			if !strings.HasPrefix(cmd.Path, above.Path+" ") {
				continue
			}
			for j := range above.Flags {
				if above.Flags[j].Persistent && match(above.Flags[j]) {
					return &above.Flags[j]
				}
			}
		}
	}
	for i := range g.GlobalFlags {
		if match(g.GlobalFlags[i]) {
			return &g.GlobalFlags[i]
		}
	}
	return nil
}

func named(name string) func(GrammarFlag) bool {
	want := normalizeFlag(name)
	return func(f GrammarFlag) bool { return normalizeFlag(f.Name) == want }
}

// value is what the CLI takes v to mean: an alias resolved, an enumerated
// value in its own case, a switch as true or false.
func (f *GrammarFlag) value(v string) string {
	if f.Type == "bool" {
		if on, err := strconv.ParseBool(v); err == nil {
			return strconv.FormatBool(on)
		}
		return v
	}
	for _, allowed := range f.AllowedValues {
		if strings.EqualFold(v, allowed) {
			return allowed
		}
	}
	for alias, target := range f.ValueAliases {
		if strings.EqualFold(v, alias) {
			return target
		}
	}
	return v
}

// Command is one p202 command line as the CLI would read it.
type Command struct {
	Line  string // as the agent wrote it, joined by spaces
	Path  string // without the leading p202; "" when nothing in it is a command
	Args  []string
	Flags map[string][]string // every value given, in order; a switch holds "true" or "false"
	// Problem says why the CLI would refuse the line. Such a command never
	// satisfies a step; a never entry still sees the attempt.
	Problem string
	// Help is a command asked for its help, which does nothing.
	Help bool
}

// switches are the names and shorthands of the flags that never take the word
// after them: the global ones, or those that are a switch on every command.
func (g *Grammar) switches(global bool) []string {
	is := map[string]bool{}
	note := func(f GrammarFlag) {
		for _, name := range []string{normalizeFlag(f.Name), f.Shorthand} {
			before, seen := is[name]
			is[name] = f.Type == "bool" && (before || !seen)
		}
	}
	for _, f := range g.GlobalFlags {
		note(f)
	}
	if !global {
		for _, c := range g.Commands {
			for _, f := range c.Flags {
				note(f)
			}
		}
	}
	delete(is, "")
	var names []string
	for _, name := range slices.Sorted(maps.Keys(is)) {
		if is[name] {
			names = append(names, name)
		}
	}
	return names
}

// Read reads the words after `p202`.
func (g *Grammar) Read(words []string) Command {
	c := Command{Line: strings.TrimSpace("p202 " + strings.Join(words, " ")), Flags: map[string][]string{}}
	problem := func(format string, args ...interface{}) {
		if c.Problem == "" {
			c.Problem = fmt.Sprintf(format, args...)
		}
	}
	var at *GrammarCommand
	where := func() string {
		if at == nil {
			return grammarRoot
		}
		return at.Path
	}
	set := func(f *GrammarFlag, v string) {
		name := normalizeFlag(f.Name)
		c.Flags[name] = append(c.Flags[name], f.value(v))
	}

	flagsOver := false
	for i := 0; i < len(words); i++ {
		w := words[i]
		switch {
		case !flagsOver && w == "--":
			flagsOver = true
		case !flagsOver && strings.HasPrefix(w, "--"):
			name, v, given := strings.Cut(w[2:], "=")
			f := g.flag(at, named(name))
			if f == nil {
				problem("%s has no flag --%s", where(), name)
				continue
			}
			switch {
			case given:
				set(f, v)
			case f.Type == "bool":
				set(f, "true")
			case i+1 < len(words):
				i++
				set(f, words[i])
			default:
				problem("--%s has no value", name)
			}
		case !flagsOver && len(w) > 1 && w[0] == '-' && !isNumber(w):
			// -q, -s value, -svalue, -s=value, and switches run together.
			for rest := w[1:]; rest != ""; {
				letter := rest[:1]
				rest = rest[1:]
				f := g.flag(at, func(f GrammarFlag) bool { return f.Shorthand == letter })
				if f == nil {
					problem("%s has no flag -%s", where(), letter)
					break
				}
				if f.Type == "bool" {
					set(f, "true")
					continue
				}
				switch {
				case rest != "":
					set(f, strings.TrimPrefix(rest, "="))
				case i+1 < len(words):
					i++
					set(f, words[i])
				default:
					problem("-%s has no value", letter)
				}
				break
			}
		default:
			if len(c.Args) == 0 && !flagsOver {
				if sub := g.child(at, w); sub != nil {
					at = sub
					continue
				}
			}
			c.Args = append(c.Args, w)
		}
	}

	c.Help = slices.Contains(c.Flags["help"], "true")
	switch {
	case at == nil && len(c.Args) > 0:
		problem("there is no command `p202 %s`", c.Args[0])
	case at == nil:
		problem("the line names no command")
	default:
		c.Path = strings.TrimPrefix(at.Path, grammarRoot+" ")
		if !at.Runnable {
			if len(c.Args) > 0 {
				problem("there is no command `%s %s`", at.Path, c.Args[0])
			} else {
				problem("`%s` is a group of commands, not one to run", at.Path)
			}
		}
	}
	return c
}

func isNumber(s string) bool {
	_, err := strconv.ParseFloat(s, 64)
	return err == nil
}

// Check says why a case cannot be graded against this binary: a step or a
// never entry naming a command, flag or value it does not have. Such a case
// would fail every agent, or, on a never entry, catch none.
func (g *Grammar) Check(c DiscoveryCase) error {
	check := func(a Alternative) error {
		words, err := splitPattern(a.Cmd)
		if err != nil {
			return err
		}
		read := g.Read(words)
		if read.Problem != "" {
			return fmt.Errorf("cmd %q: %s", a.Cmd, read.Problem)
		}
		at := g.command(read.Path)
		for name, v := range a.Flags {
			f := g.flag(at, named(name))
			if f == nil {
				return fmt.Errorf("cmd %q has no flag --%s", a.Cmd, name)
			}
			if v == nil || isPlaceholder(*v) || len(f.AllowedValues) == 0 || isNumber(*v) {
				continue
			}
			if !slices.Contains(f.AllowedValues, f.value(*v)) {
				return fmt.Errorf("cmd %q: --%s does not take %q (it takes %s)", a.Cmd, name, *v, strings.Join(f.AllowedValues, ", "))
			}
		}
		for _, name := range a.UnlessFlags {
			if g.flag(at, named(name)) == nil {
				return fmt.Errorf("cmd %q has no flag --%s", a.Cmd, name)
			}
		}
		return nil
	}
	for i, s := range c.Steps {
		for _, a := range append(append([]Alternative{}, s.OneOf...), s.AllOf...) {
			if err := check(a); err != nil {
				return fmt.Errorf("steps[%d]: %w", i, err)
			}
		}
	}
	for i, a := range c.Never {
		if err := check(a); err != nil {
			return fmt.Errorf("never[%d]: %w", i, err)
		}
	}
	return nil
}

func (g *Grammar) command(path string) *GrammarCommand {
	for i := range g.Commands {
		if g.Commands[i].Path == grammarRoot+" "+path {
			return &g.Commands[i]
		}
	}
	return nil
}
