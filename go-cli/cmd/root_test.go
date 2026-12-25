package cmd

import (
	"testing"

	"github.com/spf13/cobra"
	"github.com/spf13/pflag"
)

// A shell or a test run resets every flag before each command. What a reset
// leaves behind is multiplied by all of them.
func TestResetAllFlagsLeavesNothingBehind(t *testing.T) {
	c := &cobra.Command{Use: "c"}
	c.Flags().String("name", "nobody", "")
	c.Flags().Bool("all", false, "")
	c.Flags().StringArray("field", nil, "")
	// Unsorted, Visit walks the list a set flag is added to.
	c.Flags().SortFlags = false
	for range 3 {
		resetAllFlags(c)
	}
	c.Flags().Visit(func(f *pflag.Flag) { t.Errorf("a reset counts --%s as given", f.Name) })

	if err := c.ParseFlags([]string{"--name", "somebody", "--all", "--field", "a"}); err != nil {
		t.Fatal(err)
	}
	resetAllFlags(c)
	c.Flags().VisitAll(func(f *pflag.Flag) {
		if f.Changed || f.Value.String() != f.DefValue {
			t.Errorf("--%s is %q (changed %t) after a reset, want %q", f.Name, f.Value.String(), f.Changed, f.DefValue)
		}
	})
}

// Every flag the CLI really has goes back to its default, whatever its type:
// one whose value cannot be set from its default's text would keep the last
// command's value in the shell.
func TestResetAllFlagsRestoresEveryFlagOfTheCLI(t *testing.T) {
	t.Cleanup(resetCommandState)
	resetCommandState()
	given := map[string]string{"bool": "true", "duration": "90s", "string": "x", "stringArray": "x", "stringSlice": "x,y"}
	sets := map[*pflag.FlagSet]string{}
	var walk func(c *cobra.Command)
	walk = func(c *cobra.Command) {
		sets[c.PersistentFlags()], sets[c.Flags()] = c.CommandPath(), c.CommandPath()
		for _, sub := range c.Commands() {
			walk(sub)
		}
	}
	walk(rootCmd)

	flags := 0
	for fs, path := range sets {
		fs.VisitAll(func(f *pflag.Flag) {
			flags++
			value := given[f.Value.Type()]
			if value == "" {
				value = "3" // the number types
			}
			for range 2 { // a repeatable flag appends from the second on
				if err := fs.Set(f.Name, value); err != nil {
					t.Errorf("%s --%s (%s): %v", path, f.Name, f.Value.Type(), err)
				}
			}
		})
	}
	resetAllFlags(rootCmd)
	for fs, path := range sets {
		fs.VisitAll(func(f *pflag.Flag) {
			if f.Changed || f.Value.String() != f.DefValue {
				t.Errorf("%s --%s is %q (changed %t) after a reset, want %q", path, f.Name, f.Value.String(), f.Changed, f.DefValue)
			}
		})
	}
	if flags < 1000 {
		t.Errorf("%d flags tried, want 1000 or more", flags)
	}
}
