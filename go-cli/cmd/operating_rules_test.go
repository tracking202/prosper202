package cmd

import (
	"os"
	"regexp"
	"strings"
	"testing"

	"github.com/spf13/pflag"
)

// commandSpan is a command line in backticks, up to the first shell operator.
var commandSpan = regexp.MustCompile("`p202 ([^`|;]+)`")

// The operating rules an agent follows (docs/cli-agent.md) name only commands
// and flags this binary has, and the onboarding skill sends its reader there.
func TestOperatingRulesNameRealCommands(t *testing.T) {
	const heading = "Operating rules for analysis"
	doc, err := os.ReadFile(repoPath("docs", "cli-agent.md"))
	if err != nil {
		t.Fatal(err)
	}
	_, section, found := strings.Cut(string(doc), "\n## "+heading+"\n")
	if !found {
		t.Fatalf("docs/cli-agent.md has no section %q", heading)
	}
	section, _, _ = strings.Cut(section, "\n## ")
	if rules := regexp.MustCompile(`(?m)^\d+\. `).FindAllString(section, -1); len(rules) != 12 {
		t.Errorf("the section has %d rules, want 12", len(rules))
	}

	spans := commandSpan.FindAllStringSubmatch(section, -1)
	if len(spans) < 10 {
		t.Fatalf("read %d command lines from the section; the reader has gone blind", len(spans))
	}
	for _, span := range spans {
		found, rest, err := rootCmd.Find(strings.Fields(span[1]))
		if err != nil || found == rootCmd || (found.HasSubCommands() && len(rest) > 0) {
			t.Errorf("`p202 %s` names no command", span[1])
			continue
		}
		for _, word := range rest {
			name, isFlag := strings.CutPrefix(word, "--")
			if isFlag && !anySetHasFlag(name, found.Flags(), found.PersistentFlags(), found.InheritedFlags()) {
				t.Errorf("`p202 %s`: %s has no --%s", span[1], found.CommandPath(), name)
			}
		}
	}

	skill, err := os.ReadFile(repoPath(".claude", "skills", "onboard-prosper202", "SKILL.md"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(skill), `"`+heading+"\" in `docs/cli-agent.md`") {
		t.Errorf("the onboard-prosper202 skill does not point to %q in docs/cli-agent.md", heading)
	}
}

func anySetHasFlag(name string, sets ...*pflag.FlagSet) bool {
	for _, set := range sets {
		if set.Lookup(name) != nil {
			return true
		}
	}
	return false
}
