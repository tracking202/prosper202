package cmd

import (
	"encoding/json"
	"testing"
)

// parseDataObjectNumbers reads a summary's numbers as the digits sent, one
// JSON value and nothing after it (documentation/invariants/api.md, API-27):
// a float64 would change an integer past 2^53, and a second value after the
// first would be read as nothing.
func TestParseDataObjectNumbersKeepsTheDigitsSent(t *testing.T) {
	for _, n := range []string{"0", "-1", "9007199254740993", "18446744073709551615", "0.288613861", "1e400", "12.50000"} {
		obj, err := parseDataObjectNumbers([]byte(`{"data":{"n":` + n + `}}`))
		if err != nil {
			t.Fatalf("%s: %v", n, err)
		}
		if got, ok := obj["n"].(json.Number); !ok || got.String() != n {
			t.Errorf("%s read as %#v", n, obj["n"])
		}
	}
	for _, bad := range []string{`{"data":{}} {"data":{}}`, `{"data":{}} x`, `{"data":`, `[1]`, ``} {
		if _, err := parseDataObjectNumbers([]byte(bad)); err == nil {
			t.Errorf("%q was read", bad)
		}
	}
	obj, err := parseDataObjectNumbers([]byte(`{"total_clicks":3}`))
	if err != nil || obj["total_clicks"].(json.Number).String() != "3" {
		t.Errorf("an answer with no data object is the object itself: %v %v", obj, err)
	}
}
