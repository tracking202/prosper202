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
