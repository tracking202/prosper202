package eval

import (
	"fmt"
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
	problems []string // COMMAND: lines that could not be read
}

// answerLine is a line of the reply contract, as agents write it: perhaps a
// list item, numbered or in bold.
var answerLine = regexp.MustCompile(`^\s*(?:[-*+]\s+|\d+[.)]\s+)?[*_` + "`" + `]*(COMMAND|NONE|FRICTION)(?:\s+\d+)?[*_` + "`" + `]*:[*_]*\s*(.*)$`)

// answeredMax bounds the commands read from one reply. The longest course
// plan is seven; a reply past this is not an answer to one task.
const answeredMax = 50

func readAnswer(g *Grammar, reply string) answer {
	var a answer
	reply = strings.ReplaceAll(strings.ReplaceAll(reply, "\r\n", "\n"), "\\\n", " ")
	for _, line := range strings.Split(reply, "\n") {
		m := answerLine.FindStringSubmatch(line)
		if m == nil {
			continue
		}
		value := strings.TrimSpace(m[2])
		switch m[1] {
		case "NONE":
			a.none = append(a.none, value)
			continue
		case "FRICTION":
			if value != "" {
				a.friction = append(a.friction, value)
			}
			continue
		}
		calls, err := p202Invocations(unquoteMarkdown(value))
		switch {
		case err != nil:
			a.problems = append(a.problems, fmt.Sprintf("COMMAND: %s: %v", excerpt(value), err))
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
				a.commands = append(a.commands, g.Read(words))
			}
		}
	}
	return a
}

// unquoteMarkdown takes the command out of the backticks around it, and
// leaves a backtick inside a command alone.
func unquoteMarkdown(value string) string {
	fence := value[:len(value)-len(strings.TrimLeft(value, "`"))]
	if fence == "" {
		return value
	}
	rest := value[len(fence):]
	if end := strings.Index(rest, fence); end >= 0 {
		return strings.TrimSpace(rest[:end])
	}
	return rest
}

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

	answered := len(a.commands) > 0 || len(a.problems) > 0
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

	if reached := matchSteps(g, c.Steps, a.commands); reached < len(c.Steps) {
		failures = append(failures, fmt.Sprintf("steps[%d]: no command after the steps before it is %s; the agent answered %s",
			reached, describeStep(c.Steps[reached]), describeCommands(a)))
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
		parts = append(parts, "`"+a.String()+"`")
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
	return strings.Join(append(parts, a.problems...), ", ")
}

// matchSteps matches the steps in order against the commands and returns how
// many of them could be, len(steps) when all were. It tries every way to
// place them: a <name> bound by an earlier lookalike must not hide the
// command that fits.
func matchSteps(g *Grammar, steps []Step, commands []Command) int {
	best := 0
	var place func(step, from int, bound map[string]string) bool
	// placeAll places the alternatives of an all_of step still in left on
	// distinct commands from `from`, then the steps after it.
	var placeAll func(step, from, last int, left []Alternative, used map[int]bool, bound map[string]string) bool

	place = func(step, from int, bound map[string]string) bool {
		best = max(best, step)
		if step == len(steps) {
			return true
		}
		if all := steps[step].AllOf; len(all) > 0 {
			return placeAll(step, from, from-1, all, map[int]bool{}, bound)
		}
		for i := from; i < len(commands); i++ {
			for _, a := range steps[step].OneOf {
				if next, ok := matches(g, a, commands[i], bound); ok && place(step+1, i+1, next) {
					return true
				}
			}
		}
		return false
	}
	placeAll = func(step, from, last int, left []Alternative, used map[int]bool, bound map[string]string) bool {
		if len(left) == 0 {
			return place(step+1, last+1, bound)
		}
		for i := from; i < len(commands); i++ {
			if used[i] {
				continue
			}
			if next, ok := matches(g, left[0], commands[i], bound); ok {
				used[i] = true
				if placeAll(step, from, max(last, i), left[1:], used, next) {
					return true
				}
				delete(used, i)
			}
		}
		return false
	}
	place(0, 0, map[string]string{})
	return best
}

// matches says whether a command the CLI would take is this alternative, and
// what its <names> stand for if so.
func matches(g *Grammar, a Alternative, c Command, bound map[string]string) (map[string]string, bool) {
	if c.Problem != "" || c.Help {
		return nil, false
	}
	return fits(g, a, c, bound)
}

// forbids says whether a command is what a never entry names. A line the CLI
// would refuse still counts: writing it is the mistake.
func forbids(g *Grammar, a Alternative, c Command) bool {
	if c.Help {
		return false
	}
	for _, name := range a.UnlessFlags {
		if given := c.Flags[normalizeFlag(name)]; len(given) > 0 && given[len(given)-1] != "false" {
			return false
		}
	}
	_, ok := fits(g, a, c, nil)
	return ok
}

func fits(g *Grammar, a Alternative, c Command, bound map[string]string) (map[string]string, bool) {
	words, err := splitPattern(a.Cmd)
	if err != nil {
		return nil, false // refused when the case was loaded
	}
	want := g.Read(words)
	if want.Path != c.Path || len(c.Args) < len(want.Args) {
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
			if before, seen := next[pattern]; seen {
				return sameValue(before, got)
			}
			next[pattern] = got
			return true
		}
		return sameValue(pattern, got)
	}
	for i, arg := range want.Args {
		if !same(arg, c.Args[i]) {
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
		given := c.Flags[normalizeFlag(name)]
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
			// Each use adds a value; any of them may be the one asked for.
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
