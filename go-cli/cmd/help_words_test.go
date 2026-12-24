package cmd

import (
	"fmt"
	"regexp"
	"sort"
	"strings"
	"testing"

	"github.com/spf13/cobra"
	"github.com/spf13/pflag"
)

// helpNamingProblems is how c's help misnames flags: a snake_case spelling
// (criteria_json for --criteria-json), or a flag's usage naming that flag.
func helpNamingProblems(c *cobra.Command, known map[string]bool) []string {
	var problems []string
	check := func(where, text string) {
		for _, m := range snakeFlagInText.FindAllStringSubmatch(text, -1) {
			if known[kebab(m[1])] {
				problems = append(problems, fmt.Sprintf("%s: %s writes --%s; write --%s", c.CommandPath(), where, m[1], kebab(m[1])))
			} else {
				problems = append(problems, fmt.Sprintf("%s: %s names --%s, which is not a flag", c.CommandPath(), where, m[1]))
			}
		}
	}
	check("its Short", c.Short)
	check("its Long", c.Long)
	check("its Example", c.Example)
	c.LocalFlags().VisitAll(func(f *pflag.Flag) {
		check("--"+kebab(f.Name)+"'s usage", f.Usage)
		for _, m := range flagInText.FindAllStringSubmatch(f.Usage, -1) {
			// --flag=false is how a switch is turned off, so its usage may say it.
			if kebab(m[1]) == kebab(f.Name) && !strings.Contains(f.Usage, "--"+m[1]+"=false") {
				problems = append(problems, fmt.Sprintf("%s: --%s's usage names itself", c.CommandPath(), kebab(f.Name)))
			}
		}
	})
	return problems
}

var (
	snakeFlagInText = regexp.MustCompile(`(?:^|[^\w-])--([A-Za-z0-9]+(?:-[A-Za-z0-9]+)*_[A-Za-z0-9_-]*[A-Za-z0-9])`)
	flagInText      = regexp.MustCompile(`(?:^|[^\w-])--([A-Za-z0-9][A-Za-z0-9_-]*)`)
)

func TestHelpNamesFlagsAsDisplayed(t *testing.T) {
	known := knownFlagNames()
	if len(known) < 200 {
		t.Fatalf("read %d flag names: the walk is not reading the tree", len(known))
	}
	n := 0
	walkCommands(rootCmd, func(c *cobra.Command) {
		n++
		for _, p := range helpNamingProblems(c, known) {
			t.Error(p)
		}
	})
	if n < 200 {
		t.Fatalf("read %d commands", n)
	}

	// The check itself, against each shape it is here to refuse.
	for name, tc := range map[string]struct {
		plant func(*cobra.Command)
		want  string
	}{
		"short":    {func(c *cobra.Command) { c.Short = "Reads --" + "criteria_json" }, "its Short writes --" + "criteria_json"},
		"long":     {func(c *cobra.Command) { c.Long = "See\n--" + "criteria_json." }, "its Long writes --" + "criteria_json"},
		"example":  {func(c *cobra.Command) { c.Example = "  p202 x --" + "aff_campaign_id=3" }, "its Example writes --" + "aff_campaign_id"},
		"no flag":  {func(c *cobra.Command) { c.Long = "See --" + "no_such_flag" }, "names --" + "no_such_flag, which is not a flag"},
		"usage":    {func(c *cobra.Command) { c.Flags().String("other", "", "(or --"+"criteria_json)") }, "--other's usage writes --" + "criteria_json"},
		"itself":   {func(c *cobra.Command) { c.Flags().String("sort_dir", "", "Direction (also --sort-dir)") }, "--sort-dir's usage names itself"},
		"harmless": {func(c *cobra.Command) { c.Long = "field sort_dir, --sort-dir, a--b_c" }, ""},
	} {
		c := &cobra.Command{Use: "x"}
		tc.plant(c)
		got := strings.Join(helpNamingProblems(c, known), "\n")
		if (tc.want == "") != (got == "") || !strings.Contains(got, tc.want) {
			t.Errorf("%s: %q, want %q", name, got, tc.want)
		}
	}
}

// generatedShortProblem is what is wrong with a generated command's Short.
func generatedShortProblem(short string) string {
	if m := regexp.MustCompile(`^(?:Create a new|Get an?|Update an?|Delete an?) (\w+-[\w-]+)`).FindStringSubmatch(short); m != nil {
		return "names the command's " + m[1] + ", not what the web UI calls it"
	}
	if m := regexp.MustCompile(`(?i)\ba ([aeio]\w*)`).FindStringSubmatch(short); m != nil {
		return "puts 'a' before " + m[1]
	}
	return ""
}

func TestGeneratedDescriptionsUseDisplayNames(t *testing.T) {
	n := 0
	for _, name := range []string{"campaign", "aff-network", "ppc-network", "ppc-account", "tracker", "landing-page", "text-ad"} {
		group, _, err := rootCmd.Find([]string{name})
		if err != nil || group == rootCmd {
			t.Fatalf("no %s group", name)
		}
		for _, c := range group.Commands() {
			if !containsString([]string{"get", "create", "update", "delete"}, c.Name()) {
				continue
			}
			n++
			if p := generatedShortProblem(c.Short); p != "" {
				t.Errorf("%s: %q %s", c.CommandPath(), c.Short, p)
			}
		}
	}
	if n < 28 {
		t.Fatalf("read %d generated commands, want the four of each entity", n)
	}
	for _, was := range []string{"Create a new ppc-account", "Get a aff-network by ID", "Update a landing-page", "Delete a aff-network", "Delete a ad"} {
		if generatedShortProblem(was) == "" {
			t.Errorf("%q passed", was)
		}
	}
}

// idFlagsFromElsewhere are the id flags whose ids no list command gives:
// the ad platform's or the shop's own ids, and the rows of a breakdown
// (their usage says which one).
var idFlagsFromElsewhere = map[string]string{
	"transaction-id": "the network's or the shop's own", "reversal-id": "the network's own", "external-sub-id": "the billing system's own",
	"external-product-id": "the shop's own",
	"country-id":          "a breakdown row", "region-id": "a breakdown row", "isp-id": "a breakdown row", "browser-id": "a breakdown row",
	"platform-id": "a breakdown row", "publisher-id": "a breakdown row", "agent-id": "a breakdown row",
	"ad-network-id": "Apple's own", "app-id": "Apple's own", "type-id": "a fixed list the usage gives",
	"dni-network-id": "the DNI service's own", "measurement-id": "Google's own", "pixel-id": "the ad platform's own", "source-id": "the ad platform's own",
	"event-source-id": "TikTok's own", "event-setting-id": "OpenAI's own", "conversion-rule-id": "LinkedIn's own", "login-customer-id": "Google's own",
}

// idFlagsFromElsewhereAt are flags whose name means a listed id elsewhere.
var idFlagsFromElsewhereAt = map[string]string{
	"p202 app postbacks list --campaign-id":             "Apple's SKAN campaign number",
	"p202 campaign economics set --model":               "how a customer pays, not an attribution model",
	"p202 report bids --model":                          "how a customer pays, not an attribution model",
	"p202 destination conversion-actions --customer-id": "Google Ads' own",
	"p202 destination create --customer-id":             "Google Ads' own",
	"p202 destination update --customer-id":             "Google Ads' own",
}

// idFlagsWithoutASource are id flags whose usage does not yet say where the
// id comes from. It started at 199 of them (4HFR) and only shrinks.
var idFlagsWithoutASource = []string{}

var sourceCommand = regexp.MustCompile("`p202 ([a-z0-9 -]+?)(?: <[^`]*)?(?: --[^`]*)?`")

func TestIdFlagsSayWhereIdsComeFrom(t *testing.T) {
	isID := func(name string) bool {
		return strings.HasSuffix(name, "-id") || name == "model" || name == "compare-model" || name == "first-touch-model"
	}
	seen, used := 0, map[string]bool{}
	var missing []string
	walkCommands(rootCmd, func(c *cobra.Command) {
		c.LocalFlags().VisitAll(func(f *pflag.Flag) {
			name := kebab(f.Name)
			at := c.CommandPath() + " --" + name
			if !isID(name) || !keepFlag(f) {
				return
			}
			seen++
			if _, ok := idFlagsFromElsewhereAt[at]; ok {
				used[at] = true
				return
			}
			if why, ok := idFlagsFromElsewhere[name]; ok {
				used[name] = true
				if why == "a breakdown row" && !strings.Contains(f.Usage, "--breakdown ") && !strings.Contains(f.Usage, "p202 ") {
					t.Errorf("%s: %q does not name the breakdown its ids are rows of", at, f.Usage)
				}
				return
			}
			m := sourceCommand.FindStringSubmatch(f.Usage)
			if m == nil {
				missing = append(missing, at)
				return
			}
			if src, rest, err := rootCmd.Find(strings.Fields(m[1])); err != nil || src == rootCmd || len(rest) > 0 || !src.Runnable() {
				t.Errorf("%s: its ids come from `p202 %s`, which is not a command", at, m[1])
			}
		})
	})
	if seen < 250 {
		t.Fatalf("read %d id flags; the tree has more", seen)
	}
	sort.Strings(missing)
	for _, at := range missing {
		if !containsString(idFlagsWithoutASource, at) {
			t.Errorf("%s does not say where its ids come from: add (from `p202 ... list`) to its usage", at)
		}
	}
	for _, at := range idFlagsWithoutASource {
		if !containsString(missing, at) {
			t.Errorf("%s says where its ids come from now: take it off idFlagsWithoutASource", at)
		}
	}
	for name := range idFlagsFromElsewhere {
		if !used[name] {
			t.Errorf("no command has --%s: take it off idFlagsFromElsewhere", name)
		}
	}
	for at := range idFlagsFromElsewhereAt {
		if !used[at] {
			t.Errorf("no %s: take it off idFlagsFromElsewhereAt", at)
		}
	}
}

// One vocabulary, the web UI's (VBE1): a traffic source is a ppc network, a
// traffic source account one of its ppc accounts.
func TestTrafficSourceMeansTheSameThingEverywhere(t *testing.T) {
	old := regexp.MustCompile(`(?i)\bppc accounts?\b|\bppc networks?\b|\btraffic networks?\b`)
	accounts, networks := 0, 0
	walkCommands(rootCmd, func(c *cobra.Command) {
		texts := map[string]string{"Short": c.Short, "Long": c.Long, "Example": c.Example}
		c.LocalFlags().VisitAll(func(f *pflag.Flag) {
			texts["--"+kebab(f.Name)] = f.Usage
			usage := strings.ToLower(f.Usage)
			switch kebab(f.Name) {
			case "ppc-account-id":
				accounts++
				if !strings.Contains(usage, "traffic source account") {
					t.Errorf("%s --ppc-account-id: %q does not call it a traffic source account", c.CommandPath(), f.Usage)
				}
			case "ppc-network-id":
				networks++
				if !strings.Contains(usage, "traffic source") || strings.Contains(strings.Split(usage, "(")[0], "traffic source account") {
					t.Errorf("%s --ppc-network-id: %q does not call it a traffic source", c.CommandPath(), f.Usage)
				}
			}
		})
		for where, text := range texts {
			if m := old.FindString(text); m != "" {
				t.Errorf("%s: %s says %q; the web UI's words are traffic source (ppc-network) and traffic source account (ppc-account)", c.CommandPath(), where, m)
			}
		}
	})
	if accounts < 10 || networks < 10 {
		t.Fatalf("read %d account and %d network flags", accounts, networks)
	}
}
