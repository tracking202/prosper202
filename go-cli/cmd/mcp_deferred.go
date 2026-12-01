package cmd

import (
	"sort"
	"strings"

	"github.com/spf13/cobra"
)

// Deferred MCP tools: tools past what the always-loaded catalogue's budget
// holds (TestMCPCatalogStaysInBudget). `p202 mcp` lists get_more_tools
// instead, the hosted connector's contract ("when no tool fits what the
// user asked, call get_more_tools with the task"): it matches the task
// against the deferred tools' names, titles, descriptions and Words, loads
// the matches into the session (the client hears notifications/tools/
// list_changed) and answers their names, one-line descriptions and input
// schemas. A call to a deferred tool that was never loaded is loaded and
// run, so a client that ignores list_changed is not stuck.
//
// A deferred tool marked NotHosted is local only. The others the hosted
// relay may load through its own get_more_tools, from `p202 mcp tools
// --deferred` (whose hosted_excludes names the local ones, and whose words
// are each tool's Words), within the areas an AI connection's key reaches
// (TestHostedMCPToolsStayInsideTheAIKeyAreas runs them). `p202 mcp call`
// runs them like any other tool.
//
// To add one: append its spec here, with Words a person would use for the
// task (TestMCPDeferredToolsAreFoundByTheirTask asks each tool's first Word).

// mcpDeferredListing is `p202 mcp tools --deferred`: the deferred tools in
// the catalogue's tool shape; hosted_excludes, staged_excludes and
// hosted_omits, as the catalogue's: the ones the hosted relay's own
// get_more_tools never loads, the ones a connection that only proposes is not
// given, and the arguments the relay leaves out; and words, each
// tool's Words, so the relay matches a task by the words mcpMatchDeferred does.
func mcpDeferredListing(root *cobra.Command, readOnly, staged bool) (map[string]interface{}, error) {
	deferred, err := buildMCPDeferredTools(root, readOnly, staged)
	if err != nil {
		return nil, err
	}
	excludes, stagedExcludes := []string{}, []string{}
	words, omits := map[string][]string{}, map[string][]string{}
	for _, s := range mcpDeferredToolSpecs {
		for _, f := range s.HostedOmit {
			omits[s.Name] = append(omits[s.Name], strings.ReplaceAll(f, "-", "_"))
		}
		if s.NotHosted {
			excludes = append(excludes, s.Name)
		}
		if s.NotStaged {
			stagedExcludes = append(stagedExcludes, s.Name)
		}
		words[s.Name] = s.Words
	}
	return map[string]interface{}{"schema": mcpCatalogSchema, "tools": deferred, "hosted_excludes": excludes,
		"staged_excludes": stagedExcludes, "hosted_omits": omits, "words": words}, nil
}

// mcpGetMoreTools is the always-loaded tool that loads deferred ones.
const mcpGetMoreTools = "get_more_tools"

// mcpDeferredToolSpecs is the one registration list of deferred tools.
var mcpDeferredToolSpecs = []mcpToolSpec{
	// Destinations (Setup › Destinations): where conversions are sent from this server.
	{Name: "destination_list", Command: []string{"destination", "list"}, Title: "Destinations and their status", Kind: mcpRead, NotHosted: true,
		Note:  "GA4, Google Ads, ChatGPT Ads: settings, status, what waits for you.",
		Words: []string{"destinations", "conversions api", "server-side conversions", "ga4", "google ads", "chatgpt ads", "openai"}},
	{Name: "destination_deliveries", Command: []string{"destination", "deliveries"}, Title: "A destination's delivery log", Kind: mcpRead, NotHosted: true,
		Args: []mcpArg{idArg("id", "Destination id (from destination_list).", true)}, Omit: []string{"conv-id"},
		Note:  destinationDeliveriesNote,
		Words: []string{"delivery log", "failed conversions", "withheld conversions", "why a conversion did not reach the ad platform", "destinations"}},
	{Name: "destination_test", Command: []string{"destination", "test"}, Title: "Test a destination", Kind: mcpCreate, NotHosted: true, NotStaged: true, OpenWorld: true,
		Args: []mcpArg{idArg("id", "Destination id (from destination_list).", true)},
		// --real sends an event the platform saves and counts; the page asks before it, a tool call cannot.
		Omit:  []string{"real"},
		Words: []string{"test destination", "test fire", "validate destination", "destinations"}},
	// ChatGPT Ads connections (Setup › Destinations › ChatGPT Ads): an ad account reached with its Advertiser API key.
	// Hosted too (the owner, 2026-11-12): the campaign tools need its connection_id. It never shows a key.
	{Name: "ad_connection_list", Command: []string{"ad-connection", "list"}, Title: "ChatGPT Ads connections", Kind: mcpRead,
		Note:  "Each ad account's id, name, currency, time zone, status and what setup made.",
		Words: []string{"chatgpt ads connection", "openai ads account", "advertiser api key", "chatgpt ads"}},
	{Name: "ad_connection_check", Command: []string{"ad-connection", "check"}, Title: "Check a ChatGPT Ads connection", Kind: mcpUpdate, NotHosted: true, NotStaged: true, OpenWorld: true, Refreshes: true,
		Args:  []mcpArg{idArg("id", "Ad connection id (from ad_connection_list).", true)},
		Note:  "The answer is recorded on the connection (status, last_error); nothing is changed at OpenAI.",
		Words: []string{"is my chatgpt ads key working", "check chatgpt ads connection", "chatgpt ads"}},
	// ChatGPT Ads campaigns, live at OpenAI through an ad connection.
	{Name: "ad_campaign_list", Command: []string{"ad-campaign", "list"}, Title: "ChatGPT Ads campaigns", Kind: mcpRead, OpenWorld: true,
		Args:  []mcpArg{idArg("connection_id", "Ad connection id (from ad_connection_list).", true)},
		Note:  "Status, budget, serving issues and tracking template; level ad-groups or ads for the rest.",
		Words: []string{"chatgpt ads campaigns", "openai ads campaign status", "why is my chatgpt ad not serving", "chatgpt ads"}},
	{Name: "ad_campaign_pause", Command: []string{"ad-campaign", "pause"}, Title: "Pause a ChatGPT Ads campaign", Kind: mcpUpdate, OpenWorld: true,
		Args: []mcpArg{idArg("connection_id", "Ad connection id.", true), adObjectArg()}, Note: adWriteNote,
		Words: []string{"pause chatgpt ads campaign", "stop a losing chatgpt campaign", "chatgpt ads"}},
	{Name: "ad_campaign_activate", Command: []string{"ad-campaign", "activate"}, Title: "Activate a ChatGPT Ads campaign", Kind: mcpUpdate, OpenWorld: true,
		Args: []mcpArg{idArg("connection_id", "Ad connection id.", true), adObjectArg()}, Note: adWriteNote,
		Words: []string{"activate chatgpt ads campaign", "resume a chatgpt campaign", "chatgpt ads"}},
	{Name: "ad_campaign_spend", Command: []string{"ad-campaign", "spend"}, Title: "ChatGPT Ads spend by campaign", Kind: mcpRead, OpenWorld: true,
		Args: []mcpArg{idArg("connection_id", "Ad connection id.", true)},
		// Live per-campaign figures; "what did ChatGPT Ads cost" is ad_spend, the ledger reports cost from.
		Words: []string{"chatgpt ads spend by campaign", "campaign spend at openai", "live campaign spend", "chatgpt ads"}},

	// The spend ledger: what ad platforms billed (ChatGPT Ads' hourly pull).
	{Name: "ad_spend", Command: []string{"spend", "list"}, Title: "What ad platforms billed, per ad", Kind: mcpRead, NotHosted: true, Keep: []string{"interval"},
		Note: "Per day or hour and ad: impressions, clicks, spend, your clicks that carried the ad, and spend no click carried (unallocated); reaches says how far it goes. No rows: the ad account's hourly pull may be off.",
		Words: []string{"ad spend", "what did chatgpt ads cost", "openai ads spend", "spend per ad", "cost per ad", "ad platform billed",
			"unallocated spend", "spend ledger"}},
	{Name: "ad_spend_sync_status", Command: []string{"spend", "sync", "list"}, Title: "ChatGPT Ads spend sync status", Kind: mcpRead, NotHosted: true,
		Words: []string{"spend sync", "is my spend sync working", "spend sync status", "last spend pull", "spend sync error", "chatgpt ads sync", "openai ads sync"}},

	// A traffic source account's conversion pixels (Setup › Traffic Sources › an account's Advanced).
	{Name: "ppc_account_pixel_list", Command: []string{"ppc-account", "pixel", "list"}, Title: "A traffic source account's pixels", Kind: mcpRead,
		Args:  []mcpArg{pixelAccountArg()},
		Words: []string{"pixels", "which pixel fires for this account", "postback url of a traffic source account", "traffic source pixel"}},
	{Name: "ppc_account_pixel_create", Command: []string{"ppc-account", "pixel", "create"}, Title: "Add a pixel to a traffic source account", Kind: mcpCreate,
		Args: []mcpArg{pixelAccountArg()}, Required: []string{"type-id", "code"},
		Note:  "From then on it fires when one of the account's clicks converts.",
		Words: []string{"add pixel", "add the facebook pixel", "add the chatgpt ads pixel", "add a postback to a traffic source account", "pixels"}},
	{Name: "ppc_account_pixel_update", Command: []string{"ppc-account", "pixel", "update"}, Title: "Change a traffic source account's pixel", Kind: mcpUpdate,
		Args:  []mcpArg{pixelAccountArg(), idArg("pixel_id", "Pixel id (from ppc_account_pixel_list).", true)},
		Words: []string{"change pixel", "edit pixel url", "pixel correction url", "pixels"}},
	{Name: "ppc_account_pixel_delete", Command: []string{"ppc-account", "pixel", "delete"}, Title: "Remove a traffic source account's pixel", Kind: mcpDelete,
		Args:  []mcpArg{pixelAccountArg(), idArg("pixel_id", "Pixel id (from ppc_account_pixel_list); or give ids for several.", false)},
		Note:  deleteNote,
		Words: []string{"remove pixel", "delete pixel", "stop a pixel firing", "pixels"}},

	// Maxx, the landing page optimizer (/maxx): sites and experiments at Maxx, reached with the install's
	// Prosper202 customer API key. Every write reaches Maxx (OpenWorld) and previews with dry_run.
	{Name: "maxx_site_list", Command: []string{"maxx", "site", "list"}, Title: "Maxx sites", Kind: mcpRead, OpenWorld: true,
		Note:  "Each site's key (p202_…, for maxx_experiment_create), status, the snippet for its pages and its postback URL template.",
		Words: maxxWords("maxx sites", "landing page optimizer sites", "maxx snippet", "maxx postback url")},
	{Name: "maxx_site_create", Command: []string{"maxx", "site", "create"}, Title: "Create a Maxx site", Kind: mcpCreate, OpenWorld: true, Required: []string{"name"},
		Note:  "Answers the snippet to put on the site's pages. " + maxxWriteNote,
		Words: maxxWords("create a maxx site", "add a site to maxx", "set up maxx on my domain")},
	{Name: "maxx_site_seen", Command: []string{"maxx", "site", "seen"}, Title: "Has Maxx seen the snippet", Kind: mcpRead, OpenWorld: true,
		Args:  []mcpArg{maxxSiteKeyArg()},
		Words: maxxWords("is the maxx snippet installed", "maxx snippet heartbeat", "is maxx running on my page")},
	{Name: "maxx_site_rotate_ingest", Command: []string{"maxx", "site", "rotate-ingest"}, Title: "Rotate a Maxx site's postback token", Kind: mcpUpdate, OpenWorld: true,
		Args:  []mcpArg{maxxSiteKeyArg()},
		Note:  "The old postback URL stops counting conversions: update it wherever it is used. " + maxxWriteNote,
		Words: maxxWords("rotate maxx postback token", "new maxx postback url", "maxx ingest token leaked")},
	{Name: "maxx_site_revoke", Command: []string{"maxx", "site", "revoke"}, Title: "Revoke a Maxx site", Kind: mcpUpdate, OpenWorld: true,
		Args:  []mcpArg{maxxSiteKeyArg()},
		Note:  "Its snippet stops serving tests, and Maxx has no un-revoke. " + maxxWriteNote,
		Words: maxxWords("revoke maxx site", "turn off maxx on a domain", "remove maxx site")},
	{Name: "maxx_site_connect", Command: []string{"maxx", "site", "connect"}, Title: "Connect a Maxx site to this install", Kind: mcpCreate, OpenWorld: true,
		Args:  []mcpArg{maxxSiteKeyArg()},
		Note:  "So the install's conversions reach Maxx; install_url defaults to the address p202 is configured with. " + maxxWriteNote,
		Words: maxxWords("connect maxx to prosper202", "send conversions to maxx", "link maxx site to tracker")},
	{Name: "maxx_experiment_list", Command: []string{"maxx", "experiment", "list"}, Title: "Maxx experiments", Kind: mcpRead, OpenWorld: true,
		Note:  "Each test's key (exp_…), name, status, site and version.",
		Words: maxxWords("maxx experiments", "landing page tests", "a/b tests", "which tests are running", "split tests")},
	{Name: "maxx_experiment_get", Command: []string{"maxx", "experiment", "get"}, Title: "A Maxx experiment", Kind: mcpRead, OpenWorld: true,
		Args:  []mcpArg{maxxExperimentKeyArg()},
		Note:  "Its version (send it as expected_version), url rules, sections and variants, segments, goal, algorithm and any editor draft.",
		Words: maxxWords("show maxx experiment", "test variants", "experiment config version")},
	{Name: "maxx_experiment_create", Command: []string{"maxx", "experiment", "create"}, Title: "Create a Maxx experiment", Kind: mcpCreate, OpenWorld: true,
		Required: []string{"site-key", "name"}, JSON: maxxExperimentJSON(),
		Note:  "A draft until maxx_experiment_publish. " + maxxWriteNote,
		Words: maxxWords("create a landing page test", "new a/b test", "test two versions of a section", "banner test", "split test my landing page")},
	{Name: "maxx_experiment_update", Command: []string{"maxx", "experiment", "update"}, Title: "Change a Maxx experiment", Kind: mcpUpdate, OpenWorld: true,
		Args: []mcpArg{maxxExperimentKeyArg()}, Required: []string{"expected-version"}, JSON: maxxExperimentJSON(),
		Note:  "Only the fields given change. A running test changes for visitors at once. " + maxxWriteNote,
		Words: maxxWords("change maxx experiment", "rename test", "change url rules", "segment the test", "change algorithm")},
	{Name: "maxx_experiment_set_sections", Command: []string{"maxx", "experiment", "set-sections"}, Title: "Replace a Maxx experiment's sections", Kind: mcpUpdate, OpenWorld: true,
		Args: []mcpArg{maxxExperimentKeyArg()}, Required: []string{"sections", "expected-version"}, JSON: map[string]mcpProperty{"sections": maxxSectionsSchema()},
		Note:  "Send every section: the list replaces what the test has. " + maxxWriteNote,
		Words: maxxWords("add a variant", "change test variants", "edit test sections")},
	{Name: "maxx_experiment_set_goal", Command: []string{"maxx", "experiment", "set-goal"}, Title: "Set a Maxx experiment's goal", Kind: mcpUpdate, OpenWorld: true,
		Args: []mcpArg{maxxExperimentKeyArg()}, Required: []string{"goal", "expected-version"}, JSON: map[string]mcpProperty{"goal": maxxGoalSchema()},
		Note:  maxxWriteNote,
		Words: maxxWords("change test goal", "optimize for payout", "what counts as a conversion in the test")},
	{Name: "maxx_experiment_publish", Command: []string{"maxx", "experiment", "publish"}, Title: "Publish a Maxx experiment", Kind: mcpUpdate, OpenWorld: true,
		Args: []mcpArg{maxxExperimentKeyArg()}, Required: []string{"expected-version"},
		Note:  "Visitors start seeing its variants. " + maxxWriteNote,
		Words: maxxWords("start the test", "publish maxx experiment", "go live with the test", "launch a/b test")},
	{Name: "maxx_experiment_pause", Command: []string{"maxx", "experiment", "pause"}, Title: "Pause a Maxx experiment", Kind: mcpUpdate, OpenWorld: true,
		Args:  []mcpArg{maxxExperimentKeyArg()},
		Note:  "Visitors get the control page. " + maxxWriteNote,
		Words: maxxWords("pause the test", "stop maxx experiment", "turn off the a/b test")},
	{Name: "maxx_experiment_archive", Command: []string{"maxx", "experiment", "archive"}, Title: "Archive a Maxx experiment", Kind: mcpUpdate, OpenWorld: true,
		Args:  []mcpArg{maxxExperimentKeyArg()},
		Note:  "It stops for good. " + maxxWriteNote,
		Words: maxxWords("archive the test", "end maxx experiment", "finish the a/b test")},
	{Name: "maxx_experiment_delete", Command: []string{"maxx", "experiment", "delete"}, Title: "Delete a Maxx experiment", Kind: mcpDelete, OpenWorld: true,
		Args:  []mcpArg{maxxExperimentKeyArgOptional()},
		Note:  "Drafts and archived tests only; its results go with it. " + deleteNote,
		Words: maxxWords("delete maxx experiment", "remove a draft test")},
	{Name: "maxx_experiment_changes", Command: []string{"maxx", "experiment", "changes"}, Title: "A Maxx experiment's change feed", Kind: mcpRead, OpenWorld: true,
		Args:  []mcpArg{maxxExperimentKeyArg()},
		Note:  "Who changed what, the dashboard's edits included: read it before changing a test someone else works on.",
		Words: maxxWords("who changed the test", "experiment history", "what did i change in the dashboard")},
	{Name: "maxx_experiment_stats", Command: []string{"maxx", "experiment", "stats"}, Title: "A Maxx experiment's results", Kind: mcpRead, OpenWorld: true,
		Args:  []mcpArg{maxxExperimentKeyArg()},
		Note:  "Visitors and conversions by variant, by day.",
		Words: maxxWords("test results", "which variant is winning", "experiment conversion rate", "a/b test results")},
	{Name: "maxx_experiment_insights", Command: []string{"maxx", "experiment", "insights"}, Title: "Segments worth splitting a Maxx test by", Kind: mcpRead, OpenWorld: true,
		Args:  []mcpArg{maxxExperimentKeyArg()},
		Note:  "Each suggestion's warm_from goes in maxx_experiment_update's segments_warm_from, with its segments.",
		Words: maxxWords("segment discovery", "does the winner differ by device", "personalize the test")},
	{Name: "maxx_experiment_live", Command: []string{"maxx", "experiment", "live"}, Title: "A Maxx experiment's live counters", Kind: mcpRead, OpenWorld: true,
		Args:  []mcpArg{maxxExperimentKeyArg()},
		Words: maxxWords("live test traffic", "is the test getting visitors today", "today's experiment numbers")},
	{Name: "maxx_experiment_edit_link", Command: []string{"maxx", "experiment", "edit-link"}, Title: "Open a Maxx experiment in the on-page editor", Kind: mcpCreate, OpenWorld: true, NotStaged: true,
		Args:  []mcpArg{maxxExperimentKeyArg()},
		Note:  "A link for the user to open; the editor saves drafts only, and it expires (expires_in seconds).",
		Words: maxxWords("visual editor", "edit the variant on the page", "maxx editor link")},

	// Goals (Setup › Campaigns and Mobile Apps): what counts as a conversion, versioned. Hosted: the goals area.
	// A goal tool takes the definition whole, as the API does, so no quick-flag default decides a part of it.
	{Name: "goal_list", Command: []string{"goal", "list"}, Title: "List goals", Kind: mcpRead, HostedOmit: mcpEveryPage,
		Words: []string{"goals", "conversion goals", "funnel steps", "what counts as a conversion", "campaign goals", "app goals"}},
	{Name: "goal_get", Command: []string{"goal", "get"}, Title: "Get a goal", Kind: mcpRead,
		Args:  []mcpArg{idArg("id", "Goal id (from goal_list).", true)},
		Words: []string{"goal definition", "which campaigns pay for a goal", "goal outcome count", "goals"}},
	{Name: "goal_create", Command: []string{"goal", "create"}, Title: "Create a goal", Kind: mcpCreate,
		Omit: append([]string{"file"}, goalDefinitionFlags...), Required: []string{"definition"},
		JSON: map[string]mcpProperty{"definition": goalDefinitionSchema()},
		Note: "Owner: exactly one of campaign_id, registration_id and account. after names goals of the same owner by goal_id, so create a funnel in order and put each answer's goal_id in the next step's after. " +
			"A staged create is a proposal with no goal_id yet: a goal after it waits until it is applied.",
		Words: []string{"create goal", "add a conversion goal", "track an event as a goal", "funnel step", "goals"}},
	{Name: "goal_update", Command: []string{"goal", "update"}, Title: "Edit a goal", Kind: mcpUpdate,
		Args: []mcpArg{idArg("id", "Goal id (from goal_list).", true)},
		Omit: append([]string{"file"}, goalDefinitionFlags...), Required: []string{"definition"},
		JSON:  map[string]mcpProperty{"definition": goalDefinitionSchema()},
		Note:  "definition replaces the whole current one: read it with goal_get, change it, send all of it. The same definition again is no new version (version_created: false).",
		Words: []string{"edit goal", "change a goal", "goal value", "goals"}},
	{Name: "goal_outcomes", Command: []string{"goal", "outcomes"}, Title: "A goal's outcomes", Kind: mcpRead,
		Args:  []mcpArg{idArg("id", "Goal id (from goal_list).", true)},
		Words: []string{"goal outcomes", "who reached a goal", "goal conversions", "goals"}},

	// Keys a site's own server holds. Local only: AiConnect keeps an AI connection's key out of users,
	// so a hosted model never mints a credential or reads a signing secret.
	{Name: "api_key_create", Command: []string{"user", "apikey", "create"}, Title: "Create an API key", Kind: mcpCreate, NotHosted: true, NotStaged: true,
		Args: []mcpArg{idArg("user_id", "User id (whoami's user_id).", true)}, Required: []string{"scope"},
		Note:  "The answer holds the new key, shown once: give it to the person and keep it out of everything else. Name the narrowest scope the key needs, such as events:write,ltv:write; * is full access.",
		Words: []string{"api key", "create an api key", "new key for a server", "key for the sdk"}},
	// Not a read: the first read makes the key, and an app should ask before a secret enters the model's context.
	{Name: "identity_key_get", Command: []string{"user", "identity-key", "get"}, Title: "Get the identity linking key", Kind: mcpCreate, NotHosted: true, NotStaged: true,
		Args:  []mcpArg{idArg("user_id", "User id (whoami's user_id).", true)},
		Note:  "The secret a site's server signs customer ids with (cust_sig). The first read makes it. Give it to the person and keep it out of everything else.",
		Words: []string{"identity key", "linking key", "sign customer ids", "cust_sig"}},
}

func pixelAccountArg() mcpArg {
	return idArg("ppc_account_id", "Traffic source account id (from ppc_account_list).", true)
}

// goalDefinitionSchema is the definition GoalDefinition::fromArray reads
// (documentation/api/22-goals.md), with each part's keys;
// TestGoalDefinitionSchemaIsTheParsers holds the two to each other. The
// server refuses an unknown key and casts nothing, so the schema only guides.
func goalDefinitionSchema() mcpProperty {
	closed := false
	object := func(desc string, props map[string]mcpProperty, required ...string) mcpProperty {
		return mcpProperty{Type: "object", Description: desc, Properties: props, Required: required, AdditionalProperties: &closed}
	}
	predicate := object("", map[string]mcpProperty{
		"prop":  {Type: "string", Description: "A property name, or $revenue."},
		"op":    {Type: "string", Enum: goalPredicateOps},
		"value": {Description: "A string, number or bool; a list of 1-50 for in; none for exists."},
	}, "prop", "op")
	return object("The goal (documentation/api/22-goals.md). Numbers are JSON numbers, ids integers.", map[string]mcpProperty{
		"name": {Type: "string", Description: "1-100 characters, unique per owner."},
		"trigger": object(`{"event": "<name>"} with optional where, or {"install": true}.`, map[string]mcpProperty{
			"event":   {Type: "string"},
			"where":   {Type: "array", Description: "Up to 20 conditions, all must hold.", Items: &predicate},
			"install": {Type: "boolean"},
		}),
		"threshold": object(`Default {"count": 1}: the Nth matching event, or {"sum": {"prop": "<prop>", "gte": <amount>}}.`, map[string]mcpProperty{
			"count": {Type: "integer"},
			"sum": object("", map[string]mcpProperty{
				"prop": {Type: "string"},
				"gte":  {Description: "An amount."},
			}, "prop", "gte"),
		}),
		"after": {Type: "array", Description: "Up to 5 goal_ids of the same owner reached first.", Items: &mcpProperty{Type: "integer"}},
		"within": {Description: `{"days": 1-3650, "from": "install" | "click"}, or null for no window.`,
			Properties: map[string]mcpProperty{"days": {Type: "integer"}, "from": {Type: "string", Enum: []string{"install", "click"}}}},
		"repeat": object(`Default {"mode": "once"}; {"mode": "each"} with optional max (required with a sum).`, map[string]mcpProperty{
			"mode": {Type: "string", Enum: []string{"once", "each"}},
			"max":  {Type: "integer"},
		}, "mode"),
		"value": object(`Default {"type": "none"}; {"type": "fixed", "amount": "4.00"}; {"type": "from_property", "prop": "$revenue"}.`, map[string]mcpProperty{
			"type":   {Type: "string", Enum: []string{"none", "fixed", "from_property"}},
			"amount": {Description: "An amount, for fixed."},
			"prop":   {Type: "string", Description: "For from_property; default $revenue."},
		}, "type"),
	}, "name", "trigger")
}

// destinationDeliveriesNote names only keys the install's answer carries
// (DestinationsController::deliveries; TestMCPDeferredNotesNameKeysTheAnswerCarries).
const destinationDeliveriesNote = "Why each failed or was withheld. meta.summary counts each status; " +
	"truncated: true: more rows at offset + limit; pagination.total counts every row the filters match."

// mcpAllToolSpecs is every tool `p202 mcp call` can run.
func mcpAllToolSpecs() []mcpToolSpec {
	return append(append([]mcpToolSpec{}, mcpToolSpecs...), mcpDeferredToolSpecs...)
}

func findMCPDeferredSpec(name string) (mcpToolSpec, bool) {
	for _, s := range mcpDeferredToolSpecs {
		if s.Name == name {
			return s, true
		}
	}
	return mcpToolSpec{}, false
}

// buildMCPDeferredTools builds the deferred tools a server with these
// policies offers, as buildMCPCatalog builds the always-loaded ones. A
// hosted run (the relay's engine) never offers a NotHosted one.
func buildMCPDeferredTools(root *cobra.Command, readOnly, staged bool) ([]mcpTool, error) {
	tools := []mcpTool{}
	for _, s := range mcpDeferredToolSpecs {
		if !s.offered(readOnly, staged) || (mcpHostedRun && s.NotHosted) {
			continue
		}
		t, err := s.tool(root)
		if err != nil {
			return nil, err
		}
		tools = append(tools, t)
	}
	return tools, nil
}

// mcpMoreToolsWords are the words of a task that say nothing about a tool.
var mcpMoreToolsWords = map[string]bool{
	"a": true, "an": true, "and": true, "are": true, "as": true, "at": true, "be": true, "by": true, "can": true, "do": true,
	"does": true, "for": true, "from": true, "get": true, "how": true, "i": true, "in": true, "is": true, "it": true, "list": true,
	"me": true, "my": true, "of": true, "on": true, "or": true, "our": true, "please": true, "show": true, "that": true, "the": true,
	"their": true, "them": true, "this": true, "to": true, "tool": true, "tools": true, "was": true, "what": true, "which": true,
	"why": true, "with": true, "you": true, "your": true,
}

// mcpTaskWords splits text into lower-case words, a trailing plural s off,
// and the words that say nothing about a tool left out.
func mcpTaskWords(text string) []string {
	fields := strings.FieldsFunc(strings.ToLower(text), func(r rune) bool {
		return (r < 'a' || r > 'z') && (r < '0' || r > '9')
	})
	out := []string{}
	for _, w := range fields {
		if len(w) > 3 && strings.HasSuffix(w, "s") && !strings.HasSuffix(w, "ss") {
			w = strings.TrimSuffix(w, "s")
		}
		if len(w) < 2 || mcpMoreToolsWords[w] {
			continue
		}
		out = append(out, w)
	}
	return out
}

// mcpMatchDeferred ranks the tools by how many of the task's words their
// name, title, description and Words hold, best first; a tool sharing none
// is left out. Ties keep the registration order.
func mcpMatchDeferred(task string, specs []mcpToolSpec, tools []mcpTool) []mcpTool {
	words := mcpTaskWords(task)
	type scored struct {
		tool  mcpTool
		score int
		order int
	}
	var hits []scored
	for i, t := range tools {
		var spec mcpToolSpec
		for _, s := range specs {
			if s.Name == t.Name {
				spec = s
			}
		}
		index := map[string]bool{}
		for _, w := range mcpTaskWords(t.Name + " " + t.Title + " " + t.Description + " " + strings.Join(spec.Words, " ")) {
			index[w] = true
		}
		score := 0
		for _, w := range words {
			if index[w] {
				score++
			}
		}
		if score > 0 {
			hits = append(hits, scored{t, score, i})
		}
	}
	sort.SliceStable(hits, func(a, b int) bool { return hits[a].score > hits[b].score })
	out := make([]mcpTool, 0, len(hits))
	for _, h := range hits {
		out = append(out, h.tool)
	}
	return out
}

// mcpOneLine is a tool's description cut to its first sentence.
func mcpOneLine(t mcpTool) string {
	d := t.Description
	if i := strings.Index(d, ". "); i >= 0 {
		d = d[:i+1]
	}
	return d
}
