package cmd

import (
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"

	"github.com/spf13/cobra"
)

// The real update command, its flags reset after the test.
func destinationFlagsCmd(t *testing.T, args ...string) *cobra.Command {
	t.Helper()
	c := destinationUpdateCmd
	resetAllFlags(c)
	t.Cleanup(func() { resetAllFlags(c) })
	if err := c.ParseFlags(args); err != nil {
		t.Fatalf("parse %v: %v", args, err)
	}
	return c
}

func TestDestinationSettingsChangeOnlyTheFlagsGiven(t *testing.T) {
	stored := map[string]interface{}{
		"measurement_id": "G-ABC123", "event_name": "purchase", "campaign_ids": []interface{}{12.0},
		"consent": map[string]interface{}{"ad_user_data": "granted", "ad_personalization": "denied"},
	}
	s, err := destinationSettings(destinationFlagsCmd(t, "--event-name", "sign_up", "--all-campaigns", "--ad-personalization", "unset"), stored)
	if err != nil {
		t.Fatal(err)
	}
	if s["measurement_id"] != "G-ABC123" || s["event_name"] != "sign_up" {
		t.Errorf("settings = %v", s)
	}
	if !reflect.DeepEqual(s["campaign_ids"], []int{}) {
		t.Errorf("--all-campaigns should clear the filter, got %v", s["campaign_ids"])
	}
	if !reflect.DeepEqual(s["consent"], map[string]interface{}{"ad_user_data": "granted"}) {
		t.Errorf("unset should drop only that signal, got %v", s["consent"])
	}
}

func TestDestinationSettingsRefuseABadParamWithAHint(t *testing.T) {
	_, err := destinationSettings(destinationFlagsCmd(t, "--param", "email=customer_email"), nil)
	if err == nil {
		t.Fatal("a param naming no click field was accepted")
	}
	if exitCodeForError(err) != 1 || hintFor(err) == "" {
		t.Errorf("exit %d, hint %q", exitCodeForError(err), hintFor(err))
	}
	if _, err := destinationSettings(destinationFlagsCmd(t, "--all-campaigns", "--campaign-id", "3"), nil); err == nil {
		t.Error("--all-campaigns with --campaign-id was accepted")
	}
}

func TestReadAPISecretTrimsAndRefusesAnEmptyFile(t *testing.T) {
	dir := t.TempDir()
	full := filepath.Join(dir, "secret.txt")
	if err := os.WriteFile(full, []byte("  Sx9-secretAPIvalue\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if got, err := readAPISecret(full); err != nil || got != "Sx9-secretAPIvalue" {
		t.Errorf("readAPISecret = %q, %v", got, err)
	}
	empty := filepath.Join(dir, "empty.txt")
	if err := os.WriteFile(empty, []byte("\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := readAPISecret(empty); err == nil || hintFor(err) == "" {
		t.Errorf("an empty secret file: err %v, hint %q", err, hintFor(err))
	}
}

// The real create command, its flags reset after the test.
func destinationCreateFlagsCmd(t *testing.T, args ...string) *cobra.Command {
	t.Helper()
	c := destinationCreateCmd
	resetAllFlags(c)
	t.Cleanup(func() { resetAllFlags(c) })
	if err := c.ParseFlags(args); err != nil {
		t.Fatalf("parse %v: %v", args, err)
	}
	return c
}

// A flag of the other destination type is refused before anything is read or
// sent, with a hint, never dropped in silence.
func TestDestinationCreateRefusesTheOtherTypesFlags(t *testing.T) {
	cases := map[string][]string{
		"google_ads credentials on ga4":    {"--name", "S", "--measurement-id", "G-ABC123", "--api-secret-file", "x", "--credentials-file", "g.json"},
		"google_ads customer on ga4":       {"--name", "S", "--measurement-id", "G-ABC123", "--api-secret-file", "x", "--customer-id", "123-456-7890"},
		"ga4 measurement id on google_ads": {"--type", "google_ads", "--name", "S", "--customer-id", "1234567890", "--conversion-action", "987654", "--credentials-file", "g.json", "--measurement-id", "G-ABC123"},
		"ga4 secret on google_ads":         {"--type", "google_ads", "--name", "S", "--customer-id", "1234567890", "--conversion-action", "987654", "--credentials-file", "g.json", "--api-secret-file", "x"},
	}
	for name, args := range cases {
		c := destinationCreateFlagsCmd(t, args...)
		err := c.RunE(c, nil)
		if err == nil {
			t.Fatalf("%s: accepted", name)
		}
		if exitCodeForError(err) != 1 || hintFor(err) == "" {
			t.Errorf("%s: exit %d, hint %q", name, exitCodeForError(err), hintFor(err))
		}
		if !strings.Contains(err.Error(), "destinations; this one is") {
			t.Errorf("%s: %v", name, err)
		}
	}
	err := destinationCreateFlagsCmd(t, "--name", "S", "--measurement-id", "G-ABC123", "--api-secret-file", "x", "--credentials-file", "g.json").RunE(destinationCreateCmd, nil)
	if !strings.Contains(hintFor(err), "--type google_ads") {
		t.Errorf("the hint should name --type google_ads, got %q", hintFor(err))
	}
}

func TestDestinationUpdateRefusesBothCredentialFiles(t *testing.T) {
	c := destinationFlagsCmd(t, "--api-secret-file", "s.txt", "--credentials-file", "g.json")
	err := c.RunE(c, []string{"3"})
	if err == nil || !strings.Contains(err.Error(), "exclusive") {
		t.Fatalf("both credential files were accepted: %v", err)
	}
	if exitCodeForError(err) != 1 || !strings.Contains(hintFor(err), "p202 destination get 3") {
		t.Errorf("exit %d, hint %q", exitCodeForError(err), hintFor(err))
	}
}

// update checks the flags against the stored type it reads.
func TestDestinationFlagsForTheStoredType(t *testing.T) {
	if err := destinationFlagsFor(destinationFlagsCmd(t, "--customer-id", "1234567890"), "ga4", "Leave --%s out."); err == nil ||
		exitCodeForError(err) != 1 || hintFor(err) != "Leave --customer-id out." {
		t.Errorf("a Google Ads flag on a GA4 destination: %v (hint %q)", err, hintFor(err))
	}
	if err := destinationFlagsFor(destinationFlagsCmd(t, "--param", "campaign=utm_campaign"), "google_ads", "Leave --%s out."); err == nil {
		t.Error("a GA4 flag on a Google Ads destination was accepted")
	}
	if err := destinationFlagsFor(destinationFlagsCmd(t, "--customer-id", "1234567890", "--send-user-data"), "google_ads", "x"); err != nil {
		t.Errorf("its own and common flags: %v", err)
	}
}

func TestCampaignConversionActionsMergeIntoTheStoredOnes(t *testing.T) {
	stored := map[string]interface{}{"campaign_conversion_actions": map[string]interface{}{"14": "111", "20": "222"}}
	s, err := destinationSettings(destinationFlagsCmd(t, "--campaign-conversion-action", "12=987655", "--campaign-conversion-action", "14="), stored)
	if err != nil {
		t.Fatal(err)
	}
	want := map[string]interface{}{"12": "987655", "20": "222"}
	if !reflect.DeepEqual(s["campaign_conversion_actions"], want) {
		t.Errorf("got %v, want %v (12 added, 14 removed, 20 kept)", s["campaign_conversion_actions"], want)
	}
	if !reflect.DeepEqual(stored["campaign_conversion_actions"], map[string]interface{}{"14": "111", "20": "222"}) {
		t.Error("the stored map was changed in place")
	}
	if _, err := destinationSettings(destinationFlagsCmd(t, "--campaign-conversion-action", "12="), nil); err == nil || exitCodeForError(err) != 1 || hintFor(err) == "" {
		t.Errorf("12= on a create should be refused with a hint: %v", err)
	}
}

// connect asks this install for the consent link and prints it: one POST to
// the destination's oauth/start, nothing else, and the answer as JSON.
func TestDestinationConnectPostsOAuthStartAndPrintsTheLink(t *testing.T) {
	var calls []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		calls = append(calls, r.Method+" "+r.URL.Path)
		w.Write([]byte(`{"data":{"authorisation_url":"https://accounts.google.com/o/oauth2/v2/auth?state=v1.1.7.x","redirect_uri":"https://track.example/tracking202/setup/destination-oauth.php","expires_at":1767225600}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	out, _, err := executeCommand("destination", "connect", "7", "--json")
	if err != nil {
		t.Fatalf("connect: %v", err)
	}
	if !reflect.DeepEqual(calls, []string{"POST /api/v3/destinations/7/oauth/start"}) {
		t.Errorf("requests = %v", calls)
	}
	if !strings.Contains(out, "accounts.google.com/o/oauth2/v2/auth") || !strings.Contains(out, "destination-oauth.php") {
		t.Errorf("the consent link and redirect URI should be printed, got %s", out)
	}

	calls = nil
	_, _, err = executeCommand("destination", "connect", "seven")
	if err == nil || exitCodeForError(err) != 1 || hintFor(err) == "" {
		t.Errorf("a bad id: err %v, exit %d, hint %q", err, exitCodeForError(err), hintFor(err))
	}
	if len(calls) != 0 {
		t.Errorf("a bad id reached the server: %v", calls)
	}
}

// resend and backfill send exactly the body the route reads, and refuse a
// call that names nothing (or both) before it reaches the server.
func TestDestinationResendAndBackfillPostWhatWasAsked(t *testing.T) {
	var calls []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		calls = append(calls, r.Method+" "+r.URL.Path+" "+string(body))
		w.Write([]byte(`{"data":{"queued":2,"more":false}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	for _, args := range [][]string{
		{"destination", "resend", "7", "--status", "failed", "--json"},
		{"destination", "resend", "7", "--delivery-id", "4812", "--json"},
		{"destination", "resend", "7", "--delivery-id", "4812", "--real-sale", "--json"},
		{"destination", "backfill", "7", "--days", "30", "--json"},
	} {
		out, _, err := executeCommand(args...)
		if err != nil {
			t.Fatalf("%v: %v", args, err)
		}
		if !strings.Contains(out, `"queued"`) {
			t.Errorf("%v should print the answer, got %s", args, out)
		}
	}
	want := []string{
		`POST /api/v3/destinations/7/deliveries/resend {"status":"failed"}`,
		`POST /api/v3/destinations/7/deliveries/resend {"delivery_id":4812}`,
		`POST /api/v3/destinations/7/deliveries/resend {"delivery_id":4812,"real_sale":true}`,
		`POST /api/v3/destinations/7/backfill {"days":30}`,
	}
	if !reflect.DeepEqual(calls, want) {
		t.Errorf("requests = %v, want %v", calls, want)
	}

	calls = nil
	for _, args := range [][]string{
		{"destination", "resend", "7"},
		{"destination", "resend", "7", "--status", "failed", "--delivery-id", "3"},
		{"destination", "resend", "7", "--status", "sent"},
		{"destination", "resend", "7", "--delivery-id", "0"},
		{"destination", "resend", "7", "--status", "withheld", "--real-sale"},
		{"destination", "backfill", "7"},
		{"destination", "backfill", "7", "--days", "91"},
		{"destination", "backfill", "seven", "--days", "3"},
	} {
		_, _, err := executeCommand(args...)
		if err == nil || exitCodeForError(err) != 1 || hintFor(err) == "" {
			t.Errorf("%v: err %v, exit %d, hint %q", args, err, exitCodeForError(err), hintFor(err))
		}
	}
	if len(calls) != 0 {
		t.Errorf("a refused call reached the server: %v", calls)
	}
}

// accounts and conversion-actions are reads of this install, which asks
// Google; pick posts a name or an ID and the install resolves it.
func TestDestinationPickCommandsSendNamesAndListFromTheInstall(t *testing.T) {
	type call struct{ method, path, query, body string }
	var calls []call
	answer := `{"data":{"accounts":[{"customer_id":"4445556666","login_customer_id":"1112223333","name":"Online Store","currency":"USD","via":"Northwind Agency"}],"notes":[]}}`
	status := http.StatusOK
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body := make([]byte, r.ContentLength)
		r.Body.Read(body)
		calls = append(calls, call{r.Method, r.URL.Path, r.URL.RawQuery, string(body)})
		w.WriteHeader(status)
		w.Write([]byte(answer))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	for _, c := range []*cobra.Command{destinationPickCmd, destinationConversionActionsCmd} {
		resetAllFlags(c)
		c := c
		t.Cleanup(func() { resetAllFlags(c) })
	}

	out, _, err := executeCommand("destination", "accounts", "7", "--json")
	if err != nil {
		t.Fatalf("accounts: %v", err)
	}
	if len(calls) != 1 || calls[0].method != "GET" || calls[0].path != "/api/v3/destinations/7/google-ads/accounts" {
		t.Errorf("accounts requests = %v", calls)
	}
	if !strings.Contains(out, "Online Store") || !strings.Contains(out, "1112223333") {
		t.Errorf("the accounts should be printed, got %s", out)
	}

	calls = nil
	if _, _, err = executeCommand("destination", "conversion-actions", "7", "--customer-id", "444-555-6666", "--login-customer-id", "1112223333", "--json"); err != nil {
		t.Fatalf("conversion-actions: %v", err)
	}
	if len(calls) != 1 || calls[0].path != "/api/v3/destinations/7/google-ads/conversion-actions" ||
		!strings.Contains(calls[0].query, "customer_id=444-555-6666") || !strings.Contains(calls[0].query, "login_customer_id=1112223333") {
		t.Errorf("conversion-actions requests = %v", calls)
	}

	calls = nil
	resetAllFlags(destinationPickCmd)
	if _, _, err = executeCommand("destination", "pick", "7", "--account", "Online Store", "--action", "Purchase (imported)", "--json"); err != nil {
		t.Fatalf("pick: %v", err)
	}
	if len(calls) != 1 || calls[0].method != "POST" || calls[0].path != "/api/v3/destinations/7/google-ads/pick" {
		t.Fatalf("pick requests = %v", calls)
	}
	if !strings.Contains(calls[0].body, `"account":"Online Store"`) || !strings.Contains(calls[0].body, `"conversion_action":"Purchase (imported)"`) {
		t.Errorf("pick body = %s", calls[0].body)
	}

	// No flag: an empty body, so the install keeps or takes the only choice.
	calls = nil
	resetAllFlags(destinationPickCmd)
	if _, _, err = executeCommand("destination", "pick", "7", "--json"); err != nil {
		t.Fatalf("pick with no flags: %v", err)
	}
	if len(calls) != 1 || calls[0].body != "{}" {
		t.Errorf("pick with no flags sent %v", calls)
	}

	// The server's per-key limit on these reads: the next step is to wait, not to reconnect or re-pick.
	status, answer = http.StatusTooManyRequests,
		`{"error":true,"status":429,"message":"Rate limit exceeded","retry_after_seconds":23,"rate_limit":{"limit":10,"window_seconds":60}}`
	for _, args := range [][]string{
		{"destination", "accounts", "7", "--json"},
		{"destination", "conversion-actions", "7", "--customer-id", "444-555-6666", "--json"},
		{"destination", "pick", "7", "--json"},
	} {
		resetAllFlags(destinationPickCmd)
		resetAllFlags(destinationConversionActionsCmd)
		_, _, err := executeCommand(args...)
		if err == nil {
			t.Fatalf("%v: a 429 was reported as done", args)
		}
		if code, hint := exitCodeForError(err), hintFor(err); code != ExitRateLimited || !strings.Contains(hint, "Wait 23 seconds") || strings.Contains(hint, "connect") {
			t.Errorf("%v: exit %d, hint %q; want %d and the wait", args, code, hint, ExitRateLimited)
		}
	}
}

func TestDestinationPickCommandsRefuseBadInputBeforeTheServerAndHintOnARefusal(t *testing.T) {
	var calls int
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		calls++
		w.WriteHeader(http.StatusUnprocessableEntity)
		w.Write([]byte(`{"error":true,"message":"There are 2 to choose from; name the Google Ads account by its name or ID: Online Store (444-555-6666), Demo Store (555-666-7777).","status":422,"field_errors":{"account":"There are 2 to choose from"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	for _, c := range []*cobra.Command{destinationPickCmd, destinationConversionActionsCmd} {
		c := c
		resetAllFlags(c)
		t.Cleanup(func() { resetAllFlags(c) })
	}

	refused := [][]string{
		{"destination", "accounts", "seven"},
		{"destination", "conversion-actions", "0"},
		{"destination", "conversion-actions", "7", "--login-customer-id", "1112223333"},
		{"destination", "conversion-actions", "7", "--customer-id", ""},
		{"destination", "pick", "x"},
		{"destination", "pick", "7", "--account", " "},
		{"destination", "pick", "7", "--action", ""},
	}
	for _, args := range refused {
		resetAllFlags(destinationPickCmd)
		resetAllFlags(destinationConversionActionsCmd)
		_, _, err := executeCommand(args...)
		if err == nil || exitCodeForError(err) != 1 || hintFor(err) == "" {
			t.Errorf("%v: err %v, exit %d, hint %q", args, err, exitCodeForError(err), hintFor(err))
		}
	}
	if calls != 0 {
		t.Errorf("bad input reached the server %d times", calls)
	}

	// The install's refusal keeps its category and its words, with where to look next.
	for _, args := range [][]string{{"destination", "pick", "7"}, {"destination", "accounts", "7"}, {"destination", "conversion-actions", "7"}} {
		resetAllFlags(destinationPickCmd)
		_, _, err := executeCommand(args...)
		if err == nil || exitCodeForError(err) != 1 {
			t.Fatalf("%v: a 422 should be a validation error, got %v (exit %d)", args, err, exitCodeForError(err))
		}
		if !strings.Contains(err.Error(), "Online Store (444-555-6666)") || !strings.Contains(hintFor(err), "p202 destination") {
			t.Errorf("%v: message %q, hint %q", args, err.Error(), hintFor(err))
		}
	}
}

func TestAGoogleAdsDestinationIsCreatedWithoutItsIDs(t *testing.T) {
	var bodies []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body := make([]byte, r.ContentLength)
		r.Body.Read(body)
		bodies = append(bodies, string(body))
		w.WriteHeader(http.StatusCreated)
		w.Write([]byte(`{"data":{"destination_id":2,"type":"google_ads","status":"needs_authorisation"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	resetAllFlags(destinationCreateCmd)
	t.Cleanup(func() { resetAllFlags(destinationCreateCmd) })
	creds := filepath.Join(tmp, "google-ads.json")
	if err := os.WriteFile(creds, []byte(`{"developer_token":"devTOKEN_abc123XYZ","oauth_client_id":"1234-abcd.apps.googleusercontent.com","oauth_client_secret":"GOCSPX-clientSecret99"}`), 0o600); err != nil {
		t.Fatal(err)
	}

	if _, _, err := executeCommand("destination", "create", "--type", "google_ads", "--name", "Search", "--credentials-file", creds, "--json"); err != nil {
		t.Fatalf("create without IDs: %v", err)
	}
	if len(bodies) != 1 || strings.Contains(bodies[0], "customer_id") || strings.Contains(bodies[0], "conversion_action") {
		t.Errorf("create sent %v", bodies)
	}

	bodies = nil
	resetAllFlags(destinationCreateCmd)
	_, _, err := executeCommand("destination", "create", "--type", "google_ads", "--name", "Search", "--credentials-file", creds, "--conversion-action", "987654")
	if err == nil || exitCodeForError(err) != 1 || !strings.Contains(hintFor(err), "destination pick") {
		t.Errorf("an action without its account: err %v, hint %q", err, hintFor(err))
	}
	if len(bodies) != 0 {
		t.Errorf("it reached the server: %v", bodies)
	}
}

// The developer token is optional and --google-api is sent only when given,
// so the server picks the API; a bad value never reaches it.
func TestAGoogleAdsDestinationNeedsNoDeveloperToken(t *testing.T) {
	var bodies []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		bodies = append(bodies, string(body))
		w.WriteHeader(http.StatusCreated)
		w.Write([]byte(`{"data":{"destination_id":2,"type":"google_ads","status":"needs_authorisation"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	t.Cleanup(func() { resetAllFlags(destinationCreateCmd) })
	run := func(credentials string, extra ...string) error {
		bodies = nil
		resetAllFlags(destinationCreateCmd)
		file := filepath.Join(tmp, "google-ads.json")
		if err := os.WriteFile(file, []byte(credentials), 0o600); err != nil {
			t.Fatal(err)
		}
		_, _, err := executeCommand(append([]string{"destination", "create", "--type", "google_ads", "--name", "Search", "--credentials-file", file, "--json"}, extra...)...)
		return err
	}
	const client = `"oauth_client_id":"1234-abcd.apps.googleusercontent.com","oauth_client_secret":"GOCSPX-clientSecret99"`

	if err := run("{" + client + "}"); err != nil {
		t.Fatalf("without a developer token: %v", err)
	}
	if len(bodies) != 1 || strings.Contains(bodies[0], "developer_token") || strings.Contains(bodies[0], "google_api") {
		t.Errorf("sent %v", bodies)
	}
	if err := run("{"+client+"}", "--google-api", "data_manager"); err != nil {
		t.Fatalf("with --google-api: %v", err)
	}
	if len(bodies) != 1 || !strings.Contains(bodies[0], `"google_api":"data_manager"`) {
		t.Errorf("sent %v", bodies)
	}

	refused := map[string]error{
		"an unknown API":           run("{"+client+"}", "--google-api", "ads"),
		"an empty developer token": run(`{"developer_token":"",` + client + `}`),
		"no client secret":         run(`{"oauth_client_id":"1234-abcd.apps.googleusercontent.com"}`),
	}
	for name, err := range refused {
		if err == nil || exitCodeForError(err) != 1 || hintFor(err) == "" {
			t.Errorf("%s: err %v, hint %q", name, err, hintFor(err))
		}
	}
	if len(bodies) != 0 {
		t.Errorf("a refused create reached the server: %v", bodies)
	}
}

func TestAChatGptAdsDestinationIsCreatedWithItsKeyFromAFile(t *testing.T) {
	var bodies []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		bodies = append(bodies, string(body))
		w.WriteHeader(http.StatusCreated)
		w.Write([]byte(`{"data":{"destination_id":3,"type":"openai_ads","status":"ready"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	resetAllFlags(destinationCreateCmd)
	t.Cleanup(func() { resetAllFlags(destinationCreateCmd) })
	keyFile := filepath.Join(tmp, "key.txt")
	if err := os.WriteFile(keyFile, []byte(" oai-capi-Key_0123456789abcdef\n"), 0o600); err != nil {
		t.Fatal(err)
	}

	if _, _, err := executeCommand("destination", "create", "--type", "openai_ads", "--name", "ChatGPT Ads", "--pixel-id", "px_4821",
		"--conversions-api-key-file", keyFile, "--campaign-event-type", "12=lead_created", "--json"); err != nil {
		t.Fatalf("create: %v", err)
	}
	if len(bodies) != 1 {
		t.Fatalf("sent %v", bodies)
	}
	for _, want := range []string{`"type":"openai_ads"`, `"pixel_id":"px_4821"`, `"conversions_api_key":"oai-capi-Key_0123456789abcdef"`, `"event_types":{"12":"lead_created"}`} {
		if !strings.Contains(bodies[0], want) {
			t.Errorf("the body lacks %s: %s", want, bodies[0])
		}
	}
	if strings.Contains(bodies[0], `"scope"`) {
		t.Errorf("no --scope sends none, so the server's default (oppref) applies: %s", bodies[0])
	}

	refused := map[string][]string{
		"a consent flag":             {"--ad-user-data", "granted"},
		"a GA4 flag":                 {"--measurement-id", "G-ABC123"},
		"a custom type's name":       {"--event-type", "lead_created", "--custom-event-name", "demo"},
		"an account without scope":   {"--scope", "all", "--ppc-account-id", "70"},
		"a custom per campaign":      {"--campaign-event-type", "12=custom"},
		"source without its account": {"--scope", "source"},
	}
	for name, extra := range refused {
		bodies = nil
		resetAllFlags(destinationCreateCmd)
		args := append([]string{"destination", "create", "--type", "openai_ads", "--name", "C", "--pixel-id", "px_4821", "--conversions-api-key-file", keyFile}, extra...)
		_, _, err := executeCommand(args...)
		if err == nil || exitCodeForError(err) != 1 || hintFor(err) == "" {
			t.Errorf("%s: err %v, hint %q", name, err, hintFor(err))
		}
		if len(bodies) != 0 {
			t.Errorf("%s reached the server: %v", name, bodies)
		}
	}
}

func TestChatGptAdsSettingsMergeOnAnUpdate(t *testing.T) {
	stored := map[string]interface{}{"pixel_id": "px_4821", "scope": "source", "ppc_account_id": 70.0, "event_types": map[string]interface{}{"12": "lead_created", "14": "trial_started"}}
	got, err := destinationSettings(destinationFlagsCmd(t, "--scope", "all", "--campaign-event-type", "12=", "--campaign-event-type", "20=page_viewed"), stored)
	if err != nil {
		t.Fatal(err)
	}
	if _, ok := got["ppc_account_id"]; ok || got["scope"] != "all" {
		t.Errorf("scope all drops the account: %v", got)
	}
	if !reflect.DeepEqual(got["event_types"], map[string]interface{}{"14": "trial_started", "20": "page_viewed"}) {
		t.Errorf("event_types %v", got["event_types"])
	}
}

// A Meta, TikTok or LinkedIn destination is created with its access token
// from a file and only its own settings; another type's flag, or a missing
// id or token, is refused before anything reaches the install.
func TestAConversionsAPIDestinationIsCreatedWithItsTokenFromAFile(t *testing.T) {
	var bodies []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		bodies = append(bodies, string(body))
		w.WriteHeader(http.StatusCreated)
		w.Write([]byte(`{"data":{"destination_id":5,"type":"meta_capi","status":"ready"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	resetAllFlags(destinationCreateCmd)
	t.Cleanup(func() { resetAllFlags(destinationCreateCmd) })
	tokenFile := filepath.Join(tmp, "token.txt")
	if err := os.WriteFile(tokenFile, []byte(" EAAB-meta-token-0123456789\n"), 0o600); err != nil {
		t.Fatal(err)
	}

	created := map[string][]string{
		"meta_capi":     {"--pixel-id", "123456789012", "--action-source", "system_generated", "--send-user-data", "--ip-address", "truncated"},
		"tiktok_events": {"--event-source-id", "C4ABCDEF123", "--event-source", "web", "--test-event-code", "TEST123", "--ip-address", "none"},
		"linkedin_capi": {"--conversion-rule-id", "1234567", "--ip-address", "full", "--refund-rate", "0.04"},
	}
	wants := map[string][]string{
		"meta_capi":     {`"pixel_id":"123456789012"`, `"action_source":"system_generated"`, `"send_user_data":true`, `"ip_address":"truncated"`},
		"tiktok_events": {`"event_source_id":"C4ABCDEF123"`, `"event_source":"web"`, `"test_event_code":"TEST123"`, `"ip_address":"none"`},
		"linkedin_capi": {`"conversion_rule_id":"1234567"`, `"refund_rate":0.04`},
	}
	for typ, extra := range created {
		bodies = nil
		resetAllFlags(destinationCreateCmd)
		args := append([]string{"destination", "create", "--type", typ, "--name", "Ads", "--access-token-file", tokenFile, "--json"}, extra...)
		if _, _, err := executeCommand(args...); err != nil {
			t.Fatalf("%s: %v", typ, err)
		}
		if len(bodies) != 1 {
			t.Fatalf("%s sent %v", typ, bodies)
		}
		for _, want := range append(wants[typ], `"type":"`+typ+`"`, `"credentials":{"access_token":"EAAB-meta-token-0123456789"}`) {
			if !strings.Contains(bodies[0], want) {
				t.Errorf("%s: the body lacks %s: %s", typ, want, bodies[0])
			}
		}
		if typ == "linkedin_capi" && strings.Contains(bodies[0], "ip_address") {
			t.Errorf("full is the default and is not sent: %s", bodies[0])
		}
	}

	refused := map[string][]string{
		"no token":                   {"--type", "meta_capi", "--pixel-id", "123456789012"},
		"no pixel":                   {"--type", "meta_capi", "--access-token-file", tokenFile},
		"no conversion rule":         {"--type", "linkedin_capi", "--access-token-file", tokenFile},
		"tiktok's id on meta":        {"--type", "meta_capi", "--pixel-id", "123456789012", "--access-token-file", tokenFile, "--event-source-id", "C4"},
		"meta's source on tiktok":    {"--type", "tiktok_events", "--event-source-id", "C4", "--access-token-file", tokenFile, "--action-source", "website"},
		"a consent flag":             {"--type", "linkedin_capi", "--conversion-rule-id", "1", "--access-token-file", tokenFile, "--ad-user-data", "granted"},
		"an IP setting not known":    {"--type", "meta_capi", "--pixel-id", "123456789012", "--access-token-file", tokenFile, "--ip-address", "half"},
		"another type's secret":      {"--type", "meta_capi", "--pixel-id", "123456789012", "--access-token-file", tokenFile, "--api-secret-file", tokenFile},
		"a refund rate over 0.9":     {"--type", "meta_capi", "--pixel-id", "123456789012", "--access-token-file", tokenFile, "--refund-rate", "0.95"},
		"a refund rate in words":     {"--type", "meta_capi", "--pixel-id", "123456789012", "--access-token-file", tokenFile, "--refund-rate", "4%"},
		"a refund rate not a number": {"--type", "meta_capi", "--pixel-id", "123456789012", "--access-token-file", tokenFile, "--refund-rate", "NaN"},
		"a refund rate for ga4":      {"--type", "ga4", "--measurement-id", "G-ABC", "--api-secret-file", tokenFile, "--refund-rate", "0.04"},
	}
	for name, extra := range refused {
		bodies = nil
		resetAllFlags(destinationCreateCmd)
		_, _, err := executeCommand(append([]string{"destination", "create", "--name", "Ads"}, extra...)...)
		if err == nil || exitCodeForError(err) != 1 || hintFor(err) == "" {
			t.Errorf("%s: err %v, hint %q", name, err, hintFor(err))
		}
		if len(bodies) != 0 {
			t.Errorf("%s reached the server: %v", name, bodies)
		}
	}
}

// update reads the stored type before it reads a token, and refuses a token for a type that takes none.
func TestAnAccessTokenIsUpdatedOnlyOnItsOwnType(t *testing.T) {
	var sent []string
	typ := "meta_capi"
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		sent = append(sent, r.Method+" "+r.URL.Path+" "+string(body))
		w.Write([]byte(`{"data":{"destination_id":5,"type":"` + typ + `","settings":{"pixel_id":"123456789012"}}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	resetAllFlags(destinationUpdateCmd)
	t.Cleanup(func() { resetAllFlags(destinationUpdateCmd) })
	tokenFile := filepath.Join(tmp, "token.txt")
	if err := os.WriteFile(tokenFile, []byte("EAAB-new-token-0123456789"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, _, err := executeCommand("destination", "update", "5", "--access-token-file", tokenFile, "--json"); err != nil {
		t.Fatalf("update: %v", err)
	}
	last := sent[len(sent)-1]
	if !strings.HasPrefix(last, "PATCH /api/v3/destinations/5") || !strings.Contains(last, `"credentials":{"access_token":"EAAB-new-token-0123456789"}`) {
		t.Errorf("sent %v", sent)
	}

	typ, sent = "ga4", nil
	resetAllFlags(destinationUpdateCmd)
	_, _, err := executeCommand("destination", "update", "5", "--access-token-file", tokenFile)
	if err == nil || exitCodeForError(err) != 1 || !strings.Contains(err.Error(), "this one is ga4") {
		t.Errorf("a token for a GA4 destination: %v", err)
	}
	for _, s := range sent {
		if !strings.HasPrefix(s, "GET ") {
			t.Errorf("a refused update wrote: %s", s)
		}
	}
	resetAllFlags(destinationUpdateCmd)
	if _, _, err := executeCommand("destination", "update", "5", "--access-token-file", tokenFile, "--api-secret-file", tokenFile); err == nil || !strings.Contains(err.Error(), "exclusive") {
		t.Errorf("two credentials: %v", err)
	}
}

// check-payload and hash-match send what was asked to the install and nothing to a platform.
func TestPayloadCheckAndHashMatchAskTheInstall(t *testing.T) {
	var sent []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		sent = append(sent, r.Method+" "+r.URL.Path+" "+string(body))
		w.Write([]byte(`{"data":{"verdict":"ok"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	reset := func() {
		resetAllFlags(destinationCheckPayloadCmd)
		resetAllFlags(destinationHashMatchCmd)
	}
	reset()
	t.Cleanup(reset)
	file := filepath.Join(tmp, "body.json")
	if err := os.WriteFile(file, []byte(`{"data":[{"event_name":"Purchase"}]}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, _, err := executeCommand("destination", "check-payload", "--file", file, "--json"); err != nil {
		t.Fatal(err)
	}
	reset()
	if _, _, err := executeCommand("destination", "hash-match", "--value", "Jo@Example.com", "--hash", "abc", "--calling-code", "1", "--json"); err != nil {
		t.Fatal(err)
	}
	if len(sent) != 2 ||
		sent[0] != `POST /api/v3/destinations/payload-check {"payload":"{\"data\":[{\"event_name\":\"Purchase\"}]}"}` ||
		sent[1] != `POST /api/v3/destinations/hash-match {"calling_code":"1","hash":"abc","value":"Jo@Example.com"}` {
		t.Errorf("sent %q", sent)
	}

	big := filepath.Join(tmp, "big.json")
	if err := os.WriteFile(big, []byte(strings.Repeat("x", destinationPayloadMaxBytes+1)), 0o600); err != nil {
		t.Fatal(err)
	}
	empty := filepath.Join(tmp, "empty.json")
	if err := os.WriteFile(empty, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	for name, args := range map[string][]string{
		"neither":          {"destination", "check-payload"},
		"both":             {"destination", "check-payload", "--file", file, "--payload", "{}"},
		"too big":          {"destination", "check-payload", "--file", big},
		"empty":            {"destination", "check-payload", "--file", empty},
		"a missing file":   {"destination", "check-payload", "--file", filepath.Join(tmp, "nope.json")},
		"no value":         {"destination", "hash-match", "--hash", "abc"},
		"value and a file": {"destination", "hash-match", "--value", "a@b.co", "--value-file", file},
	} {
		sent = nil
		reset()
		_, _, err := executeCommand(args...)
		if err == nil || exitCodeForError(err) != 1 || hintFor(err) == "" {
			t.Errorf("%s: err %v, hint %q", name, err, hintFor(err))
		}
		for _, s := range sent {
			if strings.HasPrefix(s, "POST ") {
				t.Errorf("%s reached the install: %s", name, s)
			}
		}
	}
}

func TestDestinationStrategyMarginValidation(t *testing.T) {
	tmp := t.TempDir()
	setTestHome(t, tmp)
	t.Cleanup(resetCommandState)
	calls := 0
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		calls++
		switch r.URL.Path {
		case "/api/v3/destinations/3":
			_, _ = io.WriteString(w, `{"data":{"type":"openai_ads","settings":{}}}`)
		case "/api/v3/destinations/3/strategy":
			body, err := io.ReadAll(r.Body)
			if err != nil || r.URL.Query().Get("dry_run") != "1" || !strings.Contains(string(body), `"margin_pct":0.01`) {
				t.Errorf("bad preview: %s %s %v", r.URL, body, err)
			}
			_, _ = io.WriteString(w, `{"data":{"dry_run":true}}`)
		default:
			t.Errorf("unexpected request %s", r.URL)
		}
	}))
	defer srv.Close()
	writeTestConfig(t, tmp, srv.URL, "fixture-key")
	run := func(margin string) error {
		_, _, err := executeCommand("destination", "set-strategy", "3", "--on", "--margin-pct", margin, "--dry-run", "--json")
		return err
	}
	for _, bad := range []string{"0.001", "0.015", "99.999", "NaN", "100.01"} {
		if err := run(bad); err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), "0.01") || hintFor(err) == "" {
			t.Fatalf("margin %s: expected an actionable validation error, got %v", bad, err)
		}
	}
	if calls != 0 {
		t.Fatalf("invalid margin reached the server %d times", calls)
	}
	if err := run("0.01"); err != nil || calls != 2 {
		t.Fatalf("expected one read and one preview, got %d calls: %v", calls, err)
	}
}

func TestStrategySendsOriginalSettingsForApply(t *testing.T) {
	for _, original := range []string{`null`, `{"enabled":true,"min_value":"42.00000","others":"withhold","since":1777000000}`} {
		t.Run(original, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var body string
			srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
				switch r.URL.Path {
				case "/api/v3/destinations/3":
					settings := "{}"
					if original != "null" {
						settings = `{"optimize":` + original + `}`
					}
					_, _ = io.WriteString(w, `{"data":{"type":"openai_ads","settings":`+settings+`}}`)
				case "/api/v3/destinations/3/strategy":
					b, _ := io.ReadAll(r.Body)
					body = string(b)
					_, _ = io.WriteString(w, `{"data":{"staged":true}}`)
				default:
					t.Errorf("unexpected request %s", r.URL)
				}
			}))
			defer srv.Close()
			writeTestConfig(t, tmp, srv.URL, "fixture-key")
			_, _, err := executeCommand("destination", "set-strategy", "3", "--hold-days", "5", "--staged", "--json")
			if err != nil || !strings.Contains(body, `"expected_optimize":`+original) || !strings.Contains(body, `"hold_days":5`) {
				t.Fatalf("missing original or proposed strategy in %s, err %v", body, err)
			}
			body = ""
			_, _, err = executeCommand("destination", "set-strategy", "3", "--remove", "--staged", "--json")
			if err != nil || !strings.Contains(body, `"expected_optimize":`+original) || !strings.Contains(body, `"optimize":null`) {
				t.Fatalf("removal must match the original settings in %s, err %v", body, err)
			}
		})
	}
}

// A leading zero is decimal: pflag's Int would store --max-refund-pct 050 as 40.
func TestDestinationStrategyPercentsAreDecimal(t *testing.T) {
	tmp := t.TempDir()
	setTestHome(t, tmp)
	t.Cleanup(resetCommandState)
	var bodies []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/api/v3/destinations/3":
			_, _ = io.WriteString(w, `{"data":{"type":"openai_ads","settings":{}}}`)
		case "/api/v3/destinations/3/strategy":
			body, _ := io.ReadAll(r.Body)
			bodies = append(bodies, string(body))
			_, _ = io.WriteString(w, `{"data":{"dry_run":true}}`)
		default:
			t.Errorf("unexpected request %s", r.URL)
		}
	}))
	defer srv.Close()
	writeTestConfig(t, tmp, srv.URL, "fixture-key")
	for in, want := range map[string]string{"050": `"max_refund_pct":50`, "50": `"max_refund_pct":50`, "010": `"max_refund_pct":10`} {
		bodies = nil
		if _, _, err := executeCommand("destination", "set-strategy", "3", "--max-refund-pct", in, "--dry-run", "--json"); err != nil {
			t.Fatalf("--max-refund-pct %s: %v", in, err)
		}
		if len(bodies) != 1 || !strings.Contains(bodies[0], want) {
			t.Fatalf("--max-refund-pct %s sent %v, want %s", in, bodies, want)
		}
		resetCommandState()
	}
	bodies = nil
	if _, _, err := executeCommand("destination", "set-strategy", "3", "--hold-days", "0x3", "--dry-run", "--json"); err == nil || len(bodies) != 0 {
		t.Fatalf("--hold-days 0x3 must be refused before any write, got %v %v", err, bodies)
	}
}

// A padded day count is decimal: pflag's Int would ask for --days 030 as 24.
func TestDestinationStrategyDaysAreDecimal(t *testing.T) {
	tmp := t.TempDir()
	setTestHome(t, tmp)
	t.Cleanup(resetCommandState)
	var days []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/api/v3/destinations/3/strategy":
			days = append(days, r.URL.Query().Get("days"))
			_, _ = io.WriteString(w, `{"data":{}}`)
		default:
			t.Errorf("unexpected request %s", r.URL)
		}
	}))
	defer srv.Close()
	writeTestConfig(t, tmp, srv.URL, "fixture-key")
	for in, want := range map[string]string{"030": "30", "30": "30", "010": "10", "090": "90"} {
		days = nil
		if _, _, err := executeCommand("destination", "strategy", "3", "--days", in, "--json"); err != nil {
			t.Fatalf("--days %s: %v", in, err)
		}
		if len(days) != 1 || days[0] != want {
			t.Fatalf("--days %s asked for %v, want %s", in, days, want)
		}
		resetCommandState()
	}
	days = nil
	if _, _, err := executeCommand("destination", "strategy", "3", "--days", "0x1e", "--json"); err == nil || len(days) != 0 {
		t.Fatalf("--days 0x1e must be refused before any read, got %v %v", err, days)
	}
}

func TestMCPDestinationStrategyFiltersByChatGptAdsCampaign(t *testing.T) {
	tools, err := buildMCPDeferredTools(rootCmd, false, false)
	if err != nil {
		t.Fatal(err)
	}
	for _, tool := range tools {
		if tool.Name == "destination_strategy" {
			if got := tool.InputSchema.Properties["campaign_id"].Pattern; got != adObjectIDPattern.String() {
				t.Fatalf("destination_strategy campaign_id pattern %q, want %q", got, adObjectIDPattern.String())
			}
			if got := tool.InputSchema.Properties["id"].Pattern; got != mcpNumericID.String() {
				t.Fatalf("destination_strategy id pattern %q, want numeric", got)
			}
			return
		}
	}
	t.Fatal("no destination_strategy tool")
}

// A refund rate is set on the stored settings, and learned takes it off so the account's own is used.
func TestARefundRateIsSetAndClearedOnUpdate(t *testing.T) {
	var sent []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		sent = append(sent, r.Method+" "+r.URL.Path+" "+string(body))
		w.Write([]byte(`{"data":{"destination_id":5,"type":"meta_capi","settings":{"pixel_id":"123456789012","refund_rate":0.04}}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	resetAllFlags(destinationUpdateCmd)
	t.Cleanup(func() { resetAllFlags(destinationUpdateCmd) })

	for flag, want := range map[string]string{"0.1": `"refund_rate":0.1`, "learned": ""} {
		sent = nil
		resetAllFlags(destinationUpdateCmd)
		if _, _, err := executeCommand("destination", "update", "5", "--refund-rate", flag, "--json"); err != nil {
			t.Fatalf("--refund-rate %s: %v", flag, err)
		}
		last := sent[len(sent)-1]
		if !strings.HasPrefix(last, "PATCH /api/v3/destinations/5") || !strings.Contains(last, `"pixel_id":"123456789012"`) {
			t.Errorf("--refund-rate %s sent %v", flag, sent)
		}
		if want != "" && !strings.Contains(last, want) {
			t.Errorf("--refund-rate %s: the body lacks %s: %s", flag, want, last)
		}
		if want == "" && strings.Contains(last, "refund_rate") {
			t.Errorf("--refund-rate learned left the stored rate: %s", last)
		}
	}

	resetAllFlags(destinationUpdateCmd)
	_, _, err := executeCommand("destination", "update", "5", "--refund-rate", "-0.1")
	if err == nil || exitCodeForError(err) != 1 || hintFor(err) == "" {
		t.Errorf("a negative rate: err %v, hint %q", err, hintFor(err))
	}
}
