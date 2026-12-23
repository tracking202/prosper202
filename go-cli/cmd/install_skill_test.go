package cmd

import (
	"os"
	"regexp"
	"strings"
	"testing"

	"github.com/spf13/cobra"
)

// The install skill tells an agent which commands to run on a server it is
// setting up, where a command that is not there costs the most to find out.
func TestInstallSkillCommandsExist(t *testing.T) {
	source, err := os.ReadFile(repoPath(".claude/skills/install-prosper202/SKILL.md"))
	if err != nil {
		t.Fatal(err)
	}
	shown := regexp.MustCompile(`(?m)^p202 (.+)$|`+"`p202 ([^`]+)`").FindAllStringSubmatch(string(source), -1)
	flags := 0
	for _, match := range shown {
		line := match[1] + match[2]
		words := strings.Fields(line)
		command, _, err := rootCmd.Find(words)
		if err != nil || command == rootCmd || command.HasSubCommands() {
			t.Errorf("the skill shows `p202 %s`, which is no command: %v", line, err)
			continue
		}
		for _, word := range words {
			if !strings.HasPrefix(word, "--") {
				continue
			}
			name, _, _ := strings.Cut(strings.TrimPrefix(word, "--"), "=")
			if !hasFlag(command, name) {
				t.Errorf("the skill shows `p202 %s`: %s has no --%s", line, command.CommandPath(), name)
			}
			flags++
		}
	}
	if len(shown) < 10 || flags < 10 {
		t.Fatalf("read only %d commands and %d flags from the skill", len(shown), flags)
	}
}

func hasFlag(command *cobra.Command, name string) bool {
	return name == "help" || command.Flags().Lookup(name) != nil || command.InheritedFlags().Lookup(name) != nil
}
