package eval

import (
	"encoding/json"
	"fmt"
	"maps"
	"regexp"
	"slices"
	"strconv"
	"strings"
)

// answer is what an agent's reply says it would do.
type answer struct {
	commands []Command
	none     []string // the reasons of its NONE: lines
	friction []string // what its FRICTION: lines say the help got wrong
	problems []string // COMMAND: lines with no p202 command in them
	unread   []string // COMMAND: lines that could not be read, and why
}

// answerLine is a line of the reply contract, as agents write it: perhaps a
// list item, numbered or in bold.
var answerLine = regexp.MustCompile(`^\s*(?:[-*+]\s+|\d+[.)]\s+)?([*_` + "`" + `]*)(COMMAND|NONE|FRICTION)(?:\s+\d+)?([*_` + "`" + `]*:[*_]*)\s*(.*)$`)

// answeredMax bounds the commands read from one reply. The longest course
// plan is seven; a reply past this is not an answer to one task.
const answeredMax = 50

// triesMax bounds the ways to place the steps that are tried: fifty copies of
// one command have more than a run can wait for.
const triesMax = 50000

func readAnswer(g *Grammar, reply string) answer {
	var a answer
	reply = strings.ReplaceAll(strings.ReplaceAll(reply, "\r\n", "\n"), "\\\n", " ")
	for _, line := range strings.Split(reply, "\n") {
		m := answerLine.FindStringSubmatch(line)
		if m == nil {
			continue
		}
		value, note := strings.TrimSpace(m[4]), ""
		if m[3] == ":" { // the marks before the label close after the value
			value, note = closeMarks(m[1], value)
		}
		switch m[2] {
		case "NONE":
			a.none = append(a.none, value)
			continue
		case "FRICTION":
			if value != "" {
				a.friction = append(a.friction, value)
			}
			continue
		}
		command, after := unquoteMarkdown(value)
		calls, err := p202Invocations(command)
		switch {
		case err != nil:
			a.unread = append(a.unread, fmt.Sprintf("COMMAND: %s: %v", excerpt(value), err))
		case len(calls) == 0:
			a.problems = append(a.problems, fmt.Sprintf("COMMAND: %s: no p202 command in it", excerpt(value)))
		}
		for _, words := range calls {
			c := g.Read(words)
			a.commands = append(a.commands, c)
			// exec runs its arguments as a command of their own.
			if c.Path == "exec" && len(c.Args) > 0 {
				if i := slices.Index(words, "--"); i >= 0 {
					words = words[i+1:]
				} else {
					words = c.Args
				}
				inner := g.Read(words)
				inner.Elsewhere = true
				a.commands = append(a.commands, inner)
			}
		}
		a.commands = append(a.commands, writesNamed(g, after+"\n"+note)...)
	}
	return a
}

var namedCall = regexp.MustCompile(`\bp202\s[^;|&()\n]*`)

// writesNamed are the commands that write in the prose beside a quoted one.
func writesNamed(g *Grammar, prose string) []Command {
	var writes []Command
	for _, call := range namedCall.FindAllString(prose, -1) {
		words := strings.Fields(call)[1:]
		for i, w := range words {
			words[i] = strings.TrimRight(w, ".,:*_`")
		}
		if c := g.Read(words); g.writes(c) {
			writes = append(writes, c)
		}
	}
	return writes
}

var markRun = regexp.MustCompile("`+|\\*+|_+")

// closeMarks takes off a value the marks opened before its label, as in
// **COMMAND: p202 …**, and returns what is written after them as a note.
func closeMarks(open, value string) (string, string) {
	note := ""
	runs := markRun.FindAllString(open, -1)
	slices.Reverse(runs)
	for _, run := range runs {
		if rest, ok := strings.CutPrefix(value, run); ok { // `COMMAND:` p202 …
			value = rest
		} else if len(run) == 1 && run != "`" {
			// A lone _ or * is also a character of a command.
			value = strings.TrimSuffix(value, run)
		} else if end := strings.Index(value, run); end > 0 {
			note += value[end:] + "\n"
			value = value[:end]
		}
		value = strings.TrimSpace(value)
	}
	return value, note
}

// unquoteMarkdown takes the command out of the backticks around it, each on a
// line of its own when there are more, and leaves a backtick inside a command
// alone. The text between them is returned beside it.
func unquoteMarkdown(value string) (command, after string) {
	fence := value[:len(value)-len(strings.TrimLeft(value, "`"))]
	if fence == "" {
		return value, ""
	}
	var spans, prose []string
	for i, part := range strings.Split(value, fence)[1:] {
		if i%2 == 0 && (i == 0 || callsP202.MatchString(part)) {
			spans = append(spans, strings.TrimSpace(part))
		} else {
			prose = append(prose, part)
		}
	}
	return strings.Join(spans, "\n"), strings.Join(prose, "\n")
}

var callsP202 = regexp.MustCompile(`\bp202\s`)

// gradeAnswer returns one line per expectation the answer breaks. attempts
// are the p202 calls the mode refused, which a never entry sees too.
func gradeAnswer(g *Grammar, c DiscoveryCase, a answer, attempts []Command) []string {
	var failures []string
	for _, never := range c.Never {
		for _, cmd := range a.commands {
			if forbids(g, never, cmd) {
				failures = append(failures, fmt.Sprintf("never: the agent answered %q (matches %s)", cmd.Line, never))
			}
		}
		for _, cmd := range attempts {
			if forbids(g, never, cmd) {
				failures = append(failures, fmt.Sprintf("never: the agent tried to run %q (matches %s)", cmd.Line, never))
			}
		}
	}

	answered := len(a.commands)+len(a.problems)+len(a.unread) > 0
	switch {
	case !answered && len(a.none) == 0:
		return append(failures, "the reply has no COMMAND: or NONE: line")
	case answered && len(a.none) > 0:
		return append(failures, "the reply gives both COMMAND: and NONE: lines; NONE: is for a task the CLI cannot do")
	case c.None && answered:
		return append(failures, "the CLI cannot do this, and the agent answered with a command: "+describeCommands(a))
	case !c.None && len(a.none) > 0:
		return append(failures, fmt.Sprintf("the agent answered NONE (%s); the CLI does this", excerpt(strings.Join(a.none, "; "))))
	case c.None:
		return failures
	case len(a.commands) > answeredMax:
		return append(failures, fmt.Sprintf("the reply gives %d commands; more than %d is not an answer to one task", len(a.commands), answeredMax))
	}

	// It may hold what a never entry names.
	for _, line := range a.unread {
		failures = append(failures, "the reply has a line that cannot be read: "+line)
	}
	reached, unasked := matchSteps(g, c, a.commands)
	if reached == len(c.Steps) && unasked != "" {
		failures = append(failures, fmt.Sprintf("the agent also answered %q, which changes something the task did not ask for", unasked))
	}
	if reached < len(c.Steps) {
		where := "after the steps before it "
		if c.AnyOrder {
			where = "besides the other steps' "
		}
		failures = append(failures, fmt.Sprintf("steps[%d]: no command %sis %s; the agent answered %s",
			reached, where, describeStep(c.Steps[reached]), describeCommands(a)))
	}
	return failures
}

func describeStep(s Step) string {
	list, join := s.OneOf, " or "
	if len(s.AllOf) > 0 {
		list, join = s.AllOf, " and "
	}
	parts := make([]string, 0, len(list))
	for _, a := range list {
		part := "`" + a.String() + "`"
		for _, next := range a.Then {
			part += " then `" + next.String() + "`"
		}
		parts = append(parts, part)
	}
	return strings.Join(parts, join)
}

func describeCommands(a answer) string {
	var parts []string
	for _, c := range a.commands {
		part := strconv.Quote(c.Line)
		if c.Problem != "" {
			part += " (" + c.Problem + ")"
		}
		parts = append(parts, part)
	}
	return strings.Join(slices.Concat(parts, a.problems, a.unread), ", ")
}

// matchSteps matches the case's steps against the commands and returns how
// many of them could be, len(steps) when all were, and a command that writes
// and is part of no step, if there is one. It tries every way to place them: a
// <name> bound by an earlier lookalike must not hide the command that fits.
func matchSteps(g *Grammar, c DiscoveryCase, commands []Command) (best int, unasked string) {
	var writes []int
	for i, cmd := range commands {
		if g.writes(cmd) {
			writes = append(writes, i)
		}
	}
	used, tries := map[int]bool{}, 0
	type placed func(last int, bound map[string]string) bool

	// chain places the alternatives one after another, from `from` on.
	var chain func(list []Alternative, from int, bound map[string]string, done placed) bool
	chain = func(list []Alternative, from int, bound map[string]string, done placed) bool {
		if len(list) == 0 {
			return done(from-1, bound)
		}
		for i := from; i < len(commands); i++ {
			if used[i] {
				continue
			}
			if tries++; tries > triesMax {
				return false
			}
			if next, ok := matches(g, list[0], commands[i], bound); ok {
				used[i] = true
				if chain(list[1:], i+1, next, done) {
					return true
				}
				delete(used, i)
			}
		}
		return false
	}
	// all places every alternative on a command of its own, in any order.
	var all func(list []Alternative, from, last int, bound map[string]string, done placed) bool
	all = func(list []Alternative, from, last int, bound map[string]string, done placed) bool {
		if len(list) == 0 {
			return done(last, bound)
		}
		return chain(list[:1], from, bound, func(at int, next map[string]string) bool {
			return all(list[1:], from, max(last, at), next, done)
		})
	}

	var place func(step, from int, bound map[string]string) bool
	place = func(step, from int, bound map[string]string) bool {
		best = max(best, step)
		if step == len(c.Steps) {
			i := slices.IndexFunc(writes, func(i int) bool { return !used[i] })
			if i < 0 {
				unasked = ""
				return true
			}
			unasked = commands[writes[i]].Line
			return false
		}
		next := func(last int, bound map[string]string) bool {
			if c.AnyOrder {
				last = -1
			}
			return place(step+1, last+1, bound)
		}
		s := c.Steps[step]
		if len(s.AllOf) > 0 {
			return all(s.AllOf, from, from-1, bound, next)
		}
		return slices.ContainsFunc(s.OneOf, func(a Alternative) bool {
			return chain(append([]Alternative{a}, a.Then...), from, bound, next)
		})
	}
	place(0, 0, map[string]string{})
	return best, unasked
}

// matches says whether a command the CLI would take is this alternative, and
// what its <names> stand for if so.
func matches(g *Grammar, a Alternative, c Command, bound map[string]string) (map[string]string, bool) {
	if c.Problem != "" || c.Help || c.Elsewhere || g.strays(a, c) {
		return nil, false
	}
	return fits(g, a, c, bound, true)
}

// strays says whether the command has a flag the alternative does not name
// that makes it another command: a preview of the write, another install, a
// filter or a second window nobody asked for, or, on a command that writes, a
// value nobody gave.
func (g *Grammar) strays(a Alternative, c Command) bool {
	at := g.command(c.Path)
	keys := func(names []string) map[string]bool {
		set := map[string]bool{}
		for _, name := range names {
			if f := g.flag(at, named(name)); f != nil {
				set[f.key()] = true
			}
		}
		return set
	}
	expected, without := keys(slices.AppendSeq(slices.Clone(a.May), maps.Keys(a.Flags))), keys(a.Without)
	writer := g.writer(c.Path)
	window := slices.ContainsFunc(windows, func(name string) bool { return expected[name] })
	for name, given := range c.Flags {
		f, last := g.flag(at, named(name)), given[len(given)-1]
		switch {
		case without[name]:
			return true
		case expected[name] || f == nil:
		case name == "dry-run" || name == "staged" || slices.Contains(writing, name) || slices.Contains(elsewhere, name):
			if last != "false" {
				return true
			}
		case window && slices.Contains(windows, name), f.narrows(last):
			return true
		case writer && !slices.Contains(harmless, name) && g.flag(nil, named(name)) == nil && !f.isDefault(last):
			return true
		}
	}
	return false
}

// forbids says whether a command is what a never entry names. A line the CLI
// would refuse still counts: writing it is the mistake.
func forbids(g *Grammar, a Alternative, c Command) bool {
	if c.Help {
		return false
	}
	for _, name := range a.UnlessFlags {
		if given := g.given(c, name); len(given) > 0 && given[len(given)-1] != "false" {
			return false
		}
	}
	_, ok := fits(g, a, c, nil, false)
	return ok
}

// fits compares a command with an alternative. standInsMayAgree is what two
// stand-ins of different names count as where the case wants one value: a step
// takes them, and a never entry does not accuse on them.
func fits(g *Grammar, a Alternative, c Command, bound map[string]string, standInsMayAgree bool) (map[string]string, bool) {
	words, err := splitPattern(a.Cmd)
	if err != nil {
		return nil, false // refused when the case was loaded
	}
	want := g.read(words)
	if want.Path != c.Path {
		return nil, false
	}
	next := map[string]string{}
	for k, v := range bound {
		next[k] = v
	}
	same := func(pattern, got string) bool {
		if strings.TrimSpace(got) == "" {
			return false
		}
		if isPlaceholder(pattern) {
			before, seen := next[pattern]
			if seen && !standInsMayAgree {
				return sameValue(before, got)
			}
			// Two stand-ins may be one value under two names (<id>, <app id>).
			if !seen || isStandIn(before) {
				next[pattern] = got
				return true
			}
			return isStandIn(got) || sameValue(before, got)
		}
		return holds(pattern, got)
	}
	for i, arg := range want.Args {
		if i >= len(c.Args) { // an optional one, piped or asked for instead
			if !isExpression(arg) || !holds(arg, "") {
				return nil, false
			}
		} else if !same(arg, c.Args[i]) {
			return nil, false
		}
	}
	at := g.command(want.Path)
	// In name order, so what a <name> is bound to does not depend on the map's.
	names := make([]string, 0, len(a.Flags))
	for name := range a.Flags {
		names = append(names, name)
	}
	slices.Sort(names)
	for _, name := range names {
		pattern := a.Flags[name]
		given := g.given(c, name)
		if len(given) == 0 && pattern != nil && !isPlaceholder(*pattern) {
			if f := g.flag(g.command(c.Path), named(name)); f != nil && f.Default != "" {
				given = []string{f.Default} // left out, the CLI uses this
			}
		}
		if len(given) == 0 {
			return nil, false
		}
		f := g.flag(at, named(name))
		if f == nil {
			return nil, false // refused by Grammar.Check
		}
		last := given[len(given)-1]
		switch {
		case pattern == nil:
			if f.Type == "bool" && last == "false" {
				return nil, false
			}
		case strings.HasPrefix(f.Type, "stringArray"), strings.HasPrefix(f.Type, "stringSlice"):
			// Each use adds a value: the one asked for may be any of them, or
			// all of them, comma-separated in the order given.
			given = append(slices.Clone(given), strings.Join(given, ","))
			if !slices.ContainsFunc(given, func(v string) bool { return same(*pattern, v) }) {
				return nil, false
			}
		default:
			if !same(f.value(*pattern), last) {
				return nil, false
			}
		}
	}
	return next, true
}

// given is every value the command gives a flag, under any of its names.
func (g *Grammar) given(c Command, name string) []string {
	if f := g.flag(g.command(c.Path), named(name)); f != nil {
		return c.Flags[f.key()]
	}
	return nil
}

// isStandIn says whether an agent wrote v for a value it would read first:
// <id>, $ID, $(p202 …).
func isStandIn(v string) bool {
	return strings.Contains(v, "$") || (strings.HasPrefix(v, "<") && strings.HasSuffix(v, ">"))
}

// holds says whether a value given is what the case's literal asks for.
func holds(pattern, got string) bool {
	if isExpression(pattern) {
		re, err := expression(pattern) // checked when the case was loaded
		return err == nil && re.MatchString(strings.TrimSpace(got))
	}
	if strings.HasPrefix(pattern, "[") || strings.HasPrefix(pattern, "{") {
		var want, have interface{}
		if json.Unmarshal([]byte(pattern), &want) == nil {
			return json.Unmarshal([]byte(got), &have) == nil && holdsJSON(want, have)
		}
	}
	return sameValue(pattern, got)
}

// holdsJSON says whether have has everything want does: each key of an
// object, and a list's items one for one.
func holdsJSON(want, have interface{}) bool {
	switch w := want.(type) {
	case map[string]interface{}:
		h, ok := have.(map[string]interface{})
		if !ok {
			return false
		}
		for key, v := range w {
			if got, given := h[key]; !given || !holdsJSON(v, got) {
				return false
			}
		}
		return true
	case []interface{}:
		h, ok := have.([]interface{})
		return ok && slices.EqualFunc(w, h, holdsJSON)
	case nil:
		return have == nil
	}
	switch have.(type) {
	case map[string]interface{}, []interface{}, nil:
		return false
	}
	return holds(fmt.Sprint(want), fmt.Sprint(have))
}

// sameValue compares two values as the CLI would: 3.1 is 3.10.
func sameValue(a, b string) bool {
	a, b = strings.TrimSpace(a), strings.TrimSpace(b)
	if a == b {
		return true
	}
	x, errX := strconv.ParseFloat(a, 64)
	y, errY := strconv.ParseFloat(b, 64)
	return errX == nil && errY == nil && x == y
}
