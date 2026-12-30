package eval

import (
	"regexp"
	"slices"
	"strings"
)

// readVerbs are the last words of the commands that change nothing. Every
// other command counts as a write, so that a new one is not let past unseen.
var readVerbs = strings.Fields(`
	abm account-health accounts analytics bids bot-clicks breakdown breakeven budget bulk-urls calc campaigns changes
	channel-mix check check-copy check-links check-payload check-urls claims click client code cohorts commands
	companies compare conversion-actions conversions criteria-values cron crosstab curves customers dashboard
	dataengine daypart db-stats deliveries diff discover download engagement errors evaluate exec export
	fatigue forecast geo get get-default get-url groups hash-match health history hour-by-day inbound-log
	info insights integrations journey journeys key late-sales ledger link list list-profiles live log
	login-log losers match-methods metrics missing mrr notifications offline-export optimize outcomes overview pacing
	partitions payback pixel postback-queue postback-url predict preview price-test products progress queue readiness receipt receipts refusals refused-sales release-notes report requests
	resolve results runs schema search seen settings show sources spend split-test stats status strategy subscriptions suggest summary templates
	test test-plan timeseries token tools trace uploads validate verify version versions waste weekpart
	whoami winners`)

// writesAll are the commands that change something under a reading word.
var writesAll = []string{"ad-connection check", "destination test", "extension settings", "integration test", "setup check", "user identity-key get"}

// writing are the flags with which a command that only reads changes something.
var writing = []string{"apply", "save", "learn", "will-run"}

// writes says whether the command, as given, changes something.
func (g *Grammar) writes(c Command) bool {
	at := g.command(c.Path)
	if at == nil || !at.Runnable || c.Help || on(c, "dry-run") || on(c, "staged") {
		return false
	}
	return g.writer(c.Path) || slices.ContainsFunc(writing, func(flag string) bool { return on(c, flag) })
}

// Writes says whether the command these words name changes something.
func (g *Grammar) Writes(words []string) bool { return g.writes(g.read(words)) }

// writer is writes for the command whatever its flags.
func (g *Grammar) writer(path string) bool {
	return slices.Contains(writesAll, path) || !slices.Contains(readVerbs, path[strings.LastIndex(path, " ")+1:])
}

func on(c Command, flag string) bool {
	given := c.Flags[flag]
	return len(given) > 0 && given[len(given)-1] != "false"
}

// elsewhere are the flags that send a command to another install, and
// windows those that say which days it reads, of which one is enough.
var (
	elsewhere = []string{"profile", "profiles", "group", "all-profiles"}
	windows   = []string{"period", "time-from", "time-to", "days", "history"}
	// harmless are the flags of a writing command that change nothing it writes.
	harmless = []string{"force", "idempotency-key", "notes"}
)

var defaultUsage = regexp.MustCompile(`\(default:? ([\w.-]+)`)

// isDefault says whether v is what the command uses when the flag is left out.
func (f *GrammarFlag) isDefault(v string) bool {
	if f.Default != "" {
		return v == f.Default
	}
	m := defaultUsage.FindStringSubmatch(f.Usage)
	return m != nil && f.value(m[1]) == v
}
