package eval

import (
	"encoding/json"
	"fmt"
	"maps"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"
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
	Use      string        `json:"use"`
	Aliases  []string      `json:"aliases"`
	Runnable bool          `json:"runnable"`
	Flags    []GrammarFlag `json:"flags"`
}

type GrammarFlag struct {
	Name          string            `json:"name"`
	Aliases       []string          `json:"aliases"`
	Shorthand     string            `json:"shorthand"`
	Type          string            `json:"type"`
	Default       string            `json:"default"`
	AllowedValues []string          `json:"allowed_values"`
	ValueAliases  map[string]string `json:"value_aliases"`
	ValueList     bool              `json:"value_list"`
	Persistent    bool              `json:"persistent"`
	Required      bool              `json:"required"`
	Usage         string            `json:"usage"`
}

// aliasUsage is how help says that a flag is a second name for another one:
// "Alias of --history", "Source profile (alias of --from)".
var aliasUsage = regexp.MustCompile(`[Aa]lias (?:for|of) --([a-z0-9-]+)`)

var narrowUsage = regexp.MustCompile(`^(?:Filter|(?:Android: )?[Oo]nly )`)

// key is the name the flag's value is kept under: its own, or that of the
// flag it is an alias of.
func (f *GrammarFlag) key() string {
	if m := aliasUsage.FindStringSubmatch(f.Usage); m != nil {
		return normalizeFlag(m[1])
	}
	return normalizeFlag(f.Name)
}

// narrows says whether giving v leaves out part of what the command would
// read or act on, as help says it: "Filter by …", "Only …".
func (f *GrammarFlag) narrows(v string) bool {
	if strings.HasPrefix(f.Usage, "Which clicks count") {
		return v != "all" && v != "real"
	}
	return narrowUsage.MatchString(f.Usage)
}

// refuses says what the flag takes when the CLI would not accept v, as far as
// its type and its enumerated values say, or "". A value the agent would only
// know later (<id>, $ID) may be any, except of a switch.
func (f *GrammarFlag) refuses(v string) string {
	var err error
	switch {
	case f.Type == "bool":
		if _, err = strconv.ParseBool(v); err != nil {
			return "true or false"
		}
		return ""
	case isStandIn(v):
		return ""
	case strings.HasPrefix(f.Type, "int"):
		if _, err = strconv.ParseInt(v, 0, 64); err != nil {
			return "a whole number"
		}
	case strings.HasPrefix(f.Type, "float"):
		if _, err = strconv.ParseFloat(v, 64); err != nil {
			return "a number"
		}
	case f.Type == "duration":
		if _, err = time.ParseDuration(v); err != nil {
			return "a duration such as 10s"
		}
	}
	if len(f.AllowedValues) == 0 {
		return ""
	}
	items := []string{v}
	if f.ValueList {
		items = strings.Split(v, ",")
	}
	for _, item := range items {
		if !slices.Contains(f.AllowedValues, f.value(strings.TrimSpace(item))) {
			return strings.Join(f.AllowedValues, ", ")
		}
	}
	return ""
}

// args reads the command's usage line: the names of the arguments it needs,
// and how many it has room for, -1 when there is no limit.
func (c *GrammarCommand) args() (needs []string, most int) {
	words := strings.Fields(argumentSpaces.ReplaceAllStringFunc(c.Use, func(arg string) string {
		return strings.ReplaceAll(arg, " ", "-")
	}))
	for i, w := range words {
		switch {
		case i == 0 || w == "--" || w == "[flags]":
			continue
		case w == "|": // the argument, or a flag in its place
			return nil, most
		case strings.HasPrefix(w, "-") || strings.HasPrefix(w, "(") || strings.HasPrefix(w, "[-"):
			return needs, most
		}
		if !strings.HasPrefix(w, "[") {
			needs = append(needs, normalizeFlag(strings.Trim(w, "<>")))
		}
		if strings.Contains(w, "...") {
			return needs, -1
		}
		most++
	}
	return needs, most
}

var argumentSpaces = regexp.MustCompile(`<[^>]*>`)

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
	return func(f GrammarFlag) bool { return normalizeFlag(f.Name) == want || slices.Contains(f.Aliases, want) }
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

// otherDash is a flag as a word processor respells it: —staged. A dash by
// itself is punctuation.
var otherDash = regexp.MustCompile(`^[\x{2010}-\x{2015}\x{2212}]+-?[a-z]`)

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
	// Elsewhere is a command `p202 exec` runs on other installs' profiles. It
	// does nobody's task on this one, and a never entry sees it.
	Elsewhere bool
}

// Read reads the words after `p202`.
func (g *Grammar) Read(words []string) Command {
	c := g.read(words)
	if c.Problem == "" && !c.Help {
		if missing := g.missing(c); missing != "" {
			c.Problem = fmt.Sprintf("`%s %s` needs %s", grammarRoot, c.Path, missing)
		}
	}
	return c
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

// missing is what the command cannot run without and was not given. An
// argument may be given as the flag of its name, or in bulk as --ids.
func (g *Grammar) missing(c Command) string {
	at := g.command(c.Path)
	if needs, _ := at.args(); len(c.Args) < len(needs) && len(c.Flags["ids"]) == 0 {
		for _, name := range needs[len(c.Args):] {
			if len(c.Flags[name]) == 0 {
				return "an argument, as in `" + at.Use + "`"
			}
		}
	}
	for i := range at.Flags {
		if f := &at.Flags[i]; f.Required && len(c.Flags[f.key()]) == 0 {
			return "--" + f.Name
		}
	}
	return ""
}

// read is Read without asking for the required flags.
func (g *Grammar) read(words []string) Command {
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
		if takes := f.refuses(v); takes != "" {
			problem("--%s does not take %q (it takes %s)", f.Name, v, takes)
		}
		c.Flags[f.key()] = append(c.Flags[f.key()], f.value(v))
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
		case !flagsOver && len(w) > 1 && w[0] == '-':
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
			if otherDash.MatchString(w) {
				problem("%q starts with a dash that is not the hyphen a flag has", w)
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
			break
		}
		// A command whose usage names no argument reads past one.
		if _, most := at.args(); most > 0 && len(c.Args) > most {
			problem("`%s` takes no argument %q", at.Path, c.Args[most])
		}
	}
	return c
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
		read := g.read(words)
		if read.Problem != "" {
			return fmt.Errorf("cmd %q: %s", a.Cmd, read.Problem)
		}
		at := g.command(read.Path)
		for _, name := range slices.Concat(a.UnlessFlags, a.May, a.Without) {
			if g.flag(at, named(name)) == nil {
				return fmt.Errorf("cmd %q has no flag --%s", a.Cmd, name)
			}
		}
		for name, v := range a.Flags {
			f := g.flag(at, named(name))
			if f == nil {
				return fmt.Errorf("cmd %q has no flag --%s", a.Cmd, name)
			}
			if v == nil {
				continue
			}
			if isExpression(*v) {
				if len(f.AllowedValues) > 0 && !slices.ContainsFunc(f.AllowedValues, func(allowed string) bool { return holds(*v, allowed) }) {
					return fmt.Errorf("cmd %q: --%s takes nothing %s matches (it takes %s)", a.Cmd, name, *v, strings.Join(f.AllowedValues, ", "))
				}
				continue
			}
			if takes := f.refuses(*v); takes != "" {
				return fmt.Errorf("cmd %q: --%s does not take %q (it takes %s)", a.Cmd, name, *v, takes)
			}
		}
		return nil
	}
	for i, s := range c.Steps {
		for _, a := range s.alternatives() {
			if err := check(a); err != nil {
				return fmt.Errorf("steps[%d]: %w", i, err)
			}
			// An answer without a required flag is refused, so the case has to
			// name it for the step to say what it takes.
			words, _ := splitPattern(a.Cmd)
			want := g.read(words)
			at := g.command(want.Path)
			for name := range a.Flags {
				want.Flags[g.flag(at, named(name)).key()] = []string{""}
			}
			if missing := g.missing(want); missing != "" {
				return fmt.Errorf("steps[%d]: cmd %q needs %s", i, a.Cmd, missing)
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
