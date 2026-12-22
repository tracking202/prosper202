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
		"ppc_account":  map[string]interface{}{"ppc_account_name": "Acct", "ppc_network_id": "5"},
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
