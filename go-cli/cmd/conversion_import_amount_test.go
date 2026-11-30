package cmd

import (
	"encoding/json"
	"os"
	"regexp"
	"testing"
)

// TestImportAmountsReadAsTheServerReadsThem holds parseImportAmount to testdata/amount_vectors.json, the
// amounts RevenueUploadImporter::parseAmount reads and refuses (tests/proofs/money/amount_vectors.php
// writes the file from the PHP reader, and Tests\Conversion\GoAndPhpReadAmountsAlikeTest holds it to that
// reader). The importer compares its reading of a row with the amount the server recorded, so one text
// read as two amounts is a sale reported as a conflict, or a changed sale reported as recorded.
func TestImportAmountsReadAsTheServerReadsThem(t *testing.T) {
	raw, err := os.ReadFile("testdata/amount_vectors.json")
	if err != nil {
		t.Fatal(err)
	}
	var vectors []struct {
		Raw   string `json:"raw"`
		Units *int64 `json:"units"`
	}
	if err := json.Unmarshal(raw, &vectors); err != nil {
		t.Fatal(err)
	}
	if len(vectors) < 400 {
		t.Fatalf("the file holds %d amounts, fewer than it was written with", len(vectors))
	}
	read, refused := 0, 0
	for _, v := range vectors {
		units, canonical, ok := parseImportAmount(v.Raw)
		switch {
		case v.Units == nil && ok:
			t.Errorf("parseImportAmount(%q) = %d (%s); the server refuses it", v.Raw, units, canonical)
		case v.Units != nil && !ok:
			t.Errorf("parseImportAmount(%q) refused; the server reads %d units", v.Raw, *v.Units)
		case v.Units != nil && units != *v.Units:
			t.Errorf("parseImportAmount(%q) = %d units; the server reads %d", v.Raw, units, *v.Units)
		}
		if v.Units == nil {
			refused++
		} else {
			read++
		}
	}
	if read < 300 || refused < 30 {
		t.Fatalf("the file holds %d amounts read and %d refused: both kinds are needed", read, refused)
	}
}

var importCanonicalAmount = regexp.MustCompile(`^-?(0|[1-9][0-9]*)\.[0-9]{2,5}$`)

// FuzzImportAmount: whatever parseImportAmount reads, the text it prints for it reads back as the same
// units, is a plain decimal, and never prints a zero as negative; and every count of units prints as text
// that reads back as itself. The importer prints an amount, sends it, and compares what comes back.
func FuzzImportAmount(f *testing.F) {
	for _, seed := range []string{"0", "-0", "12.5", "$1,234.56", "-0.000005", "0.000004", "999999.99999", "9999999999999.999995",
		"1e5", "", "12,50", "007", " 3 "} {
		f.Add(seed, int64(0))
	}
	f.Add("1", int64(-1))
	f.Add("1", int64(999999999999999999))
	f.Add("1", int64(-99999))
	f.Fuzz(func(t *testing.T, raw string, n int64) {
		// 10^18 units is read (9999999999999.999995 rounds up to it) and prints with a 14th digit, which
		// no reader takes: ten million times past what a conversion row holds, and the server refuses it.
		if units, canonical, ok := parseImportAmount(raw); ok && units > -1000000000000000000 && units < 1000000000000000000 {
			if !importCanonicalAmount.MatchString(canonical) || (units == 0 && canonical != "0.00") {
				t.Fatalf("parseImportAmount(%q) printed %q for %d units", raw, canonical, units)
			}
			again, text, ok := parseImportAmount(canonical)
			if !ok || again != units || text != canonical {
				t.Fatalf("parseImportAmount(%q) = %d (%q), which reads back as %d (%q), %v", raw, units, canonical, again, text, ok)
			}
		}
		if n > -1000000000000000000 && n < 1000000000000000000 {
			units, _, ok := parseImportAmount(formatImportUnits(n))
			if !ok || units != n {
				t.Fatalf("%d units print as %q, which reads back as %d, %v", n, formatImportUnits(n), units, ok)
			}
		}
	})
}
