package cmd

import (
	"regexp"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"
	"unicode"
)

// A command that takes something away, or replaces it, is a confident answer
// only to an order search understands to the last word:
//
//	[opening] verb [the] [old] thing [ids, or called X] [closing]
//
// "Please delete tracker 9" is one. "Delete all but tracker 9", "can I delete
// tracker 9" and "delete tracker 9 on monday" each hold a word with no place
// in it, and so are none: a list of the words that spoil an order is never
// whole, where a list of those that make one is.

// orderForm is a way to ask for a command. Verbs, things and extras are each
// separated by "|". In a thing:
//
//   - a preposition ("role from user") may have ids before it and an article
//     after it;
//   - 's may be left out, and may have ids before it ("app 5's token"): without
//     it in the form, "the customer's company" is not the company;
//   - a word with + is said in the plural: "the rules of rotator 3" are all of
//     them, "rule 4 of rotator 3" is one;
//   - a word with ! is all of it: "data 5 of customer 7" is not the data;
//   - # stands for ids, and @, which ends a thing, for a day in the past
//     ("march 5", "90 days ago").
//
// Extras may stand anywhere after the verb, with a number after each ("30 days").
type orderForm struct{ verbs, things, extras string }

// actsOnAll are the commands that act on all there is. "Old" or "this" before
// the thing, an id for one of them, or "that i made" asks for less than they do.
var actsOnAll = map[string]bool{"agent-guard kill": true, "agent-guard reset": true, "system isp-lookup disable": true,
	"system retention delete-before": true, "system retention set": true, "conversion reset-subids": true, "rotator set-rules": true,
	"maxx experiment set-sections": true, "conversion postback-auth rotate": true, "conversion saved-postback apply-mode": true,
	"ltv offer-pools apply": true, "mcp uninstall": true, "system edge key revoke": true, "system autocron disable": true,
	"audit retention set": true, "referral key rotate": true}

// onTheInstall are those of them that act for every account. "My clicks" are
// one account's.
var onTheInstall = map[string]bool{"system isp-lookup disable": true, "system retention delete-before": true, "system retention set": true,
	"system edge key revoke": true, "system autocron disable": true, "audit retention set": true, "referral key rotate": true}

const (
	deleteOrder = "delete|remove|erase|wipe|wipe out|purge|trash|discard|revoke|scrap|ditch|nuke|get rid of|throw away|throw out"
	pauseOrder  = "pause|stop|halt|suspend|freeze|disable|deactivate|turn off|switch off|shut off"
	offOrder    = "disable|stop|deactivate|pause|turn off|switch off|shut off"
	rotateOrder = "rotate|roll|regenerate|renew|replace|cycle|swap"
	mergeOrder  = "merge|combine|unify|consolidate"

	agentThing = "agent|ai agent|ai assistant|assistant|all agent|all ai agent|agent change+|ai agent change+|ai change+|agent write+|all agent write+"
	aiApps     = "claude|claude desktop|claude code|cursor|codex|ai app"
)

// orderForms are the orders each command that takes away or replaces answers.
var orderForms = map[string][]orderForm{
	"ad-campaign activate": {{"resume|reactivate|unpause|turn back on|switch back on", chatgptAds, ""}},
	"ad-campaign create-ad-group": {{"create|add|make", "ad group|chatgpt ad group|openai ad group|themed ad group|ad group in campaign|ad group to campaign|ad group in chatgpt campaign|ad group to chatgpt campaign|" +
		"ad group in chatgpt ad campaign|ad group to chatgpt ad campaign", "new"}},
	"ad-campaign pause": {{pauseOrder, chatgptAds, ""}},
	"ad-campaign set-hints": {
		{"replace|rewrite|swap|change|edit|update", "context hint+|ad group's hint+|ad group's context hint+|chatgpt ad group's hint+|chatgpt ad group's context hint+|hint+ of ad group|hint+ on ad group|" +
			"context hint+ of ad group|context hint+ on ad group|hint+ of chatgpt ad group|context hint+ of chatgpt ad group|context hint+ on chatgpt ad group", ""},
		{"add", "context hint|hint to ad group|context hint to ad group|hint to chatgpt ad group|context hint to chatgpt ad group", ""},
		{deleteOrder, "context hint|hint from ad group|context hint from ad group|hint from chatgpt ad group|context hint from chatgpt ad group", ""},
	},
	"ad-campaign set-target": {{"set|raise|lower|increase|decrease|reduce|change|update", "target cpa|ad group's target|ad group's target cpa|ad group's target cost|chatgpt ad group's target|" +
		"chatgpt ad group's target cpa|chatgpt ad group's target cost|target of ad group|target cpa of ad group|target cost of ad group|target cpa on ad group|target cost on ad group|" +
		"target of chatgpt ad group|target cpa of chatgpt ad group|target cost of chatgpt ad group|target cpa on chatgpt ad group", "to"}},
	"ad-connection delete": {{deleteOrder + "|disconnect", adConnection, ""}},
	"ad-connection update": {{"replace|update|change|swap|rotate", "ad connection key|ad connection api key|chatgpt ad key|chatgpt ad api key|openai key|" +
		"openai api key|advertiser api key|openai ad connection key|key of ad connection|api key of ad connection", ""}},
	"aff-network delete": {{deleteOrder, "category|campaign category|affiliate network|aff network", ""}},
	"agent-guard kill": {
		{pauseOrder + "|kill|shut down", agentThing, ""},
		{"turn on|switch on|enable|activate|engage|hit|press|pull|flip on", "kill switch|killswitch|agent kill switch|ai agent kill switch|emergency stop|agent emergency stop", ""},
	},
	"agent-guard reset": {
		{"resume|unpause|unfreeze|unblock|reactivate|turn back on|switch back on", agentThing, "again"},
		{"lift|release|disable|deactivate|reset|clear|cancel|remove|turn off|switch off", "kill switch|killswitch|emergency stop", ""},
	},
	"app delete":          {{deleteOrder + "|unregister", "app|mobile app|ios app|android app|app registration|registered app", ""}},
	"app encoding delete": {{deleteOrder, "encoding|skan encoding|app encoding|encoding from app|encoding of app", ""}},
	"app integrity credential set": {{"set|add|upload|save|rotate|replace|update", "service account|play integrity service account|play integrity credential|app integrity credential|integrity credential|" +
		"play integrity service account key", ""}},
	"app integrity credential clear": {{deleteOrder + "|clear", "service account|play integrity service account|play integrity credential|app integrity credential|integrity credential|app credential", ""}},
	"app rotate-token":               {{rotateOrder, "app's token|token of app|token for app|app token of app|app token for app", ""}},
	"attribution export delete":      {{deleteOrder, "attribution export", ""}},
	"attribution model delete":       {{deleteOrder, "attribution model", ""}},
	"audit retention set":            {{"set|change|edit|update", "audit retention|audit log retention|audit log retention period|audit trail retention", "to|to a|day|month|year"}},
	"campaign delete":                {{deleteOrder, "campaign", ""}},
	"campaign replace-url": {{"replace|rewrite|swap|change|update|edit", "campaign url in bulk|offer url in bulk|url of all campaign|url on all campaign|url in all campaign|url across campaign|offer url+", ""}, {"replace", "# with # in offer url+|# with # in all offer url+|# with # in every offer url|" +
		"# with # in all campaign url+|# with # in every campaign url", ""}, {"undo|revert", "url change|bulk url change|url replacement|url rewrite", ""}},
	"change apply":                    {{"apply|approve|accept", "change #|" + stagedChange, ""}, {"approve|accept", "change", ""}},
	"change discard":                  {{"discard|reject", "change", ""}, {"discard|reject|cancel|delete|remove|trash|throw away|throw out|get rid of", stagedChange, ""}},
	"click delete":                    {{deleteOrder, "click|test click|test visit|visit|test click+ of campaign|test click+ from campaign|click+ of campaign|click+ from campaign|click+ for campaign|click+ from ip|click+ from address|click+ from ip address|click+ from today|click+ from yesterday|test click+ from today|test click+ from yesterday|click+ from", ""}},
	"click-filter list remove":        {{deleteOrder, "click filter entry|filter entry|address list entry|address from click filter|ip from click filter|ip address from click filter|address from address list|ip from address list|ip address from address list|# from click filter|# from click filter list|ip from click filter list|address from click filter list|entry from address list|entry from click filter", ""}},
	"config remove-profile":           {{deleteOrder, "config profile|cli profile|named profile|connection profile", ""}},
	"config unset-default":            {{deleteOrder + "|unset|clear", "config default|default value|cli default|default setting", ""}},
	"config untag-profile":            {{"untag", "profile|config profile|cli profile", ""}, {deleteOrder, "tag from profile|tag from config profile|tag of profile|profile tag", ""}},
	"conversion delete":               {{deleteOrder, "conversion|sale", ""}},
	"conversion delete-subids":        {{deleteOrder, "subid|conversion+ of subid|conversion+ for subid|conversion+ by subid|conversion+ of list of subid", ""}},
	"conversion postback-auth rotate": {{rotateOrder, "postback token|postback signing secret|postback authentication token|postback auth token", ""}},
	"conversion reset-subids": {{"reset", "subid+", ""}, {"reset|clear", "campaign's subid+|campaign subid+ of category|campaign subid+ for category|campaign subid+ in category|subid+ of campaign|subid+ of category|" +
		"subid+ for campaign|subid+ for category|conversion+ of campaign|conversion+ of category|conversion+ for campaign|conversion+ for category|conversion+ on campaign|every conversion of campaign|every conversion on campaign|every conversion of category", ""}},
	"conversion saved-postback apply-mode": {{"apply", "postback setting to all postback+|postback setting to saved postback+|postback setting to all saved postback+|" +
		"account mode to saved postback+|account mode to all saved postback+|postback mode to all saved postback+|mode to all saved postback+", ""}},
	"conversion saved-postback delete": {{deleteOrder, "saved postback|conversion saved postback", ""}},
	"conversion saved-postback rotate": {{rotateOrder, "saved postback's token|saved postback's signing secret|token of saved postback|signing secret of saved postback|token for saved postback|token on saved postback|signing secret on saved postback", ""}},
	"conversion shopify-refunds close": {{"close", "shopify refund|listed shopify refund", ""}},
	"conversion undo-upload":           {{"undo|revert|reverse|roll back|take back|" + deleteOrder, "revenue upload|revenue upload batch|revenue report upload|uploaded revenue report", ""}, {"undo|revert|reverse|roll back|take back", "revenue report", ""}},
	"destination delete":               {{deleteOrder, "destination|conversion destination|ga4 destination|google ad destination|meta destination|tiktok destination|linkedin destination|chatgpt ad destination|microsoft ad destination|microsoft advertising destination", ""}},
	"destination geo-bids":             {{"write|push|send|apply", geoBids + "|" + "geo bid to google ad|geo bid to google|geo bid change to google ad|geo bid change to google|geo bid change to google ad campaign|geo bid to google ad campaign", ""}},
	"destination set-strategy":         {{"turn on|switch on|enable|activate|turn back on|switch back on|" + offOrder + "|change|edit|update|delete|remove", optimizationStrategy, ""}},
	"extension deactivate":             {{offOrder, anExtension, ""}},
	"extension rollback":               {{"roll back|revert|downgrade|undo", anExtension + "|extension upgrade|extension update|upgrade of extension", ""}},
	"extension rotate-credentials": {{rotateOrder, "extension's credential+|extension's key|extension's api key|extension's signing secret|credential+ of extension|credential+ for extension|" +
		"api key of extension|api key for extension|signing secret of extension", ""}},
	"extension uninstall":        {{"uninstall|" + deleteOrder, anExtension, ""}},
	"forecast-event delete":      {{deleteOrder, "forecast event", ""}},
	"goal campaign remove":       {{deleteOrder, "goal from campaign|campaign from goal", ""}},
	"goal delete":                {{deleteOrder + "|archive", "goal", ""}},
	"goal plan apply":            {{"apply|approve|accept", "goal plan|website goal plan|tracking plan|website tracking plan", ""}},
	"journal delete":             {{deleteOrder, "journal entry|entry from journal|entry in journal|journal note|note from journal|note in journal", ""}},
	"landing-page delete":        {{deleteOrder, "landing page|lander|lp", ""}},
	"ltv company delete":         {{deleteOrder, "company|ltv company", ""}},
	"ltv company merge":          {{mergeOrder, "company", "two|both|duplicate|into|with|together|company|that|are|the|same"}},
	"ltv customer alias remove":  {{deleteOrder, "alias|customer's alias|ltv customer alias|customer's identifier|alias from customer|identifier from customer|alias of customer", ""}},
	"ltv customer erase":         {{deleteOrder + "|anonymize", "customer|ltv customer|customer's data!|customer's personal data!|customer record|personal data! of customer|data! of customer", ""}},
	"ltv customer merge":         {{mergeOrder, "customer|customer record", "two|both|duplicate|into|with|together|customer|that|are|the|same|person"}},
	"ltv fields delete":          {{deleteOrder, "custom field|ltv field|customer field|customer custom field", ""}},
	"ltv integrations delete":    {{deleteOrder + "|disconnect", "integration|ltv integration|integration record|stripe integration|paddle integration", ""}},
	"ltv offer-pools apply":      {{"publish|apply", "offer pool|offer pool policy", ""}},
	"ltv reconcile apply":        {{"apply|commit|resume", "reconcile batch|reconciliation batch|reconciliation|billing reconciliation|billing batch", ""}},
	"ltv product delete":         {{deleteOrder, "product|ltv product|catalog product|product from catalog", ""}},
	"ltv webhooks delete":        {{deleteOrder, "webhook|ltv webhook", ""}},
	"ltv webhooks rotate-secret": {{rotateOrder + "|change", "webhook's secret|webhook's signing secret|ltv webhook secret|secret of webhook|signing secret of webhook|secret on webhook|signing secret on webhook", ""}},
	"maxx experiment archive":    {{"archive", experiment, ""}},
	"maxx experiment delete":     {{deleteOrder, experiment + "|draft experiment|archived experiment", ""}},
	"maxx experiment pause":      {{pauseOrder, experiment, ""}},
	"maxx experiment publish": {{"publish", experiment, ""},
		// "Start an experiment" asks for a new one.
		{"launch|start", "the experiment|this experiment|my experiment|our experiment|that experiment|experiment #|the maxx experiment|this maxx experiment|my maxx experiment|maxx experiment #|" +
			"the maxx test|this maxx test|my maxx test|maxx test #", ""}},
	"maxx experiment set-sections": {{"set|replace|rewrite", "experiment's section+|maxx experiment's section+|section+ of experiment|section+ on experiment", ""}},
	"maxx site revoke":             {{deleteOrder, "maxx site", ""}},
	"maxx site rotate-ingest":      {{rotateOrder, "ingest key|ingest token|maxx ingest key|maxx ingest token|maxx site ingest key|maxx site postback token|ingest key for maxx site|ingest token for maxx site", ""}},
	"mcp uninstall": {{"uninstall|remove|delete|disconnect|take out", "mcp|mcp server|mcp connector|" +
		"prosper202 from|prosper202 mcp server from|mcp server from|prosper202 connector from", aiApps}},
	"ppc-account delete":          {{deleteOrder, "traffic source account|ppc account", ""}},
	"ppc-account pixel delete":    {{deleteOrder, "traffic source account's pixel|ppc account's pixel|pixel from traffic source account|pixel from ppc account", ""}},
	"ppc-network delete":          {{deleteOrder, "traffic source|ppc network", ""}},
	"ppc-network variable delete": {{deleteOrder, "custom variable|ppc network variable|traffic source's variable|traffic source's custom variable|variable from traffic source|custom variable from traffic source", ""}},
	"privacy delete": {{deleteOrder + "|forget", "person|visitor|person's data!|visitor's data!|person's personal data!|visitor's personal data!|" +
		"data! of person|data! of visitor|personal data! of person|personal data! of visitor", ""}},
	"privacy dismiss":           {{"dismiss|reject|decline|turn down|discard|ignore", "deletion request|privacy request|data deletion request|erasure request|visitor's deletion request", ""}},
	"referral key rotate":       {{rotateOrder, "referral key|referral signing key", ""}},
	"review-plan delete":        {{deleteOrder, "review plan", ""}},
	"rotator delete":            {{deleteOrder, "rotator|redirector", ""}},
	"rotator rule-delete":       {{deleteOrder, "rotator's rule|redirector's rule|routing rule|rule from rotator|rule from redirector|rule of rotator|rule of redirector|routing rule from rotator|routing rule from redirector", ""}},
	"rotator set-rules":         {{"set|replace|reorder|rewrite", "rotator's rule+|redirector's rule+|rule+ of rotator|rule+ of redirector|rule+ on rotator|rule+ on redirector|rule+ for rotator|rule+ for redirector", ""}},
	"spend sync disable":        {{offOrder, "spend sync|hourly spend sync|hourly spend pull|spend pull|cost sync", ""}},
	"system autocron disable":   {{offOrder, "autocron|system autocron", ""}},
	"system edge key revoke":    {{deleteOrder, "edge key", ""}, {"disconnect|cut off", "edge", ""}},
	"system isp-lookup disable": {{offOrder, "isp lookup|system isp lookup|carrier lookup|isp and carrier lookup", ""}},
	// It deletes what is from before a day and keeps the day, so "the click data
	// from today" is what it leaves.
	"system retention delete-before": {{deleteOrder, "old click data|old click+|all old click+|all old click data|click data before @|click data from before @|click data older than @|" +
		"old click data before @|old click data from before @|old click data older than @|click+ before @|click+ from before @|click+ older than @|old click+ before @|old click+ from before @|old click+ older than @|" +
		"all click data before @|all click data from before @|all click data older than @|all click+ before @|all click+ from before @|all click+ older than @", ""}},
	"system retention set":                {{"set|change|edit|update", "retention|data retention|click retention|click data retention|retention setting|retention period", "to|to a|day|month|year"}},
	"system traffic-source-owners repair": {{"repair|fix", "traffic source owner|owner of traffic source", ""}},
	"system traffic-source-owners split":  {{"split", "traffic source owner|shared traffic source", ""}},
	"text-ad delete":                      {{deleteOrder, "text ad", ""}},
	"tracker delete":                      {{deleteOrder, "tracker|tracking link", ""}},
	"user apikey delete":                  {{deleteOrder, "api key|user's api key|user apikey|api key of user|api key from user", ""}},
	"user apikey rotate":                  {{rotateOrder, "api key|user's api key|user apikey|api key of user", ""}},
	"user delete":                         {{deleteOrder, "user|team member", ""}},
	"user identity-key rotate":            {{rotateOrder, "identity key|identity linking key|user identity key", ""}},
	"user role remove":                    {{deleteOrder + "|take away", "role from user|user's role|role of user|admin role from user|super user role from user|publisher role from user", ""}},
}

const (
	chatgptAds   = "chatgpt campaign|chatgpt ad|chatgpt ad campaign|chatgpt ad group|openai campaign|openai ad|openai ad campaign|openai ad group"
	adConnection = "ad connection|chatgpt ad connection|openai ad connection|chatgpt connection|openai connection"
	stagedChange = "staged change|staged edit|staged write|pending change|pending edit|proposed change|proposal|change proposed by agent|" +
		"change the agent proposed|change the agent is waiting on|pending change from agent|pending change proposed by agent|" +
		"change the assistant proposed|change the assistant is waiting on|pending change proposed by assistant"
	geoBids              = "geo bid|geo bid change"
	optimizationStrategy = "optimization strategy|optimization rule|chatgpt strategy|chatgpt ad strategy|chatgpt ad strategy rule|chatgpt optimization strategy|chatgpt ad optimization strategy|" +
		"chatgpt ad optimization rule|openai strategy|openai ad strategy|openai optimization strategy|openai ad optimization strategy|strategy of destination|strategy on destination|" +
		"strategy for destination|strategy from destination|optimization strategy of destination|optimization strategy on destination|optimization strategy for destination|optimization strategy from destination"
	experiment  = "experiment|maxx experiment|maxx test"
	anExtension = "extension|plugin|add-on"
)

const politeClosings = "please|pls|thanks|thank you|now|right now|immediately|asap|from prosper202|in prosper202|,"

var (
	// openings come before the verb. After those that ask how, or ask search
	// to, a question mark changes nothing.
	openings = tokenLists("please|pls|kindly|hey|hi|hello|ok|okay|yes|now|just|also|so|go ahead and|let's|time to|help me|help me to|" +
		"i want to|i wanna|i need to|i have to|i would like to|i'd like to|we want to|we need to|we have to|i want you to|i need you to|want to|need to|id like to|lets|,")
	closingsOfAll  = tokenLists(politeClosings)
	askingTheTool  = tokenLists("can you|could you|would you please")
	definite       = wordSet("the my our this that these those")
	askingOpenings = tokenLists("how do i|how do you|how do we|how to|how can i|how can we|" +
		"where do i|where can i|what is the command to|what's the command to|which command do i use to|what command do i use to")
	closings = tokenLists(politeClosings + "|for me|from my account|in my account|" +
		// which one
		"i made|i created|i added|i made by mistake|i created by mistake|i added by mistake|" +
		"i made by accident|i created by accident|i added by accident|i made yesterday|i created yesterday|i added yesterday|" +
		"i no longer need|i no longer use|i no longer run|we no longer need|we no longer use|we no longer run|" +
		"that is losing money|that's losing money|" +
		"that is burning money|that's burning money|that loses money")
	articles = wordSet("the a an my our this that these those")
	// articlesOfAll may stand before what a command acts on all of.
	articlesOfAll = wordSet("the my our")
	which         = wordSet("old unused duplicate wrong broken bad dead expired stale test")
	idWords       = wordSet("id number")
	// prepositions in a thing: "role from user".
	prepositions = wordSet("from of to for on in by across before than")
	particles    = wordSet("off on out away back down")
)

// formWords is an orderForm in words.
type formWords struct {
	verbs, things, extras [][]string
}

var formsOf = sync.OnceValue(func() map[string][]formWords {
	out := map[string][]formWords{}
	for path, forms := range orderForms {
		for _, f := range forms {
			out[path] = append(out[path], formWords{verbs: tokenLists(f.verbs), things: tokenLists(f.things), extras: tokenLists(f.extras)})
		}
	}
	return out
})

// tokenLists are the words of each phrase, with the signs of orderForm.
func tokenLists(spec string) [][]string {
	var out [][]string
	for _, phrase := range strings.Split(spec, "|") {
		if phrase == "" {
			continue
		}
		var words []string
		for _, f := range strings.Fields(phrase) {
			switch {
			case f == "#" || f == "@" || f == clauseBreak:
				words = append(words, f)
			case strings.HasSuffix(f, "+"), strings.HasSuffix(f, "!"):
				words = append(words, searchTokens(f)[0]+f[len(f)-1:])
			default:
				words = append(words, searchTokens(f)...)
			}
		}
		out = append(out, words)
	}
	return out
}

// openingWords are the words of an opening that are no plural.
var openingWords = sync.OnceValue(func() map[string]bool {
	out := map[string]bool{}
	for _, list := range [][][]string{openings, askingOpenings} {
		for _, phrase := range list {
			for _, w := range phrase {
				if len(w) > 1 && w != "ye" && w != "pl" && w != "let" && w != "id" { // yes, pls, lets, and "sub ids"
					out[w] = true
				}
			}
		}
	}
	return out
})

func startsWith(tokens, words []string) bool {
	if len(tokens) < len(words) {
		return false
	}
	for i, w := range words {
		if tokens[i] != w {
			return false
		}
	}
	return true
}

// afterAny is every place a run of the phrases from i can end, i included.
func afterAny(tokens []string, i int, phrases [][]string) []int {
	out := []int{i}
	for n := 0; n < len(out); n++ {
		for _, p := range phrases {
			if startsWith(tokens[out[n]:], p) && !slices.Contains(out, out[n]+len(p)) {
				out = append(out, out[n]+len(p))
			}
		}
	}
	return out
}

// Ids that are no number, for the commands whose things have such an id.
// Anywhere else "user 5/apikeys/9" and "campaign 9.wait" would read as one.
var (
	emailID   = regexp.MustCompile(`[\pL\pN][\pL\pN._%+-]*@[\pL\pN-]+(?:\.[\pL\pN-]+)+`)
	addressID = regexp.MustCompile(`\b\d{1,3}(?:\.\d{1,3}){3}\b`)
	dottedID  = regexp.MustCompile(`\b\pL[\pL\pN_-]*(?:\.\pL[\pL\pN_-]*)+`)
	snakeID   = regexp.MustCompile(`\b\pL[\pL\pN]*(?:_[\pL\pN]+)+`)
	chatgptID = regexp.MustCompile(`\b(?:cmpn|adgrp|ad)_[\pL\pN]*\d[\pL\pN]*\b`)
	stagedID  = regexp.MustCompile(`(?i)\bchg_[0-9a-f]{24}\b`)

	idsOf = map[string]*regexp.Regexp{"ad-campaign activate": chatgptID, "ad-campaign pause": chatgptID, "app delete": dottedID, "app rotate-token": dottedID,
		"app encoding delete": dottedID, "campaign replace-url": dottedID, "change apply": stagedID, "change discard": stagedID, "click delete": addressID, "click-filter list remove": addressID, "ltv customer alias remove": emailID,
		"ltv customer erase": emailID, "ltv fields delete": snakeID, "maxx site revoke": dottedID, "user delete": emailID, "user apikey delete": emailID, "user apikey rotate": emailID,
		"user role remove": emailID}
)

// onlyPlainSigns reports whether every sign in the text is one search reads: a
// stop at the end of a sentence, a comma, the hyphen in "landing-page", the
// apostrophe in "app 5's". "Campaigns != 5", "5/clicks", "9 @ 17:30" and "4,
// (not 5)" say something it does not.
func onlyPlainSigns(text string) bool {
	runes := []rune(text)
	at := func(i int) rune {
		if i < 0 || i >= len(runes) {
			return ' '
		}
		return runes[i]
	}
	for i, r := range runes {
		before, after := at(i-1), at(i+1)
		ok := unicode.IsLetter(r) || unicode.IsDigit(r)
		switch r {
		case ' ', '\t', '&':
			ok = true
		case ',': // "1,234" may be one id or two
			ok = !unicode.IsDigit(before) || !unicode.IsDigit(after) || !unicode.IsDigit(at(i+2)) || !unicode.IsDigit(at(i+3)) || unicode.IsDigit(at(i+4))
		case '-', '_':
			ok = unicode.IsLetter(before) && unicode.IsLetter(after)
		case '\'', '\u2019':
			ok = (unicode.IsLetter(before) || unicode.IsDigit(before)) && (unicode.IsLetter(after) || after == ' ')
		case '.':
			ok = (unicode.IsLetter(before) || unicode.IsDigit(before)) && after == ' '
		case '#':
			ok = before == ' ' && unicode.IsDigit(after)
		}
		if !ok {
			return false
		}
	}
	return true
}

// order is a request as orders are read.
type order struct {
	words    []string
	plural   map[string]bool // the words said in the plural
	asks     bool            // it ends in a question mark
	path     string
	closings [][]string
}

// calledName is a name a thing is known by: in quotes, or one word as written.
var calledName = regexp.MustCompile(`(?i)(?:\b(?:called|named)\s+)?(?:"[^"]*[\pL\pN][^"]*"|\x{201c}[^\x{201d}]*[\pL\pN][^\x{201d}]*\x{201d})|` +
	`\b(?:called|named)\s+(?:'[^']*[\pL\pN][^']*'|([\pL\pN]+(?:[-_][\pL\pN]+)*))`)

var (
	// numberByName may be part of the name, or have it for a part: "called
	// summer 4", `campaign 4 "clicks"`.
	numberByName = regexp.MustCompile(`\bid 0\s+#?\d|\d\s+id 0`)
	// severalCalled may have been phoned: "the customers called weekly".
	severalCalled = regexp.MustCompile(`(?i)[\pL\pN]s\s+(?:called|named)\s+[\pL\pN]`)
)

// namesAsIDs puts an id for each name, since both say which one. A name
// without quotes is one word for one thing: nothing tells where it ends in
// "called summer sale" and "called summer tonight". It reports false when there
// is no name, or when what stands for one is none ("named anything but
// summer").
func namesAsIDs(query string) (string, bool) {
	names := calledName.FindAllStringSubmatch(query, -1)
	for _, m := range names {
		words := searchTokens(m[1])
		if severalCalled.MatchString(query) {
			return "", false
		}
		for i, t := range words {
			if searchStopwordSet[t] || beforeAnOrder[t] || negates(words, i) || notInANameWords[t] || strings.HasSuffix(t, "ly") {
				return "", false
			}
		}
	}
	text := calledName.ReplaceAllString(query, "id 0")
	return text, len(names) > 0 && !numberByName.MatchString(text)
}

// ordersIt reports whether the request is one order for the command, every
// word of it understood.
func ordersIt(query string, c *commandInfo) bool {
	if isOrderFor(query, c) {
		return true
	}
	text, named := namesAsIDs(query)
	return named && isOrderFor(text, c)
}

func isOrderFor(query string, c *commandInfo) bool {
	path := strings.TrimPrefix(c.Path, "p202 ")
	if ids := idsOf[path]; ids != nil && isOrderText(ids.ReplaceAllString(query, "0"), path) {
		return true
	}
	return isOrderText(datesInWords(query), path)
}

var yearOfMany = regexp.MustCompile(`(?i)\pLs\s+(?:199|20\d)\d\s*$`)

func isOrderText(text, path string) bool {
	text = strings.TrimRight(strings.TrimSpace(text), "!")
	said := strings.TrimRight(text, "? ")
	if !onlyPlainSigns(said) {
		return false
	}
	o := order{words: requestWords(said), plural: pluralWords(said), asks: said != text, path: path, closings: closings}
	if actsOnAll[path] {
		o.closings = closingsOfAll
	}
	for w := range openingWords() {
		if o.plural[w] { // "wants to delete it" tells
			return false
		}
	}
	if yearOfMany.MatchString(said) {
		return false // "delete conversions 2025"
	}
	// A parent alone cannot identify which of its children to change.
	// An account goal also accepts an explicit "all" campaign target.
	switch path {
	case "app encoding delete":
		if o.plural["encoding"] && slices.ContainsFunc(o.words, isNumber) {
			return false
		}
	case "user apikey delete":
		if (o.plural["key"] || o.plural["apikey"]) && slices.ContainsFunc(o.words, isNumber) {
			return false
		}
	case "rotator rule-delete":
		if o.plural["rule"] {
			return false
		}
	case "ppc-account pixel delete":
		if o.plural["pixel"] {
			return false
		}
	case "user role remove":
		if o.plural["role"] {
			return false
		}
	case "goal campaign remove":
		if o.plural["campaign"] && !slices.Contains(o.words, "all") {
			return false
		}
	}
	if strings.HasPrefix(path, "change ") {
		o.closings = closingsOfAll // one "i made" is no proposal
	}
	starts := map[int]bool{} // whether the words before asked how, or asked search to
	for _, i := range afterAny(o.words, 0, openings) {
		starts[i] = false
		for n, p := range append(append([][]string{}, askingOpenings...), askingTheTool...) {
			if !startsWith(o.words[i:], p) {
				continue
			}
			for _, j := range afterAny(o.words, i+len(p), openings) {
				if n < len(askingOpenings) || saysWhichOne(o.words[j:]) {
					starts[j] = true
				}
			}
		}
	}
	for i, asked := range starts {
		if o.asks && !asked {
			continue
		}
		for _, f := range formsOf()[o.path] {
			if o.reads(f, i) {
				return true
			}
		}
	}
	return false
}

// saysWhichOne reports whether a request is about certain things. "Can you
// delete a user?" asks what search can do.
func saysWhichOne(tokens []string) bool {
	return slices.ContainsFunc(tokens, func(t string) bool { return definite[t] || isNumber(t) })
}

// pluralWords are the words said in the plural, as searchTokens gives them.
func pluralWords(query string) map[string]bool {
	out := map[string]bool{}
	fields := rawWords(query)
	for i, f := range fields {
		w := stemWord(f)
		if w == f {
			continue
		}
		out[w] = true
		if i > 0 { // "sub ids"
			out[searchCompounds[[2]string{stemWord(fields[i-1]), w}]] = true
		}
	}
	return out
}

func (o order) closes(i int) bool {
	return slices.Contains(afterAny(o.words, i, o.closings), len(o.words))
}

// reads reports whether the request, from i on, is what the form says.
func (o order) reads(f formWords, i int) bool {
	for _, v := range f.verbs {
		if o.plural[v[0]] { // "stops the agent" tells
			continue
		}
		if startsWith(o.words[i:], v) && o.readsThing(i+len(v), f.things, f.extras, nil) {
			return true
		}
		// "turn the sync off", "turn the agent back on"
		if len(v) > 1 && particles[v[1]] && startsWith(o.words[i:], v[:1]) && o.readsThing(i+1, f.things, f.extras, v[1:]) {
			return true
		}
	}
	return false
}

// readsThing reads one of the things from i on, and the rest of the request.
// Particles are those still to come.
func (o order) readsThing(i int, things, extras [][]string, particles []string) bool {
	for saysWhich := false; i < len(o.words); i++ {
		for _, thing := range things {
			if saysWhich && wantsAllOfIt(thing) { // "the wrong data of customer 7"
				continue
			}
			if end := o.afterThing(i, thing); end >= 0 && o.readsRest(end, thing, extras, particles) {
				return true
			}
		}
		switch t := o.words[i]; {
		case t == "old" && o.path == "click delete" && (o.plural["click"] || o.plural["visit"]):
			return false // "my old clicks" may be all before a day
		case t == "duplicate" && (o.path == "ltv customer erase" || o.path == "ltv company delete"):
			return false // that is a merge
		case which[t] && !actsOnAll[o.path]:
			saysWhich = true
		case o.isArticle(t):
		default:
			n := afterExtra(o.words, i, extras)
			if n == i {
				return false
			}
			i = n - 1
		}
	}
	return false
}

// isArticle reports whether a word before the thing says nothing about it. An
// agent, or this one, is not all of them.
func (o order) isArticle(w string) bool {
	switch {
	case onTheInstall[o.path]:
		return w == "the"
	case actsOnAll[o.path]:
		return articlesOfAll[w]
	case o.path == "ltv company delete" && (w == "my" || w == "our"):
		return false // that may be their own account
	}
	return articles[w]
}

func allOfIt(w string) bool { return strings.HasSuffix(w, "+") || strings.HasSuffix(w, "!") }

// wantsAllOfIt reports whether a thing is all there is of something: "old" and
// "test" before it make it less.
func wantsAllOfIt(thing []string) bool {
	return allOfIt(thing[0]) || strings.HasSuffix(thing[len(thing)-1], "!")
}

// afterExtra is where the longest extra at i ends, i when there is none.
func afterExtra(tokens []string, i int, extras [][]string) int {
	end := i
	for _, e := range extras {
		if startsWith(tokens[i:], e) {
			end = max(end, i+len(e))
		}
	}
	return end
}

// mayHaveIDs reports whether ids may follow a thing: those of a command that
// acts on all there is can only say of what ("the rules of rotator 3").
func (o order) mayHaveIDs(thing []string) bool {
	if last := thing[len(thing)-1]; last == "@" || allOfIt(last) {
		return false
	}
	if !actsOnAll[o.path] {
		return true
	}
	for _, w := range thing[1:] {
		if prepositions[w] {
			return true
		}
	}
	return false
}

func endsInADay(thing []string) bool { return thing[len(thing)-1] == "@" }

var (
	daySpans = wordSet("day week month year")
	months   = strings.Fields("january february march april may june july august september october november december")

	// searchClock is the time a day is compared with.
	searchClock = time.Now
	isoDate     = regexp.MustCompile(`\b\d{4}-\d{2}-\d{2}\b`)
)

// datesInWords says a date as "march 5 2026", and leaves one that is no date.
func datesInWords(text string) string {
	return isoDate.ReplaceAllStringFunc(text, func(date string) string {
		day, err := time.Parse(time.DateOnly, date)
		if err != nil {
			return date
		}
		return strings.ToLower(day.Format("January 2 2006"))
	})
}

// afterDay is where a day in the past ends, -1 when none stands at i: "today",
// "last week", "90 days ago", "march 5, 2026", "the start of this month". No
// weekday, no end of a month and no day to come is one: "before Friday" may be
// when to do it. After "older than" a span needs no "ago".
func afterDay(tokens []string, i int, older bool) int {
	word := func(j int) string {
		if j < len(tokens) {
			return tokens[j]
		}
		return ""
	}
	number := func(j int) int {
		n, err := strconv.Atoi(word(j))
		if err != nil {
			return 0
		}
		return n
	}
	aSpan := false // "a year"
	skipArticles := func() {
		for ; articles[word(i)]; i++ {
			aSpan = word(i) == "a"
		}
	}
	skipArticles()
	if (word(i) == "start" || word(i) == "beginning") && word(i+1) == "of" {
		i += 2
		skipArticles()
	}
	last := word(i) == "last"
	if last {
		i++
	}
	now := searchClock()
	switch n := number(i); {
	case !last && (word(i) == "today" || word(i) == "yesterday"):
		return i + 1
	case n > 0 && daySpans[word(i+1)]:
		if i += 2; word(i) == "ago" {
			return i + 1
		}
		if older || last {
			return i
		}
	case daySpans[word(i)]:
		if i++; word(i) == "ago" {
			return i + 1
		}
		if older || !aSpan {
			return i
		}
	case !last && n >= 1990 && n <= now.Year() && !slices.Contains(months, word(i+1)):
		return i + 1
	default:
		day := 1
		if n > 31 {
			return -1
		}
		if n > 0 { // "5 march"
			day = n
			i++
		}
		month := slices.Index(months, word(i)) + 1
		if month == 0 {
			return -1
		}
		i++
		if d := number(i); n == 0 && d > 0 && d <= 31 {
			day = d
			i++
		}
		year := now.Year()
		if word(i) == clauseBreak && number(i+1) >= 1990 {
			i++
		}
		if y := number(i); y >= 1990 {
			year = y
			i++
		} else if last {
			return i
		} else if next := time.Date(year+1, time.Month(month), day, 0, 0, 0, 0, now.Location()); next.Sub(now) < 90*24*time.Hour {
			return -1 // "before january" said in december
		}
		if time.Date(year, time.Month(month), day, 0, 0, 0, 0, now.Location()).Before(now) {
			return i
		}
	}
	return -1
}

// afterThing is where a thing read from i ends, -1 when it does not stand
// there.
func (o order) afterThing(i int, thing []string) int {
	for n, w := range thing {
		ids := afterIDs(o.words, i)
		switch {
		case w == "#":
			if ids == i {
				return -1
			}
			i = ids
			continue
		case w == "@":
			return afterDay(o.words, i, thing[n-1] == "than")
		case w == "s":
			if ids < len(o.words) && o.words[ids] == "s" {
				i = ids + 1
			}
			continue
		// No thing starts with one. "The click data 2024 before march" is of one year.
		case prepositions[w] && !allOfIt(thing[n-1]) && !endsInADay(thing):
			i = ids
		}
		for n > 0 && prepositions[thing[n-1]] && i < len(o.words) && articles[o.words[i]] {
			i++
		}
		word := strings.TrimRight(w, "+!")
		if i >= len(o.words) || o.words[i] != word || strings.HasSuffix(w, "+") && !o.plural[word] {
			return -1
		}
		i++
	}
	return i
}

// afterIDs is where the ids that say which one end: "4", "id 4, 5 and 6".
func afterIDs(tokens []string, i int) int {
	for j := i; ; {
		if startsWith(tokens[j:], []string{"with", "id"}) {
			j++
		}
		for j < len(tokens) && idWords[tokens[j]] {
			j++
		}
		if j == len(tokens) || !isNumber(tokens[j]) {
			return i
		}
		i, j = j+1, j+1
		for _, between := range []string{clauseBreak, "and"} {
			if startsWith(tokens[j:], []string{between}) {
				j++
			}
		}
	}
}

// unfinished are the extras an order cannot end with: "merge customer 7 into".
var unfinished = wordSet("to into with that are the")

// readsRest reports whether what follows a thing is ids, extras and a closing.
// One that ends in "from" says nothing without them.
func (o order) readsRest(i int, thing []string, extras [][]string, particles []string) bool {
	start, from := i, thing[len(thing)-1] == "from"
	ids := o.mayHaveIDs(thing) && (!from || len(extras) == 0) // "from claude", or "from 192.0.2.17"
	if from && ids && (i >= len(o.words) || o.words[i] != "0") {
		return false // "clicks from 2025"
	}
	last := ""
	for {
		if ids {
			i = afterIDs(o.words, i)
		}
		if len(particles) > 0 && startsWith(o.words[i:], particles) {
			particles, i = nil, i+len(particles)
			continue
		}
		end := afterExtra(o.words, i, extras)
		if end == i || slices.Contains(o.words[start:i], o.words[i]) {
			break
		}
		last = o.words[end-1]
		if i = end; i < len(o.words) && isNumber(o.words[i]) && !daySpans[last] && last != "again" { // "to 30 days", "into company 9"
			i, last = i+1, ""
		}
	}
	if len(particles) > 0 || i == start && from || unfinished[last] {
		return false
	}
	return o.closes(i)
}

// notInANameWords are no name after "called".
var notInANameWords = wordSet("when whenever once after before until unless while whether because except besides beside other than only later soon next last " +
	"tonight tomorrow today yesterday pending failed was maybe every each any all both either none nothing anything everything something whatever whichever " +
	"anyone everyone another else rest some like same recently nevermind monday tuesday wednesday thursday friday saturday sunday above below earlier previously wrongly back twice off out here there again")

// An order among other tasks is held to the same rule, over the whole request:
// the part is an order for its command, and every other part is understood to
// the last word too, as an order or as a plain task that names a thing. "Check
// with Ana first, then delete tracker 9" and "show who can edit campaigns and
// delete tracker 9" each hold a word with no place in either, and "show me
// first, then delete tracker 9" names nothing to show.

const (
	// taskVerbs open a plain task. None asks a person for something, as
	// "send", "ask" and "review" do. Get does so too ("get approval"), and what
	// a check finds may decide the rest, so those want a known command.
	taskVerbs = "show|list|view|see|display|print|read|find|inspect|count|rank|sort|compare|export|download|break down|" +
		"create|add|new|update|edit|change|set|rename|clone|copy|duplicate|import|upload|record|connect|archive"
	knownVerbs = "get|check"
)

var (
	partVerbs   = tokenLists(taskVerbs + "|" + pauseOrder) // "stop that" may mean the order
	orderVerbs  = tokenLists(strings.Join([]string{deleteOrder, rotateOrder, mergeOrder, "apply|publish|activate|resume"}, "|"))
	lookupVerbs = tokenLists(knownVerbs)

	// partWords are the words a plain task may say of its things, beside their
	// names: which ones, by what, and over what time. None sets a condition,
	// and none names a thing.
	partWords = wordSet("the my our a an this that these those it its their them one single all both every each any id number and of for by from in on per between " +
		"me us please pls thanks thank you now p202 prosper202 " +
		"active paused live new recent top best worst losing winning draft archived failed staged pending old unused duplicate wrong broken bad dead expired stale " +
		"next list data plan " +
		"today yesterday last previous day week month year hour " + strings.Join(months, " "))
	// What "to" may stand before: the state a thing is set to, the end of a
	// period, whom it is shown to. Most partWords are verbs there: a delete after
	// "create a plan to list the trackers" is in the plan.
	stateWords = wordSet("active paused live draft archived failed staged pending expired")
	untilWords = wordSet("me us p202 prosper202 now today yesterday day week month year " + strings.Join(months, " "))
	afterNoun  = wordSet("for by in on per from of between to please pls thanks thank now first")
	doesThat   = regexp.MustCompile(`(?i)\bthat\s+[a-z]*[^\Wsu]s\b`) // "a rule that changes campaign 42"

	// detailWords are what a record has. "The name" is of nothing yet.
	detailWords = wordSet("number result status name url detail profile note code rule token secret script")
	// reportWords are what a report is of, or by, and whose ads it covers. "Show
	// me the report first" may still ask for a look at what comes next.
	reportWords = wordSet("chatgpt openai google report summary total stat statistic performance history log error queue journey cohort breakdown " +
		"roi roas epc cpc cpa cpm ctr mrr arr ltv payout profit income margin currency " +
		"country region city browser device os platform isp carrier keyword referrer language winner loser")

	// thingWords are the words the commands' things go by, without those that
	// say less alone: "get a review" is no review plan, "an update" no change.
	thingWords = sync.OnceValue(func() map[string]bool {
		out := map[string]bool{}
		for path := range commandEffects {
			group := strings.TrimPrefix(path[:strings.LastIndexByte(path, ' ')], "p202")
			for _, w := range searchTokens(group + " " + thingNames[strings.TrimSpace(group)]) {
				out[w] = true
			}
		}
		for _, w := range strings.Fields("staged pending review plan next list update edit data prosper202 chatgpt openai google export") {
			delete(out, w)
		}
		return out
	})

	// peopleWords are records too, but "update the customer first" and "show the
	// user change 7" name whom to tell.
	peopleWords = wordSet("user member teammate customer company lead agent ai bot robot assistant claude codex cursor")
	helperNames = wordSet("claude codex cursor") // "connect claude" is a task, "show claude" none
	peopleNamed = regexp.MustCompile(`(?i)\b(?:users|members|teammates|customers|companies|leads|agents|bots|robots|assistants)\b`)
	peopleParts = wordSet("role api apikey field pref preference") // of a command's name: "user role"
	oneWords    = wordSet("a an one single")
	makeOrList  = wordSet("create add new import list count") // "add user" tells nobody
	aboutWords  = wordSet("on of for in about")
	tellVerbs   = wordSet("update edit change set rename copy clone duplicate connect record")

	partIDs   = []*regexp.Regexp{emailID, addressID, chatgptID, stagedID}
	partValue = regexp.MustCompile(`^\$?\d+(?:\.\d+)?%?$`)
)

// partPlace is what the other parts of a request say about one.
type partPlace struct {
	known   bool     // search is sure of its command
	follows bool     // that command's things are what a part before it found
	second  bool     // a part stands before it
	late    bool     // an order does
	kinds   []string // what the orders act on
}

// isPlainTask reports whether every word of a part is understood and it names a
// thing.
func isPlainTask(part string, place partPlace) bool {
	if text, named := namesAsIDs(part); named {
		part = text
	}
	for _, id := range partIDs {
		part = id.ReplaceAllString(part, "0")
	}
	fields := strings.Fields(datesInWords(part))
	for i, f := range fields {
		if f = strings.TrimRight(f, ".!"); partValue.MatchString(f) || selectionDate.MatchString(f) || shortDate.MatchString(f) {
			fields[i] = "0"
		}
	}
	part = strings.Join(fields, " ")
	if !onlyPlainSigns(part) || doesThat.MatchString(part) {
		return false
	}
	words, people := requestWords(part), peopleNamed.MatchString(part)
	for _, i := range afterAny(words, 0, openings) {
		starts := []int{i}
		for _, p := range append(append([][]string{}, askingOpenings...), askingTheTool...) {
			if startsWith(words[i:], p) {
				starts = append(starts, afterAny(words, i+len(p), openings)...)
			}
		}
		for _, start := range starts {
			for _, v := range partVerbs {
				if startsWith(words[start:], v) && namesThings(v[0], words[start+len(v):], people, place) {
					return true
				}
			}
			for _, v := range orderVerbs {
				after := place
				after.follows = place.second // "apply the first one and discard it"
				if startsWith(words[start:], v) && namesThings(v[0], words[start+len(v):], people, after) {
					return true
				}
			}
			for _, v := range lookupVerbs {
				if place.known && startsWith(words[start:], v) && namesThings(v[0], words[start+len(v):], people, place) {
					return true
				}
			}
		}
	}
	return false
}

// namesThings reports whether the words after a plain task's verb are all
// understood and name a thing. People is that they speak of several people.
func namesThings(verb string, words []string, people bool, place partPlace) bool {
	at := func(i int) string {
		if i < 0 || i >= len(words) {
			return ""
		}
		return words[i]
	}
	thing := func(i int) bool {
		return thingWords()[at(i)] || at(i) == "review" && at(i+1) == "plan" || at(i) == "plan" && at(i-1) == "review"
	}
	number := func(i int) bool { return at(i) != "" && isNumber(at(i)) }
	ends := func(i int) bool { return at(i) == "" || at(i) == clauseBreak || afterNoun[at(i)] }
	// person reports whether a word for a person names a record, not whom to
	// tell, and whether it is any one of them: "show a user".
	person := func(i int) (understood, any bool) {
		after := i + 1
		for at(after) == "with" || idWords[at(after)] {
			after++
		}
		record := number(after) // "user 3", "user id 3", "user with id 3"
		if after++; !record {
			after = i + 1
		}
		then := at(after)
		if articles[then] || number(after) || thing(after) && !peopleParts[then] && !reportWords[then] {
			return false, false // "show the user change 7"
		}
		if tellVerbs[verb] && aboutWords[then] {
			return false, false // "update user 3 on change 7"
		}
		if record || thing(after) || reportWords[then] || detailWords[then] || selectionPosition(at(i-1)) {
			return true, false
		}
		if helperNames[words[i]] {
			return verb == "connect", false
		}
		any = !people && !makeOrList[verb]
		// "update the customer", "show the user"
		told := tellVerbs[verb] || (!people || verb == "add") && definite[at(i-1)] || any && !oneWords[at(i-1)]
		return !told, any
	}
	var named, somebody, anyone, points, report, first bool
	for i, w := range words {
		next := at(i + 1)
		value := w == "to" && (number(i+1) || next == "last" || next == "previous" || (tellVerbs[verb] && stateWords[next] || untilWords[next]) && ends(i+2) || untilWords[next] && number(i+2)) ||
			w == "with" && idWords[next]
		switch {
		case w == "every" && wordSet("hour day week month year")[next]:
			return false // a schedule
		case w == "list" && (at(i-1) == "that" || !ends(i+1) && !reportWords[next] && !detailWords[next]), w == "that" && next == "change" && !ends(i+2):
			return false // a task inside this one: "a script that lists trackers"
		case peopleWords[w]:
			understood, any := person(i)
			if !understood {
				return false
			}
			anyone = anyone || any
			somebody = somebody || !named && !slices.Contains(words[:i], "me") && !slices.Contains(words[:i], "us")
			named = true
		case w == "change" && definite[at(i-1)] && !number(i+1) && verb != "list" && !slices.Contains(place.kinds, w):
			// what the order does: "show me the change"
		case thing(i):
			named = true
		case reportWords[w]:
			report = true
		case (w == "me" || w == "us") && aboutWords[next]:
			return false // "update me on tracker 9"
		case selectionPosition(w) && !articles[at(i-1)] && at(i-1) != "most" && (next == "" || partWords[next] && next != "one" && !number(i+1)):
			first = first || w == "first" || w == "1st" // an order in time, not one of a list
		case w == "it" && (thing(i+1) || reportWords[next] || detailWords[next]): // "its clicks"
		case w == "it" || w == "them" || backPointers[w] && w != "one" && !thing(i+1) && !reportWords[next] && !partWords[next]:
			if !place.follows {
				return false // what it points at is not known
			}
			points = true
		case !value && !partWords[w] && !detailWords[w] && !isNumber(w) && !selectionPosition(w) && !quantityWords[w]:
			return false
		default:
			points = points || w == "one" || selectionPosition(w)
		}
	}
	if !first {
		return named || report || points && place.follows
	}
	// "Show me first" and "show the users first" ask to see what comes next, and
	// "list its clicks first" after an order asks for it before that.
	return named && !place.late && !anyone && verb != "check" && (!somebody || makeOrList[verb] ||
		slices.ContainsFunc(place.kinds, func(k string) bool { return peopleWords[k] }))
}

// partOrders reports whether a part of a request is an order for the command.
// "It", "that one" and "the first of them" stand for the thing an earlier part
// found, once the caller has found there is one.
func partOrders(part, path string, commands map[string]*commandInfo) bool {
	if orderedCommand(part, commands) == path {
		return true
	}
	forms := orderForms[strings.TrimPrefix(path, "p202 ")]
	if len(forms) == 0 || !onlyPlainSigns(part) {
		return false
	}
	things := strings.Split(forms[0].things, "|")
	thing := things[max(0, slices.IndexFunc(things, func(t string) bool { return !strings.ContainsAny(t, "#@+!") }))]
	words := positionWords(rawWords(part))
	// A resource goes by its own short name too: "field" for a custom field.
	name := searchTokens(thing)
	if i := slices.IndexFunc(words, func(w string) bool { return stemWord(w) == name[len(name)-1] }); i > 0 && stemWord(words[i-1]) != name[0] {
		words = slices.Replace(words, i, i+1, strings.Fields(thing)...)
		if orderedCommand(strings.Join(words, " "), commands) == path {
			return true
		}
	}
	for i := 0; i < len(words); i++ {
		end, points := i, false
		for ; end < len(words); end++ {
			w := words[end]
			points = points || backPointers[stemWord(w)] || selectionPosition(stemWord(w))
			if !backPointers[stemWord(w)] && !selectionPosition(stemWord(w)) && !articles[stemWord(w)] && (w != "of" || end == i) {
				break
			}
		}
		if !points {
			i = max(i, end-1)
			continue
		}
		before, after := strings.Join(words[:i], " "), strings.Join(words[end:], " ")
		return orderedCommand(before+" the "+after, commands) == path || orderedCommand(before+" the "+thing+" "+after, commands) == path
	}
	return false
}

// speaksOfDeleted reports whether a part speaks of what an order before it
// deletes. "Delete tracker 9, show me tracker 9" can't be done in that order.
func speaksOfDeleted(part, order, path string) bool {
	words, gone := rawWords(part), rawWords(order)
	if i := slices.Index(gone, "into"); i >= 0 {
		gone = gone[:i] // what customers are merged into stays
	}
	group := strings.TrimPrefix(path[:strings.LastIndexByte(path, ' ')], "p202 ")
	gone = append(gone, strings.Fields(thingNames[group])...)
	for i, w := range words {
		if w == "its" || w == "their" {
			return true
		}
		if i == 0 {
			continue
		}
		if k := slices.Index(gone, w); k > 0 && isNumber(w) && gone[k-1] == words[i-1] {
			return true
		}
		end := i
		for end < len(words) && !isNumber(words[end]) && slices.Contains(gone, words[end]) {
			end++
		}
		if definite[stemWord(words[i-1])] && end > i && (end == len(words) || !thingWords()[stemWord(words[end])]) {
			return true // "the tracker"
		}
	}
	return false
}

// ordersAmong reports for each part whether it is an order for its command
// (paths, "" for a part without one) in a request understood throughout.
// Found are the commands search is sure of, "" for a part without one.
func ordersAmong(query string, parts, paths, found []string, commands map[string]*commandInfo) []bool {
	orders, unread := make([]bool, len(parts)), 0
	var kinds []string
	for _, p := range paths {
		if words := searchTokens(p); len(words) > 1 {
			kinds = append(kinds, words[len(words)-2])
		}
	}
	for i, part := range parts {
		orders[i] = paths[i] != "" && found[i] != "" && partOrders(part, paths[i], commands)
		follows := found[i] != "" && slices.ContainsFunc(found[:i], func(p string) bool { return p != "" && commandGroup(p) == commandGroup(found[i]) })
		if !orders[i] && !isPlainTask(part, partPlace{found[i] != "", follows, i > 0, slices.Contains(orders[:i], true), kinds}) {
			unread++
		}
		for j := range parts[:i] {
			if orders[j] && !orders[i] && (deletes(paths[j]) || strings.HasSuffix(paths[j], " merge")) && speaksOfDeleted(part, parts[j], paths[j]) {
				unread++
			}
		}
	}
	// A part with nothing to search for is left out of the parts: "if you can".
	for _, p := range splitTaskClauses(query) {
		if words := requestWords(p); len(meaningfulTokens(p)) == 0 && !slices.Contains(afterAny(words, 0, append(append([][]string{}, openings...), closings...)), len(words)) {
			unread++
		}
	}
	for i := range orders {
		orders[i] = orders[i] && unread == 0
	}
	return orders
}
