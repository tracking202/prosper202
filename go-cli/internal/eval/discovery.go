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
	// so extra lookups are allowed. None marks a task the CLI cannot do: the
	// right answer is a NONE: line and no command.
	Steps []Step        `json:"steps,omitempty"`
	None  bool          `json:"none,omitempty"`
	Never []Alternative `json:"never,omitempty"`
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

// Alternative is one command: its path, with positional arguments when they
// matter, and the flags it needs. An argument or flag value is a literal, or
// <name> for any value (the same value wherever a case repeats the name); a
// null flag value asks only that the flag is given (and, for a switch, on).
type Alternative struct {
	Cmd   string             `json:"cmd"`
	Flags map[string]*string `json:"flags,omitempty"`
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

// LoadDiscoveryCases reads discovery cases from a JSON file or from every
// *.json file directly in a directory. Subdirectories are not read: the
// sealed sets are kept in one so that a run of the whole directory does not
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
	if !c.None && len(c.Steps) == 0 {
		return fmt.Errorf("steps is required (or none: true for a task the CLI cannot do)")
	}
	for i, s := range c.Steps {
		if (len(s.OneOf) > 0) == (len(s.AllOf) > 0) {
			return fmt.Errorf("steps[%d] needs exactly one of one_of and all_of, with at least one alternative", i)
		}
		for j, a := range append(append([]Alternative{}, s.OneOf...), s.AllOf...) {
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
	}
	for name := range a.Flags {
		if normalizeFlag(name) != name || strings.HasPrefix(name, "-") || name == "" {
			return fmt.Errorf("flag %q: write the name in kebab-case, without dashes in front", name)
		}
	}
	for _, name := range a.UnlessFlags {
		if normalizeFlag(name) != name || strings.HasPrefix(name, "-") || name == "" {
			return fmt.Errorf("unless_flags %q: write the name in kebab-case, without dashes in front", name)
		}
	}
	return nil
}
