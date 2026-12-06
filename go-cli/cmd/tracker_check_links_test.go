package cmd

import (
	"errors"
	"io/fs"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const checkLinksAnswer = `{"data":{"platform":null,"counts":{"break":1,"warn":0,"ok":1},"total":2,"links":[
{"link":"https://lp.example/a?utm_source=google&gclid=Cj0KCQiA","kind":"url","status":"break","platform":"google",
 "issues":[{"severity":"break","code":"fixedclick","text":"Has a fixed gclid (Cj0KCQiA), copied from one click.","fix":"Removed gclid. Google Ads adds a fresh one per click."}],
 "fixed":"https://lp.example/a?utm_source=google","tracker":null},
{"link":"https://t.example/tracking202/redirect/dl.php?t202id=6122&t202kw={keyword}","kind":"url","status":"ok","platform":"google",
 "issues":[],"fixed":null,
 "tracker":{"tracker_id":12,"tracker_id_public":6122,"campaign":"Spring","traffic_source":"Google Ads","traffic_source_account":"Main"}}]}}`

func TestTrackerCheckLinksPostsEveryLinkAndPrintsEachAnswer(t *testing.T) {
	_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, checkLinksAnswer })
	file := filepath.Join(t.TempDir(), "links.txt")
	if err := os.WriteFile(file, []byte("\ufeff# from the ad\n\nhttps://t.example/tracking202/redirect/dl.php?t202id=6122&t202kw={keyword}\n"), 0o600); err != nil {
		t.Fatal(err)
	}

	stdout, _, err := executeCommand("tracker", "check-links", "https://lp.example/a?utm_source=google&gclid=Cj0KCQiA", "--file", file)
	if err != nil {
		t.Fatalf("tracker check-links: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "POST" || (*seen)[0].Path != "/api/v3/trackers/check-links" {
		t.Fatalf("requests = %+v, want one POST /trackers/check-links", *seen)
	}
	links, _ := (*seen)[0].Body["links"].([]interface{})
	if len(links) != 2 || links[0] != "https://lp.example/a?utm_source=google&gclid=Cj0KCQiA" ||
		links[1] != "https://t.example/tracking202/redirect/dl.php?t202id=6122&t202kw={keyword}" {
		t.Errorf("links sent = %#v; want the argument, then the file's one link without its BOM, comment or blank line", (*seen)[0].Body["links"])
	}
	if _, sent := (*seen)[0].Body["platform"]; sent {
		t.Errorf("platform sent without --platform: %#v", (*seen)[0].Body)
	}
	for _, want := range []string{
		"2 link(s): 1 break, 0 warn, 1 ok",
		"1. BREAK  https://lp.example/a?utm_source=google&gclid=Cj0KCQiA",
		"[break] Has a fixed gclid (Cj0KCQiA)",
		"Fix: Removed gclid.",
		"Fixed: https://lp.example/a?utm_source=google",
		"2. OK  https://t.example/",
		"Tracker 12 (t202id=6122): Spring, Google Ads",
	} {
		if !strings.Contains(stdout, want) {
			t.Errorf("output lacks %q:\n%s", want, stdout)
		}
	}
}

func TestTrackerCheckLinksQuietPrintsEachLinkFixed(t *testing.T) {
	_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, checkLinksAnswer })

	stdout, _, err := executeCommand("tracker", "check-links", "--quiet", "--platform", "google",
		"--link", "https://lp.example/a?utm_source=google&gclid=Cj0KCQiA",
		"--link", "https://t.example/tracking202/redirect/dl.php?t202id=6122&t202kw={keyword}")
	if err != nil {
		t.Fatalf("tracker check-links --quiet: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Body["platform"] != "google" {
		t.Fatalf("requests = %+v, want one with platform google", *seen)
	}
	want := "https://lp.example/a?utm_source=google\nhttps://t.example/tracking202/redirect/dl.php?t202id=6122&t202kw={keyword}\n"
	if stdout != want {
		t.Errorf("--quiet printed %q, want %q", stdout, want)
	}
}

// A link that still breaks with every fix made has no fixed link; --quiet
// prints it as a comment, not as a link to paste.
func TestTrackerCheckLinksQuietMarksALinkThatStillBreaks(t *testing.T) {
	answer := `{"data":{"platform":null,"counts":{"break":1,"warn":0,"ok":1},"total":2,"links":[
{"link":"https://lp.example/a?utm_source={{site_source_name}}","kind":"url","status":"break","platform":"google",
 "issues":[{"severity":"break","code":"macroforeign","text":"A Meta macro.","fix":"No equivalent here; remove or replace it."}],
 "fixed":null,"tracker":null},
{"link":"utm_source=google","kind":"params","status":"ok","platform":"google","issues":[],"fixed":null,"tracker":null}]}}`
	newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, answer })

	stdout, _, err := executeCommand("tracker", "check-links", "--quiet",
		"https://lp.example/a?utm_source={{site_source_name}}", "utm_source=google")
	if err != nil {
		t.Fatalf("tracker check-links --quiet: %v", err)
	}
	want := "# still breaks: https://lp.example/a?utm_source={{site_source_name}}\nutm_source=google\n"
	if stdout != want {
		t.Errorf("--quiet printed %q, want %q", stdout, want)
	}
}

// The check changes nothing: --staged does not stamp it, where the server
// would refuse it.
func TestTrackerCheckLinksIsNotStaged(t *testing.T) {
	_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, checkLinksAnswer })

	if _, _, err := executeCommand("tracker", "check-links", "a=1", "b=2", "--staged", "--json"); err != nil {
		t.Fatalf("tracker check-links --staged: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Query.Get("staged") != "" {
		t.Fatalf("requests = %+v, want one POST without staged", *seen)
	}
}

func TestTrackerCheckLinksRefusesBeforeAnyRequest(t *testing.T) {
	many := make([]string, 0, trackingLinkMax+3)
	many = append(many, "tracker", "check-links")
	for i := 0; i <= trackingLinkMax; i++ {
		many = append(many, "https://lp.example/?n=1")
	}
	oversize := []string{"tracker", "check-links"}
	for i := 0; i < trackingLinkMax; i++ {
		oversize = append(oversize, "https://lp.example/?q="+strings.Repeat("a", 4000))
	}
	cases := map[string]struct {
		args []string
		hint string
	}{
		"no links":                {[]string{"tracker", "check-links"}, "--file"},
		"blank file":              {[]string{"tracker", "check-links", "--file", "BLANK"}, "--link"},
		"missing file":            {[]string{"tracker", "check-links", "--file", "/nonexistent/links.txt"}, "one link a line"},
		"encoded batch too large": {oversize, "smaller batches"},
		"too many":                {many, "runs of 300"},
		"wrong platform":          {[]string{"tracker", "check-links", "a=1", "--platform", "bing"}, ""},
	}
	for name, c := range cases {
		_, seen := newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, checkLinksAnswer })
		args := append([]string{}, c.args...)
		for i, a := range args {
			if a == "BLANK" {
				args[i] = filepath.Join(t.TempDir(), "blank.txt")
				if err := os.WriteFile(args[i], []byte("\n# nothing\n  \n"), 0o600); err != nil {
					t.Fatal(err)
				}
			}
		}
		_, _, err := executeCommand(args...)
		if err == nil {
			t.Errorf("%s: accepted", name)
			continue
		}
		if code := exitCodeForError(err); code != ExitValidation {
			t.Errorf("%s: exit %d, want %d (%v)", name, code, ExitValidation, err)
		}
		if c.hint != "" && !strings.Contains(hintFor(err), c.hint) {
			t.Errorf("%s: hint %q lacks %q", name, hintFor(err), c.hint)
		}
		if len(*seen) != 0 {
			t.Errorf("%s: %d requests before the refusal", name, len(*seen))
		}
	}
}

// A server older than the check answers 404; the hint says to upgrade, not
// that the links are wrong.
func TestTrackerCheckLinksOnAnOlderServerSaysToUpgrade(t *testing.T) {
	newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) {
		return 404, `{"error":true,"status":404,"message":"Not found"}`
	})

	_, _, err := executeCommand("tracker", "check-links", "a=1", "--json")
	if err == nil {
		t.Fatal("a 404 was reported as a check")
	}
	if !strings.Contains(hintFor(err), "upgrade Prosper202") {
		t.Errorf("hint %q does not say to upgrade", hintFor(err))
	}
}

// An answer that does not check the links sent is the server's failure, not
// a check with nothing found.
func TestTrackerCheckLinksRefusesAnAnswerForOtherLinks(t *testing.T) {
	newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, checkLinksAnswer })

	_, _, err := executeCommand("tracker", "check-links", "a=1")
	if err == nil {
		t.Fatal("an answer for 2 links was printed as the check of 1")
	}
	if code := exitCodeForError(err); code != ExitServer {
		t.Errorf("exit %d, want %d", code, ExitServer)
	}
}

// The same number of entries is not enough: each must name the link sent in
// its place.
func TestTrackerCheckLinksRefusesAnAnswerNamingOtherLinks(t *testing.T) {
	newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, checkLinksAnswer })

	_, _, err := executeCommand("tracker", "check-links",
		"https://t.example/tracking202/redirect/dl.php?t202id=6122&t202kw={keyword}",
		"https://lp.example/a?utm_source=google&gclid=Cj0KCQiA")
	if err == nil {
		t.Fatal("an answer naming the links in another order was printed as their check")
	}
	if code := exitCodeForError(err); code != ExitServer {
		t.Errorf("exit %d, want %d", code, ExitServer)
	}
}

// A link over the server's limit comes back as its start and "…": that is
// still the check of the link sent.
func TestTrackerCheckLinksAcceptsALongLinkEchoedCut(t *testing.T) {
	long := "https://lp.example/?q=" + strings.Repeat("a", trackingLinkMaxBytes)
	answer := `{"data":{"platform":null,"counts":{"break":1,"warn":0,"ok":0},"total":1,"links":[
{"link":"` + long[:200] + `…","kind":"bad","status":"break","platform":null,
 "issues":[{"severity":"break","code":"toolong","text":"Is too long.","fix":null}],"fixed":null,"tracker":null}]}}`
	newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, answer })

	stdout, _, err := executeCommand("tracker", "check-links", long)
	if err != nil {
		t.Fatalf("tracker check-links: %v", err)
	}
	if !strings.Contains(stdout, "1 link(s): 1 break") {
		t.Errorf("output lacks the check:\n%s", stdout)
	}
}

// A link that is not UTF-8 reaches the server as JSON carries it, each such
// byte a U+FFFD, and is echoed that way: still the check of the link sent.
func TestTrackerCheckLinksAcceptsALinkEchoedAsJSONCarriedIt(t *testing.T) {
	answer := `{"data":{"platform":null,"counts":{"break":1,"warn":0,"ok":0},"total":1,"links":[
{"link":"a=��","kind":"bad","status":"break","platform":null,
 "issues":[{"severity":"break","code":"encoding","text":"Is not UTF-8.","fix":null}],"fixed":null,"tracker":null}]}}`
	newSetupServer(t, setupFeatures, func(r *http.Request) (int, string) { return 200, answer })

	if _, _, err := executeCommand("tracker", "check-links", "a=\xff\xfe"); err != nil {
		t.Fatalf("tracker check-links: %v", err)
	}
}

// A --file that cannot be read is a validation error that keeps its cause,
// so errors.Is still finds it, and names what to give instead.
func TestTrackerCheckLinksUnreadableFileKeepsItsCause(t *testing.T) {
	_, _, err := executeCommand("tracker", "check-links", "--file", filepath.Join(t.TempDir(), "missing.txt"))
	if err == nil {
		t.Fatal("tracker check-links read a missing file")
	}
	if !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("the cause is lost: %v", err)
	}
	if code := exitCodeForError(err); code != ExitValidation {
		t.Errorf("exit code = %d, want %d", code, ExitValidation)
	}
	if hint := hintFor(err); !strings.Contains(hint, "one link a line") {
		t.Errorf("hint = %q", hint)
	}
}
