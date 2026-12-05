package cmd

import (
	"encoding/json"
	"errors"
	"io/fs"
	"net/http"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
)

// An answer AdCopyCheck gave for a 40-character headline and a description
// ending "!!", checked for Google (limits left out).
const adCopyAnswer = `{"data":{"platforms":["google"],"keywords":[],"format":"lines","summary":{"ads":1,"lines":2,"lines_to_fix":2,"lines_to_check":0,"over_hard_limit":1,"cut_off":0,"style_or_policy":1,"style_or_policy_to_fix":1,"ad_problems":2},"fields":[{"platform":"google","field":"headline","name":"RSA headline","limit":30,"hard":true,"counts_double_width_as_2":true,"lines":1,"over":1,"longest":40},{"platform":"google","field":"description","name":"RSA description","limit":90,"hard":true,"counts_double_width_as_2":true,"lines":1,"over":0,"longest":29}],"ads":[{"label":"Your ad","text_ad_id":null,"issues":[{"severity":"fix","code":"fewh","what":"1 headline","why":"A responsive search ad needs at least 3 headlines on Google and Microsoft.","fix":"Add 2 more."},{"severity":"fix","code":"fewd","what":"1 description","why":"A responsive search ad needs at least 2 descriptions.","fix":"Add 1 more."}],"lines":[{"role":"headline","index":1,"text":"Trail Running Shoes For Every Season Now","pin":null,"label_guessed":false,"counts":[{"platform":"google","field":"headline","count":40,"limit":30,"hard":true,"over":10}],"status":"fix","issues":[{"severity":"fix","code":"len","what":"40 characters, over the 30 limit","why":"Google Ads won’t accept it.","fix":"Cut 10 characters.","platforms":["google"]}],"suggested":null,"suggested_still_over":10},{"role":"description","index":1,"text":"Grip that holds on wet rock!!","pin":null,"label_guessed":false,"counts":[{"platform":"google","field":"description","count":29,"limit":90,"hard":true,"over":0}],"status":"fix","issues":[{"severity":"fix","code":"rep","what":"Repeated punctuation “!!”","why":"Google’s rules don’t allow punctuation or symbols repeated in a row.","fix":"Keep one."}],"suggested":"Grip that holds on wet rock!","suggested_still_over":0}]}],"skipped":[],"ads_not_checked":0}}`

func TestTextAdCheckCopyPostsPastedCopyAndPrintsEachLine(t *testing.T) {
	_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, adCopyAnswer })

	stdout, _, err := executeCommand("text-ad", "check-copy", "--copy", "H1: Trail Running Shoes For Every Season Now\nD1: Grip that holds on wet rock!!",
		"--platform", "google", "--keyword", "trail shoes")
	if err != nil {
		t.Fatalf("text-ad check-copy: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "POST" || (*seen)[0].Path != "/api/v3/text-ads/check-copy" {
		t.Fatalf("requests = %+v, want one POST /text-ads/check-copy", *seen)
	}
	want := map[string]interface{}{
		"copy":      "H1: Trail Running Shoes For Every Season Now\nD1: Grip that holds on wet rock!!",
		"platforms": []interface{}{"google"},
		"keywords":  []interface{}{"trail shoes"},
	}
	if !reflect.DeepEqual((*seen)[0].Body, want) {
		t.Errorf("body = %#v, want %#v", (*seen)[0].Body, want)
	}
	for _, line := range []string{
		"1 ads, 2 lines: 2 to fix, 0 to check (1 over a hard limit, 0 cut off), 2 ad problems",
		"fix len: 40 characters, over the 30 limit. Cut 10 characters.",
		"fix   headline 1       40/30     Trail Running Shoes For Every Season Now",
		"suggested: Grip that holds on wet rock!",
	} {
		if !strings.Contains(stdout, line) {
			t.Errorf("output lacks %q:\n%s", line, stdout)
		}
	}
}

func TestTextAdCheckCopySendsSavedAdsAndTheRawAnswerUnderJSON(t *testing.T) {
	cases := map[string]struct {
		args []string
		body map[string]interface{}
	}{
		"ids": {[]string{"--text-ad-id", "4,9", "--text-ad-id", "12"}, map[string]interface{}{"text_ad_ids": []interface{}{4.0, 9.0, 12.0}}},
		"all": {[]string{"--all"}, map[string]interface{}{"all_text_ads": true}},
	}
	for name, c := range cases {
		_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, adCopyAnswer })
		stdout, _, err := executeCommand(append([]string{"text-ad", "check-copy", "--json"}, c.args...)...)
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		if len(*seen) != 1 || !reflect.DeepEqual((*seen)[0].Body, c.body) {
			t.Errorf("%s: requests = %+v, want one with body %v", name, *seen, c.body)
		}
		var got struct {
			Data struct {
				Summary map[string]int `json:"summary"`
			} `json:"data"`
		}
		if err := json.Unmarshal([]byte(stdout), &got); err != nil || got.Data.Summary["lines_to_fix"] != 2 {
			t.Errorf("%s: --json printed %q (%v), want the server's answer", name, stdout, err)
		}
	}
}

func TestTextAdCheckCopyReadsAFile(t *testing.T) {
	_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, adCopyAnswer })
	path := filepath.Join(t.TempDir(), "ads.csv")
	if err := os.WriteFile(path, []byte("Headline 1,Description 1\nTrail shoes,Grip on wet rock\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, _, err := executeCommand("text-ad", "check-copy", "--file", path, "--unlabeled-as", "headline", "--json"); err != nil {
		t.Fatalf("--file: %v", err)
	}
	want := map[string]interface{}{"copy": "Headline 1,Description 1\nTrail shoes,Grip on wet rock\n", "unlabeled_as": "headline"}
	if len(*seen) != 1 || !reflect.DeepEqual((*seen)[0].Body, want) {
		t.Fatalf("requests = %+v, want one with body %v", *seen, want)
	}
}

// What the server would refuse is refused before any request, with a hint
// that names the way out.
func TestTextAdCheckCopyRefusesBadFlagsBeforeAnyRequest(t *testing.T) {
	big := filepath.Join(t.TempDir(), "big.txt")
	if err := os.WriteFile(big, []byte(strings.Repeat("a", adCopyMaxBytes+1)), 0o600); err != nil {
		t.Fatal(err)
	}
	ids := make([]string, adCopyMaxAds+1)
	for i := range ids {
		ids[i] = "1"
	}
	cases := []struct {
		args []string
		msg  string
		hint string
	}{
		{nil, "give the copy to check", "--all"},
		{[]string{"--copy", "H1: x", "--all"}, "not --copy and --all", "--text-ad-id"},
		{[]string{"--copy", "H1: x", "--platform", "facebook"}, "google, microsoft, meta, tiktok, linkedin", "Repeat --platform"},
		{[]string{"--copy", "H1: x", "--keyword", "a", "--keyword", "b", "--keyword", "c", "--keyword", "d", "--keyword", "e", "--keyword", "f"}, "at most 5", "five at a time"},
		{[]string{"--copy", "H1: x", "--keyword", " "}, "--keyword is empty", "trail shoes"},
		{[]string{"--copy", "H1: x", "--unlabeled-as", "body"}, "auto, headline, description, primary_text", "auto reads"},
		{[]string{"--all", "--unlabeled-as", "headline"}, "pasted copy only", "drop --unlabeled-as"},
		{[]string{"--text-ad-id", "0"}, "", "p202 text-ad list"},
		{[]string{"--text-ad-id", "16777216"}, "1 to 16777215", "p202 text-ad list"},
		{[]string{"--text-ad-id", "4x"}, "", ""},
		{[]string{"--text-ad-id", strings.Join(ids, ",")}, "at most 300", "--all"},
		{[]string{"--file", big}, "over 1000000 bytes", "Split the copy"},
		{[]string{"--file", filepath.Join(t.TempDir(), "missing.csv")}, "reading", "readable"},
	}
	for _, c := range cases {
		_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, adCopyAnswer })
		_, _, err := executeCommand(append([]string{"text-ad", "check-copy"}, c.args...)...)
		if err == nil {
			t.Errorf("%q was accepted", c.args)
			continue
		}
		if code := exitCodeForError(err); code != ExitValidation {
			t.Errorf("%q: exit %d, want %d (%v)", c.args, code, ExitValidation, err)
		}
		if !strings.Contains(err.Error(), c.msg) {
			t.Errorf("%q: error %q lacks %q", c.args, err, c.msg)
		}
		if !strings.Contains(hintFor(err), c.hint) {
			t.Errorf("%q: hint %q lacks %q", c.args, hintFor(err), c.hint)
		}
		if len(*seen) != 0 {
			t.Errorf("%q: %d requests before the refusal", c.args, len(*seen))
		}
	}
}

// A server older than the check answers 404 and says nothing of it among its
// capabilities: the hint says to upgrade, not that the route is mistyped.
func TestTextAdCheckCopyOnAnOlderServerSaysToUpgrade(t *testing.T) {
	newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) {
		return 404, `{"message":"Not found","field_errors":{}}`
	})
	_, _, err := executeCommand("text-ad", "check-copy", "--copy", "H1: x")
	if err == nil {
		t.Fatal("a 404 was accepted")
	}
	if !strings.Contains(hintFor(err), "upgrade Prosper202 to 1.9.81") {
		t.Errorf("hint %q does not say to upgrade", hintFor(err))
	}
}

// A refusal from the server keeps its field errors and its category.
func TestTextAdCheckCopyPassesTheServersRefusalOn(t *testing.T) {
	newSetupServer(t, "\"ad_copy_check\":true,"+setupFeatures, func(r *http.Request) (int, string) {
		return 422, `{"message":"Validation failed","field_errors":{"text_ad_ids":"text ad 4 is not one of yours, or was removed (GET /text-ads lists them)"}}`
	})
	_, _, err := executeCommand("text-ad", "check-copy", "--text-ad-id", "4")
	if err == nil {
		t.Fatal("a 422 was accepted")
	}
	if code := exitCodeForError(err); code != ExitValidation {
		t.Errorf("exit %d, want %d", code, ExitValidation)
	}
	if !strings.Contains(err.Error(), "text ad 4 is not one of yours") {
		t.Errorf("error %q lost the field error", err)
	}
}

// A file that cannot be read is a validation error that still carries the
// reason, so errors.Is sees it through the wrap (CLI error contract, item 2).
func TestTextAdCheckCopyUnreadableFileKeepsTheCause(t *testing.T) {
	newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, adCopyAnswer })
	_, _, err := executeCommand("text-ad", "check-copy", "--file", filepath.Join(t.TempDir(), "missing.csv"))
	if err == nil {
		t.Fatal("a missing file was accepted")
	}
	if !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("error %q does not wrap fs.ErrNotExist", err)
	}
	if code := exitCodeForError(err); code != ExitValidation {
		t.Errorf("exit %d, want %d", code, ExitValidation)
	}
}
