package cmd

import (
	"slices"
	"strings"
)

// Record names come from the CLI. Keep compound names intact ("text ad",
// "user role") and include children which can also be named on their own
// ("role" in "roles assigned to user 5"). A name alone is never an order.
var relationshipNouns = func() map[string]bool {
	names := map[string]bool{
		"rule": true, "redirector": true, "key": true, "api key": true,
		"user api key": true, "click filter": true, "link": true, "subid": true,
		"filter": true, "ad group": true, "visit": true, "sale": true, "staged change": true,
		"subscription": true,
	}
	for _, row := range commandEffectTable {
		if !slices.ContainsFunc(strings.Fields(row.destructive), func(s string) bool {
			return s == "delete" || s == "remove" || s == "erase"
		}) {
			continue
		}
		words := strings.Fields(row.parent)
		for i := range words {
			name := rawWords(strings.Join(words[i:], " "))
			name[len(name)-1] = recordNoun(name[len(name)-1])
			names[strings.Join(name, " ")] = true
		}
	}
	return names
}()

func recordNoun(s string) string {
	if s == "alias" || s == "aliases" {
		return "alias"
	}
	return stemWord(s)
}

// nextRecord finds the longest name at the first position where one starts.
// Words between two such names describe the relationship, not a new target.
func nextRecord(words []string) (string, int, int) {
	for i, w := range words {
		if w == "not" || w == "and" || w == "or" {
			break
		}
		for end := min(i+4, len(words)); end > i; end-- {
			name := strings.Join(words[i:end], " ")
			if relationshipNouns[name] {
				return name, i, end
			}
		}
	}
	return "", 0, 0
}

// Resolve a relationship by the two named resources, independent of the
// wording joining them. In "webhooks belonging to customer 3" the target
// comes first. In "customer 3's webhooks" the owner comes first. Neither
// form identifies a webhook by the owner ID.
func relatedAction(words []string, ask searchAsk) string {
	nouns := make([]string, len(words))
	for i, w := range words {
		nouns[i] = recordNoun(w)
	}
	child, first, end := nextRecord(nouns)
	if child == "" {
		return ""
	}
	owner, start, _ := nextRecord(nouns[end:])
	between := nouns[end : end+start]
	if (len(between) == 1 && recordID.MatchString(between[0])) ||
		slices.Contains(between, "s") {
		child, owner = owner, child
	}
	// A rotator can send traffic to a campaign or page by default or
	// through a routing rule. Inspect it before changing either route.
	if ask.deletion() && (child == "campaign" || child == "landing page") &&
		(owner == "rotator" || owner == "redirector" || owner == "rule") && slices.Contains(between, "from") {
		return "p202 rotator get"
	}
	// "Remove user 5 from role 2" requests detachment. When the
	// relationship has no detach operation, offer inspection only.
	if ask.verb == "remove" && slices.Contains(between, "from") {
		switch child + "/" + owner {
		case "user/role":
			return "p202 user role remove"
		case "customer/webhook":
			return "p202 ltv webhooks list"
		case "rotator/rule":
			return "p202 rotator get"
		case "app/encoding":
			return "p202 app encoding list"
		}
	}
	if ask.verb == "revoke" {
		// A key account may have a role. Revoking that role does not
		// remove a key, a user, or the account.
		switch child {
		case "user role", "role":
			return "p202 user role remove"
		case "api key", "key", "apikey", "user api key", "user apikey":
			if ask.words["user"] {
				return "p202 user apikey delete"
			}
		}
		return ""
	}
	if ask.deletion() {
		switch child {
		case "visit":
			child = "click"
		case "sale":
			child = "conversion"
		}
		if owner == "" && end+1 < len(words) && recordID.MatchString(words[end]) && words[end+1] == "s" {
			// Erasing a customer's data names the customer. More
			// specific possessions still belong to the child lookup.
			if child == "customer" && ask.verb == "erase" {
				switch strings.Join(words[end+2:], " ") {
				case "data", "personal data":
					return "p202 ltv customer erase"
				}
			}
			return inspectRecord(child)
		}
		if unknownCollection(words, nouns, first, end, len(between)) {
			return inspectRecord(child)
		}
	}
	if owner == "" {
		return ""
	}
	if slices.Contains(between, "no") || slices.Contains(between, "without") {
		return singleActionTarget("", child, ask)
	}
	if child == "goal" && owner == "campaign" && ask.deletion() {
		return "p202 goal campaign remove"
	}
	// An external subscription ID (e.g. sub_123) is not a record number.
	// The request can still identify the upsert without selecting a record.
	if child == "subscription" && owner == "customer" && ask.verb == "update" {
		return "p202 ltv subscription upsert"
	}
	if child == "api key" {
		child = "apikey"
	}
	if path := childAction(child, strings.Fields(owner), ask); path != "" {
		return path
	}
	if path := singleActionTarget("", child, ask); path != "" {
		return path
	}
	// There is no general write on these groups. Inspect the records
	// rather than substituting an operation on their parent.
	switch child {
	case "link":
		return "p202 tracker list"
	case "ad group":
		return "p202 ad-campaign list"
	case "click filter", "filter":
		return "p202 click-filter list"
	}
	return ""
}

// A plural collection outside the catalog can precede the owner ("notes
// tied to customer 3") or modify a record name ("conversion labels").
// Neither identifies the record to delete.
func unknownCollection(words, nouns []string, first, end, gap int) bool {
	if gap > 1 && words[end] != nouns[end] && words[end] != "ids" {
		return true
	}
	if first < 2 || end == len(words) || !recordID.MatchString(words[end]) {
		return false
	}
	for i, w := range words[:first-1] {
		if w == nouns[i] || intentFillers[nouns[i]] || intentAsking[nouns[i]] || selectionPosition(w) {
			continue
		}
		if w != "ids" && w != "this" && w != "us" {
			return true
		}
	}
	return false
}

// Some list commands may repair public IDs. Use the catalog if there
// is no strictly read-only inspection of the named record.
func inspectRecord(name string) string {
	if path := collectionPath(strings.Fields(name)); effectOf(path) == effectRead {
		return path
	}
	return "p202 commands"
}

// A qualified rule name refers to the rule. In "rotator 3 rule 4"
// the number separates two records instead.
func nextFieldRecord(words []string) (string, int, int) {
	name, start, end := nextRecord(words)
	if (name == "rotator" || name == "redirector") && end < len(words) && words[end] == "rule" {
		return "rule", start, end + 1
	}
	return name, start, end
}

// An update can assign a reference to a different record. In "update
// tracker 4 campaign to 7" the campaign is a field, not the object being
// changed. Require a singular field that the owner's update command accepts.
func fieldUpdate(tree commandTree, words []string, ask searchAsk) string {
	if ask.intent != intentChange || !valueVerbs[ask.verb] {
		return ""
	}
	nouns := make([]string, len(words))
	for i, w := range words {
		if w == "all" || w == "every" || w == "not" || w == "never" || quantityWords[w] {
			return ""
		}
		nouns[i] = recordNoun(w)
		switch nouns[i] {
		case "category":
			nouns[i] = "aff network"
		case "url":
			nouns[i] = "link"
		}
	}
	first, _, end := nextFieldRecord(nouns)
	second, start, stop := nextFieldRecord(nouns[end:])
	if first == "" || second == "" {
		return ""
	}
	start += end
	stop += end
	if recordNoun(words[end-1]) != words[end-1] || recordNoun(words[stop-1]) != words[stop-1] {
		return ""
	}
	owner, field := first, second
	between := nouns[end:start]
	if len(between) > 0 && between[0] == "id" {
		between = between[1:]
	}
	if stop < len(words) && words[stop] == "id" {
		stop++
	}
	secondID := stop < len(words) && recordID.MatchString(words[stop])
	switch {
	case ask.verb == "set" && len(between) == 2 && recordID.MatchString(between[0]) && between[1] == "for" && secondID:
		owner, field = second, first
	case len(between) > 0 && recordID.MatchString(between[0]):
		for _, w := range between[1:] {
			if w != "s" && w != "the" && w != "default" {
				return ""
			}
		}
	case len(between) > 0 && (between[0] == "of" || between[0] == "on" || between[0] == "for") && secondID:
		owner, field = second, first
	default:
		return ""
	}
	// These relationships are written outside the owner's generic update.
	// A rule holds its destinations together in --redirects-json.
	switch owner + "/" + field {
	case "rotator/rule", "redirector/rule", "rule/campaign", "rule/landing page", "rule/link":
		return "p202 rotator rule-update"
	case "goal/campaign":
		return "p202 goal campaign set"
	case "subscription/customer":
		return "p202 ltv subscription upsert"
	}
	if field == "click" && stop < len(words) && (words[stop] == "cpc" || words[stop] == "cpa") {
		field += "-" + words[stop]
	}
	ask.verb = "update"
	path := singleActionTarget("", owner, ask)
	field = strings.ReplaceAll(field, " ", "-")
	for _, doc := range tree.Commands {
		if doc.Path != path {
			continue
		}
		for _, flag := range doc.Flags {
			name := "-" + flag.Name
			if flag.Name == field || strings.HasSuffix(name, "-"+field+"-id") || (field == "link" && strings.HasSuffix(name, "-url")) ||
				(field == "app" && flag.Name == "app-registration-id") ||
				(field == "campaign" && flag.Name == "default-campaign") ||
				(field == "landing-page" && flag.Name == "default-lp") {
				return path
			}
		}
	}
	return ""
}

// An assignment has one owner and one value. Scan the complete clause
// before discarding punctuation. A trailing "please" cannot hide a bad
// value, and commas and conjunctions can all introduce another number.
func singleFieldValue(clause string) bool {
	words := strings.Fields(selectionPunctuation.Replace(strings.ToLower(clause)))
	// A subscription upsert needs an external ID and an amount. A rule
	// destination identifies neither the rotator nor the whole redirect set.
	// Offer discovery without confirming a write from two numbers alone.
	rule := slices.Contains(words, "rule")
	if slices.Contains(words, "subscription") || rule &&
		(slices.Contains(words, "campaign") || slices.Contains(words, "page") || slices.Contains(words, "landing-page") ||
			slices.Contains(words, "link") || slices.Contains(words, "url")) {
		return false
	}
	remaining := 2
	if len(words) > 1 && words[1] == "its" {
		remaining-- // The previous lookup identified the owner.
	}
	cost := false
	for _, w := range words {
		word := strings.TrimRight(w, "!?.")
		switch {
		case word == "cpc" || word == "cpa":
			cost = true
		case word == "0" && slices.Contains(words, "goal") && slices.Contains(words, "campaign"):
			// A zero campaign can unlink a tracker but cannot share a goal.
			return false
		case recordID.MatchString(word) || word == "0" || (cost && selectionAmount.MatchString(word)):
			remaining--
			if remaining < 0 {
				return false
			}
		case malformedID.MatchString(word):
			return false
		}
	}
	return true
}

// Resolve "its campaign" only after a successful, literal lookup of
// one record. A previous list, ambiguous lookup or unsupported field
// cannot authorize an update.
func fieldAfterLookup(tree commandTree, previous searchStep, clause string, ask searchAsk) string {
	if !previous.GoodMatch || len(previous.Results) == 0 || !strings.HasSuffix(previous.Results[0].Command, " get") {
		return ""
	}
	ref := subjectWords(clause)
	if len(ref) < 5 || ref[0] != "update" || ref[1] != "its" || ref[len(ref)-2] != "to" || !recordID.MatchString(ref[len(ref)-1]) || !singleFieldValue(clause) {
		return ""
	}
	subject := subjectWords(previous.Part)
	if len(subject) < 3 || !recordID.MatchString(subject[len(subject)-1]) {
		return ""
	}
	resource := strings.TrimSuffix(previous.Results[0].Command, " get")
	if strings.Join(subject[1:len(subject)-1], " ") != strings.Join(rawWords(strings.TrimPrefix(resource, "p202 ")), " ") {
		return ""
	}
	words := append([]string{"update"}, subject[1:]...)
	path := fieldUpdate(tree, append(words, ref[2:]...), ask)
	if path != resource+" update" {
		return ""
	}
	return path
}

// setAmountTarget recognizes a complete numeric assignment to an existing
// record. In particular, "set goal 8 value to 2.75" is not an instruction
// to create something else that happens to mention goal values.
func setAmountTarget(query string) string {
	words := withoutPoliteSuffix(strings.Fields(strings.ToLower(query)))
	if len(words) < 5 || words[0] != "set" {
		return ""
	}
	owner, id, field, value := "", "", "", ""
	switch {
	case len(words) == 6 && words[2] == "of":
		field, owner, id, value = words[1], words[3], words[4], words[5]
	case len(words) == 6 && words[4] == "to":
		owner, id, field, value = words[1], words[2], words[3], words[5]
	case len(words) == 5:
		owner, id, value, field = words[1], words[2], words[3], words[4]
	default:
		return ""
	}
	if !recordID.MatchString(strings.TrimSuffix(id, ":")) || (!recordID.MatchString(value) && !selectionAmount.MatchString(value)) {
		return ""
	}
	switch owner + " " + field {
	case "campaign payout":
		return "p202 campaign update"
	case "goal value":
		return "p202 goal update"
	case "tracker cost", "tracker cpc", "tracker cpa":
		return "p202 tracker update"
	}
	return ""
}
