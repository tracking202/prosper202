package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math"
	"net/http"
	"os"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// Destinations: the ad platforms an account's conversions are sent to from
// its own server (/api/v3/destinations). Secrets (the GA4 API secret, the
// Google Ads credentials) are read from a file or piped stdin, never a flag
// value, and never printed: reads say only whether credentials are set.

var (
	destinationIDPattern    = regexp.MustCompile(`^[1-9][0-9]{0,9}$`)
	destinationParamFields  = []string{"utm_source", "utm_medium", "utm_campaign", "utm_term", "utm_content", "keyword", "c1", "c2", "c3", "c4", "campaign_id", "click_id"}
	destinationConsent      = newEnum([]string{"granted", "denied", "unset"}, enumHint("What you state for Google's consent signal; unset stops sending it."))
	destinationTypes        = newEnum([]string{"ga4", "google_ads", "openai_ads", "meta_capi", "tiktok_events", "linkedin_capi"})
	destinationIPAddress    = newEnum([]string{"full", "truncated", "none"}, enumHint("full: as the click stored it (the default); truncated: network only, an IPv4 /24 or IPv6 /48, never counted as an identifier a platform requires; none: never sent."))
	tiktokEventSources      = newEnum([]string{"web", "offline", "crm"})
	openAiEventTypes        = []string{"order_created", "checkout_started", "items_added", "contents_viewed", "lead_created", "registration_completed", "appointment_scheduled", "page_viewed", "subscription_created", "trial_started", "custom"}
	openAiScopes            = newEnum([]string{"oppref", "source", "all"}, enumHint("oppref: only conversions from ChatGPT ad clicks (the default); source: every conversion of --ppc-account-id; all: every conversion."))
	googleAPIs              = newEnum([]string{"data_manager", "google_ads"}, enumHint("data_manager: Google's Data Manager API, which any Google Cloud project can use; google_ads: the Google Ads API, only for projects that uploaded conversions between 17 December 2025 and 15 June 2026."))
	googleAdsCredentialKeys = []string{"oauth_client_id", "oauth_client_secret", "developer_token"}
)

const destinationListHint = "`p202 destination list` shows your destinations and their ids."

var destinationCmd = &cobra.Command{
	Use:   "destination",
	Short: "Send conversions to ad platforms (GA4, Google Ads, ChatGPT Ads, Meta, TikTok, LinkedIn) from your server: add, test, delivery log",
	Long: "Each new conversion is queued for every enabled destination with the conversion itself and\n" +
		"sent by the minutely cron job from this server, retried with backoff. Raw personal data never\n" +
		"leaves it: with --send-user-data, only SHA-256 hashes of the customer's normalised email and phone.\n\n" +
		"  p202 destination create --name \"Store GA4\" --measurement-id G-ABC123 --api-secret-file secret.txt\n" +
		"  p202 destination create --type google_ads --name Search --credentials-file google-ads.json\n" +
		"  p202 destination create --type openai_ads --name \"ChatGPT Ads\" --pixel-id px_4821 --conversions-api-key-file key.txt\n" +
		"  p202 destination create --type meta_capi --name Meta --pixel-id 123456789012 --access-token-file token.txt --send-user-data\n" +
		"  p202 destination check-payload body.json   # what Meta, TikTok, Google or LinkedIn would refuse in a payload you send\n" +
		"  p202 destination connect 2   # open the link it prints, signed in to Prosper202\n" +
		"  p202 destination pick 2 --account \"Online Store\" --action Purchase   # from your Google Ads account\n" +
		"  p202 destination test 1\n" +
		"  p202 destination deliveries 1 --status failed\n" +
		"  p202 destination resend 1 --status failed",
}

func destinationArg(raw string) error {
	if !destinationIDPattern.MatchString(raw) {
		return validationError("destination id must be a whole number greater than 0: %s", raw).WithHint("%s", destinationListHint)
	}
	return nil
}

func destinationNoStaged(name string) error {
	if api.StagedMode() {
		return validationError("--staged cannot apply to `destination %s`: the route is not stageable, and its body can carry a secret", name).
			WithHint("Run it without --staged.")
	}
	return nil
}

// readAPISecret reads the secret from --api-secret-file ("-" is piped stdin).
func readAPISecret(file string) (string, error) {
	return readSecretFile(file, "api-secret-file", "API secret",
		"Create a secret in GA4: Admin › Data streams › your web stream › Measurement Protocol API secrets.")
}

// readConversionsAPIKey reads the key from --conversions-api-key-file ("-" is piped stdin).
func readConversionsAPIKey(file string) (string, error) {
	return readSecretFile(file, "conversions-api-key-file", "Conversions API key",
		"Create a key in ChatGPT Ads Manager › Conversions › Conversions API keys.")
}

// readAccessToken reads a Meta, TikTok or LinkedIn access token from --access-token-file ("-" is piped stdin).
func readAccessToken(file, platform string) (string, error) {
	where := map[string]string{
		"meta_capi":     "Create one in Meta Events Manager › your pixel › Settings › Conversions API › Generate access token.",
		"tiktok_events": "Create one in TikTok Events Manager › your pixel or event set › Settings › Generate access token.",
		"linkedin_capi": "Use an OAuth access token of your LinkedIn app with the rw_conversions scope.",
	}[platform]
	return readSecretFile(file, "access-token-file", "access token", where)
}

// readSecretFile reads one secret from a file ("-" is piped stdin), trimmed.
func readSecretFile(file, flag, what, emptyHint string) (string, error) {
	var raw []byte
	var err error
	if file == "-" {
		if isTerminal(os.Stdin) {
			return "", validationError("--%s - reads piped stdin, and nothing is piped", flag).
				WithHint("Pipe it in (`printf %%s \"$SECRET\" | p202 … --%s -`) or pass a file path.", flag)
		}
		raw, err = io.ReadAll(io.LimitReader(os.Stdin, 4096))
	} else {
		raw, err = os.ReadFile(file)
	}
	if err != nil {
		return "", validationError("reading the %s: %v", what, err).WithHint("Pass the path of a file holding only the secret, or - for piped stdin.")
	}
	secret := strings.TrimSpace(string(raw))
	if secret == "" {
		return "", validationError("the %s file is empty", what).WithHint("%s", emptyHint)
	}
	return secret, nil
}

// readGoogleAdsCredentials reads the Google Ads credentials from a JSON file
// ("-" is piped stdin): oauth_client_id, oauth_client_secret and, if there is
// one, developer_token, which Google no longer asks for.
func readGoogleAdsCredentials(file string) (map[string]interface{}, error) {
	var raw []byte
	var err error
	if file == "-" {
		if isTerminal(os.Stdin) {
			return nil, validationError("--credentials-file - reads piped stdin, and nothing is piped").
				WithHint("Pipe the JSON in or pass a file path.")
		}
		raw, err = io.ReadAll(io.LimitReader(os.Stdin, 16384))
	} else {
		raw, err = os.ReadFile(file)
	}
	if err != nil {
		return nil, validationError("reading the credentials file: %v", err).WithHint("Pass the path of a JSON file, or - for piped stdin.")
	}
	creds := map[string]interface{}{}
	if err := json.Unmarshal(raw, &creds); err != nil {
		return nil, validationError("the credentials file is not a JSON object: %v", err).
			WithHint(`It holds {"oauth_client_id": "….apps.googleusercontent.com", "oauth_client_secret": "…"}.`)
	}
	for _, k := range googleAdsCredentialKeys {
		if _, given := creds[k]; !given && k == "developer_token" {
			continue
		}
		if v, ok := creds[k].(string); !ok || strings.TrimSpace(v) == "" {
			return nil, validationError("the credentials file has no %s", k).
				WithHint("It needs oauth_client_id and oauth_client_secret (developer_token is optional: leave it out if you have none); the refresh token is stored by `p202 destination connect`, never typed.")
		}
	}
	for k := range creds {
		if !containsString(googleAdsCredentialKeys, k) {
			return nil, validationError("the credentials file holds %s, which is not a Google Ads credential", k).
				WithHint("It takes only %s.", strings.Join(googleAdsCredentialKeys, ", "))
		}
	}
	return creds, nil
}

// destinationTypeFlags are the flags only one destination type reads (its
// settingKeys and its credentials). A flag of the other type is refused,
// never dropped: an agent would read a dropped flag as applied.
var destinationTypeFlags = map[string][]string{
	"ga4":           {"measurement-id", "api-secret-file", "event-name", "client-id-source", "user-id-source", "param", "ad-user-data", "ad-personalization"},
	"google_ads":    {"credentials-file", "google-api", "customer-id", "login-customer-id", "conversion-action", "campaign-conversion-action", "ad-user-data", "ad-personalization"},
	"openai_ads":    {"pixel-id", "conversions-api-key-file", "event-type", "custom-event-name", "campaign-event-type", "scope", "ppc-account-id", "refund-rate"},
	"meta_capi":     {"pixel-id", "access-token-file", "event-name", "action-source", "test-event-code", "refund-rate"},
	"tiktok_events": {"event-source-id", "access-token-file", "event-name", "event-source", "test-event-code", "refund-rate"},
	"linkedin_capi": {"conversion-rule-id", "access-token-file", "refund-rate"},
}

// accessTokenTypes are the destination types whose credential is one access token.
var accessTokenTypes = map[string]struct{ platform, required, idFlag, where string }{
	"meta_capi":     {"Meta", "--pixel-id", "pixel-id", "The pixel id and the access token are in Meta Events Manager › your pixel › Settings."},
	"tiktok_events": {"TikTok", "--event-source-id", "event-source-id", "The pixel code (or event set id, with --event-source offline or crm) and the access token are in TikTok Events Manager."},
	"linkedin_capi": {"LinkedIn", "--conversion-rule-id", "conversion-rule-id", "The conversion rule id is the conversion's id in Campaign Manager › Conversions; the token is an OAuth token with rw_conversions."},
}

// destinationFlagsFor refuses a flag the destination's type does not read.
func destinationFlagsFor(cmd *cobra.Command, typ, hint string) error {
	for _, other := range destinationTypes.values {
		if other == typ {
			continue
		}
		for _, f := range destinationTypeFlags[other] {
			if cmd.Flags().Changed(f) && !containsString(destinationTypeFlags[typ], f) {
				return validationError("--%s is for %s destinations; this one is %s", f, other, typ).WithHint(hint, f)
			}
		}
	}
	return nil
}

// destinationTypeFlagChanged reports whether any type-specific flag was given.
func destinationTypeFlagChanged(cmd *cobra.Command) bool {
	for _, flags := range destinationTypeFlags {
		for _, f := range flags {
			if cmd.Flags().Changed(f) {
				return true
			}
		}
	}
	return false
}

// destinationSettings applies the flags the caller set over $base (the
// stored settings on an update, empty on a create).
func destinationSettings(cmd *cobra.Command, base map[string]interface{}) (map[string]interface{}, error) {
	s := map[string]interface{}{}
	for k, v := range base {
		s[k] = v
	}
	for flag, key := range map[string]string{"measurement-id": "measurement_id", "event-name": "event_name",
		"customer-id": "customer_id", "login-customer-id": "login_customer_id", "conversion-action": "conversion_action",
		"pixel-id": "pixel_id", "custom-event-name": "custom_event_name", "test-event-code": "test_event_code",
		"event-source-id": "event_source_id", "conversion-rule-id": "conversion_rule_id"} {
		if cmd.Flags().Changed(flag) {
			v, _ := cmd.Flags().GetString(flag)
			s[key] = v
		}
	}
	for flag, key := range map[string]string{"client-id-source": "client_id_source", "user-id-source": "user_id_source", "event-type": "event_type", "scope": "scope",
		"action-source": "action_source", "event-source": "event_source", "google-api": "google_api"} {
		if v := enumValue(cmd, flag); v != "" {
			s[key] = v
		}
	}
	if cmd.Flags().Changed("scope") && s["scope"] != "source" {
		// The account is a setting of scope source only; the server refuses it beside any other.
		if cmd.Flags().Changed("ppc-account-id") {
			return nil, validationError("--ppc-account-id is for --scope source").WithHint("Give --scope source with it, or leave it out.")
		}
		delete(s, "ppc_account_id")
	}
	if cmd.Flags().Changed("ppc-account-id") {
		n, _ := cmd.Flags().GetInt("ppc-account-id")
		if n <= 0 {
			return nil, validationError("--ppc-account-id must be a traffic source account id: %d", n).WithHint("`p202 ppc-account list` shows the ids.")
		}
		s["ppc_account_id"] = n
	}
	if cmd.Flags().Changed("scope") && s["scope"] == "source" && s["ppc_account_id"] == nil {
		return nil, validationError("--scope source needs --ppc-account-id: the traffic source account whose conversions are sent").
			WithHint("`p202 ppc-account list` shows the ids; give --ppc-account-id with it.")
	}
	if cmd.Flags().Changed("event-type") && s["event_type"] != "custom" {
		if cmd.Flags().Changed("custom-event-name") {
			return nil, validationError("--custom-event-name is for --event-type custom").WithHint("Give --event-type custom with it, or leave it out.")
		}
		delete(s, "custom_event_name")
	}
	if cmd.Flags().Changed("campaign-event-type") {
		// Merged into the stored map, as --campaign-conversion-action is: N= (on an update) removes campaign N's.
		types := map[string]interface{}{}
		if stored, ok := s["event_types"].(map[string]interface{}); ok {
			for k, v := range stored {
				types[k] = v
			}
		}
		values, _ := cmd.Flags().GetStringArray("campaign-event-type")
		for _, p := range values {
			id, typ, ok := strings.Cut(p, "=")
			if n, err := strconv.Atoi(id); !ok || err != nil || n <= 0 || (typ == "" && base == nil) || (typ != "" && (!containsString(openAiEventTypes, typ) || typ == "custom")) {
				return nil, validationError("--campaign-event-type %q must be campaign_id=event_type, the type one of: %s", p, strings.Join(openAiEventTypes[:len(openAiEventTypes)-1], ", ")).
					WithHint("For example --campaign-event-type 12=lead_created; on an update, 12= removes campaign 12's. `p202 campaign list` shows the campaign ids.")
			}
			if typ == "" {
				delete(types, id)
				continue
			}
			types[id] = typ
		}
		s["event_types"] = types
	}
	if cmd.Flags().Changed("param") {
		params := map[string]interface{}{}
		values, _ := cmd.Flags().GetStringArray("param")
		for _, p := range values {
			name, field, ok := strings.Cut(p, "=")
			if !ok || name == "" || !containsString(destinationParamFields, field) {
				return nil, validationError("--param %q must be name=field, the field one of: %s", p, strings.Join(destinationParamFields, ", ")).
					WithHint("For example --param campaign=utm_campaign --param keyword=keyword.")
			}
			params[name] = field
		}
		s["params"] = params
	}
	if cmd.Flags().Changed("campaign-conversion-action") {
		// Merged into the stored map: each flag sets one campaign's action, and N= (on an update) removes it.
		actions := map[string]interface{}{}
		if stored, ok := s["campaign_conversion_actions"].(map[string]interface{}); ok {
			for k, v := range stored {
				actions[k] = v
			}
		}
		values, _ := cmd.Flags().GetStringArray("campaign-conversion-action")
		for _, p := range values {
			id, action, ok := strings.Cut(p, "=")
			if n, err := strconv.Atoi(id); !ok || err != nil || n <= 0 || (action == "" && base == nil) {
				return nil, validationError("--campaign-conversion-action %q must be campaign_id=conversion_action", p).
					WithHint("For example --campaign-conversion-action 12=987654; on an update, 12= removes campaign 12's. `p202 campaign list` shows the campaign ids.")
			}
			if action == "" {
				delete(actions, id)
				continue
			}
			actions[id] = action
		}
		s["campaign_conversion_actions"] = actions
	}
	if all, _ := cmd.Flags().GetBool("all-campaigns"); all {
		if cmd.Flags().Changed("campaign-id") {
			return nil, validationError("--all-campaigns and --campaign-id are exclusive").WithHint("Give one of them.")
		}
		s["campaign_ids"] = []int{}
	}
	if cmd.Flags().Changed("campaign-id") {
		raw, _ := cmd.Flags().GetStringArray("campaign-id")
		ids := []int{}
		for _, r := range raw {
			n, err := strconv.Atoi(r)
			if err != nil || n <= 0 {
				return nil, validationError("--campaign-id must be a campaign id: %s", r).WithHint("`p202 campaign list` shows the ids.")
			}
			ids = append(ids, n)
		}
		s["campaign_ids"] = ids
	}
	if cmd.Flags().Changed("send-user-data") {
		v, _ := cmd.Flags().GetBool("send-user-data")
		s["send_user_data"] = v
	}
	if v := enumValue(cmd, "ip-address"); v != "" {
		// full is the default and is not stored: the server serves no ip_address for it.
		if v == "full" {
			delete(s, "ip_address")
		} else {
			s["ip_address"] = v
		}
	}
	if cmd.Flags().Changed("refund-rate") {
		v, _ := cmd.Flags().GetString("refund-rate")
		if v == "learned" {
			delete(s, "refund_rate")
		} else {
			rate, err := strconv.ParseFloat(v, 64)
			if err != nil || math.IsNaN(rate) || math.IsInf(rate, 0) || rate < 0 || rate > 0.9 {
				return nil, validationError("--refund-rate must be a share from 0 to 0.9, or learned: %s", v).
					WithHint("For example --refund-rate 0.04 sends each sale at 96%% of its value; --refund-rate learned uses the account's own refunds.")
			}
			s["refund_rate"] = rate
		}
	}
	consent, _ := s["consent"].(map[string]interface{})
	if consent == nil {
		consent = map[string]interface{}{}
	}
	for flag, key := range map[string]string{"ad-user-data": "ad_user_data", "ad-personalization": "ad_personalization"} {
		switch v := enumValue(cmd, flag); v {
		case "":
		case "unset":
			delete(consent, key)
		default:
			consent[key] = v
		}
	}
	s["consent"] = consent
	return s, nil
}

func destinationClient(name string) (*api.Client, error) {
	if err := destinationNoStaged(name); err != nil {
		return nil, err
	}
	return api.NewFromConfig()
}

var destinationListCmd = &cobra.Command{
	Use:   "list",
	Short: "List destinations (credentials never shown)",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("destinations", nil)
		if err != nil {
			return err
		}
		return render(data)
	},
}

var destinationGetCmd = &cobra.Command{
	Use:   "get <id>",
	Short: "Show one destination and its settings",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("destinations/"+args[0], nil)
		if err != nil {
			return withHint(err, "%s", destinationListHint)
		}
		return render(data)
	},
}

var destinationCreateCmd = &cobra.Command{
	Use:   "create --name <name> --measurement-id <G-…> --api-secret-file <file>",
	Short: "Add a GA4, Google Ads, ChatGPT Ads, Meta, TikTok or LinkedIn destination",
	Long: "GA4 (the default): each new conversion goes to a GA4 web stream as an event (purchase by default)\n" +
		"with its value, currency and transaction id. Run `p202 destination test <id>` after: GA4's\n" +
		"validation endpoint says what is wrong without recording anything.\n\n" +
		"--type google_ads sends each new conversion to Google Ads with your own OAuth client\n" +
		"(--credentials-file, a JSON file), through Google's Data Manager API: turn that API on in the client's\n" +
		"Google Cloud project. --google-api google_ads uses the Google Ads API instead, which takes conversions\n" +
		"only from projects that already uploaded some by 15 June 2026; it is the default when the credentials\n" +
		"file holds a developer_token. Then run `p202 destination connect <id>` and open the address it prints;\n" +
		"until then conversions wait. Through the Data Manager API a delivery is sent once Google takes it, and\n" +
		"becomes failed, with the reason, if Google says within a day that it did not count it.\n\n" +
		"--type openai_ads sends each new conversion to ChatGPT Ads through OpenAI's Conversions API with\n" +
		"--pixel-id and --conversions-api-key-file. By default only conversions whose click was on a\n" +
		"ChatGPT ad (it carries oppref) go; --scope all sends every conversion. OpenAI keeps the first event\n" +
		"it gets for a conversion and takes nothing older than 7 days.\n\n" +
		"--type meta_capi, tiktok_events or linkedin_capi delivers each new conversion to that platform's\n" +
		"conversions API, with --access-token-file and --pixel-id (Meta), --event-source-id (TikTok) or\n" +
		"--conversion-rule-id (LinkedIn). Each event is checked as `p202 destination check-payload` checks one, and\n" +
		"one the platform would refuse fails with the reason before it leaves. A visitor who refused consent, or who\n" +
		"may be in the EEA, the UK or Switzerland, never reaches them. With --send-user-data the visitor's IP\n" +
		"address goes too (--ip-address truncated sends its network only, which never counts as an identifier a\n" +
		"platform requires; none leaves it out). A Meta website event needs the visitor's browser, which only a\n" +
		"conversion a pixel in that browser reported has; without --action-source the server picks website or\n" +
		"system_generated from its campaigns' recent sales. None of the four takes a refund back, so a sale goes\n" +
		"net of the refunds recorded before it is sent, times one minus the expected refund share (--refund-rate;\n" +
		"left out, the account's own, learned from its refunds once it predicts better than none, else 0); one\n" +
		"refunded in full, or that replaces a sale already sent, is not sent. GA4 and Google Ads get each later\n" +
		"refund as a correction instead: GA4 a refund event, Google Ads the order's value restated\n" +
		"(through the Data Manager API a sale refunded in full goes to 0 and still counts as one conversion).",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		switch enumValue(cmd, "type") {
		case "google_ads":
			return createGoogleAdsDestination(cmd)
		case "openai_ads":
			return createOpenAiDestination(cmd)
		case "meta_capi", "tiktok_events", "linkedin_capi":
			return createAccessTokenDestination(cmd, enumValue(cmd, "type"))
		}
		if err := destinationFlagsFor(cmd, "ga4", "Add --type google_ads, openai_ads, meta_capi, tiktok_events or linkedin_capi for that kind of destination, or leave --%s out."); err != nil {
			return err
		}
		name, _ := cmd.Flags().GetString("name")
		file, _ := cmd.Flags().GetString("api-secret-file")
		if name == "" || file == "" || !cmd.Flags().Changed("measurement-id") {
			return validationError("--name, --measurement-id and --api-secret-file are required").
				WithHint("The Measurement ID and the API secret are on GA4's Admin › Data streams › your web stream.")
		}
		settings, err := destinationSettings(cmd, nil)
		if err != nil {
			return err
		}
		secret, err := readAPISecret(file)
		if err != nil {
			return err
		}
		c, err := destinationClient("create")
		if err != nil {
			return err
		}
		data, err := c.Post("destinations", map[string]interface{}{
			"type": "ga4", "name": name, "settings": settings, "credentials": map[string]interface{}{"api_secret": secret},
		})
		if err != nil {
			return err
		}
		return render(data)
	},
}

func createOpenAiDestination(cmd *cobra.Command) error {
	if err := destinationFlagsFor(cmd, "openai_ads", "Leave --%s out: it is not a ChatGPT Ads setting."); err != nil {
		return err
	}
	name, _ := cmd.Flags().GetString("name")
	file, _ := cmd.Flags().GetString("conversions-api-key-file")
	if name == "" || file == "" || !cmd.Flags().Changed("pixel-id") {
		return validationError("--name, --pixel-id and --conversions-api-key-file are required for openai_ads").
			WithHint("Both are in ChatGPT Ads Manager › Conversions: your web pixel's id, and a key under Conversions API keys.")
	}
	settings, err := destinationSettings(cmd, nil)
	if err != nil {
		return err
	}
	key, err := readConversionsAPIKey(file)
	if err != nil {
		return err
	}
	c, err := destinationClient("create")
	if err != nil {
		return err
	}
	data, err := c.Post("destinations", map[string]interface{}{
		"type": "openai_ads", "name": name, "settings": settings, "credentials": map[string]interface{}{"conversions_api_key": key},
	})
	if err != nil {
		return err
	}
	return render(data)
}

func createAccessTokenDestination(cmd *cobra.Command, typ string) error {
	t := accessTokenTypes[typ]
	if err := destinationFlagsFor(cmd, typ, "Leave --%s out: it is not a "+t.platform+" setting."); err != nil {
		return err
	}
	name, _ := cmd.Flags().GetString("name")
	file, _ := cmd.Flags().GetString("access-token-file")
	if name == "" || file == "" || !cmd.Flags().Changed(t.idFlag) {
		return validationError("--name, %s and --access-token-file are required for %s", t.required, typ).WithHint("%s", t.where)
	}
	settings, err := destinationSettings(cmd, nil)
	if err != nil {
		return err
	}
	token, err := readAccessToken(file, typ)
	if err != nil {
		return err
	}
	c, err := destinationClient("create")
	if err != nil {
		return err
	}
	data, err := c.Post("destinations", map[string]interface{}{
		"type": typ, "name": name, "settings": settings, "credentials": map[string]interface{}{"access_token": token},
	})
	if err != nil {
		return err
	}
	return render(data)
}

func createGoogleAdsDestination(cmd *cobra.Command) error {
	if err := destinationFlagsFor(cmd, "google_ads", "Leave --%s out: it is not a Google Ads setting."); err != nil {
		return err
	}
	name, _ := cmd.Flags().GetString("name")
	file, _ := cmd.Flags().GetString("credentials-file")
	if name == "" || file == "" {
		return validationError("--name and --credentials-file are required for google_ads").
			WithHint("The credentials file is JSON with oauth_client_id and oauth_client_secret. Leave --customer-id and --conversion-action out to choose them after `p202 destination connect`, with `p202 destination pick`.")
	}
	if cmd.Flags().Changed("conversion-action") && !cmd.Flags().Changed("customer-id") {
		return validationError("--conversion-action needs --customer-id: a conversion action belongs to an account").
			WithHint("Give both, or neither: after `p202 destination connect <id>`, `p202 destination pick <id>` chooses them from your Google Ads account by name.")
	}
	settings, err := destinationSettings(cmd, nil)
	if err != nil {
		return err
	}
	creds, err := readGoogleAdsCredentials(file)
	if err != nil {
		return err
	}
	c, err := destinationClient("create")
	if err != nil {
		return err
	}
	data, err := c.Post("destinations", map[string]interface{}{
		"type": "google_ads", "name": name, "settings": settings, "credentials": creds,
	})
	if err != nil {
		return err
	}
	return render(data)
}

var destinationConnectCmd = &cobra.Command{
	Use:   "connect <id>",
	Short: "Connect a Google Ads destination to your Google account (prints a consent link)",
	Long: "Prints the link to Google's consent screen for the destination's OAuth client. Open it within 10\n" +
		"minutes in a browser signed in to Prosper202 as the same user; Google sends it back to this install,\n" +
		"which stores the refresh token. Register the redirect_uri it prints on the OAuth client first.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		c, err := destinationClient("connect")
		if err != nil {
			return err
		}
		data, err := c.Post("destinations/"+args[0]+"/oauth/start", map[string]interface{}{})
		if err != nil {
			return withHint(err, "%s", destinationListHint)
		}
		return render(data)
	},
}

const destinationPickHint = "`p202 destination accounts <id>` lists the accounts, `p202 destination conversion-actions <id>` the actions; a destination must be connected first (`p202 destination connect <id>`)."

var destinationAccountsCmd = &cobra.Command{
	Use:   "accounts <id>",
	Short: "Google Ads accounts a connected destination can send to",
	Long: "Reads, from Google, the accounts the Google user you connected can open: each with its customer ID,\n" +
		"its name and, when it is reached through a manager account, that manager (its login customer ID).\n" +
		"`p202 destination pick <id> --account <name or ID>` sets one.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("destinations/"+args[0]+"/google-ads/accounts", nil)
		if err != nil {
			return googleAdsReadError(err, fmt.Sprintf("The destination must be a connected Google Ads one: `p202 destination get %s` shows its status, `p202 destination connect %s` connects it. If Google will not list the accounts, set the IDs yourself: `p202 destination update %s --customer-id <account> --conversion-action <ctId>`.", args[0], args[0], args[0]))
		}
		return render(data)
	},
}

// googleAdsReadError attaches hint to a failed Google Ads read, except to a
// 429: the server's per-key limit on these reads, whose only next step is the
// class-wide one, to wait the seconds it names (api.HintFor).
func googleAdsReadError(err error, hint string) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == http.StatusTooManyRequests {
		return err
	}
	return withHint(err, "%s", hint)
}

var destinationConversionActionsCmd = &cobra.Command{
	Use:   "conversion-actions <id>",
	Short: "List the conversion actions of a Google Ads account that take uploaded clicks",
	Long: "Reads, from Google, the enabled conversion actions that take uploaded click conversions (source Import):\n" +
		"of the destination's own account, or of --customer-id (with --login-customer-id when it is reached\n" +
		"through a manager). `p202 destination pick <id> --action <name or ID>` sets one.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		params := map[string]string{}
		for flag, key := range map[string]string{"customer-id": "customer_id", "login-customer-id": "login_customer_id"} {
			if cmd.Flags().Changed(flag) {
				v, _ := cmd.Flags().GetString(flag)
				if v == "" {
					return validationError("--%s cannot be empty", flag).WithHint("Give the 10-digit customer ID (123-456-7890), or leave the flag out for the destination's own account.")
				}
				params[key] = v
			}
		}
		if _, login := params["login_customer_id"]; login && params["customer_id"] == "" {
			return validationError("--login-customer-id needs --customer-id: it is the manager that account is reached through").
				WithHint("`p202 destination accounts %s` shows each account with its manager.", args[0])
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("destinations/"+args[0]+"/google-ads/conversion-actions", params)
		if err != nil {
			return googleAdsReadError(err, destinationPickHint)
		}
		return render(data)
	},
}

var destinationPickCmd = &cobra.Command{
	Use:   "pick <id> [--account <name or ID>] [--action <name or ID>]",
	Short: "Set a Google Ads destination's account and conversion action by name",
	Long: "Chooses from what Google lists for the connected Google user, so no ID has to be looked up:\n\n" +
		"  p202 destination pick 2 --account \"Online Store\" --action \"Store purchase\"\n" +
		"  p202 destination pick 2                      (one account and one action: both are taken)\n" +
		"  p202 destination pick 2 --action \"Sign-up\"   (keeps the account, changes the action)\n\n" +
		"A name is matched whole, ignoring case; an ID works too. Without --account the destination keeps its\n" +
		"account, or takes the only one there is; without --action it keeps its action or takes the account's\n" +
		"only one. When there are several, the error lists them. The manager an account is reached through is\n" +
		"set as its login customer ID. Another account takes none of the old one's conversion actions with it.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		body := map[string]interface{}{}
		for flag, key := range map[string]string{"account": "account", "action": "conversion_action"} {
			if cmd.Flags().Changed(flag) {
				v, _ := cmd.Flags().GetString(flag)
				if strings.TrimSpace(v) == "" {
					return validationError("--%s cannot be empty", flag).WithHint("Give a name or an ID, or leave the flag out. %s", destinationPickHint)
				}
				body[key] = v
			}
		}
		c, err := destinationClient("pick")
		if err != nil {
			return err
		}
		data, err := c.Post("destinations/"+args[0]+"/google-ads/pick", body)
		if err != nil {
			return googleAdsReadError(err, destinationPickHint)
		}
		return render(data)
	},
}

var destinationUpdateCmd = &cobra.Command{
	Use:   "update <id>",
	Short: "Update a destination's name, on/off, settings or API secret",
	Long: "Only the flags you give are applied; the rest of the settings stay as they are.\n\n" +
		"  p202 destination update 1 --disable\n" +
		"  p202 destination update 1 --campaign-id 12 --campaign-id 14 --send-user-data\n" +
		"  p202 destination update 2 --campaign-conversion-action 12=987655   (sets campaign 12's; 12= removes it)\n\n" +
		"When Google refuses a Google Ads destination's conversions because its Google Cloud project is not allowlisted\n" +
		"for the Google Ads API, send them through the Data Manager API and connect again; what waits is sent then:\n\n" +
		"  p202 destination update 3 --google-api data_manager\n" +
		"  p202 destination connect 3",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		enable, _ := cmd.Flags().GetBool("enable")
		disable, _ := cmd.Flags().GetBool("disable")
		if enable && disable {
			return validationError("--enable and --disable are exclusive").WithHint("Give one of them.")
		}
		credentialFlags := 0
		for _, f := range []string{"api-secret-file", "credentials-file", "conversions-api-key-file", "access-token-file"} {
			if cmd.Flags().Changed(f) {
				credentialFlags++
			}
		}
		if credentialFlags > 1 {
			return validationError("--api-secret-file, --credentials-file, --conversions-api-key-file and --access-token-file are exclusive: a destination has one kind of credentials").
				WithHint("--api-secret-file is a GA4 destination's, --credentials-file a Google Ads one's, --conversions-api-key-file a ChatGPT Ads one's, --access-token-file a Meta, TikTok or LinkedIn one's; `p202 destination get %s` shows its type.", args[0])
		}
		c, err := destinationClient("update")
		if err != nil {
			return err
		}
		body := map[string]interface{}{}
		if cmd.Flags().Changed("name") {
			v, _ := cmd.Flags().GetString("name")
			body["name"] = v
		}
		if enable || disable {
			body["enabled"] = enable
		}
		settingsFlags := []string{"measurement-id", "event-name", "client-id-source", "user-id-source", "param", "campaign-id", "all-campaigns", "send-user-data", "ad-user-data", "ad-personalization",
			"google-api", "customer-id", "login-customer-id", "conversion-action", "campaign-conversion-action",
			"pixel-id", "event-type", "custom-event-name", "campaign-event-type", "scope", "ppc-account-id",
			"ip-address", "action-source", "test-event-code", "event-source-id", "event-source", "conversion-rule-id", "refund-rate"}
		changed := false
		for _, f := range settingsFlags {
			changed = changed || cmd.Flags().Changed(f)
		}
		storedType := ""
		if changed || destinationTypeFlagChanged(cmd) {
			if err := c.BindTaskReads(); err != nil {
				return err
			}
			raw, err := c.Get("destinations/"+args[0], nil)
			if err != nil {
				return withHint(err, "%s", destinationListHint)
			}
			var current struct {
				Data struct {
					Type     string                 `json:"type"`
					Settings map[string]interface{} `json:"settings"`
				} `json:"data"`
			}
			if err := json.Unmarshal(raw, &current); err != nil {
				return fmt.Errorf("reading destination %s: %w", args[0], err)
			}
			if err := destinationFlagsFor(cmd, current.Data.Type, "Leave --%s out; `p202 destination get "+args[0]+"` shows the destination's type and settings."); err != nil {
				return err
			}
			storedType = current.Data.Type
			if changed {
				if body["settings"], err = destinationSettings(cmd, current.Data.Settings); err != nil {
					return err
				}
			}
		}
		if file, _ := cmd.Flags().GetString("api-secret-file"); file != "" {
			secret, err := readAPISecret(file)
			if err != nil {
				return err
			}
			body["credentials"] = map[string]interface{}{"api_secret": secret}
		}
		if file, _ := cmd.Flags().GetString("conversions-api-key-file"); file != "" {
			key, err := readConversionsAPIKey(file)
			if err != nil {
				return err
			}
			body["credentials"] = map[string]interface{}{"conversions_api_key": key}
		}
		if file, _ := cmd.Flags().GetString("access-token-file"); file != "" {
			// --access-token-file is a type flag, so the stored type was read and checked above.
			token, err := readAccessToken(file, storedType)
			if err != nil {
				return err
			}
			body["credentials"] = map[string]interface{}{"access_token": token}
		}
		if file, _ := cmd.Flags().GetString("credentials-file"); file != "" {
			creds, err := readGoogleAdsCredentials(file)
			if err != nil {
				return err
			}
			body["credentials"] = creds
		}
		if len(body) == 0 {
			return validationError("nothing to change").WithHint("Give at least one flag; `p202 destination update --help` lists them.")
		}
		data, err := c.Patch("destinations/"+args[0], body)
		if err != nil {
			return withHint(err, "%s", destinationListHint)
		}
		return render(data)
	},
}

var destinationDeleteCmd = &cobra.Command{
	Use:   "delete <id>",
	Short: "Delete a destination (unsent conversions cancelled; the log stays)",
	Args:  cobra.MaximumNArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		for _, a := range args {
			if err := destinationArg(a); err != nil {
				return err
			}
		}
		if err := destinationNoStaged("delete"); err != nil {
			return err
		}
		return bulkOrSingleDelete(cmd, "destinations", "destination")
	},
}

var destinationTestCmd = &cobra.Command{
	Use:   "test <id>",
	Short: "Send a made-up conversion to the platform's validation endpoint",
	Long: "Without --real nothing is saved: GA4's /debug/mp/collect, Google Ads' validateOnly, ChatGPT Ads' validate_only.\n" +
		"Meta and TikTok send a test event only with a test event code (their test events tool keeps it out of reports);\n" +
		"without one, and always for LinkedIn, which has no test mode, the event is built and checked and not sent.\n" +
		"For Meta, TikTok and LinkedIn the answer's forecast puts the newest 200 paid sales of the last 30 days through\n" +
		"the same checks, sending nothing: would_fail and reasons say how many real sales these settings would lose.\n\n" +
		"--real (ChatGPT Ads, with an ad connection to the pixel's account) sends a real event, which OpenAI saves and\n" +
		"counts as a conversion, then reads the account's recent events and says whether it arrived (arrived: true).\n" +
		"Every --real sends one more counted conversion. When the answer is state not_listed (OpenAI took it, but its\n" +
		"recent events, a sample of at most 50, do not show it yet) or unread (OpenAI took it, and its recent events\n" +
		"could not be read), do not send another: read again with --check-sent-at <sent_at from that answer>, which\n" +
		"only reads and sends nothing (OpenAI lists events from the last 15 minutes). A check whose read fails is an\n" +
		"error, never not_listed. state stream_off: the ad account's event stream is off, so look in Ads Manager.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		c, err := destinationClient("test")
		if err != nil {
			return err
		}
		body := map[string]interface{}{}
		if cmd.Flags().Changed("check-sent-at") {
			if real, _ := cmd.Flags().GetBool("real"); real {
				return validationError("--check-sent-at reads the event already sent and does not go with --real").
					WithHint("Drop --real: --check-sent-at only reads and sends nothing.")
			}
			sentAt, _ := cmd.Flags().GetInt64("check-sent-at")
			if sentAt <= 0 {
				return validationError("--check-sent-at must be the sent_at (Unix seconds) of the real test event's answer").
					WithHint("It is in the answer of `p202 destination test <id> --real`.")
			}
			body["check_sent_at"] = sentAt
		}
		if real, _ := cmd.Flags().GetBool("real"); real {
			body["real"] = true
			// The flag is the operator's word that a counted event is meant; the API refuses real without it.
			body["confirm_counted"] = true
		}
		data, err := c.PostUpdate("destinations/"+args[0]+"/test", nil, body)
		if err != nil {
			if _, check := body["check_sent_at"]; check {
				return withStatusHint(err, statusHint{http.StatusNotFound, "", destinationListHint},
					statusHint{http.StatusUnprocessableEntity, "check_sent_at", "Use the sent_at of the answer that --real gave; the destination's real test events are the test rows of `p202 destination deliveries <id> --kind test`."},
					statusHint{http.StatusUnprocessableEntity, "connection", "Replace the ad connection's Advertiser API key: `p202 ad-connection update <id> --api-key-file <file>` (`p202 ad-connection list` names the connection)."},
					statusHint{http.StatusUnprocessableEntity, "destination", "--check-sent-at needs a ChatGPT Ads destination with an ad connection to its pixel's account (`p202 ad-connection list`)."})
			}
			if _, real := body["real"]; real {
				if api.MayHaveRun(err) {
					return withHint(err, "%s", "The event may have been sent, and OpenAI counts each one, so do not send another yet. `p202 destination deliveries "+args[0]+" --kind test` lists it with its sent_at once the server has logged it; `p202 destination test "+args[0]+" --check-sent-at <sent_at>` then says whether it arrived, sending nothing. If none is listed after a minute, look in Ads Manager › Conversions.")
				}
				if openAINotReached(err) {
					return withHint(err, "%s", "The event may have been sent, whatever the message says: the install had no usable answer from OpenAI, which counts each event it took. Do not send another yet; look for this one in Ads Manager › Conversions first. `p202 destination deliveries "+args[0]+" --kind test` shows the attempt and why it failed (--check-sent-at cannot read a failed one).")
				}
				return withStatusHint(err, statusHint{http.StatusNotFound, "", destinationListHint},
					statusHint{http.StatusUnprocessableEntity, "real", "--real needs a ChatGPT Ads destination and an ad connection to its pixel's account (`p202 ad-connection list`)."})
			}
			return withHint(err, "%s", destinationListHint)
		}
		return render(data)
	},
}

// openAINotReached reports whether the install answered that it did not reach
// OpenAI. That covers an answer lost after the request went out as well as a
// connection never made: the server answers both the same.
func openAINotReached(err error) bool {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) || apiErr.Status != http.StatusServiceUnavailable {
		return false
	}
	details, _ := apiErr.Raw["details"].(map[string]interface{})
	return details["reason"] == "unreachable"
}

var destinationDeliveriesCmd = &cobra.Command{
	Use:   "deliveries <id>",
	Short: "A destination's delivery log: sent, pending, failed, withheld, cancelled",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		params := map[string]string{}
		for _, f := range []string{"status", "kind"} {
			if v := enumValue(cmd, f); v != "" {
				params[f] = v
			}
		}
		for flag, key := range map[string]string{"conv-id": "conv_id", "limit": "limit", "offset": "offset"} {
			if cmd.Flags().Changed(flag) {
				v, _ := cmd.Flags().GetInt(flag)
				params[key] = strconv.Itoa(v)
			}
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("destinations/"+args[0]+"/deliveries", params)
		if err != nil {
			return withHint(err, "%s", destinationListHint)
		}
		return render(data)
	},
}

var destinationResendStatuses = newEnum([]string{"failed", "withheld"})

var destinationResendCmd = &cobra.Command{
	Use:   "resend <id> (--delivery-id <n> | --status failed|withheld)",
	Short: "Resend failed or withheld conversions: one delivery, or every one of a status",
	Long: "After you fix what the platform refused (a token, an account, a conversion action), the conversions\n" +
		"that ran out of tries stay failed until they are sent again. --status takes the deliveries of the last\n" +
		"90 days, 5,000 a call (the answer's `more` says to run it again); a withheld one is checked again and\n" +
		"withheld again if it is still held back. A conversion already sent is never sent twice.\n\n" +
		"One withheld by the \"bot check\" is on a click filtered as a bot or fraud, with nothing that confirmed the\n" +
		"sale. If you know it is real, send it with --real-sale; offline conversion files then take it too.\n\n" +
		"  p202 destination deliveries 1 --status failed\n" +
		"  p202 destination resend 1 --status failed\n" +
		"  p202 destination resend 1 --delivery-id 4812\n" +
		"  p202 destination resend 1 --delivery-id 4812 --real-sale",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		status := enumValue(cmd, "status")
		byID := cmd.Flags().Changed("delivery-id")
		if byID == (status != "") {
			return validationError("pass --delivery-id for one delivery or --status for every delivery of it, not both").
				WithHint("`p202 destination deliveries %s --status failed` lists the failed ones with their delivery_id.", args[0])
		}
		realSale, _ := cmd.Flags().GetBool("real-sale")
		if realSale && !byID {
			return validationError("--real-sale is said of one delivery and needs --delivery-id").
				WithHint("`p202 destination deliveries %s --status withheld` lists the withheld ones with their delivery_id and reason.", args[0])
		}
		body := map[string]interface{}{"status": status}
		if byID {
			id, _ := cmd.Flags().GetInt("delivery-id")
			if id <= 0 {
				return validationError("--delivery-id must be a whole number greater than 0").
					WithHint("`p202 destination deliveries %s` shows each row's delivery_id.", args[0])
			}
			body = map[string]interface{}{"delivery_id": id}
			if realSale {
				body["real_sale"] = true
			}
		}
		c, err := destinationClient("resend")
		if err != nil {
			return err
		}
		data, err := c.Post("destinations/"+args[0]+"/deliveries/resend", body)
		if err != nil {
			return withHint(err, "`p202 destination deliveries %s` shows its deliveries; %s", args[0], destinationListHint)
		}
		return render(data)
	},
}

var destinationBackfillCmd = &cobra.Command{
	Use:   "backfill <id> --days <n>",
	Short: "Queue recent conversions a destination has no delivery for",
	Long: "Queues each paid conversion of the last --days that this destination's campaigns take and its log has no\n" +
		"row for, oldest first, 5,000 a call (the answer's `more` says to run it again). GA4 takes 1 to 3 days\n" +
		"(it refuses an event more than 72 hours old); ChatGPT Ads 1 to 7; Meta and TikTok 1 (they drop a repeat of\n" +
		"their pixel's event only within 48 hours, so an older sale would be counted twice); Google Ads and LinkedIn\n" +
		"1 to 90 (LinkedIn drops a repeat of an Insight Tag event only when the tag sent the same event id).\n" +
		"They go out with the cron job's runs.\n\n" +
		"  p202 destination backfill 2 --days 30",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		days, _ := cmd.Flags().GetInt("days")
		if days < 1 || days > 90 {
			return validationError("--days must be 1 to 90 (1 to 3 for a GA4 destination)").
				WithHint("Pass how many days back to send, for example --days 3.")
		}
		c, err := destinationClient("backfill")
		if err != nil {
			return err
		}
		data, err := c.Post("destinations/"+args[0]+"/backfill", map[string]interface{}{"days": days})
		if err != nil {
			return withHint(err, "%s", destinationListHint)
		}
		return render(data)
	},
}

func destinationSettingFlags(cmd *cobra.Command) {
	cmd.Flags().String("name", "", "A name for it")
	cmd.Flags().String("measurement-id", "", "GA4 web stream Measurement ID (G-…)")
	cmd.Flags().String("api-secret-file", "", "File holding the GA4 Measurement Protocol API secret; - reads piped stdin")
	cmd.Flags().String("event-name", "", "The event name: GA4's (default purchase); Meta's or TikTok's standard event (default Purchase)")
	cmd.Flags().String("client-id-source", "", "Where the GA client id is, one of {values}: click (p202.<click id>) or the c variable your landing page puts the _ga id in")
	cmd.Flags().String("user-id-source", "", "Send a user_id, one of {values}: customer sends p202c.<customer id>")
	cmd.Flags().StringArray("param", nil, "An event parameter as name=field (repeatable), field one of: "+strings.Join(destinationParamFields, ", "))
	cmd.Flags().StringArray("campaign-id", nil, "Only this campaign's conversions (from `p202 campaign list`; repeatable); none for every campaign")
	cmd.Flags().Bool("all-campaigns", false, "Every campaign's conversions (clears --campaign-id)")
	cmd.Flags().Bool("send-user-data", false, "Send SHA-256 hashes of the customer's email and phone (never the raw values)")
	cmd.Flags().String("ad-user-data", "", "Google consent signal you state for visitors outside Europe, one of {values}")
	cmd.Flags().String("ad-personalization", "", "Google consent signal you state for visitors outside Europe, one of {values}")
	cmd.Flags().String("credentials-file", "", "For google_ads: JSON file with oauth_client_id and oauth_client_secret (a developer_token is optional); - reads piped stdin")
	cmd.Flags().String("google-api", "", "For google_ads: which Google API conversions go through, one of {values}; left out on create, data_manager unless the credentials file holds a developer_token. After switching to data_manager, connect again")
	cmd.Flags().String("customer-id", "", "For google_ads: the customer ID conversions go to (123-456-7890)")
	cmd.Flags().String("login-customer-id", "", "For google_ads: the manager account your access goes through, if any")
	cmd.Flags().String("conversion-action", "", "For google_ads: conversion action ID (ctId in its address), or customers/<id>/conversionActions/<id>")
	cmd.Flags().StringArray("campaign-conversion-action", nil, "For google_ads: campaign_id=conversion_action for one campaign (repeatable); on update it is merged with the stored ones, and campaign_id= removes one")
	cmd.Flags().String("pixel-id", "", "For openai_ads: the ChatGPT Ads web pixel id (Ads Manager › Conversions); for meta_capi: the Meta pixel id (Events Manager)")
	cmd.Flags().String("conversions-api-key-file", "", "For openai_ads: file holding the Conversions API key; - reads piped stdin")
	cmd.Flags().String("event-type", "", "For openai_ads: the event type conversions are sent as, one of {values} (default order_created)")
	cmd.Flags().String("custom-event-name", "", "For openai_ads with --event-type custom: its name (lowercase letters, digits, - and _, starting and ending with a letter or digit)")
	cmd.Flags().StringArray("campaign-event-type", nil, "For openai_ads: campaign_id=event_type for one campaign (repeatable); on update it is merged with the stored ones, and campaign_id= removes one")
	cmd.Flags().String("scope", "", "For openai_ads: which conversions are sent, one of {values}")
	cmd.Flags().Int("ppc-account-id", 0, "For openai_ads with --scope source: the traffic source account whose conversions are sent (from `p202 ppc-account list`)")
	cmd.Flags().String("ip-address", "", "With --send-user-data, the visitor's IP address as it is sent, one of {values}")
	cmd.Flags().String("access-token-file", "", "For meta_capi, tiktok_events, linkedin_capi: file holding the platform's access token; - reads piped stdin")
	cmd.Flags().String("action-source", "", "For meta_capi: website (needs the visitor's browser, which only a pixel's conversion has) or system_generated for conversions reported by postback or API; left out, picked from its campaigns' recent sales; Meta checks its other sources")
	cmd.Flags().String("test-event-code", "", "For meta_capi, tiktok_events: the test events tool's code; only the test fire goes under it, real sales always go as real events (empty clears it)")
	cmd.Flags().String("event-source-id", "", "For tiktok_events: the pixel code (web) or event set id (offline, crm) from Events Manager")
	cmd.Flags().String("event-source", "", "For tiktok_events: one of {values} (default web)")
	cmd.Flags().String("conversion-rule-id", "", "For linkedin_capi: the conversion's id in Campaign Manager › Conversions")
	cmd.Flags().String("refund-rate", "", "For openai_ads, meta_capi, tiktok_events, linkedin_capi: the share of a sale expected refunded (0 to 0.9), sent off each sale's value; learned uses the account's own refunds")
	enumFlag(cmd, "ip-address", destinationIPAddress)
	enumFlag(cmd, "event-source", tiktokEventSources)
	enumFlag(cmd, "event-type", newEnum(openAiEventTypes))
	enumFlag(cmd, "scope", openAiScopes)
	enumFlag(cmd, "google-api", googleAPIs)
	enumFlag(cmd, "client-id-source", newEnum([]string{"click", "c1", "c2", "c3", "c4"}))
	enumFlag(cmd, "user-id-source", newEnum([]string{"none", "customer"}))
	enumFlag(cmd, "ad-user-data", destinationConsent)
	enumFlag(cmd, "ad-personalization", destinationConsent)
}

func init() {
	destinationSettingFlags(destinationCreateCmd)
	destinationCreateCmd.Flags().String("type", "", "Destination type, one of {values} (default ga4)")
	enumFlag(destinationCreateCmd, "type", destinationTypes)
	destinationSettingFlags(destinationUpdateCmd)
	destinationUpdateCmd.Flags().Bool("enable", false, "Turn it on")
	destinationUpdateCmd.Flags().Bool("disable", false, "Turn it off (it queues nothing; what it queued waits)")
	registerDeleteFlags(destinationDeleteCmd, "destination")
	destinationDeliveriesCmd.Flags().String("status", "", "Only this status, one of {values}")
	destinationDeliveriesCmd.Flags().String("kind", "", "Only this kind, one of {values}")
	destinationDeliveriesCmd.Flags().Int("conv-id", 0, "Only this conversion's delivery (from `p202 conversion list`)")
	destinationDeliveriesCmd.Flags().Int("limit", 50, "Rows to return (1-500)")
	destinationDeliveriesCmd.Flags().Int("offset", 0, "Rows to skip")
	enumFlag(destinationDeliveriesCmd, "status", newEnum([]string{"pending", "sent", "failed", "withheld", "cancelled"}))
	enumFlag(destinationDeliveriesCmd, "kind", newEnum([]string{"conversion", "correction", "test"}))
	destinationConversionActionsCmd.Flags().String("customer-id", "", "The account whose actions to list (123-456-7890); default the destination's own")
	destinationConversionActionsCmd.Flags().String("login-customer-id", "", "The manager account --customer-id is reached through, if any")
	destinationPickCmd.Flags().String("account", "", "The Google Ads account, by its name or customer ID")
	destinationPickCmd.Flags().String("action", "", "The conversion action, by its name or ID")
	destinationResendCmd.Flags().Int("delivery-id", 0, "The one delivery to send again (from `p202 destination deliveries`)")
	destinationResendCmd.Flags().String("status", "", "Send every delivery of this status again, one of {values}")
	enumFlag(destinationResendCmd, "status", destinationResendStatuses)
	destinationResendCmd.Flags().Bool("real-sale", false, "With --delivery-id: the sale is real although its click looks like a bot, so send it")
	destinationTestCmd.Flags().Int64("check-sent-at", 0, "Read OpenAI's recent events again for the real test event sent at this Unix time (its sent_at); sends nothing")
	destinationTestCmd.Flags().Bool("real", false, "ChatGPT Ads with an ad connection: send a real event, which OpenAI saves and counts as a conversion, and read it back")
	destinationBackfillCmd.Flags().Int("days", 0, "How many days back (1-3 for GA4, 1-7 for ChatGPT Ads, Meta and TikTok, 1-90 for Google Ads and LinkedIn)")
	destinationCmd.AddCommand(destinationListCmd, destinationGetCmd, destinationCreateCmd, destinationUpdateCmd,
		destinationDeleteCmd, destinationTestCmd, destinationDeliveriesCmd, destinationConnectCmd,
		destinationResendCmd, destinationBackfillCmd,
		destinationAccountsCmd, destinationConversionActionsCmd, destinationPickCmd)
	rootCmd.AddCommand(destinationCmd)
}
