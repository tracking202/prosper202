package cmd

import (
	"strings"
)

// searchTask is one thing a person or an agent sets out to do: the command
// line that does it, the web UI pages that do the same, and the words people
// use when they ask for it. `p202 search` ranks a task's pages and phrases
// with a command's own name, and offers the task's command line as the one
// to try; `p202 commands --json` lists each command's tasks.
//
// Search matches words, so it finds a command only when the asker uses the
// words its text uses. Measured before this table: 20 of 39 UI menu labels
// put the right command first as a good match; "spy" did not ("Spy" was a
// word in one flag's help), "realtime traffic", "live clicks" and "tail
// clicks" found no click command at all, and "real-time traffic" found
// `click list` through `--show real`, the filter for human clicks.
//
// Pages are the UI's own menu labels: a top-level label as it reads ("Spy",
// "Settings"), a section strip's label under its section ("Analyze › Text
// Ads"), since Setup and Analyze both have a "Text Ads". The test reads the
// menus (tracking202/_config/sub-menu.php and top.php,
// 202-config/template.php) and holds this table to them both ways.
//
// Phrases say what the task is, the way people ask for it. They are written
// from the task, not copied from a test: TestSearchFindsTheEvalAsksCommand
// measures search against the agent-eval cases' asks, and a phrase lifted
// from an ask would only teach that one ask.
type searchTask struct {
	// Run is the command line, flags included: "p202 click list --follow".
	// Empty for a page the CLI has no command for (Instead says why).
	Run     string
	Pages   []string
	Phrases []string
	// Instead, for a task the CLI does not do, says where it is done; Hint
	// names a command that helps, when one does.
	Instead string
	Hint    string
}

var searchTasks = []searchTask{
	// Visitors and Spy
	{Run: "p202 click list --follow", Pages: []string{"Spy"},
		Phrases: []string{"realtime traffic", "realtime clicks", "live traffic", "live clicks", "watch clicks", "watch traffic",
			"tail clicks", "stream clicks", "monitor traffic", "clicks as they arrive", "clicks as they come in", "incoming clicks"}},
	{Run: "p202 click list", Pages: []string{"Visitors"},
		Phrases: []string{"visitor log", "recent clicks", "click history", "individual clicks"}},
	{Run: "p202 conversion list", Pages: []string{"Conversion Logs"},
		Phrases: []string{"conversion log", "conversion history", "recent conversions", "individual conversions", "every conversion"}},

	// Setup
	{Run: "p202 ppc-network list", Pages: []string{"Setup › Traffic Sources"},
		Phrases: []string{"traffic sources", "ad networks"}},
	{Run: "p202 ppc-account list",
		Phrases: []string{"traffic source accounts", "ad accounts"}},
	{Run: "p202 ppc-network update",
		Phrases: []string{"rename traffic source", "rename ad network"}},
	// Creating each thing: an ask to add one names the thing, which is its
	// list page's name ("add a new traffic source" found a pixel command).
	{Run: "p202 ppc-network create",
		Phrases: []string{"add a traffic source", "new ad network", "add an ad network"}},
	{Run: "p202 ppc-account create",
		Phrases: []string{"add a traffic source account", "new ad account", "another account on an ad network"}},
	{Run: "p202 ppc-network variable create",
		Phrases: []string{"add a traffic source variable", "new tracking token for an ad network"}},
	{Run: "p202 aff-network create",
		Phrases: []string{"add a category", "new campaign category", "add a partner network", "new affiliate network"}},
	{Run: "p202 campaign create",
		Phrases: []string{"add a campaign", "new campaign", "add an offer"}},
	{Run: "p202 landing-page create",
		Phrases: []string{"add a landing page", "new landing page", "new pre-sell page"}},
	{Run: "p202 text-ad create",
		Phrases: []string{"add a text ad", "new text ad", "save ad copy", "new ad creative"}},
	{Run: "p202 rotator create",
		Phrases: []string{"add a redirector", "new rotator"}},
	{Run: "p202 goal create",
		Phrases: []string{"add a goal", "new conversion goal"}},
	{Run: "p202 conversion create",
		Phrases: []string{"add a conversion by hand", "record a sale manually", "log a conversion for a click"}},
	{Run: "p202 app create",
		Phrases: []string{"add a mobile app", "register an app"}},
	{Run: "p202 app integrity credential set",
		Phrases: []string{"play integrity service account key", "play integrity credentials"}},
	{Run: "p202 app encoding create",
		Phrases: []string{"add a skan encoding", "new conversion value encoding"}},
	{Run: "p202 user create",
		Phrases: []string{"add a user", "new team member", "invite a teammate", "give someone a login"}},
	{Run: "p202 user apikey create",
		Phrases: []string{"new api key", "generate an api key", "api key for a script or an agent", "scoped api key",
			"api key that cannot write"}},
	{Run: "p202 user apikey rotate",
		Phrases: []string{"replace an api key", "api key leaked", "swap a key without an outage"}},
	{Run: "p202 user apikey list",
		Phrases: []string{"my api keys", "which api keys are active"}},
	{Run: "p202 user apikey delete",
		Phrases: []string{"revoke an api key", "end a leaked key at once"}},
	{Run: "p202 attribution model create",
		Phrases: []string{"add an attribution model", "new attribution model"}},
	{Run: "p202 attribution export create",
		Phrases: []string{"export an attribution breakdown", "schedule an attribution export"}},
	{Run: "p202 forecast-event create",
		Phrases: []string{"add a forecast event", "mark a holiday or promotion for the forecast", "tell the forecast about an anomaly"}},
	{Run: "p202 review-plan create",
		Phrases: []string{"save a review plan", "new review plan"}},
	{Run: "p202 maxx site create",
		Phrases: []string{"add a maxx site", "new site for landing page tests", "maxx snippet for a new site"}},
	{Run: "p202 ltv customer upsert",
		Phrases: []string{"add a customer", "new customer record", "bring a customer over from my crm"}},
	{Run: "p202 ltv company create",
		Phrases: []string{"add a company", "new company for b2b customers"}},
	{Run: "p202 ltv product upsert",
		Phrases: []string{"add a product", "new product in the catalog"}},
	{Run: "p202 ltv subscription upsert",
		Phrases: []string{"add a subscription", "new subscription", "record a customer's plan"}},
	{Run: "p202 ltv fields create",
		Phrases: []string{"add a custom field", "new customer field"}},
	{Run: "p202 ltv webhooks create",
		Phrases: []string{"add a webhook", "new webhook endpoint", "send customer events to my server"}},
	{Run: "p202 ltv integrations create",
		Phrases: []string{"add an integration record", "new billing integration"}},
	{Run: "p202 config add-profile",
		Phrases: []string{"add a profile", "new profile for another install", "set up a second install"}},
	{Run: "p202 goal campaign set",
		Phrases: []string{"share a goal across campaigns", "funnel goal shared by campaigns", "account-wide goal"}},
	{Run: "p202 ppc-network add-chatgpt-ads",
		Phrases: []string{"add chatgpt ads", "set up chatgpt ads", "openai ads traffic source", "chatgpt traffic source"}},
	{Run: "p202 tracker get-url",
		Phrases: []string{"chatgpt tracking template", "ads manager tracking template", "openai ads destination url"}},
	{Run: "p202 ppc-account update",
		Phrases: []string{"rename traffic source account", "rename ad account", "default account"}},
	{Run: "p202 ppc-account pixel create",
		Phrases: []string{"traffic source postback", "server to server pixel for an ad network", "report conversions back to the traffic source",
			"s2s postback to the ad network", "add an ad account pixel"}},
	{Run: "p202 ppc-account pixel list",
		Phrases: []string{"traffic source account pixels", "which pixels an ad account fires"}},
	{Run: "p202 aff-network list", Pages: []string{"Setup › Categories"},
		Phrases: []string{"partner networks", "offer categories"}},
	{Run: "p202 aff-network update",
		Phrases: []string{"rename category", "rename partner network"}},
	{Run: "p202 campaign list", Pages: []string{"Setup › Campaigns"},
		Phrases: []string{"all campaigns", "my offers"}},
	{Run: "p202 campaign optimize",
		Phrases: []string{"redirect losing campaign traffic", "pick a better offer by earnings per click",
			"rank alternative campaigns by revenue per click", "find a higher epc destination"}},
	{Run: "p202 campaign replace-url",
		Phrases: []string{"bulk url change", "rewrite offer urls"}},
	{Run: "p202 landing-page list", Pages: []string{"Setup › Landing Pages"}},
	{Run: "p202 text-ad list", Pages: []string{"Setup › Text Ads"}},
	{Run: "p202 rotator list", Pages: []string{"Setup › Redirector"},
		Phrases: []string{"rotators", "split test offers", "redirect rules"}},
	{Run: "p202 landing-page split-test",
		Phrases: []string{"split test results", "a/b test results", "ab test results", "which variant is winning", "is my split test significant",
			"statistical significance", "chance to beat control", "sample ratio mismatch", "how long to run a split test", "is the split test done"}},
	{Run: "p202 rotator split-test",
		Phrases: []string{"rotator split test results", "which destination is winning", "which offer is winning the split"}},
	{Run: "p202 report test-plan", Pages: []string{"Analyze › Test Planner"},
		Phrases: []string{"sample size calculator", "how many visitors do i need for a split test", "how long should a split test run",
			"test duration calculator", "plan a split test", "statistical power", "minimum detectable effect"}},
	{Run: "p202 landing-page test-plan",
		Phrases: []string{"when can my split test end", "landing page test end date", "is my split test big enough"}},
	{Run: "p202 rotator test-plan",
		Phrases: []string{"rotator test end date", "how long should the rotator test run"}},
	{Run: "p202 maxx experiment test-plan",
		Phrases: []string{"how long should the maxx experiment run", "experiment sample size"}},
	{Run: "p202 rotator rule-create",
		Phrases: []string{"add a redirector rule", "add a rotator rule", "new redirect rule", "redirect visitors by ip address"}},
	{Run: "p202 landing-page price-test",
		Phrases: []string{"price test results", "which price wins", "which price earns more per visitor", "should i raise my price",
			"revenue per visitor by price", "price test with refunds", "best price by country"}},
	{Run: "p202 rotator price-test",
		Phrases: []string{"rotator price test", "which price wins in my rotator"}},
	{Run: "p202 rotator set-rules",
		Phrases: []string{"redirector rules", "rotator rules", "rule order", "reorder rules", "weighted split", "split traffic by weight",
			"add a redirector rule"}},
	{Run: "p202 app list", Pages: []string{"Setup › Mobile Apps"},
		Phrases: []string{"registered apps"}},
	{Run: "p202 landing-page code", Pages: []string{"Setup › Get LP Code"},
		Phrases: []string{"landing page code", "landing page tracking script", "lp code"}},
	{Run: "p202 landing-page check",
		Phrases: []string{"check my page", "is the tracking code installed", "verify the code is on the page"}},
	{Run: "p202 text-ad check-copy", Pages: []string{"Setup › Check Ad Copy"},
		Phrases: []string{"check ad copy", "ad character limits", "headline too long", "ad copy policy", "responsive search ad headlines",
			"will google accept my ad", "ad disapproved"}},
	{Run: "p202 tracker create-with-url", Pages: []string{"Setup › Get Links"},
		Phrases: []string{"tracking link", "generate a tracking link", "new tracking link",
			"campaign link", "several tracking links at once",
			"tracking link with the ad network's macros", "keyword macro in the link"}},
	{Run: "p202 tracker check-links", Pages: []string{"Setup › Check Links"},
		Phrases: []string{"validate a tracking template", "final url suffix", "utm parameters wrong", "missing click id"}},
	{Run: "p202 conversion postback-url", Pages: []string{"Setup › Postback/Pixel"},
		Phrases: []string{"postback url", "s2s postback", "server to server postback"}},
	{Run: "p202 conversion pixel",
		Phrases: []string{"conversion pixel", "thank you page pixel", "tracking pixel"}},
	{Run: "p202 conversion match-methods",
		Phrases: []string{"how conversions were matched", "conversions matched by ip", "guessed conversions",
			"cookie conversions", "conversions without a subid"}},
	{Run: "p202 conversion postback-auth get",
		Phrases: []string{"postback token", "secure postbacks", "fake conversions", "forged postbacks",
			"sign postbacks", "rotate postback token", "require token"}},
	{Run: "p202 conversion offline-export --format google", Pages: []string{"Setup › Offline Conversions"},
		Phrases: []string{"offline conversions csv", "google ads offline conversions",
			"upload conversions to google ads", "gclid upload", "microsoft ads offline conversions", "msclkid upload",
			"bing offline conversions", "scheduled conversion upload"}},
	{Run: "p202 destination create", Pages: []string{"Setup › Destinations"},
		Phrases: []string{"send conversions to google analytics", "ga4 measurement protocol", "server side conversions",
			"conversions api", "send conversions to ad platforms", "send conversions to chatgpt ads", "openai conversions api",
			"add a destination", "new conversion destination"}},
	{Run: "p202 destination create --type meta_capi",
		Phrases: []string{"meta conversions api", "facebook conversions api", "send conversions to meta", "facebook capi"}},
	{Run: "p202 destination create --type tiktok_events",
		Phrases: []string{"tiktok events api", "send conversions to tiktok"}},
	{Run: "p202 destination create --type linkedin_capi",
		Phrases: []string{"linkedin conversions api", "send conversions to linkedin"}},
	{Run: "p202 destination create --ip-address truncated",
		Phrases: []string{"anonymize ip for conversions api", "truncate ip in server side conversions"}},
	{Run: "p202 destination create --ip-address none",
		Phrases: []string{"leave ip out of server side conversions"}},
	{Run: "p202 destination check-payload",
		Phrases: []string{"check my conversions api payload", "why did meta reject my event", "validate capi payload",
			"is my events api request valid", "conversion payload checker"}},
	{Run: "p202 destination hash-match",
		Phrases: []string{"which hash does meta expect", "check a hashed email", "sha256 email normalization", "hashed phone number format"}},
	{Run: "p202 ad-connection create --api-key-file key.txt",
		Phrases: []string{"connect chatgpt ads", "connect openai ads", "chatgpt ads api key", "advertiser api key",
			"link my chatgpt ad account"}},
	{Run: "p202 destination strategy",
		Phrases: []string{"which sales does chatgpt ads optimize for", "suggested target cpa for chatgpt ads", "chatgpt ads context hint themes",
			"chatgpt ads last click vs multi touch", "is my chatgpt ads data enough to optimize"}},
	{Run: "p202 destination set-strategy --on",
		Phrases: []string{"optimize chatgpt ads for new customers", "only send qualified sales to openai", "wait out the refund window before reporting a sale",
			"send profit to chatgpt ads", "minimum order value to report a sale"}},
	{Run: "p202 ad-campaign set-hints --add trips",
		Phrases: []string{"add context hints", "change chatgpt ads context hints", "remove a context hint"}},
	{Run: "p202 ad-campaign set-target --target 42.50",
		Phrases: []string{"set chatgpt ads target cpa", "change target cost per conversion in chatgpt ads"}},
	{Run: "p202 ad-campaign create-ad-group",
		Phrases: []string{"new chatgpt ads ad group for a theme", "split context hints into ad groups"}},
	{Run: "p202 ad-connection setup",
		Phrases: []string{"set up the chatgpt ads pixel", "create an openai conversions api key", "chatgpt ads event settings",
			"openai ads pixel and conversions"}},
	{Run: "p202 ad-connection update --api-key-file key.txt",
		Phrases: []string{"replace the advertiser api key", "rotate the chatgpt ads key", "openai refused the stored key"}},
	{Run: "p202 ad-campaign list",
		Phrases: []string{"list chatgpt ads campaigns", "chatgpt ad status", "why is my chatgpt ad not serving", "chatgpt ad rejected",
			"openai ads campaign budget"}},
	{Run: "p202 ad-campaign pause --dry-run",
		Phrases: []string{"pause a chatgpt ads campaign", "stop a losing chatgpt campaign", "turn off chatgpt ad", "pause openai ad"}},
	{Run: "p202 ad-campaign activate --dry-run",
		Phrases: []string{"activate a chatgpt ads campaign", "turn a chatgpt campaign back on", "resume chatgpt ad"}},
	{Run: "p202 ad-campaign get",
		Phrases: []string{"why is this chatgpt ad rejected", "chatgpt ad review status", "one chatgpt campaign's budget"}},
	{Run: "p202 ad-campaign set-template",
		Phrases: []string{"push the tracking template to chatgpt ads", "set the chatgpt campaign query string", "chatgpt ads url parameters"}},
	{Run: "p202 ad-campaign attach-events",
		Phrases: []string{"attach conversion events to a chatgpt campaign", "chatgpt campaign conversion event settings"}},
	{Run: "p202 ad-campaign spend",
		Phrases: []string{"chatgpt ads spend by campaign", "openai ads spend by campaign", "campaign spend live at openai"}},
	// Maxx, the landing page optimizer (no page on the install: its dashboard is on Tracking202).
	{Run: "p202 maxx experiment list",
		Phrases: []string{"maxx experiments", "landing page tests", "which a/b tests are running", "landing page optimizer tests"}},
	{Run: "p202 maxx experiment create --dry-run",
		Phrases: []string{"create a landing page test", "new a/b test on my landing page", "split test a landing page section", "test a banner on my page"}},
	{Run: "p202 maxx experiment publish --dry-run",
		Phrases: []string{"publish a maxx test", "start the landing page test", "launch the a/b test"}},
	{Run: "p202 maxx experiment pause --dry-run",
		Phrases: []string{"pause a maxx test", "stop the landing page test"}},
	{Run: "p202 maxx experiment stats",
		Phrases: []string{"maxx daily results", "a/b test results by day", "maxx visitors by variant by day"}},
	{Run: "p202 maxx experiment results",
		Phrases: []string{"maxx test results", "which landing page variant is winning", "a/b test results by variant",
			"chance each maxx variant is best", "how long until the maxx test is done", "is the maxx test significant"}},
	{Run: "p202 maxx experiment sources",
		Phrases: []string{"maxx test results by traffic source", "which landing page variant wins on each traffic source", "a/b test results per traffic source account", "maxx experiment results by traffic source", "experiment breakdown by ad network account"}},
	{Run: "p202 maxx site list",
		Phrases: []string{"maxx snippet", "maxx sites", "maxx postback url"}},
	{Run: "p202 maxx site seen",
		Phrases: []string{"is the maxx snippet installed", "is maxx running on my page"}},
	{Run: "p202 ad-connection check",
		Phrases: []string{"is my chatgpt ads key still working", "chatgpt ads account currency and time zone"}},
	{Run: "p202 spend conversions --period last7",
		Phrases: []string{"chatgpt ads conversions", "conversions openai reports per ad", "reconcile platform conversions",
			"compare ad platform conversions with mine"}},
	{Run: "p202 spend sync enable",
		Phrases: []string{"pull chatgpt ads spend", "sync openai ad spend hourly", "turn on spend sync",
			"real cost from chatgpt ads instead of cpc"}},
	{Run: "p202 destination resend --status failed",
		Phrases: []string{"send failed conversions again", "retry failed deliveries", "resend conversions to google ads",
			"conversions missing in the ad platform after fixing the token"}},
	{Run: "p202 destination update --scope all",
		Phrases: []string{"send every conversion to chatgpt ads instead", "chatgpt ads view through conversions",
			"credit people who saw a chatgpt ad", "openai destination scope all"}},
	{Run: "p202 destination backfill",
		Phrases: []string{"send earlier conversions to a new destination", "backfill conversions"}},
	{Run: "p202 destination deliveries",
		Phrases: []string{"ga4 delivery log", "why did a conversion not reach google analytics", "test ga4 destination"}},
	{Run: "p202 conversion postback-auth readiness",
		Phrases: []string{"which networks send no token", "safe to require the postback token",
			"postbacks without a token", "who would be refused"}},
	{Run: "p202 conversion inbound-log record",
		Phrases: []string{"record a refused postback", "recover a lost conversion", "replay a postback",
			"record it now"}},
	{Run: "p202 conversion shopify-refunds list",
		Phrases: []string{"shopify refunds waiting", "pending shopify refund", "refund not recorded", "refused shopify refund",
			"record a shopify refund", "refunds still counted as revenue"}},
	{Run: "p202 conversion inbound-log --outcome refused", Pages: []string{"Setup › Inbound Log"},
		Phrases: []string{"postback log", "refused postbacks", "why a postback failed", "conversions not showing",
			"ipn log", "rejected pixel", "inbound requests"}},

	// Overview
	{Run: "p202 report breakdown --breakdown campaign", Pages: []string{"Overview › Campaign Overview"},
		Phrases: []string{"campaign performance", "stats per campaign"}},
	{Run: "p202 report timeseries", Pages: []string{"Overview › Breakdown Analysis"},
		Phrases: []string{"performance over time", "daily stats", "trend"}},
	{Run: "p202 report timeseries --group-by campaign",
		Phrases: []string{"trend per campaign", "daily stats by campaign", "a series per traffic source", "over time by campaign",
			"each campaign over time"}},
	{Run: "p202 report summary --compare previous",
		Phrases: []string{"compare with the previous period", "period over period", "versus last week", "against yesterday",
			"change from last month", "up or down from before"}},
	{Run: "p202 report daypart", Pages: []string{"Overview › Day Parting"},
		Phrases: []string{"dayparting", "time of day"}},
	{Run: "p202 report weekpart", Pages: []string{"Overview › Week Parting"},
		Phrases: []string{"weekparting", "weekday performance"}},
	{Run: "p202 report bot-clicks", Pages: []string{"Analyze › Bot Clicks"},
		Phrases: []string{"bot clicks", "click fraud", "invalid clicks", "bot traffic", "suspicious clicks", "data centre clicks"}},
	{Run: "p202 report bot-clicks --print exclusions",
		Phrases: []string{"exclusion list for bots", "block bot placements"}},
	{Run: "p202 report bot-clicks --print request",
		Phrases: []string{"invalid click refund", "refund request", "invalid click investigation"}},
	{Run: "p202 report hour-by-day", Pages: []string{"Analyze › Hour by Day"},
		Phrases: []string{"hour by day", "ad schedule", "bid adjustments by hour", "best hours to run ads",
			"hours to switch off", "dayparting schedule"}},
	{Run: "p202 report hour-by-day --paste google",
		Phrases: []string{"google ads ad schedule", "paste ad schedule", "microsoft ads ad schedule", "meta dayparting", "tiktok dayparting"}},
	{Run: "p202 report groups", Pages: []string{"Overview › Group Overview"},
		Phrases: []string{"nested report", "group by several dimensions"}},
	{Run: "p202 report pacing --budget 45000", Pages: []string{"Overview › Pacing"},
		Phrases: []string{"spend pacing", "budget pacing", "monthly budget", "month end spend", "spend forecast",
			"on track for budget", "over budget", "underspend", "daily budget to set", "target cost per sale"}},
	{Run: "p202 report geo", Pages: []string{"Analyze › Geo Confidence"},
		Phrases: []string{"location bid adjustments", "geo bid adjustments", "which countries to scale", "countries to exclude",
			"how sure is a country's cpa", "region bid adjustments", "city bid adjustments", "geo opportunities"}},
	{Run: "p202 report late-sales", Pages: []string{"Overview › Late Sales"},
		Phrases: []string{"sales still to come", "late conversions", "conversion lag", "delayed sales", "expected final cpa",
			"true roi of recent days", "conversions that have not arrived yet", "time to convert"}},
	{Run: "p202 report channel-mix --margin 40", Pages: []string{"Overview › Channel Mix"},
		Phrases: []string{"channel mix", "marketing mix", "media mix", "mix model", "incrementality", "incremental sales",
			"beyond last click", "budget allocation", "where to move budget", "which channel to cut", "diminishing returns"}},
	{Run: "p202 dashboard",
		Phrases: []string{"overall performance", "how are we doing", "performance today", "profit and roi"}},
	{Run: "p202 report summary --aff-campaign-id 1,4",
		Phrases: []string{"combined total", "several campaigns together", "total for a set of campaigns"}},

	{Run: "p202 autopilot suggest",
		Phrases: []string{"budget suggestions", "what to scale", "where to move budget", "which traffic source to pause",
			"next week's budget", "autopilot", "budget allocation", "suggest budget changes"}},

	// Analyze: each page is one breakdown dimension.
	{Run: "p202 report breakdown --breakdown keyword", Pages: []string{"Analyze › Keywords"},
		Phrases: []string{"count different keywords that sent clicks", "how many keywords sent clicks"}},
	{Run: "p202 report breakdown --breakdown text_ad", Pages: []string{"Analyze › Text Ads"}},
	{Run: "p202 report breakdown --breakdown referer", Pages: []string{"Analyze › Referers"}},
	{Run: "p202 report breakdown --breakdown ip", Pages: []string{"Analyze › IPs"},
		Phrases: []string{"clicks by ip address", "clicks by ip addresses", "ips that clicked", "which ips clicked"}},
	{Run: "p202 report breakdown --breakdown country", Pages: []string{"Analyze › Countries"}},
	{Run: "p202 report breakdown --breakdown region", Pages: []string{"Analyze › Regions"}},
	{Run: "p202 report breakdown --breakdown city", Pages: []string{"Analyze › Cities"}},
	{Run: "p202 report breakdown --breakdown isp", Pages: []string{"Analyze › ISP/Carrier"}},
	{Run: "p202 report breakdown --breakdown landing_page", Pages: []string{"Analyze › Landing Pages"}},
	{Run: "p202 report breakdown --breakdown device", Pages: []string{"Analyze › Devices"}},
	{Run: "p202 report breakdown --breakdown browser", Pages: []string{"Analyze › Browsers"}},
	{Run: "p202 report breakdown --breakdown platform", Pages: []string{"Analyze › Platforms"}},
	{Run: "p202 report breakdown --breakdown c1", Pages: []string{"Analyze › Custom Variables"},
		Phrases: []string{"c1 c2 c3 c4", "custom variable breakdown"}},
	{Run: "p202 report breakdown --breakdown publisher", Pages: []string{"Analyze › Publishers"},
		Phrases: []string{"publisher link report", "clicks and conversions by publisher", "what a publisher's links did"}},
	{Run: "p202 report client --period lastmonth", Pages: []string{"Analyze › Client Report"},
		Phrases: []string{"client report", "report for a client", "monthly report for a client", "write up the month",
			"plain english summary of the month", "report for my manager"}},
	{Run: "p202 report breakdown --breakdown publisher_link",
		Phrases: []string{"clicks per publisher link", "links of a publisher", "tracking link of a publisher's clicks"}},
	{Run: "p202 report waste", Pages: []string{"Analyze › Wasted Spend"},
		Phrases: []string{"wasted spend", "wasted ad spend", "placement exclusions",
			"exclusion list", "how sure is it wasting money"}},
	{Run: "p202 report waste --fixes --platform google",
		Phrases: []string{"google ads negatives", "paste negatives into google ads", "meta exclusions", "tiktok exclusions", "microsoft ads negatives"}},
	{Run: "p202 report claims --claimed-conversions 3:480,5:260", Pages: []string{"Analyze › Platform Claims"},
		Phrases: []string{"platform claims", "ad platform over-claiming", "platforms claim more conversions than sales",
			"compare facebook conversions with my own", "view-through conversions", "attribution reality check"}},
	{Run: "p202 report fatigue", Pages: []string{"Analyze › Ad Fatigue"},
		Phrases: []string{"ad fatigue", "creative fatigue", "which ads are wearing out", "when to refresh an ad",
			"creative refresh dates", "is my ad worn out"}},
	{Run: "p202 report account-health --file export.csv", Pages: []string{"Analyze › Account Health"},
		Phrases: []string{"account health", "audit my google ads account", "ad account audit", "google ads export", "google ads keyword report",
			"audit pasted campaign or ad group data", "google ads keywords spending without converting",
			"keywords with no sales", "missing negative keywords", "match types and negatives", "quality score check"}},
	{Run: "p202 report budget", Pages: []string{"Analyze › Budget Curves"},
		Phrases: []string{"budget curves", "returns curve", "diminishing returns", "where to move budget",
			"reallocate budget between traffic sources", "how much more would more spend bring",
			"marginal roas", "where each source stops returning its cost", "what the next dollar brings", "scale or cut each source",
			"am i overspending", "max cpa per source"}},
	{Run: "p202 report summary",
		Phrases: []string{"unique visitors", "how many people", "different people who clicked", "distinct visitors", "refunds and chargebacks",
			"refund rate", "conversions that matched no click", "totals for a period"}},
	{Run: "p202 ltv summary", Pages: []string{"Analyze › Customer LTV"},
		Phrases: []string{"customer lifetime value"}},
	{Run: "p202 ltv payback --gross-margin-pct 80", Pages: []string{"Analyze › Payback"},
		Phrases: []string{"payback period", "cac payback", "ltv to cac ratio", "months to recover acquisition cost",
			"unit economics per source", "saas payback", "cac ceiling", "max acquisition cost per customer",
			"predicted customer value"}},
	{Run: "p202 ltv payback refit",
		Phrases: []string{"refit payback model", "retrain ltv model", "update churn forecast now"}},
	{Run: "p202 ltv offer-pools show", Pages: []string{"Setup › Offer Pools"},
		Phrases: []string{"offer pools", "cross selling", "recommendation settings", "list offers by business"}},
	{Run: "p202 ltv offer-pools preview",
		Phrases: []string{"preview customer offers", "explain next offer", "test offer rules"}},
	{Run: "p202 ltv offer-pools apply",
		Phrases: []string{"publish offer pools", "assign offers", "edit cross sell rules"}},
	{Run: "p202 ltv products",
		Phrases: []string{"product catalog", "list products", "products by sku"}},
	{Run: "p202 ltv curves --by cohort", Pages: []string{"Analyze › Cohort curves"},
		Phrases: []string{"cohort retention", "retention curve", "retention by cohort", "lifetime value by cohort",
			"are newer customers sticking around", "ltv curve by traffic source", "customer survival curve"}},
	{Run: "p202 ltv webhooks revive",
		Phrases: []string{"revive webhook", "reactivate webhook", "webhook stopped sending", "resend missed webhook deliveries"}},
	{Run: "p202 ltv webhooks rotate-secret",
		Phrases: []string{"rotate webhook secret", "new webhook signing secret", "webhook secret leaked", "change webhook secret"}},
	{Run: "p202 app report", Pages: []string{"Analyze › Mobile Apps"},
		Phrases: []string{"app installs report", "skadnetwork postbacks"}},
	{Run: "p202 report bids --aff-campaign-id 1", Pages: []string{"Analyze › Target Bids"},
		Phrases: []string{"target bid", "target cpc", "target cpa", "target cpm", "target roas", "how much can i bid",
			"what can i pay per click", "max cpc from lifetime value", "bid from customer lifetime value", "payback period",
			"bid calculator", "what moves the target bid"}},
	{Run: "p202 campaign economics set",
		Phrases: []string{"unit economics", "set gross margin", "set churn rate", "set order value", "set close rate",
			"subscription churn and price", "repeat purchase rate", "profit to keep per customer",
			"save campaign economics", "save economics", "customer economics", "store margin and churn for a campaign"}},
	{Run: "p202 review-plan list", Pages: []string{"Analyze › Review Plans"},
		Phrases: []string{"review plan", "saved review plans", "scheduled report checks", "action points",
			"weekly account review", "alert when a keyword goes over target cpa"}},
	{Run: "p202 review-plan suggest --from-data",
		Phrases: []string{"suggest a review plan", "what should I check every week", "reporting cadence", "review schedule"}},
	{Run: "p202 review-plan run",
		Phrases: []string{"run review plan now", "which rows to cut or scale", "check my plan now"}},

	// Update
	{Run: "p202 conversion mark-subids", Pages: []string{"Update › Update Subids"}},
	{Run: "p202 click update-cpc", Pages: []string{"Update › Update CPC"},
		Phrases: []string{"set what clicks cost", "record click cost"}},
	{Run: "p202 conversion reset-subids", Pages: []string{"Update › Reset Campaign Subids"}},
	{Run: "p202 conversion delete-subids", Pages: []string{"Update › Delete Subids"}},
	{Run: "p202 conversion upload-revenue", Pages: []string{"Update › Upload Revenue Reports"},
		Phrases: []string{"commission report", "network revenue csv"}},
	{Run: "p202 conversion uploads",
		Phrases: []string{"revenue uploads", "upload batch ids", "past revenue reports"}},
	{Run: "p202 conversion undo-upload",
		Phrases: []string{"undo a revenue upload", "undo an upload", "undo a conversion import", "take back a revenue report",
			"remove an uploaded report", "delete an upload batch"}},
	{Run: "p202 spend import",
		Phrases: []string{"import ad spend", "import spend", "record ad spend", "record spend", "upload ad platform spend",
			"load spend from the ad platform", "send hourly spend per ad", "write the spend ledger"}},
	{Run: "p202 spend list",
		Phrases: []string{"ad spend", "spend ledger", "what the ad platform billed", "what an ad cost", "cost per ad per hour", "spend per ad", "spend by day",
			"what the ad platform charged", "unallocated spend", "spend no click matched", "how far spend data reaches",
			"what did chatgpt ads cost", "chatgpt ads spend per ad", "openai ads spend by day"}},

	// Connecting an AI app (no page does this)
	{Run: "p202 mcp install --client claude-desktop",
		Phrases: []string{"connect claude", "connect claude desktop", "connect an ai app", "set up mcp",
			"add prosper202 to claude", "use prosper202 from claude", "mcp server setup"}},
	{Run: "p202 mcp install --client claude-code",
		Phrases: []string{"connect claude code", "add prosper202 to claude code"}},
	{Run: "p202 mcp install --client cursor",
		Phrases: []string{"connect cursor", "add prosper202 to cursor", "use prosper202 from cursor"}},
	{Run: "p202 mcp install --client codex",
		Phrases: []string{"connect codex", "add prosper202 to codex", "use prosper202 from codex"}},

	// Account menu
	{Run: "p202 agent-guard show", Pages: []string{"AI agent limits"},
		Phrases: []string{"ai agent limits", "agent spend cap", "spend caps for agents", "kill switch", "budget guardrails",
			"limit what the agent may spend", "agent decision log"}},
	{Run: "p202 agent-guard set --daily-cap 500",
		Phrases: []string{"daily spend cap", "cap agent spend", "monthly spend cap", "largest budget raise", "agent changes that need approval"}},
	{Run: "p202 agent-guard kill",
		Phrases: []string{"stop the agent", "turn the kill switch on", "freeze agent changes"}},
	{Run: "p202 agent-guard check",
		Phrases: []string{"may the agent raise the budget", "check a budget change against the limits"}},
	{Run: "p202 user prefs update", Pages: []string{"Personal Settings"},
		Phrases: []string{"my preferences", "report defaults", "privacy setting", "same ip fallback"}},
	{Run: "p202 user prefs update --user-pref-consent-banner 1",
		Phrases: []string{"consent banner", "cookie banner", "visitor consent", "ask visitors before tracking", "gdpr consent",
			"privacy policy link", "consent tool", "tcf consent", "google consent mode"}},
	{Run: "p202 click-filter get",
		Phrases: []string{"why are clicks filtered", "click filtering settings", "repeat visit window"}},
	{Run: "p202 click-filter list add",
		Phrases: []string{"always count clicks from an office", "filter a click farm", "click filter address list"}},
	{Run: "p202 click-filter test",
		Phrases: []string{"would this address be filtered"}},
	{Run: "p202 config set-url",
		Phrases: []string{"instance url", "api url", "install address", "server address", "connect the cli to an install"}},
	{Run: "p202 system info", Pages: []string{"Settings"},
		Phrases: []string{"install settings", "versions", "database size", "geoip database age", "geolite build date"}},
	{Run: "p202 system integrations", Pages: []string{"3rd Party API Integrations"},
		Phrases: []string{"clickbank url", "jvzoo url", "instant notification url", "shopify webhook url"}},
	{Run: "p202 system integrations record-held",
		Phrases: []string{"record held sales", "held notifications", "sales in another currency", "currency mismatch"}},
	// The CLI's own setting: the docs call it the install's base URL, and
	// its summary the URL the API is reached at.
	{Run: "p202 config set-url", Phrases: []string{"base url", "instance url", "api url", "api base url"}},
	{Run: "p202 skill install", Pages: []string{"AI Skills"},
		Phrases: []string{"media buyer skills", "install skills for claude", "claude code skills", "ad account audit skill",
			"weekly performance review", "search terms cleanup", "creative fatigue check"}},
	{Run: "p202 skill check",
		Phrases: []string{"check a skill file", "validate skill.md"}},
	{Run: "p202 learning list", Pages: []string{"What Prosper202 Learned"},
		Phrases: []string{"what prosper202 learned", "learned settings", "learned from my data", "expert defaults",
			"settings tuned to my account", "why is this setting used"}},
	{Run: "p202 learning refresh",
		Phrases: []string{"learn from my data now", "relearn settings", "check learned settings now"}},
	{Run: "p202 learning hold",
		Phrases: []string{"keep the expert default", "stop learning a setting", "turn off a learned setting"}},
	{Run: "p202 learning release",
		Phrases: []string{"use the learned value again", "learn a held setting again"}},
	{Run: "p202 user list", Pages: []string{"User Management"},
		Phrases: []string{"team members"}},
	{Run: "p202 attribution breakdown", Pages: []string{"Attribution"},
		Phrases: []string{"multi touch attribution", "attribution report"}},
	{Run: "p202 attribution queue",
		Phrases: []string{"attribution worker backlog", "why attribution is failing", "failing model recompute"}},
	{Run: "p202 attribution retry",
		Phrases: []string{"try failed attribution again", "retry failed attribution"}},
	{Run: "p202 system login-log",
		Phrases: []string{"sign-in attempts", "login history", "failed logins"}},
	{Run: "p202 system retention show",
		Phrases: []string{"request header retention", "how long request headers are kept", "retention setting"}},
	{Run: "p202 system retention set",
		Phrases: []string{"change the retention setting", "turn on automatic click deletion"}},
	{Run: "p202 system retention delete-before --dry-run",
		Phrases: []string{"delete old clicks", "delete click data before a date", "purge old click data", "preview a click deletion"}},
	{Run: "p202 system traffic-source-owners show",
		Phrases: []string{"missing traffic source", "traffic source taken by another user", "traffic source in the wrong account", "move a traffic source back"}},
	{Run: "p202 system traffic-source-owners split",
		Phrases: []string{"traffic source shared by two users", "give each user their own traffic source", "split a shared traffic source"}},

	// Pages and tasks with no command.
	{Pages: []string{"Home"},
		Instead: "the account home is a get-started checklist",
		Hint:    "Its steps are `p202 ppc-network create` and `p202 ppc-account create`, `p202 campaign create`, then `p202 tracker create-with-url`."},
	// The menu shows "Watch" and "& Discounts" only on wide screens
	// (p202c-nav__label--long), so the short names are names people see.
	{Pages: []string{"Watch TV202"}, Phrases: []string{"tv202"},
		Instead: "it plays Tracking202's hosted videos", Hint: "Open the page in the web UI."},
	{Pages: []string{"Hot Deals & Discounts"}, Phrases: []string{"hot deals"},
		Instead: "it lists Tracking202's hosted offers", Hint: "Open the page in the web UI."},
	{Pages: []string{"VIP Perks Profile"}, Instead: "it is your profile on Tracking202's hosted service", Hint: "Open the page in the web UI."},
	{Pages: []string{"Shared Benchmarks"}, Phrases: []string{"what is sent to the benchmarks"},
		Instead: "sharing is set on its web UI page", Hint: "Open the page in the web UI."},
	{Pages: []string{"Help"}, Instead: "it links the documentation and support",
		Hint: "`p202 --help`, `p202 <command> --help` and `p202 commands` describe the CLI."},
	{Phrases: []string{"refresh the geoip database", "maxmind license key"},
		Instead: "the GeoIP refresh is set up and run in the web UI, under Account › Settings › GeoIP database",
		Hint:    "`p202 system info` shows the database's build date and age (geoip_database) and how its last refresh ended (geoip_refresh)."},
	{Phrases: []string{"upgrade", "1-click upgrade", "upgrade prosper202", "install upgrade"},
		Instead: "upgrades run from the web UI's upgrade page",
		Hint:    "`p202 system info` says which version is installed and whether an upgrade is needed."},
}

// searchSections are the UI's top-level tabs that only hold a strip of
// pages; each page is in the table under its section, so the tab itself is
// not a task.
var searchSections = map[string]string{
	"Setup":         "a section tab: its pages are under it (Setup › Traffic Sources, …)",
	"Overview":      "a section tab: its pages are under it (Overview › Campaign Overview, …)",
	"Analyze":       "a section tab: its pages are under it (Analyze › Keywords, …)",
	"Update":        "a section tab: its pages are under it (Update › Update Subids, …)",
	"Prosper202 CS": "the tracking section's tab: it opens Overview",
}

// taskCommandPath is the command a task line runs: its words up to the
// first flag ("p202 report breakdown --breakdown ip" → "p202 report
// breakdown").
func taskCommandPath(run string) string {
	var words []string
	for _, w := range strings.Fields(run) {
		if strings.HasPrefix(w, "-") {
			break
		}
		words = append(words, w)
	}
	return strings.Join(words, " ")
}

// taskFlags are the flag names a task line sets.
func taskFlags(run string) map[string]bool {
	out := map[string]bool{}
	for _, w := range strings.Fields(run) {
		if strings.HasPrefix(w, "--") {
			out[strings.TrimPrefix(w, "--")] = true
		}
	}
	return out
}

// tasksFor lists the tasks a command runs, in table order.
func tasksFor(path string) []taskInfo {
	var out []taskInfo
	for _, t := range searchTasks {
		if t.Run != "" && taskCommandPath(t.Run) == path {
			out = append(out, taskInfo{Run: t.Run, UIPages: t.Pages, Phrases: t.Phrases})
		}
	}
	return out
}

// tasksNotInCLI lists the pages and tasks no command does.
func tasksNotInCLI() []taskInfo {
	var out []taskInfo
	for _, t := range searchTasks {
		if t.Run == "" {
			out = append(out, taskInfo{UIPages: t.Pages, Phrases: t.Phrases, Instead: t.Instead, Hint: t.Hint})
		}
	}
	return out
}

// taskInfo is a task as `p202 commands --json` prints it.
type taskInfo struct {
	Run     string   `json:"run,omitempty"`
	UIPages []string `json:"ui_pages,omitempty"`
	Phrases []string `json:"phrases,omitempty"`
	Instead string   `json:"instead,omitempty"`
	Hint    string   `json:"hint,omitempty"`
}
