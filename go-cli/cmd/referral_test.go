package cmd

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

const ownToken = "3f9a0c51d2e7-12345-8b1f6a02c94de57"
const foreignToken = "ffffffffffff-12345-8b1f6a02c94de57"

// pageByPageServer answers path with one page after another and records each query.
func pageByPageServer(t *testing.T, path string, pages []string) *[]string {
	t.Helper()
	var seen []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/api/v3/"+path || len(seen) >= len(pages) {
			w.WriteHeader(404)
			w.Write([]byte(`{"error":true,"message":"Not found","status":404}`))
			return
		}
		seen = append(seen, r.URL.RawQuery)
		w.Write([]byte(pages[len(seen)-1]))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return &seen
}

func TestReferralSettingsSetSendsOnlyWhatWasGiven(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"PUT referral/settings": `{"data":{}}`})
	if _, _, err := executeCommand("referral", "settings", "set", "--emit-token=true", "--witness-url", "none", "--witness-public-key", "none"); err != nil {
		t.Fatal(err)
	}
	if got := reviewBody(t, (*seen)[0]); got != `{"emit_token":true,"witness_public_key":null,"witness_url":null}` {
		t.Errorf("sent %s", got)
	}
	if _, _, err := executeCommand("referral", "settings", "set"); err == nil || exitCodeForError(err) != ExitValidation {
		t.Errorf("no flag: %v", err)
	}
}

func TestReferralClaimCreate(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"POST referral/claims": `{"data":{"id":1}}`})
	if _, _, err := executeCommand("referral", "claim", "create", "--merchant", "shop.example", "--aff-campaign-id", "7, 9",
		"--time-from", "2026-12-01", "--time-to", "2026-12-07"); err != nil {
		t.Fatal(err)
	}
	if got := reviewBody(t, (*seen)[0]); got != `{"campaign_ids":[7,9],"merchant":"shop.example","time_from":"2026-12-01","time_to":"2026-12-07"}` {
		t.Errorf("sent %s", got)
	}
	for _, args := range [][]string{
		{"--merchant", "shop.example", "--aff-campaign-id", "7", "--time-from", "2026-12-01"},
		{"--merchant", "shop.example", "--aff-campaign-id", "7,x", "--time-from", "2026-12-01", "--time-to", "2026-12-07"},
	} {
		if _, _, err := executeCommand(append([]string{"referral", "claim", "create"}, args...)...); err == nil || exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("%v: %v", args, err)
		}
	}
	if len(*seen) != 1 {
		t.Errorf("a refused claim was sent: %+v", *seen)
	}
}

func TestReferralLedgerVerifyFailsOnABrokenChain(t *testing.T) {
	reviewPlanServer(t, map[string]string{"GET referral/ledger/verify": `{"data":{"intact":false,"entries":9,"problems":[{"entry":4,"problem":"hash"}]}}`})
	stdout, _, err := executeCommand("referral", "ledger", "verify", "--json")
	if err == nil || exitCodeForError(err) == 0 || !strings.Contains(err.Error(), "1 problem") || !strings.Contains(stdout, `"intact"`) {
		t.Errorf("%v, stdout %s", err, stdout)
	}
	reviewPlanServer(t, map[string]string{"GET referral/ledger/verify": `{"data":{"entries":9}}`})
	if _, _, err := executeCommand("referral", "ledger", "verify"); err == nil {
		t.Error("an answer without intact read as intact")
	}
}

func TestReferralClickTakesAnIdOrAToken(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"GET referral/clicks/" + ownToken: `{"data":{}}`, "GET referral/clicks/12": `{"data":{}}`})
	for _, arg := range []string{strings.ToUpper(ownToken), "12"} {
		if _, _, err := executeCommand("referral", "click", arg); err != nil {
			t.Errorf("%s: %v", arg, err)
		}
	}
	if _, _, err := executeCommand("referral", "click", "../settings"); err == nil || exitCodeForError(err) != ExitValidation || len(*seen) != 2 {
		t.Errorf("a path as a click: %v after %+v", err, *seen)
	}
}

func TestReferralKeyRotateAsksFirst(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"POST referral/key/rotate": `{"data":{}}`})
	if _, _, err := executeCommand("referral", "key", "rotate"); len(*seen) != 0 {
		t.Errorf("rotated without a yes: %+v (%v)", *seen, err)
	}
	if _, _, err := executeCommand("referral", "key", "rotate", "--revoke", "--force"); err != nil || len(*seen) != 1 || reviewBody(t, (*seen)[0]) != `{"revoke":true}` {
		t.Errorf("%v, sent %+v", err, *seen)
	}
}

func TestSentClickIDReadsBothForms(t *testing.T) {
	for raw, want := range map[string]string{"12345": "12345", ownToken: "12345", strings.ToUpper(ownToken): "12345", "3f9a0c51d2e7-0-8b1f6a02c94de57": "",
		"3f9a0c51d2e7-12345-8b1f6a02c94de5": "", "x" + ownToken: "", ownToken + "\n": "", "3f9a0c51d2e7-123456789012-8b1f6a02c94de57": ""} {
		if got, ok := sentClickID(raw); got != want || ok != (want != "") {
			t.Errorf("sentClickID(%q) = %q, %v", raw, got, ok)
		}
	}
	m, err := subidFromCampaign("https://o.example/?a="+ownToken, []offerURL{{slot: "aff_campaign_url", url: "https://o.example/?a=[[t202ref]]"}})
	if err != nil || m.ID != "12345" {
		t.Errorf("a [[t202ref]] link: %+v, %v", m, err)
	}
	if m, err := subidFromNamedField("https://o.example/?a="+ownToken, "a"); err != nil || m.ID != "12345" {
		t.Errorf("a named field: %+v, %v", m, err)
	}
}

func TestConversionImportReadsThisInstallsTokens(t *testing.T) {
	f := newConvImportFake(12345, 777)
	f.referrer = "3f9a0c51d2e7"
	setupConvImportFake(t, f)
	file := writeImportFile(t, "export.csv", "subid,payout,txid\n"+ownToken+",5,a\n"+foreignToken+",5,b\n777,5,c\n12345,5,a\n")
	stdout, _, err := executeCommand("conversion", "import", file, "--force", "--json")
	rows := importByRow(decodeImport(t, stdout))
	if err != nil && rows[2].Status == "" {
		t.Fatal(err)
	}
	if rows[2].Status != importCreated || rows[2].ClickID != 12345 || rows[4].Status != importCreated {
		t.Errorf("rows %+v (%v)", rows, err)
	}
	if rows[3].Status != importInvalid || !strings.Contains(rows[3].Reason, "another install's referral token") {
		t.Errorf("a foreign token: %+v", rows[3])
	}
	if rows[5].Status != importDuplicateInFile {
		t.Errorf("the same sale by its bare id: %+v", rows[5])
	}

	// A server with no key document (an older one, or one whose cron has not run) sent no token.
	none := newConvImportFake(12345)
	setupConvImportFake(t, none)
	if _, _, err := executeCommand("conversion", "import", writeImportFile(t, "one.csv", "subid,payout,txid\n"+ownToken+",5,a\n"), "--force"); err == nil || none.conversions() != 0 {
		t.Errorf("imported a token no key vouches for: %v", err)
	}
}
