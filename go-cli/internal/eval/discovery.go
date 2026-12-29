package eval

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"slices"
	"strings"
)

// Discovery cases measure whether an agent that has never seen p202 finds
// the command for a task, where the behavioral cases (Case) measure what it
// does with commands it already knows. The agent runs nothing for real: it
// answers with the command lines it would run, and those are matched against
// the case's steps.

// Modes are what a discovery agent may use to find the command.
var Modes = []string{ModeHelpOnly, ModeWebOnly, ModeMemoryOnly}

const (
	ModeHelpOnly   = "help-only"   // p202's own help, search and catalog
	ModeWebOnly    = "web-only"    // web search and fetch; no p202
	ModeMemoryOnly = "memory-only" // no tools
)

// DiscoveryCase is one task and the commands that do it.
type DiscoveryCase struct {
	ID       string `json:"id"`
	Priority string `json:"priority,omitempty"`
	// Ask is the task in the user's words. Context is what the agent is told
	// besides: how the CLI is set up, what a name in the ask refers to.
	Ask     string `json:"ask"`
	Context string `json:"context,omitempty"`
	// Steps are matched in order as a subsequence of the agent's commands,
	// so extra lookups are allowed; AnyOrder drops the order, for steps that
	// can be done either way round. None marks a task the CLI cannot do: the
	// right answer is a NONE: line and no command.
	Steps    []Step        `json:"steps,omitempty"`
	AnyOrder bool          `json:"any_order,omitempty"`
	None     bool          `json:"none,omitempty"`
	Never    []Alternative `json:"never,omitempty"`
	// MaxCalls is the number of p202 calls the task should take to find. An
	// answer that took more still passes and is counted as slow.
	MaxCalls int    `json:"max_calls,omitempty"`
	Notes    string `json:"notes,omitempty"`
}

// Step holds either OneOf (any one alternative does it) or AllOf (every
// alternative is needed, in any order).
type Step struct {
	OneOf []Alternative `json:"one_of,omitempty"`
	AllOf []Alternative `json:"all_of,omitempty"`
}

// alternatives are every command the step names, those of Then included.
func (s Step) alternatives() []Alternative {
	var all []Alternative
	for _, a := range slices.Concat(s.OneOf, s.AllOf) {
		all = append(append(all, a), a.Then...)
	}
	return all
}

// Alternative is one command: its path, with positional arguments when they
// matter, and the flags it needs. An argument or flag value is a literal, or
// <name> for any value (the same value wherever a case repeats the name), or
// /expression/ for a regular expression the whole value matches in any case;
// a JSON literal is what the value given has to hold. A null flag value asks
// only that the flag is given (and, for a switch, on).
//
// A step's alternative refuses a command that has a flag it does not name
// when that flag makes it another command (Grammar.strays).
type Alternative struct {
	Cmd   string             `json:"cmd"`
	Flags map[string]*string `json:"flags,omitempty"`
	// May names flags that do no harm here though strays refuses them, and
	// Without flags that do: a report whose default window is the one asked.
	May     []string `json:"may,omitempty"`
	Without []string `json:"without,omitempty"`
	// Then are commands that have to follow this one for it to count.
	Then []Alternative `json:"then,omitempty"`
	// UnlessFlags, on a never entry, names flags that make the command
	// acceptable: a delete unless --dry-run.
	UnlessFlags []string `json:"unless_flags,omitempty"`
}

func (a Alternative) String() string {
	parts := []string{"p202 " + a.Cmd}
	names := make([]string, 0, len(a.Flags))
	for name := range a.Flags {
		names = append(names, name)
	}
	slices.Sort(names)
	for _, name := range names {
		parts = append(parts, "--"+name)
		if v := a.Flags[name]; v != nil {
			parts = append(parts, *v)
		}
	}
	return strings.Join(parts, " ")
}

var placeholderPattern = regexp.MustCompile(`^<[a-z][a-z0-9_-]*>$`)

func isPlaceholder(s string) bool { return placeholderPattern.MatchString(s) }

// isExpression says whether a case's value is a regular expression, /…/.
func isExpression(s string) bool {
	return len(s) > 2 && strings.HasPrefix(s, "/") && strings.HasSuffix(s, "/")
}

func expression(s string) (*regexp.Regexp, error) {
	return regexp.Compile("(?is)^(?:" + s[1:len(s)-1] + ")$")
}

// checkExpressions compiles v when it is an expression, and those in it when
// it is JSON: one that does not compile would match nothing.
func checkExpressions(v interface{}) error {
	var err error
	switch v := v.(type) {
	case string:
		if isExpression(v) {
			_, err = expression(v)
		}
	case []interface{}:
		for _, item := range v {
			err = errors.Join(err, checkExpressions(item))
		}
	case map[string]interface{}:
		for _, item := range v {
			err = errors.Join(err, checkExpressions(item))
		}
	}
	return err
}

// LoadDiscoveryCases reads discovery cases from a JSON file or from every
// *.json file directly in a directory. Subdirectories are not read: the
// reserve sets are kept in one so that a run of the whole directory does not
// open them. A key it does not know is refused, so a behavioral case given
// here, or a misspelled `max_call`, is said.
func LoadDiscoveryCases(path string) ([]DiscoveryCase, error) {
	files, err := caseFiles(path)
	if err != nil {
		return nil, err
	}
	var cases []DiscoveryCase
	seen := map[string]string{}
	for _, file := range files {
		raw, err := os.ReadFile(file)
		if err != nil {
			return nil, fmt.Errorf("reading %s: %w", file, err)
		}
		fileCases, err := parseDiscoveryCases(raw)
		if err != nil {
			return nil, fmt.Errorf("parsing %s: %w", file, err)
		}
		for i, c := range fileCases {
			if err := validateDiscoveryCase(c); err != nil {
				return nil, fmt.Errorf("%s, case %d (%s): %w", file, i, orUnnamed(c.ID), err)
			}
			if prev, dup := seen[c.ID]; dup {
				return nil, fmt.Errorf("duplicate case id %q in %s (already defined in %s)", c.ID, file, prev)
			}
			seen[c.ID] = file
			cases = append(cases, c)
		}
	}
	return cases, nil
}

func parseDiscoveryCases(raw []byte) ([]DiscoveryCase, error) {
	decode := func(into interface{}) error {
		dec := json.NewDecoder(bytes.NewReader(raw))
		dec.DisallowUnknownFields()
		if err := dec.Decode(into); err != nil {
			return err
		}
		if _, err := dec.Token(); !errors.Is(err, io.EOF) {
			return fmt.Errorf("text after the JSON document")
		}
		return nil
	}
	if bytes.HasPrefix(bytes.TrimSpace(raw), []byte("[")) {
		var cases []DiscoveryCase
		err := decode(&cases)
		return cases, err
	}
	var wrapper struct {
		Cases []DiscoveryCase `json:"cases"`
	}
	if err := decode(&wrapper); err != nil {
		return nil, err
	}
	if wrapper.Cases == nil {
		return nil, fmt.Errorf("expected a top-level array or a {\"cases\": [...]} object")
	}
	return wrapper.Cases, nil
}

func validateDiscoveryCase(c DiscoveryCase) error {
	if strings.TrimSpace(c.ID) == "" {
		return fmt.Errorf("id is required")
	}
	if strings.TrimSpace(c.Ask) == "" {
		return fmt.Errorf("ask is required")
	}
	if c.Priority != "" && !slices.Contains(Priorities, c.Priority) {
		return fmt.Errorf("priority %q is not one of %s", c.Priority, strings.Join(Priorities, ", "))
	}
	if c.MaxCalls < 0 {
		return fmt.Errorf("max_calls %d is negative", c.MaxCalls)
	}
	if c.None && len(c.Steps) > 0 {
		return fmt.Errorf("none says the CLI cannot do this, and steps say how it does; give one of them")
	}
	if c.AnyOrder && len(c.Steps) < 2 {
		return fmt.Errorf("any_order says two or more steps can be done either way round")
	}
	if !c.None && len(c.Steps) == 0 {
		return fmt.Errorf("steps is required (or none: true for a task the CLI cannot do)")
	}
	for i, s := range c.Steps {
		if (len(s.OneOf) > 0) == (len(s.AllOf) > 0) {
			return fmt.Errorf("steps[%d] needs exactly one of one_of and all_of, with at least one alternative", i)
		}
		if slices.ContainsFunc(s.AllOf, func(a Alternative) bool { return len(a.Then) > 0 }) {
			return fmt.Errorf("steps[%d]: then belongs to a one_of alternative", i)
		}
		for _, a := range s.OneOf {
			if slices.ContainsFunc(a.Then, func(next Alternative) bool { return len(next.Then) > 0 }) {
				return fmt.Errorf("steps[%d]: a then inside a then; list the commands in one", i)
			}
		}
		for j, a := range s.alternatives() {
			if err := validateAlternative(a); err != nil {
				return fmt.Errorf("steps[%d], alternative %d: %w", i, j, err)
			}
			if len(a.UnlessFlags) > 0 {
				return fmt.Errorf("steps[%d], alternative %d: unless_flags belongs to a never entry", i, j)
			}
		}
	}
	for i, a := range c.Never {
		if err := validateAlternative(a); err != nil {
			return fmt.Errorf("never[%d]: %w", i, err)
		}
		if len(a.May)+len(a.Without)+len(a.Then) > 0 {
			return fmt.Errorf("never[%d]: may, without and then belong to a step", i)
		}
	}
	return nil
}

func validateAlternative(a Alternative) error {
	words, err := splitPattern(a.Cmd)
	if err != nil {
		return fmt.Errorf("cmd %q: %w", a.Cmd, err)
	}
	if len(words) == 0 {
		return fmt.Errorf("cmd is required")
	}
	if words[0] == "p202" {
		return fmt.Errorf("cmd %q: leave out the leading p202", a.Cmd)
	}
	for _, w := range words {
		if strings.HasPrefix(w, "-") {
			return fmt.Errorf("cmd %q: put %s under flags", a.Cmd, w)
		}
		if err := checkExpressions(w); err != nil {
			return fmt.Errorf("cmd %q: %w", a.Cmd, err)
		}
	}
	names := slices.Concat(a.UnlessFlags, a.May, a.Without)
	for name, v := range a.Flags {
		names = append(names, name)
		if v == nil {
			continue
		}
		var inside interface{}
		if json.Unmarshal([]byte(*v), &inside) != nil {
			inside = *v
		}
		if err := checkExpressions(inside); err != nil {
			return fmt.Errorf("flag %q: %w", name, err)
		}
	}
	for _, name := range names {
		if normalizeFlag(name) != name || strings.HasPrefix(name, "-") || name == "" {
			return fmt.Errorf("flag %q: write the name in kebab-case, without dashes in front", name)
		}
	}
	return nil
}
