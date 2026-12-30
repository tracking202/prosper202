package cmd

import (
	"bytes"
	"strings"
	"testing"

	"github.com/spf13/cobra"
)

func aliasTestCommand(t *testing.T, path ...string) *cobra.Command {
	t.Helper()
	c, _, err := rootCmd.Find(path)
	if err != nil || c == nil || c.Name() != path[len(path)-1] {
		t.Fatalf("no command %v: %v", path, err)
	}
	return c
}

func TestCategoryAndCampaignIdNameTheAffFlags(t *testing.T) {
	c := aliasTestCommand(t, "report", "breakdown")
	t.Cleanup(func() { resetAllFlags(rootCmd) })
	for _, tc := range []struct{ alias, flag string }{
		{"category-id", "aff-network-id"},
		{"campaign-id", "aff-campaign-id"},
		{"traffic-source", "ppc-network-id"},
		{"traffic-source-account", "ppc-account-id"},
	} {
		// The kebab spelling and the snake_case one every flag also takes.
		for _, name := range []string{tc.alias, strings.ReplaceAll(tc.alias, "-", "_")} {
			resetAllFlags(rootCmd)
			given := "--" + name + "=4"
			if err := c.Flags().Parse([]string{given}); err != nil {
				t.Fatalf("%s: %v", given, err)
			}
			f := c.Flags().Lookup(tc.flag)
			if f == nil || !f.Changed || f.Value.String() != "4" {
				t.Errorf("%s: --%s = %v, want 4 and changed", given, tc.flag, f)
			}
		}
	}
}

func TestAnAliasLeavesAFlagOfItsOwnNameAlone(t *testing.T) {
	c := aliasTestCommand(t, "app", "report")
	if c.Flags().Lookup("aff-campaign-id") == nil {
		t.Fatal("app report has no --aff-campaign-id: pick a command that has both")
	}
	if f := c.Flags().Lookup("campaign-id"); f == nil || f.Name != "campaign-id" {
		t.Fatalf("app report --campaign-id = %v, want its own SKAN flag", f)
	}
	if err := flagAliasConflict(rootCmd, []string{"app", "report", "--campaign-id", "1", "--aff-campaign-id", "2"}); err != nil {
		t.Fatalf("two different flags were refused as one: %v", err)
	}
}

func TestAnAliasIsNotAFlagWhereTheCommandLacksIt(t *testing.T) {
	c := aliasTestCommand(t, "rotator", "list")
	if f := c.Flags().Lookup("category-id"); f != nil {
		t.Fatalf("rotator list answers --category-id with --%s", f.Name)
	}
}

func TestBothNamesOfOneFlagAreRefused(t *testing.T) {
	var stderr bytes.Buffer
	// The flag's own name in its snake_case spelling is still the same flag.
	snake := "--" + strings.ReplaceAll("aff-network-id", "-", "_")
	code := run([]string{"report", "summary", "--category-id", "1", snake, "1"}, &stderr)
	if code != ExitValidation {
		t.Fatalf("exit %d, want %d: %s", code, ExitValidation, stderr.String())
	}
	for _, want := range []string{"--category-id and --aff-network-id name the same flag", "Hint: Give the flag once"} {
		if !strings.Contains(stderr.String(), want) {
			t.Errorf("stderr lacks %q:\n%s", want, stderr.String())
		}
	}
	err := flagAliasConflict(rootCmd, []string{"report", "summary", "--campaign-id=1", "--aff-campaign-id=2"})
	if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "--campaign-id or --aff-campaign-id") {
		t.Fatalf("campaign-id with aff-campaign-id: %v (hint %q)", err, hintFor(err))
	}
}

func TestTwoAliasesOfOneFlagAreRefusedTogether(t *testing.T) {
	for _, args := range [][]string{
		{"--traffic-source", "1", "--traffic-source-id", "2"},
		{"--" + "ppc_network_id", "1", "--traffic-source", "2"},
	} {
		err := flagAliasConflict(rootCmd, append([]string{"report", "breakdown"}, args...))
		if err == nil || !strings.Contains(err.Error(), "name the same flag") {
			t.Errorf("%v: %v", args, err)
		}
	}
}
