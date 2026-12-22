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
