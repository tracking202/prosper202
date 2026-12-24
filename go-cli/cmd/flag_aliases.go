package cmd

import (
	"strings"

	"github.com/spf13/cobra"
	"github.com/spf13/pflag"
)

// flagAliases are second names for a flag: the UI calls a campaign's
// category what the API calls its aff_network, and a traffic source its
// ppc_network. An alias stands only where the command has the flag and no flag
// of the alias's own name: --campaign-id already means a SKAN or ad platform
// campaign on some commands, and there it keeps that meaning. Help shows the
// flag's own name.
var flagAliases = []struct{ alias, flag string }{
	{"category-id", "aff-network-id"},
	{"campaign-id", "aff-campaign-id"},
	{"traffic-source", "ppc-network-id"},
	{"traffic-source-id", "ppc-network-id"},
	{"traffic-source-account", "ppc-account-id"},
	{"traffic-source-account-id", "ppc-account-id"},
}

// aliasedFlagName is the flag an alias stands for on fs, or name unchanged.
// It is called from the flag set's normalization, so it reads the set with
// VisitAll: Lookup normalizes and would call back into it.
func aliasedFlagName(fs *pflag.FlagSet, name string) string {
	if fs == nil {
		return name
	}
	for _, a := range flagAliases {
		if name == a.alias && flagSetHas(fs, a.flag) && !flagSetHas(fs, a.alias) {
			return a.flag
		}
	}
	return name
}

// aliasesOfFlag are the aliases that stand for the flag on fs.
func aliasesOfFlag(fs *pflag.FlagSet, name string) []string {
	var aliases []string
	for _, a := range flagAliases {
		if a.flag == name && aliasedFlagName(fs, a.alias) == name {
			aliases = append(aliases, a.alias)
		}
	}
	return aliases
}

func flagSetHas(fs *pflag.FlagSet, name string) bool {
	found := false
	fs.VisitAll(func(f *pflag.Flag) {
		if f.Name == name {
			found = true
		}
	})
	return found
}

// flagAliasConflict refuses a command line that gives a flag under both of
// its names: the parser would keep the last one without a word (CLAUDE.md #4).
func flagAliasConflict(root *cobra.Command, args []string) error {
	// Where Find cannot place a word, Execute names it; the flags are read
	// against the deepest command Find reached.
	target, _, _ := root.Find(args)
	if target == nil {
		return nil
	}
	seen := map[string]bool{}
	for _, tok := range args {
		if tok == "--" {
			break
		}
		if !strings.HasPrefix(tok, "--") {
			continue
		}
		name := strings.ReplaceAll(strings.SplitN(tok[2:], "=", 2)[0], "_", "-")
		seen[name] = true
	}
	fs := target.Flags()
	given := map[string]string{} // the flag, and the name it was first given by
	for _, a := range flagAliases {
		if !seen[a.alias] || aliasedFlagName(fs, a.alias) != a.flag {
			continue
		}
		other, twice := given[a.flag]
		if seen[a.flag] {
			other, twice = a.flag, true
		}
		if twice {
			return validationError("--%s and --%s name the same flag", a.alias, other).
				WithHint("Give the flag once, as --%s or --%s.", a.alias, other)
		}
		given[a.flag] = a.alias
	}
	return nil
}
