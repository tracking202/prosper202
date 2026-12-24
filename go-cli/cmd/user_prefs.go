package cmd

import (
	"encoding/json"
	"fmt"
	"os"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// prefFlag is one `user prefs update` flag; the flag is the preference
// column it writes. TestPrefFlagsMatchThePreferenceRules holds this table to
// Prosper202\User\PreferenceRules, which the server checks every value
// against: a flag the server does not know would be refused there, and a
// choice it does not offer would be refused here first.
type prefFlag struct {
	name   string
	desc   string
	values []string // fixed choices; nil: free text
	clear  bool     // `--<name> ""` is sent, and clears the value
	hint   string   // next step printed with a value not in values
}

// accountCurrencies are UsersController::SUPPORTED_CURRENCIES.
var accountCurrencies = []string{
	"AUD", "BRL", "CAD", "CHF", "CNY", "CZK", "DKK", "EUR", "GBP", "HKD",
	"HUF", "ILS", "INR", "JPY", "MXN", "MYR", "NOK", "NZD", "PHP", "PLN",
	"RUB", "SEK", "SGD", "THB", "TRY", "TWD", "USD",
}

// dailyEmailHours are the hours the server accepts; "never" is sent as "".
// Personal settings no longer offers them: the hosted daily email report was
// switched off on 2026-10-29, and the flag is kept so existing scripts run.
var dailyEmailHours = func() []string {
	out := []string{"never"}
	for h := 0; h < 24; h++ {
		out = append(out, fmt.Sprintf("%02d", h))
	}
	return out
}()

var privacySettings = []string{"disabled", "eu", "all"}

var prefFlags = []prefFlag{
	// Personal settings
	{name: "user_tracking_domain", desc: "Domain tracking links are built on, e.g. track.example.com (\"\" uses this install's own)", clear: true},
	{name: "user_daily_email", desc: "No effect since 1.9.79: Tracking202 switched the hosted daily email report off (still accepted, and stored)", values: dailyEmailHours},
	{name: "user_keyword_searched_or_bidded", desc: "Keyword to record: the one searched or the one bid on", values: []string{"searched", "bidded"}},
	{name: "user_pref_referer_data", desc: "Referer to record: the browser's, or the t202ref link parameter", values: []string{"browser", "t202ref"}},
	{name: "user_pref_dynamic_bid", desc: "Click cost: 0 from the tracker's setup, 1 from the t202b link parameter (0 to 99.99; any other bid costs the tracker's)", values: binaryValues},
	{name: "user_pref_privacy", desc: "Every privacy switch at once: disabled, eu (European traffic only) or all traffic", values: privacySettings},
	{name: "user_pref_privacy_masking", desc: "Whose IP address and user agent are stored shortened: disabled (nobody's), eu or all", values: privacySettings},
	{name: "user_pref_privacy_cookies", desc: "Who gets no tracking cookies, whatever they answer: disabled (nobody), eu or all", values: privacySettings},
	{name: "user_pref_privacy_consent", desc: "Who is linked only after a yes, and never sent to destinations: disabled (nobody), eu or all", values: privacySettings},
	{name: "user_pref_consent_banner", desc: "Landing pages show a consent banner to visitors the privacy mode holds back: 1 on, 0 off (they stay unlinked unless your own consent tool or p202.consent(true) says yes)", values: binaryValues},
	{name: "user_pref_consent_tools", desc: "Landing pages take the answer of the page's IAB TCF v2 or Google Consent Mode tool: 1 on, 0 off", values: binaryValues},
	{name: "user_pref_consent_signals", desc: "Consent cookies (TCF, GPP, US Privacy) on clicks: restricted (for visitors who must be asked), all (everyone; Europe is asked first) or off", values: []string{"off", "restricted", "all"}},
	{name: "user_pref_visitor_cookie_days", desc: "Days the p202vid visitor cookie lasts, 1 to 395 (180 unless set); each visit that may set it starts it again"},
	{name: "user_retention_clicks_days", desc: "Delete this account's clicks after this many days: 30 to 3650, or 0 to keep them"},
	{name: "user_retention_conversions_days", desc: "Delete this account's conversions, with their clicks, after this many days (revenue in LTV stays): 30 to 3650, or 0 to keep them"},
	{name: "user_retention_ips_days", desc: "Shorten this account's stored IP addresses after this many days, and remove conversions' user agents: 1 to 3650, or 0 to keep them"},
	{name: "user_retention_identity_days", desc: "Delete this account's links between visits after this many days: 7 to 3650, or 0 to keep them"},
	{name: "user_retention_deliveries_days", desc: "Delete finished LTV webhook deliveries after this many days: 7 to 3650, or 0 to keep them"},
	{name: "user_consent_title", desc: "Consent banner title, at most 80 characters (\"\" the default wording)", clear: true},
	{name: "user_consent_text", desc: "Consent banner text, at most 600 characters (\"\" the default wording)", clear: true},
	{name: "user_consent_accept", desc: "Consent banner Accept button, at most 40 characters (\"\" the default)", clear: true},
	{name: "user_consent_reject", desc: "Consent banner Reject button, at most 40 characters (\"\" the default)", clear: true},
	{name: "user_consent_link", desc: "Consent banner privacy policy link text, at most 40 characters (\"\" the default)", clear: true},
	{name: "user_consent_policy_url", desc: "Privacy policy the consent banner links to, http:// or https:// (\"\" no link)", clear: true},
	{name: "user_pref_same_ip_fallback", desc: "When a pixel names no click: 1 credits your latest click from the visitor's IP address in the last 30 days, on the pixel's campaign when it names one (a guess, matched by same_ip), 0 credits none", values: binaryValues},
	{name: "user_pref_fast_postbacks", desc: "Answer a network's postback (pb.php, gpb.php) once it is checked and kept, and record it right after (1), or after it is recorded (0)", values: binaryValues},
	{name: "user_pref_click_id_params", desc: "Postback parameters your networks send an ad click id back in, comma-separated (aff_sub3): read when a postback's SubID is empty (\"\" for none)", clear: true},
	{name: "user_pref_cloak_referer", desc: "What a cloaked link shows as referer: origin (this domain) or never (blank)", values: []string{"origin", "never"}},
	{name: "user_pref_ad_settings", desc: "Whether the offers panel shows", values: []string{"show_all", "hide_all"},
		hint: "These set the offers panel. hide_login was removed in 1.9.81: the sign-in page has no signed-in user, so it never hid that page's ad. An admin of a paid install hides it on Account › Settings › Sign-in page ad."},
	{name: "user_account_currency", desc: "Account currency; re-prices every campaign's payout into it", values: accountCurrencies},
	// Report defaults (the report pages' saved choices)
	{name: "user_pref_time_predefined", desc: "Default report date range", values: []string{"today", "yesterday", "last7", "last14", "last30", "thismonth", "lastmonth", "thisyear", "lastyear", "alltime"}},
	{name: "user_pref_limit", desc: "Default rows per report page", values: []string{"10", "25", "50", "75", "100", "150", "200"}},
	{name: "user_cpc_or_cpv", desc: "Show costs per click (cpc) or per view (cpv, 5 decimals)", values: []string{"cpc", "cpv"}},
	{name: "chart_time_range", desc: "Overview chart resolution", values: []string{"hours", "days"}},
	// Integrations (secrets: a value here stays in shell history)
	{name: "user_slack_incoming_webhook", desc: "Slack incoming webhook URL, https:// (\"\" stops Slack notifications)", clear: true},
	{name: "ipqs_api_key", desc: "IPQualityScore API key (\"\" removes it)", clear: true},
	{name: "cb_key", desc: "ClickBank secret key; changing it resets its verification (\"\" removes it)", clear: true},
	{name: "zaxaa_api_signature", desc: "Zaxaa API signature (\"\" removes it)", clear: true},
	{name: "jvzoo_ipn_secret_key", desc: "JVZoo JVZIPN secret key, as JVZoo shows it under Seller Settings; it verifies both JVZoo URLs (\"\" removes it)", clear: true},
	{name: "paykickstart_ipn_secret_keys", desc: "PayKickstart IPN secret keys, one for each PayKickstart campaign, separated by commas; replaces every stored key (\"\" removes them all)", clear: true},
	{name: "shopify_webhook_secret", desc: "Shopify webhook signing secret, as Shopify shows it under Settings > Notifications > Webhooks; it verifies the Shopify webhook URL (\"\" removes it)", clear: true},
	// LTV › Settings
	{name: "user_ltv_customer_cparam", desc: "Tracking variable that carries a customer id: 0 off, 1-4 for c1-c4", values: []string{"0", "1", "2", "3", "4"}},
	{name: "user_ltv_personalization_fields", desc: "Fields a landing page may personalize with: comma list of first_name, last_name, company, city, country, cf:<field_key>, rec:next_offer (\"\" none)", clear: true},
	{name: "user_ltv_score_weights", desc: "Engagement score weights, volume:N,time:N,scroll:N,video:N,recency:N summing to 100 (\"\" the defaults 40/20/15/15/10)", clear: true},
	{name: "user_ltv_rec_fatigue", desc: "Next-offer fatigue: times,days such as 3,21; 0 turns it off (\"\" the defaults)", clear: true},
}

func registerPrefFlags(cmd *cobra.Command) {
	for _, f := range prefFlags {
		cmd.Flags().String(f.name, "", f.desc)
		if f.values != nil {
			var opts []enumOption
			if f.hint != "" {
				opts = append(opts, enumHint(f.hint))
			}
			enumFlag(cmd, f.name, newEnum(f.values, opts...))
		}
		if f.clear {
			allowEmpty(cmd, f.name)
		}
	}
}

func runUserPrefsUpdate(cmd *cobra.Command, args []string) error {
	userID, err := validateID(args[0])
	if err != nil {
		return err
	}
	body := map[string]interface{}{}
	for _, f := range prefFlags {
		if !cmd.Flags().Changed(f.name) {
			continue
		}
		v, _ := cmd.Flags().GetString(f.name)
		if f.values != nil {
			v = enumValue(cmd, f.name)
		}
		if f.name == "user_daily_email" && v == "never" {
			v = ""
		}
		body[f.name] = v
	}
	if len(body) == 0 {
		return validationError("no preferences specified; pass at least one flag to update").
			WithHint("%s", "`p202 user prefs update --help` lists them; `p202 user prefs get "+userID+"` shows the current values.")
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := c.Put("users/"+userID+"/preferences", body)
	if err != nil {
		return err
	}
	if err := renderPrefs(data); err != nil {
		return err
	}
	// What a change of the account's currency does to what is already
	// recorded, as the server says it (--json carries it in the answer).
	var answer struct {
		Change struct {
			Earlier string `json:"earlier_conversions"`
		} `json:"currency_change"`
	}
	if !jsonOutput && !ndjsonOutput && !quietOutput && json.Unmarshal(data, &answer) == nil && answer.Change.Earlier != "" {
		fmt.Fprintln(os.Stderr, "Note: "+answer.Change.Earlier)
	}
	return nil
}

// renderPrefs renders a preferences answer. The server serves a secret only
// as whether one is stored, {"stored": true}; a table shows that as
// (stored) or (not stored), and --json, --ndjson and --quiet get the answer
// as the API gave it.
func renderPrefs(data []byte) error {
	if jsonOutput || ndjsonOutput || quietOutput {
		return render(data)
	}
	return render(withStoredStates(data))
}

// withStoredStates puts (stored) or (not stored) in place of each
// {"stored": <bool>} in the answer's data; anything else is left as it is.
func withStoredStates(data []byte) []byte {
	var answer map[string]json.RawMessage
	if json.Unmarshal(data, &answer) != nil {
		return data
	}
	var prefs map[string]json.RawMessage
	if json.Unmarshal(answer["data"], &prefs) != nil || prefs == nil {
		return data
	}
	for key, raw := range prefs {
		var state map[string]json.RawMessage
		if json.Unmarshal(raw, &state) != nil || len(state) != 1 {
			continue
		}
		var stored bool
		if json.Unmarshal(state["stored"], &stored) != nil {
			continue
		}
		label := `"(not stored)"`
		if stored {
			label = `"(stored)"`
		}
		prefs[key] = json.RawMessage(label)
	}
	encoded, err := json.Marshal(prefs)
	if err != nil {
		return data
	}
	answer["data"] = encoded
	out, err := json.Marshal(answer)
	if err != nil {
		return data
	}
	return out
}
