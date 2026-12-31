package cmd

import "strings"

// What running a command does, for `p202 search` and get_more_tools:
//
//   - read: changes nothing on the install, at an ad platform or on this
//     computer beyond an output file the caller names;
//   - write: creates or changes something;
//   - destructive: deletes a record, data, a credential or access, merges
//     records, ends a credential (every rotate), or performs an arbitrary
//     recorded write (change apply).
//
// Every runnable command is on one line here, or
// TestEveryCommandHasAnEffect fails: a name alone decides nothing.
type commandEffect string

const (
	effectRead        commandEffect = "read"
	effectWrite       commandEffect = "write"
	effectDestructive commandEffect = "destructive"
)

// commandEffectTable lists, per parent command, the subcommands that read,
// write and destroy. Classify by possible persistent changes even on GET:
// campaign and landing page reads repair missing public IDs, and setup
// commands can initialize postback settings. What the install notes about
// every request (an API key's last use, the audit log's seal) is no change.
var commandEffectTable = []struct{ parent, reads, writes, destructive string }{
	{"ad-campaign", "get list spend", "activate attach-events create-ad-group pause set-hints set-target set-template", ""},
	{"ad-connection", "get list", "check create setup update", "delete"},
	{"aff-network", "get list", "create update", "delete"},
	{"agent-guard", "log show", "check kill reset set", ""},
	{"alert", "get links list", "set", ""},
	{"", "analytics calc commands dashboard diff export forecast reconcile search whoami", "exec import mcp re-sync shell sync", ""},
	{"app", "get link list notifications report schema verify", "create update", "delete rotate-token"},
	{"app encoding", "get list", "create update", "delete"},
	{"app install", "get list token", "simulate", ""},
	{"app integrity", "status", "", ""},
	{"app integrity credential", "", "set", "clear"},
	{"app postbacks", "get list", "", ""},
	{"attention", "list", "dismiss restore", ""},
	{"attribution", "breakdown journey journeys queue", "retry", ""},
	{"attribution export", "download get list", "create retry", "delete"},
	{"attribution journeys", "list", "", ""},
	{"attribution model", "get list", "create update", "delete"},
	{"audit", "list verify", "", ""},
	{"audit retention", "show", "", "set"},
	{"autopilot", "suggest", "", ""},
	{"brief", "show status", "set", ""},
	{"campaign", "check-urls optimize", "clone create get list overview replace-url setup templates update", "delete"},
	{"campaign economics", "get", "set", ""},
	{"change", "list show", "", "apply discard"},
	{"click", "conversions get list", "not-fraud update-cpc", "delete"},
	{"click-filter", "get list test", "set", ""},
	{"click-filter list", "", "add update", "remove"},
	{"completion", "bash fish powershell zsh", "", ""},
	{"config", "get-default list-profiles show test", "add-profile rename-profile set-default set-key set-url tag-profile unset-default untag-profile use", "remove-profile"},
	{"conversion", "get inbound-log list match-methods offline-export postback-queue uploads", "create import mark-subids pixel postback-url simulate upload-revenue", "delete delete-subids reset-subids undo-upload"},
	{"conversion inbound-log", "", "record", ""},
	{"conversion postback-auth", "readiness", "get set", "rotate"},
	{"conversion postback-queue", "", "retry", ""},
	{"conversion saved-postback", "get list readiness", "apply-mode create update", "delete rotate"},
	{"conversion shopify-refunds", "list", "record", "close"},
	{"delivery", "list", "replay", ""},
	{"destination", "accounts campaigns check-payload conversion-actions deliveries get hash-match list strategy", "backfill connect create geo-bids pick resend set-strategy test update", "delete"},
	{"eval", "", "run", ""},
	{"event", "", "send", ""},
	{"extension", "get list validate", "activate health-check install keygen rollback settings sign test upgrade", "deactivate rotate-credentials uninstall"},
	{"forecast-event", "get list", "create update", "delete"},
	{"goal", "evaluate get list outcomes reevaluate validate versions", "create update", "delete"},
	{"goal campaign", "list", "set", "remove"},
	{"goal plan", "preview", "apply", ""},
	{"integration", "get list", "test", ""},
	{"journal", "export get list", "create update", "delete"},
	{"landing-page", "price-test split-test test-plan", "check code create get list send-to-winner update", "delete"},
	{"learning", "list", "hold refresh release", ""},
	{"ltv", "abm breakdown cohorts companies curves customers engagement ledger mrr payback predict products subscriptions summary", "", ""},
	{"ltv company", "", "create update", "delete merge"},
	{"ltv customer", "", "update upsert", "erase merge"},
	{"ltv customer alias", "", "add", "remove"},
	{"ltv engagement-event", "", "record", ""},
	{"ltv fields", "list", "create update", "delete"},
	{"ltv integrations", "list", "create", "delete"},
	{"ltv next-offer", "get", "impression", ""},
	{"ltv offer-pools", "compare preview show", "apply", ""},
	{"ltv payback", "", "refit", ""},
	{"ltv product", "", "update upsert", "delete"},
	{"ltv reconcile", "preview receipt", "apply", ""},
	{"ltv references", "missing show", "fill", ""},
	{"ltv revenue", "", "record", ""},
	{"ltv subscription", "", "event upsert", ""},
	{"ltv webhooks", "deliveries list", "create revive", "delete rotate-secret"},
	{"maxx experiment", "changes get insights list live results sources stats test-plan", "create edit-link pause publish set-goal set-sections update", "archive delete"},
	{"maxx site", "list seen", "connect create", "revoke rotate-ingest"},
	{"mcp", "tools", "call install", "uninstall"},
	{"migrate", "", "binom redtrack voluum", ""},
	{"ppc-account", "get list", "create update", "delete"},
	{"ppc-account pixel", "list", "create update", "delete"},
	{"ppc-network", "get list", "add-chatgpt-ads create update", "delete"},
	{"ppc-network variable", "list", "create update", "delete"},
	{"privacy", "requests", "export", "delete dismiss"},
	{"referral", "click key ledger receipts resolve settings", "register", ""},
	{"referral claim", "get list", "create", ""},
	{"referral key", "", "", "rotate"},
	{"referral ledger", "verify", "", ""},
	{"referral settings", "", "set", ""},
	{"report", "account-health bids bot-clicks breakdown breakeven budget channel-mix claims client crosstab daypart fatigue geo groups hour-by-day late-sales losers pacing refused-sales summary test-plan timeseries waste weekpart winners", "", ""},
	{"review-plan", "get list runs suggest", "create run update", "delete"},
	{"rotator", "check criteria-values get list price-test split-test stats test test-plan trace", "create rule-create rule-update send-to-winner update", "delete rule-delete set-rules"},
	{"setup", "health progress", "audit check", ""},
	{"skill", "check list show", "install updates", ""},
	{"spend", "conversions list", "import", ""},
	{"spend sync", "list", "disable enable run", ""},
	{"sync", "history status", "", ""},
	{"system", "cron dataengine db-stats diagnostics errors health info integrations login-log metrics partitions release-notes version", "", ""},
	{"system autocron", "show", "disable enable", ""},
	{"system edge", "refusals show", "", ""},
	{"system edge key", "", "create", "revoke"},
	{"system host-survey", "show", "decline share", ""},
	{"system integrations", "", "record-held", ""},
	{"system isp-lookup", "show", "disable enable", ""},
	{"system licence", "show", "install renew", ""},
	{"system retention", "show", "", "delete-before set"},
	{"system traffic-source-owners", "show", "repair split", ""},
	{"text-ad", "check-copy get list", "create update", "delete"},
	{"tracker", "bulk-urls check-links get get-url list", "check create create-with-url test update", "delete"},
	{"user", "get list", "create update", "delete"},
	{"user apikey", "list", "create", "delete rotate"},
	{"user identity-key", "", "get sign", "rotate"},
	{"user prefs", "get", "update", ""},
	{"user role", "list", "assign", "remove"},
}

// commandWritesWith are reads that write when run with one of these flags.
var commandWritesWith = map[string][]string{
	"p202 app link":            {"--apply"},
	"p202 campaign check-urls": {"--http"}, // the offer's network may count the request as a click
	"p202 goal reevaluate":     {"--apply"},
	"p202 report fatigue":      {"--learn"},
	"p202 review-plan suggest": {"--save"},
}

var commandEffects = func() map[string]commandEffect {
	out := map[string]commandEffect{}
	for _, row := range commandEffectTable {
		for effect, leaves := range map[commandEffect]string{effectRead: row.reads, effectWrite: row.writes, effectDestructive: row.destructive} {
			for _, leaf := range strings.Fields(leaves) {
				out[strings.Join(strings.Fields("p202 "+row.parent+" "+leaf), " ")] = effect
			}
		}
	}
	return out
}()

// effectOf is a command's effect by its path ("p202 campaign delete"); ""
// for a path the table does not have.
func effectOf(path string) commandEffect { return commandEffects[path] }

// effectOfLine is the effect of a command line of that command: a read run
// with a flag that makes it write is a write. It never says less than the
// command's own effect: a delete offered with --dry-run is still a delete.
func effectOfLine(path, line string) commandEffect {
	e := effectOf(path)
	if e != effectRead {
		return e
	}
	words := strings.Fields(line)
	for _, flag := range commandWritesWith[path] {
		for _, w := range words {
			if w == flag || strings.HasPrefix(w, flag+"=") {
				return effectWrite
			}
		}
	}
	return e
}

// previews reports whether a command line only shows what it would do.
func previews(line string) bool {
	for _, w := range strings.Fields(line) {
		if w == "--dry-run" {
			return true
		}
	}
	return false
}
