package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
)

func campaignSetupServer(t *testing.T, status int, answer string) *[]cloneRequest {
	t.Helper()
	var got []cloneRequest
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/api/versions" {
			_, _ = io.WriteString(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
			return
		}
		var body map[string]interface{}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			t.Errorf("body: %v", err)
		}
		got = append(got, cloneRequest{r.Method + " " + r.URL.RequestURI(), r.Header.Get("Idempotency-Key"), body})
		w.WriteHeader(status)
		_, _ = io.WriteString(w, answer)
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return &got
}

func TestCampaignSetupSendsEachPartByIdOrAsANewRecord(t *testing.T) {
	got := campaignSetupServer(t, 201, `{"data":{"created":["campaign","tracker"],"link":{"direct_url":"https://t.example/dl.php?t202id=7"}}}`)
	stdout, _, err := executeCommand("campaign", "setup", "--aff-network-id", "3", "--ppc-account-name", "Acct", "--ppc-network-id", "5",
		"--aff-campaign-name", "Offer", "--aff-campaign-url", "https://o.example", "--aff-campaign-payout", "12.50",
		"--landing-page-nickname", "Page", "--landing-page-url", "https://lp.example", "--click-cpc", "0.25", "--idempotency-key", "k1", "--json")
	if err != nil {
		t.Fatalf("campaign setup: %v", err)
	}
	if !strings.Contains(stdout, "t202id=7") {
		t.Errorf("stdout %q does not show the link", stdout)
	}
	want := []cloneRequest{{"POST /api/v3/campaigns/setup", "k1", map[string]interface{}{
		"aff_network":  "3",
		"ppc_network":  "5",
		"ppc_account":  map[string]interface{}{"ppc_account_name": "Acct"},
		"campaign":     map[string]interface{}{"aff_campaign_name": "Offer", "aff_campaign_url": "https://o.example", "aff_campaign_payout": "12.50"},
		"landing_page": map[string]interface{}{"landing_page_nickname": "Page", "landing_page_url": "https://lp.example"},
		"tracker":      map[string]interface{}{"click_cpc": "0.25"},
	}}}
	if !reflect.DeepEqual(*got, want) {
		t.Errorf("sent %v, want %v", *got, want)
	}
}

func TestCampaignSetupDryRunIsAPreview(t *testing.T) {
	got := campaignSetupServer(t, 200, `{"data":{"dry_run":true,"would_create":["tracker"]}}`)
	if _, _, err := executeCommand("campaign", "setup", "--aff-campaign-id", "42", "--dry-run"); err != nil {
		t.Fatalf("campaign setup --dry-run: %v", err)
	}
	if want := []cloneRequest{{"POST /api/v3/campaigns/setup?dry_run=1", "", map[string]interface{}{"campaign": "42"}}}; !reflect.DeepEqual(*got, want) {
		t.Errorf("sent %v, want %v", *got, want)
	}
}

func TestCampaignSetupRefusals(t *testing.T) {
	for name, tc := range map[string]struct {
		args []string
		says string
	}{
		"no campaign":            {[]string{"--aff-network-id", "3"}, "a campaign is required"},
		"an id and a new record": {[]string{"--aff-campaign-id", "3", "--aff-campaign-name", "x"}, "--aff-campaign-id names one there is and --aff-campaign-name describes a new one"},
		"a word for an id":       {[]string{"--aff-campaign-id", "3", "--ppc-account-id", "mine"}, "mine"},
		"a source twice":         {[]string{"--aff-campaign-id", "3", "--ppc-network-id", "5", "--ppc-network-name", "x"}, "--ppc-network-id names one there is and --ppc-network-name describes a new one"},
		"an empty field":         {[]string{"--aff-campaign-id", "3", "--click-cpc", ""}, "--click-cpc was given an empty value"},
	} {
		t.Run(name, func(t *testing.T) {
			got := campaignSetupServer(t, 201, `{}`)
			_, _, err := executeCommand(append([]string{"campaign", "setup"}, tc.args...)...)
			if err == nil || !strings.Contains(err.Error(), tc.says) {
				t.Fatalf("answered %v, want %q", err, tc.says)
			}
			if exitCodeForError(err) != 1 || hintFor(err) == "" {
				t.Errorf("exit %d, hint %q", exitCodeForError(err), hintFor(err))
			}
			if len(*got) != 0 {
				t.Errorf("sent %v", *got)
			}
		})
	}
}

func TestCampaignSetupNamesTheStepsOnAnOlderServer(t *testing.T) {
	campaignSetupServer(t, 404, `{"error":true,"message":"Not found","status":404}`)
	_, _, err := executeCommand("campaign", "setup", "--aff-campaign-id", "42")
	if err == nil || !strings.Contains(hintFor(err), "1.9.82") || !strings.Contains(hintFor(err), "tracker create-with-url") {
		t.Fatalf("err %v, hint %q", err, hintFor(err))
	}
}

const campaignSetupTemplateAnswer = `{"data":{"created":["ppc_network","ppc_account","campaign","tracker"],"reused":["aff_network"],
	"aff_network":{"aff_network_id":3},"ppc_network":{"ppc_network_id":4},"ppc_account":{"ppc_account_id":6},"campaign":{"aff_campaign_id":9},"tracker":{"tracker_id":5},
	"link":{"direct_url":"https://t.example/dl.php?t202id=7"},
	"template":{"source":"taboola","network":"clickbank","missing_variables":[],"warnings":["a warning"]},
	"postback":{"url":"https://t.example/gpb.php?subid={tid}","incomplete":"no token here","auth_mode":"off","recovered":null,"notes":["a note"]}}}`

func TestCampaignSetupFromATemplateShowsBothURLs(t *testing.T) {
	got := campaignSetupServer(t, 201, campaignSetupTemplateAnswer)
	stdout, stderr, err := executeCommand("campaign", "setup", "--source-template", "taboola", "--network-template", "clickbank",
		"--ppc-network-name", "Taboola US", "--aff-campaign-name", "Offer", "--aff-campaign-url", "https://o.example", "--aff-campaign-payout", "1", "--idempotency-key", "k1")
	if err != nil {
		t.Fatal(err)
	}
	want := map[string]interface{}{
		"template":    map[string]interface{}{"source": "taboola", "network": "clickbank"},
		"ppc_network": map[string]interface{}{"ppc_network_name": "Taboola US"},
		"campaign":    map[string]interface{}{"aff_campaign_name": "Offer", "aff_campaign_url": "https://o.example", "aff_campaign_payout": "1"},
	}
	if len(*got) != 1 || !reflect.DeepEqual((*got)[0].Body, want) {
		t.Errorf("sent %v, want %v", *got, want)
	}
	for _, line := range []string{
		"Created: traffic source 4, traffic source account 6, campaign 9, tracker 5\n", "Used, not changed: category 3\n",
		"\n  https://t.example/dl.php?t202id=7\n", "Postback URL, for clickbank:\n  https://t.example/gpb.php?subid={tid}\n", "- a note\n",
	} {
		if !strings.Contains(stdout, line) {
			t.Errorf("stdout lacks %q:\n%s", line, stdout)
		}
	}
	for _, note := range []string{"no token here", "a warning"} {
		if !strings.Contains(stderr, "Note: "+note) {
			t.Errorf("stderr lacks %q:\n%s", note, stderr)
		}
	}
	stdout, _, err = executeCommand("campaign", "setup", "--source-template", "taboola", "--aff-campaign-id", "9", "--json")
	if err != nil || !json.Valid([]byte(stdout)) || !strings.Contains(stdout, `"auth_mode"`) {
		t.Errorf("--json printed %q, %v", stdout, err)
	}
}

func TestCampaignSetupSaysWhichCommandListsWhatWasRefused(t *testing.T) {
	for field, command := range map[string]string{
		"template.source": "campaign templates", "template.network": "campaign templates",
		"ppc_network": "ppc-network list", "ppc_account": "ppc-account list", "aff_network": "aff-network list",
		"campaign.aff_campaign_url": "[[subid]]",
	} {
		campaignSetupServer(t, 422, `{"error":true,"message":"Validation failed","status":422,"field_errors":{"`+field+`":"no"}}`)
		_, _, err := executeCommand("campaign", "setup", "--source-template", "x", "--aff-campaign-id", "9")
		if err == nil || exitCodeForError(err) != 1 || !strings.Contains(hintFor(err), command) {
			t.Errorf("%s: err %v, hint %q", field, err, hintFor(err))
		}
	}
}

func campaignTemplatesServer(t *testing.T, status int, answer string) {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/api/versions" {
			_, _ = io.WriteString(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
			return
		}
		if r.Method+" "+r.URL.RequestURI() != "GET /api/v3/setup/templates" {
			t.Errorf("asked %s %s", r.Method, r.URL.RequestURI())
		}
		w.WriteHeader(status)
		_, _ = io.WriteString(w, answer)
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
}

func TestCampaignTemplatesListsBothSides(t *testing.T) {
	const answer = `{"data":{"sources":[{"key":"taboola","name":"Taboola","variables":[{"name":"Site","parameter":"site","placeholder":"{site}"}],"notes":["s note"]}],
		"networks":[{"key":"affise","name":"Affise","click_id_parameter":null,"postback_url":"https://t.example/gpb.php?subid={sub1}","notes":["n note"]}],
		"postback_urls_incomplete":"no token here","postback_auth_mode":"off","postback_auth_recovered":null}}`
	campaignTemplatesServer(t, 200, answer)
	stdout, stderr, err := executeCommand("campaign", "templates")
	if err != nil {
		t.Fatal(err)
	}
	for _, line := range []string{"taboola  (Taboola)", "site={site}", "- s note", "affise  (Affise)", "click id parameter: ask your network", "https://t.example/gpb.php?subid={sub1}", "- n note"} {
		if !strings.Contains(stdout, line) {
			t.Errorf("stdout lacks %q:\n%s", line, stdout)
		}
	}
	if !strings.Contains(stderr, "Note: no token here") {
		t.Errorf("stderr %q does not say the URLs are incomplete", stderr)
	}
	stdout, _, err = executeCommand("campaign", "templates", "--json")
	if err != nil || !json.Valid([]byte(stdout)) || !strings.Contains(stdout, `"postback_urls_incomplete"`) {
		t.Errorf("--json printed %q, %v", stdout, err)
	}
}

func TestCampaignTemplatesNamesTheVersionOnAnOlderServer(t *testing.T) {
	campaignTemplatesServer(t, 404, `{"error":true,"message":"Not found","status":404}`)
	_, _, err := executeCommand("campaign", "templates")
	if err == nil || !strings.Contains(hintFor(err), "1.9.82") || !strings.Contains(hintFor(err), "conversion postback-url") {
		t.Fatalf("err %v, hint %q", err, hintFor(err))
	}
}
