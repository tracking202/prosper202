package cmd

import (
	"net/netip"
	"regexp"
	"strings"
)

// A redirector rule's criterion value, read as the redirects read it
// (Prosper202\Rotator\Criterion in the PHP tree). `rotator test` predicts
// where a visitor goes and `diff` compares two installs' rules, so both read
// a value the way rtr.php and offrtr.php do; tests/fixtures/
// rotator-criterion-values.json holds both trees to the same answers.

// criterionEveryone is the value that matches every visitor, as stored.
const criterionEveryone = "ALL"

// criterionValues is a stored value as the redirects compare it: split on
// commas, each value trimmed, the empty ones dropped.
func criterionValues(stored string) []string {
	values := []string{}
	for _, v := range strings.Split(stored, ",") {
		if v = criterionTrim(v); v != "" {
			values = append(values, v)
		}
	}
	return values
}

// criterionTrim is PHP's trim(), which is what the redirects trim a value
// with: space, tab, newline, carriage return, vertical tab and NUL.
// strings.TrimSpace also takes a form feed and the Unicode spaces (a pasted
// no-break space), which the redirects keep on the value, so `rotator test`
// read "ALL" + no-break space as every visitor where the redirects read no one.
func criterionTrim(value string) string {
	return strings.Trim(value, " \t\n\r\v\x00")
}

// criterionMatchesEveryone is whether a criterion with these values matches
// every visitor: one of them is ALL, in any case, whatever the statement.
func criterionMatchesEveryone(values []string) bool {
	for _, v := range values {
		if strings.EqualFold(criterionTrim(v), criterionEveryone) {
			return true
		}
	}
	return false
}

// criterionNormalize is a value as the writers store it: criterionValues
// joined with ",", every visitor as ALL.
func criterionNormalize(stored string) string {
	values := criterionValues(stored)
	for i, v := range values {
		if criterionMatchesEveryone([]string{v}) {
			values[i] = criterionEveryone
		}
	}
	return strings.Join(values, ",")
}

// criterionCompared is a value as two installs' rules are compared
// (Criterion::compared()): by what the redirects read, so a row stored as
// typed ("us", "Mobile", "2001:DB8::1") and the same rule as the other
// install's writer stores it are one. A country that names its code is its
// code, a device is in lower case, an address is in one spelling; a value
// holding ALL is as criterionNormalize leaves it.
func criterionCompared(criterionType, stored string) string {
	values := criterionValues(stored)
	if criterionMatchesEveryone(values) {
		return criterionNormalize(stored)
	}
	seen := map[string]bool{}
	out := make([]string, 0, len(values))
	for _, v := range values {
		switch criterionType {
		case "country":
			if code, ok := criterionCountryCode(v); ok {
				v = code
			} else if !strings.HasSuffix(v, ")") {
				// A country the redirects match to nobody, in the form a sync
				// sends it (Criterion::synced()): one "?" at its end.
				v = strings.TrimRight(v, "?") + "?"
			}
		case "device":
			v = asciiLower(v)
		case "ip":
			// As the server reads one (FILTER_VALIDATE_IP): no zone.
			if addr, err := netip.ParseAddr(v); err == nil && addr.Zone() == "" {
				v = addr.String()
			}
		}
		if !seen[v] {
			seen[v] = true
			out = append(out, v)
		}
	}
	return strings.Join(out, ",")
}

// asciiLower is PHP's strtolower(): A to Z only, as the redirects compare a device.
func asciiLower(value string) string {
	return strings.Map(func(r rune) rune {
		if r >= 'A' && r <= 'Z' {
			return r + ('a' - 'A')
		}
		return r
	}, value)
}

// criterionCountryPattern is a country value that names a country by its
// code: two letters alone (rows stored before the writers wrote Name(CC)),
// or two letters in the brackets that end it (Criterion::countryCode()).
var criterionCountryPattern = regexp.MustCompile(`^([A-Za-z]{2})$|\(([A-Za-z]{2})\)$`)

// criterionCountryCode is the country a country value names, as its
// upper-case code, and false when it names none that way: "Germany", "DEU",
// "Germany( DE )" and "Germany(DE) x" name no code, and the redirects compare
// such a value with the visitor's whole "Name(CC)", which is always a value
// that names a code, so it never matches.
func criterionCountryCode(value string) (string, bool) {
	m := criterionCountryPattern.FindStringSubmatch(value)
	if m == nil {
		return "", false
	}
	if m[2] != "" {
		return strings.ToUpper(m[2]), true
	}
	return strings.ToUpper(m[1]), true
}

// criterionCountryListed is whether a country criterion's values list a
// visitor whose country code is code (CriterionMatcher::countryListed()).
func criterionCountryListed(values []string, code string) bool {
	for _, v := range values {
		if named, ok := criterionCountryCode(v); ok && named == strings.ToUpper(code) {
			return true
		}
	}
	return false
}

// criterionStatementKnown is whether the redirects read a statement at all:
// any other matches no visitor, unless a value is ALL.
func criterionStatementKnown(statement string) bool {
	return statement == "is" || statement == "is_not"
}
