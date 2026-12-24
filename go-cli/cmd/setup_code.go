package cmd

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"regexp"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// The code the UI's Setup section hands out, from the API that builds it the
// way the pages do (GET /landing-pages/{id}/code, GET
// /conversions/postback-code; capabilities features.setup_section):
//
//	p202 landing-page code <id> [--offer campaign:<id>|rotator:<id> ...]
//	p202 conversion postback-url [--type simple|advanced] [--campaign] [--amount] [--subid] [--scheme]
//	p202 conversion pixel [--type simple|advanced|universal] [--iframe] [...]
//
// Under --json (or --ndjson/--csv) each prints the API's answer as sent, so
// an agent reads every snippet; in a table-mode terminal the snippets are
// printed as text to copy, each under the sentence the page puts above it.
// Under --quiet postback-url and pixel print their one value, as a terminal
// does, and landing-page code its id, as every record's --quiet does.

// setupOfferRe is one offer of an advanced landing page, as the API reads it.
var setupOfferRe = regexp.MustCompile(`^(campaign|rotator):[1-9][0-9]{0,9}$`)

// setupMaxOffers is SetupCodeController::MAX_OFFERS.
const setupMaxOffers = 100

const setupOfferHint = "Give each offer as --offer campaign:<id> (ids from `p202 campaign list`) or --offer rotator:<id> (`p202 rotator list`), in the order they appear on the page."

// setupMachineOutput is whether the answer is printed as the API sent it.
// --quiet is not: it rendered the answer as ids, and a postback-code answer
// has none, so `conversion postback-url -q` and `conversion pixel -q` printed
// nothing and exited 0 where a script wanted the URL or the pixel.
func setupMachineOutput() bool {
	return jsonOutput || ndjsonOutput || csvOutput
}

// setupRequestError attaches the next step to a failed Setup request: a 404
// from a server that does not advertise the Setup API is that server's age,
// not a wrong id, and the class-wide "run list" hint would send the caller
// looking for an id that is fine.
// landingPageCheckLimitHint is the next step for a check refused by the
// server's per-key limit (429): when to run it again, from the answer's own
// retry_after_seconds and rate_limit. "" for any other error.
func landingPageCheckLimitHint(err error, id string) string {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) || apiErr.Status != 429 {
		return ""
	}
	wait := "the seconds the message names"
	if apiErr.RetryAfter > 0 {
		wait = fmt.Sprintf("%d seconds", apiErr.RetryAfter)
	}
	limit := ""
	if rate, ok := apiErr.Raw["rate_limit"].(map[string]interface{}); ok {
		if n, ok := rate["limit"].(float64); ok && n >= 1 {
			if window, ok := rate["window_seconds"].(float64); ok && window >= 1 {
				limit = fmt.Sprintf(" (%d pages every %d seconds)", int(n), int(window))
			}
		}
	}
	return fmt.Sprintf("Nothing was fetched: this API key has had as many landing pages fetched as it may%s. "+
		"Wait %s, then run `p202 landing-page check %s` again. A page checked in the last 30 seconds is answered "+
		"from that check at once, without counting.", limit, wait, id)
}

func setupRequestError(c *api.Client, err error, page string) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) {
		return err
	}
	if apiErr.Status == 404 && !c.SupportsCapability("features", "setup_section") && c.CapabilitiesError() == nil {
		return withHint(err, "This server has no Setup API (capabilities features.setup_section): upgrade Prosper202, or copy the code from %s in the UI.", page)
	}
	if apiErr.Status == 404 {
		if hint := setupNotFoundHint(apiErr.Message); hint != "" {
			return withHint(err, "%s", hint)
		}
	}
	if hint := setupPermissionHint(apiErr); hint != "" {
		return withHint(err, "%s", hint)
	}
	if apiErr.Status == 422 {
		for field, message := range apiErr.FieldErrors {
			if field == "offers" || strings.HasPrefix(field, "offers[") {
				return withHint(err, "%s", setupOfferHint)
			}
			if field == "postback_id" {
				return withHint(err, "%s", savedPostbackListHint+" It needs a role with access_to_api_integrations and a key with conversions:write.")
			}
			if (field == "pixel_code" || field == "correction_url") && postbackAddressRefused(message) {
				flag := "--code"
				if field == "correction_url" {
					flag = "--correction-url"
				}
				return withHint(err, "Point %s at the network's public postback URL: this server sends postbacks only to public addresses, never to a private, loopback, link-local or metadata one, or to a local name. An operator whose receiver is on their own network can allow that network with P202_WEBHOOK_ALLOW_NETWORKS in 202-config.php.", flag)
			}
		}
	}
	return err
}

// setupPermissionHint names the roles that hold the permission a Setup route
// refused for, as the installer seeds them (DataSeeder::seedRolePermissions);
// "" for any other error.
func setupPermissionHint(apiErr *api.APIError) string {
	if apiErr.Status != 403 {
		return ""
	}
	for _, p := range []struct{ permission, roles string }{
		{"'remove_traffic_source'", "remove_traffic_source (Super user or Admin), as Setup > Traffic Sources does to remove a source or one of its variables"},
		{"'access_to_setup_section'", "access_to_setup_section (Super user, Admin or Campaign manager), as the Setup pages do"},
	} {
		if strings.Contains(apiErr.Message, p.permission) {
			return fmt.Sprintf("The key's user needs a role with %s: `p202 user role list` shows the roles, `p202 user role assign <user_id> <role_id>` grants one.", p.roles)
		}
	}
	return ""
}

// postbackAddressRefused is whether a pixel field error is the postback
// sender's address rule (WebhookGuard::postbackRefusal()'s sentences).
func postbackAddressRefused(message string) bool {
	return strings.Contains(message, "Postbacks are only sent to public") || strings.Contains(message, "single-label name")
}

// setupNotFound reads which record a Setup 404 names (the controllers' own
// sentences), so the hint can name the command that lists that record: the
// class-wide "run list" would name the failing command's sibling, which for
// `ppc-account pixel list 99` is itself.
var setupNotFound = []struct {
	re   *regexp.Regexp
	hint string
}{
	{regexp.MustCompile(`^Variable \d+ not found on traffic source (\d+)$`), "`p202 ppc-network variable list %s` lists that traffic source's variables and their ids."},
	{regexp.MustCompile(`^Pixel \d+ not found on traffic source account (\d+)$`), "`p202 ppc-account pixel list %s` lists that account's pixels and their ids."},
	{regexp.MustCompile(`^Traffic source account \d+ not found$`), "No live traffic source account of yours has that id: `p202 ppc-account list` lists them."},
	{regexp.MustCompile(`^Traffic source \d+ not found$`), "No live traffic source of yours has that id: `p202 ppc-network list` lists them."},
	{regexp.MustCompile(`^Landing page \d+ not found$`), "No live landing page of yours has that id: `p202 landing-page list` lists them (the public lpip= id works too)."},
}

func setupNotFoundHint(message string) string {
	for _, nf := range setupNotFound {
		if m := nf.re.FindStringSubmatch(message); m != nil {
			if len(m) > 1 {
				return fmt.Sprintf(nf.hint, m[1])
			}
			return nf.hint
		}
	}
	return ""
}

func newLandingPageCodeCmd(entity crudEntity) *cobra.Command {
	cmd := &cobra.Command{
		Use:   "code <id>",
		Short: "Print a landing page's tracking code (Setup > Get LP Code)",
		Long: "Prints what Setup > Get LP Code hands out for the landing page: the script to put\n" +
			"above </body> of the page visitors arrive on, and the ways out to the offer.\n\n" +
			"A simple page (landing_page_type 0) links out to its own campaign: an outbound link\n" +
			"(go.php?lpip=), a PHP redirect page, or a JavaScript redirect page.\n" +
			"An advanced page (landing_page_type 1) links out to each offer you name, in order:\n" +
			"  --offer campaign:<id>  a campaign (`p202 campaign list`), via go.php?acip=\n" +
			"  --offer rotator:<id>   a redirector (`p202 rotator list`), via go.php?rpi=\n" +
			"each with its own outbound link and PHP redirect page.\n\n" +
			"The links are scheme-relative (//host/...), as the page writes them, so they work on\n" +
			"an http or an https landing page. Accepts the internal landing_page_id, or the public\n" +
			"id the code carries (lpip=). Needs a role with access_to_setup_section.",
		Example: "  p202 landing-page code 12\n" +
			"  p202 landing-page code 14 --offer campaign:3 --offer rotator:2\n" +
			"  p202 landing-page code 14 --offer campaign:3,campaign:5 --json",
		Args: cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			id, err := validateID(args[0])
			if err != nil {
				return err
			}
			offers, _ := cmd.Flags().GetStringSlice("offer")
			if len(offers) > setupMaxOffers {
				return validationError("at most %d offers at once, got %d", setupMaxOffers, len(offers))
			}
			for i, offer := range offers {
				if !setupOfferRe.MatchString(offer) {
					return validationError("--offer %q (offer %d) is not campaign:<id> or rotator:<id>", offer, i+1).WithHint("%s", setupOfferHint)
				}
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			params := map[string]string{}
			if len(offers) > 0 {
				params["offers"] = strings.Join(offers, ",")
			}
			data, err := c.Get("landing-pages/"+id+"/code", params)
			if err != nil && isNotFoundErr(err) {
				if internal := resolvePublicID(c, entity, id); internal != "" && internal != id {
					// Said, not silent, as `landing-page get` says it.
					fmt.Fprintf(os.Stderr, "No landing page has id %s; showing landing page %s, whose public %s is %s.\n",
						id, internal, entity.PublicIDField, id)
					data, err = c.Get("landing-pages/"+internal+"/code", params)
				}
			}
			if err != nil {
				return setupRequestError(c, err, "Setup > Get LP Code")
			}
			// --quiet prints the landing page's id, as every record's does:
			// the code is several snippets, none of which stands for the rest.
			if setupMachineOutput() || quietOutput {
				return render(data)
			}
			return printLandingPageCode(data)
		},
	}
	cmd.Flags().StringSlice("offer", nil, "An advanced page's offer, campaign:ID or rotator:ID; repeat the flag (or comma-separate) for each, in order")
	return cmd
}

func newLandingPageCheckCmd(entity crudEntity) *cobra.Command {
	return &cobra.Command{
		Use:   "check <id>",
		Short: "Check that a landing page carries its tracking code (Setup > Get LP Code's Check my page)",
		Long: "Has the server fetch the landing page's saved URL and read its HTML for the code\n" +
			"`p202 landing-page code` prints. The answer says what was found:\n" +
			"  present        the current code for this landing page\n" +
			"  legacy         the older landing.js code, which still works\n" +
			"  mixed          this page's code and another landing page's\n" +
			"  other_tracker  this page's id, loaded from another tracking domain\n" +
			"  wrong_id       only another landing page's code\n" +
			"  commented      the code only inside an HTML comment\n" +
			"  absent         no code\n" +
			"  error          the page could not be fetched (the message says why)\n\n" +
			"The answer is kept, and Setup > Landing Pages shows it beside the page. Only public\n" +
			"addresses are fetched. Code a tag manager adds after the page loads is not seen.\n" +
			"The command exits 0 whatever was found; read `found` or `status` under --json.\n" +
			"A page checked in the last 30 seconds is answered from that check (`fetched: false`,\n" +
			"with `fetch_again_in_seconds`) rather than fetched again. Each API key may have 10 pages\n" +
			"fetched a minute; past that the server answers 429 and the error says when to try again.\n" +
			"Accepts the internal landing_page_id, or the public id the code carries (lpip=).\n" +
			"Needs a role with access_to_setup_section; a read-only key may run it.",
		Example: "  p202 landing-page check 12\n" +
			"  p202 landing-page check 12 --json",
		Args: cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			id, err := validateID(args[0])
			if err != nil {
				return err
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			data, err := c.Post("landing-pages/"+id+"/check", nil)
			if err != nil && isNotFoundErr(err) {
				if internal := resolvePublicID(c, entity, id); internal != "" && internal != id {
					fmt.Fprintf(os.Stderr, "No landing page has id %s; checking landing page %s, whose public %s is %s.\n",
						id, internal, entity.PublicIDField, id)
					data, err = c.Post("landing-pages/"+internal+"/check", nil)
				}
			}
			if err != nil {
				if hint := landingPageCheckLimitHint(err, id); hint != "" {
					return withHint(err, "%s", hint)
				}
				return setupRequestError(c, err, "Setup > Get LP Code")
			}
			if setupMachineOutput() || quietOutput {
				return render(data)
			}
			var check struct {
				Data struct {
					LandingPageID int    `json:"landing_page_id"`
					URL           string `json:"landing_page_url"`
					Status        string `json:"status"`
					Message       string `json:"message"`
					Note          string `json:"note"`
				} `json:"data"`
			}
			if err := json.Unmarshal(data, &check); err != nil || check.Data.Status == "" {
				return &CLIError{Category: "server", ExitCode: ExitServer,
					Message: fmt.Sprintf("the server's answer is not a landing page check (%v)", err),
					Hint:    "Check the server with `p202 system health`; rerun with --json to see what it sent."}
			}
			fmt.Printf("Landing page %d (%s): %s\n%s\n", check.Data.LandingPageID, check.Data.URL, check.Data.Status, check.Data.Message)
			if check.Data.Note != "" {
				fmt.Println(check.Data.Note)
			}
			return nil
		},
	}
}

type landingPageCode struct {
	Data struct {
		LandingPageID      int             `json:"landing_page_id"`
		LandingPageType    string          `json:"landing_page_type"`
		Nickname           string          `json:"landing_page_nickname"`
		URL                string          `json:"landing_page_url"`
		Loader             string          `json:"loader"`
		LoaderDeferred     string          `json:"loader_deferred_pixel"`
		PurLink            *string         `json:"purlink"`
		OutboundLink       string          `json:"outbound_link"`
		OutboundPHP        string          `json:"outbound_php"`
		OutboundJavascript string          `json:"outbound_javascript"`
		Segments           json.RawMessage `json:"segments"`
		Offers             []struct {
			Position     int     `json:"position"`
			Type         string  `json:"type"`
			ID           int     `json:"id"`
			Name         string  `json:"name"`
			PurLink      *string `json:"purlink"`
			OutboundLink string  `json:"outbound_link"`
			OutboundPHP  string  `json:"outbound_php"`
		} `json:"offers"`
	} `json:"data"`
}

// printLandingPageCode prints the code as the page lays it out, as text.
func printLandingPageCode(data []byte) error {
	var code landingPageCode
	if err := json.Unmarshal(data, &code); err != nil || code.Data.Loader == "" {
		return &CLIError{Category: "server", ExitCode: ExitServer,
			Message: fmt.Sprintf("the server's answer is not landing-page code (%v)", err),
			Hint:    "Check the server with `p202 system health`; rerun with --json to see what it sent."}
	}
	d := code.Data
	var b strings.Builder
	fmt.Fprintf(&b, "Landing page %d %q (%s): %s\n", d.LandingPageID, d.Nickname, d.LandingPageType, d.URL)
	b.WriteString("Test every link yourself before you run traffic to it.\n\n")
	b.WriteString("1. Landing page code\n")
	b.WriteString("Put this right above the </body> tag of ONLY the page your visitors first arrive on, not in a template every page of the site includes.\n\n")
	b.WriteString(strings.TrimSpace(d.Loader) + "\n\n")
	if d.LoaderDeferred != "" {
		b.WriteString("With the deferred pixel (instead of the code above): after a PurLink click the offer opens in a new tab, and this page fires your traffic source's pixels when the network's postback reports the conversion.\n\n")
		b.WriteString(strings.TrimSpace(d.LoaderDeferred) + "\n\n")
	}
	if d.LandingPageType == "simple" {
		b.WriteString("2. Link out to the offer: choose one.\n\n")
		if d.PurLink != nil && *d.PurLink != "" {
			b.WriteString("PurLink: link straight to the offer, no tracker redirect (the landing page code fills in [[subid]] and other tokens)\n")
			b.WriteString(*d.PurLink + "\n" + purLinkSubidWarning(*d.PurLink) + "\n")
		}
		b.WriteString("Option 1: outbound redirect link (use it as the link to the offer on your page)\n")
		b.WriteString(d.OutboundLink + "\n\n")
		b.WriteString("Option 2: outbound PHP redirect (save it as a page on your site, e.g. redirect.php, and link to that page; hides your offer link)\n")
		b.WriteString(strings.TrimSpace(d.OutboundPHP) + "\n\n")
		b.WriteString("Option 3: outbound JavaScript redirect (a page that lets other tracking tags fire before the visitor leaves)\n")
		b.WriteString(strings.TrimSpace(d.OutboundJavascript) + "\n\n")
	} else {
		b.WriteString("2. Link out to each offer: use its outbound link as that offer's link on your page, or save its PHP redirect as a page on your site and link to that.\n\n")
		for _, o := range d.Offers {
			fmt.Fprintf(&b, "Offer %d: %s %d %q\n", o.Position, o.Type, o.ID, o.Name)
			if o.PurLink != nil && *o.PurLink != "" {
				b.WriteString("PurLink (straight to the offer):\n" + *o.PurLink + "\n" + purLinkSubidWarning(*o.PurLink))
			}
			b.WriteString("Outbound link:\n" + o.OutboundLink + "\n")
			b.WriteString("PHP redirect:\n" + strings.TrimSpace(o.OutboundPHP) + "\n\n")
		}
	}
	if segments := orderedStrings(d.Segments); len(segments) > 0 {
		b.WriteString("Dynamic content: the loader fills any element named after one of these, e.g.\n")
		b.WriteString("  <span name=\"t202Country\" t202Default=\"Your Country\">Your Country</span>\n")
		for _, kv := range segments {
			fmt.Fprintf(&b, "  %-17s %s\n", kv[0], kv[1])
		}
	}
	fmt.Print(b.String())
	return nil
}

var purLinkSubid = regexp.MustCompile(`(?i)(\[\[|%5b%5b)subid(\]\]|%5d%5d)`)

// purLinkSubidWarning says so when a PurLink cannot carry the click back.
func purLinkSubidWarning(link string) string {
	if purLinkSubid.MatchString(link) {
		return ""
	}
	return "Add [[subid]] to the campaign URL where your network takes its SubID, or its conversions cannot be matched to the click.\n"
}

// orderedStrings reads a JSON object of strings in the order it was sent (a
// Go map would not keep it): the segments come in the page's order, the
// visitor's country first. Anything else reads as nothing to list.
func orderedStrings(raw json.RawMessage) [][2]string {
	dec := json.NewDecoder(bytes.NewReader(raw))
	if tok, err := dec.Token(); err != nil || tok != json.Delim('{') {
		return nil
	}
	var out [][2]string
	for dec.More() {
		key, err := dec.Token()
		if err != nil {
			return nil
		}
		var value string
		if err := dec.Decode(&value); err != nil {
			return nil
		}
		name, _ := key.(string)
		out = append(out, [2]string{name, value})
	}
	return out
}

// postbackCode is GET /conversions/postback-code's answer.
type postbackCode struct {
	Data struct {
		Scheme     string `json:"scheme"`
		CampaignID *int   `json:"campaign_id"`
		// Why the URLs leave out p202_token: a key without conversions:write.
		TokenWithheld string `json:"postback_token_withheld"`
		// This read replaced a credential it could not open: said once.
		Recovered string `json:"postback_auth_recovered"`
		Simple    struct {
			Pixel       string `json:"pixel"`
			PostbackURL string `json:"postback_url"`
		} `json:"simple"`
		Advanced struct {
			Pixel       string `json:"pixel"`
			PostbackURL string `json:"postback_url"`
		} `json:"advanced"`
		Universal struct {
			Javascript string `json:"javascript"`
			Iframe     string `json:"iframe"`
		} `json:"universal"`
	} `json:"data"`
}

var postbackTypes = []string{"simple", "advanced", "universal"}

// registerPostbackCodeFlags adds the page's choices: the pixel type, the
// campaign the advanced pixel reports under, the amount, the sub id macro and
// the protocol.
func registerPostbackCodeFlags(cmd *cobra.Command, types []string, typeHint string) {
	cmd.Flags().String("type", "", "Pixel type: "+strings.Join(types, ", ")+" (default simple; advanced when --campaign is given)")
	enumFlag(cmd, "type", newEnum(types, enumHint(typeHint)))
	cmd.Flags().String("campaign", "", "Campaign ID the advanced pixel reports under (fills cid; from p202 campaign list)")
	cmd.Flags().String("amount", "", "Amount: a number, or your network's payout macro such as {payout}; empty pays the campaign's payout")
	cmd.Flags().String("subid", "", "Your network's sub id macro, such as {aff_sub}, #s1#, xxC1xx or [=SID=]; empty leaves subid= for you to fill")
	cmd.Flags().String("scheme", "", "http or https (default: the scheme the tracking domain is reached on)")
	enumFlag(cmd, "scheme", newEnum([]string{"http", "https"}))
	cmd.Flags().String("postback-id", "", "A saved postback whose id and token it carries (from `p202 conversion saved-postback list`); default your account's")
	emptyHint(cmd, "postback-id", "Omit --postback-id for your account's own token.")
}

// postbackCodeQuery reads the choices, before any request: the pixel type,
// and the query the API takes.
func postbackCodeQuery(cmd *cobra.Command) (string, map[string]string, error) {
	kind, _ := cmd.Flags().GetString("type")
	campaign, _ := cmd.Flags().GetString("campaign")
	if kind == "" {
		kind = "simple"
		if campaign != "" {
			kind = "advanced"
		}
	}
	params := map[string]string{}
	if campaign != "" {
		if kind != "advanced" {
			return "", nil, validationError("--campaign fills the advanced pixel's cid; the %s pixel has none", kind).
				WithHint("Use --type advanced with --campaign, or drop --campaign.")
		}
		id, err := validateID(campaign)
		if err != nil {
			return "", nil, withHint(err, "--campaign is a campaign id from `p202 campaign list`.")
		}
		params["campaign_id"] = id
	}
	if v, _ := cmd.Flags().GetString("postback-id"); v != "" {
		if err := savedPostbackID(v); err != nil {
			return "", nil, err
		}
		params["postback_id"] = v
	}
	for _, name := range []string{"amount", "subid", "scheme"} {
		if v, _ := cmd.Flags().GetString(name); v != "" {
			params[name] = v
		}
	}
	return kind, params, nil
}

// fetchPostbackCode asks the API for the snippets and reads its answer.
func fetchPostbackCode(params map[string]string) ([]byte, *postbackCode, error) {
	c, err := api.NewFromConfig()
	if err != nil {
		return nil, nil, err
	}
	data, err := c.Get("conversions/postback-code", params)
	if err != nil {
		return nil, nil, setupRequestError(c, err, "Setup > Postback / Pixel")
	}
	var code postbackCode
	if err := json.Unmarshal(data, &code); err != nil || code.Data.Simple.PostbackURL == "" {
		return nil, nil, &CLIError{Category: "server", ExitCode: ExitServer,
			Message: fmt.Sprintf("the server's answer is not postback code (%v)", err),
			Hint:    "Check the server with `p202 system health`; rerun with --json to see what it sent."}
	}
	return data, &code, nil
}

var conversionPostbackURLCmd = &cobra.Command{
	Use:   "postback-url",
	Short: "Print the server-to-server postback URL to give the network or advertiser that reports your conversions (Setup > Postback / Pixel)",
	Long: "Prints the postback URL Setup > Postback / Pixel shows: gpb.php on this install's\n" +
		"tracking domain, which the network calls with the conversion's sub id (and amount).\n\n" +
		"  --subid   the network's sub id macro, e.g. {aff_sub} (HasOffers), #s2# (Cake)\n" +
		"  --amount  a number or the network's payout macro, e.g. {payout}; empty pays the\n" +
		"            campaign's payout\n" +
		"  --campaign <id>  the advanced postback, which also carries cid\n" +
		"  --postback-id <id>  a saved postback's URL, with its own id and token\n" +
		"  --sid     name the sub id parameter sid instead of subid, for a network whose\n" +
		"            postback form takes only sid. The postback reads either name.\n\n" +
		"The network replaces its macro with the click id when it calls the URL, so give it\n" +
		"the URL as printed.\n\n" +
		"Stdout is the URL alone, under --quiet too; --json prints every pixel and postback\n" +
		"the page shows. Needs a role with access_to_setup_section.",
	Example: "  p202 conversion postback-url --subid '{aff_sub}' --amount '{payout}'\n" +
		"  p202 conversion postback-url --subid '{aff_sub}' --sid\n" +
		"  p202 conversion postback-url --campaign 3 --subid '#s2#'",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		kind, params, err := postbackCodeQuery(cmd)
		if err != nil {
			return err
		}
		data, code, err := fetchPostbackCode(params)
		if err != nil {
			return err
		}
		sid, _ := cmd.Flags().GetBool("sid")
		if setupMachineOutput() {
			if sid {
				if data, err = postbackCodeWithSid(data); err != nil {
					return err
				}
			}
			return render(data)
		}
		url := code.Data.Simple.PostbackURL
		if kind == "advanced" {
			url = code.Data.Advanced.PostbackURL
		}
		name := "subid"
		if sid {
			if url, err = withSidParameter(url); err != nil {
				return err
			}
			name = "sid"
		}
		fmt.Fprintf(os.Stderr, "Server-to-server postback URL, %s (give this to your network):\n", kind)
		if params["subid"] == "" {
			fmt.Fprintf(os.Stderr, "  %s= is empty: put your network's sub id macro after it, or rerun with --subid.\n", name)
		}
		if kind == "advanced" && params["campaign_id"] == "" {
			fmt.Fprintln(os.Stderr, "  cid= is empty: rerun with --campaign <id> for the campaign this postback reports under.")
		}
		if !sid {
			fmt.Fprintln(os.Stderr, "  If the network only supports sid, rerun with --sid.")
		}
		noteTokenChanges(code)
		fmt.Println(url)
		return nil
	},
}

var subidParameterRe = regexp.MustCompile(`([?&])subid=`)

// withSidParameter renames the URL's subid parameter to sid, which gpb.php
// reads when no subid is sent.
func withSidParameter(url string) (string, error) {
	at := subidParameterRe.FindStringIndex(url)
	if at == nil {
		return "", &CLIError{Category: "server", ExitCode: ExitServer,
			Message: "the server's postback URL has no subid parameter to name sid",
			Hint:    "Run it without --sid to see the URL the server gives."}
	}
	return url[:at[0]+1] + "sid=" + url[at[1]:], nil
}

// postbackCodeWithSid is the API's answer with both postback URLs' subid
// parameter named sid; everything else is as the server sent it.
func postbackCodeWithSid(data []byte) ([]byte, error) {
	var answer map[string]json.RawMessage
	var body map[string]json.RawMessage
	if err := json.Unmarshal(data, &answer); err != nil {
		return nil, fmt.Errorf("reading the postback code: %w", err)
	}
	if err := json.Unmarshal(answer["data"], &body); err != nil {
		return nil, fmt.Errorf("reading the postback code: %w", err)
	}
	for _, kind := range []string{"simple", "advanced"} {
		var snippets map[string]json.RawMessage
		var url string
		if err := json.Unmarshal(body[kind], &snippets); err != nil {
			return nil, fmt.Errorf("reading the %s postback: %w", kind, err)
		}
		if err := json.Unmarshal(snippets["postback_url"], &url); err != nil {
			return nil, fmt.Errorf("reading the %s postback: %w", kind, err)
		}
		url, err := withSidParameter(url)
		if err != nil {
			return nil, err
		}
		if snippets["postback_url"], err = json.Marshal(url); err != nil {
			return nil, fmt.Errorf("encoding the %s postback: %w", kind, err)
		}
		if body[kind], err = json.Marshal(snippets); err != nil {
			return nil, fmt.Errorf("encoding the %s postback: %w", kind, err)
		}
	}
	var err error
	if answer["data"], err = json.Marshal(body); err != nil {
		return nil, fmt.Errorf("encoding the postback code: %w", err)
	}
	return json.Marshal(answer)
}

var conversionPixelCmd = &cobra.Command{
	Use:   "pixel",
	Short: "Print the conversion pixel for your thank-you page (Setup > Postback / Pixel)",
	Long: "Prints the pixel Setup > Postback / Pixel shows, to put on the conversion or\n" +
		"thank-you page:\n\n" +
		"  --type simple     an image pixel (gpx.php): one click tracked at a time (default)\n" +
		"  --type advanced   the same with cid (--campaign): several clicks at once\n" +
		"  --type universal  the universal smart pixel (upx.php), which also fires your\n" +
		"                    traffic sources' pixels: a JavaScript tag with a fallback for\n" +
		"                    browsers without JavaScript, or a plain iframe with --iframe\n\n" +
		"Stdout is the pixel alone, under --quiet too: the image or iframe tag on one line,\n" +
		"or the universal JavaScript tag as the page writes it (a <script> block and its\n" +
		"<noscript> fallback, over several lines); --json prints every pixel and postback\n" +
		"the page shows.\n" +
		"Needs a role with access_to_setup_section.",
	Example: "  p202 conversion pixel\n" +
		"  p202 conversion pixel --type advanced --campaign 3 --amount 12.50\n" +
		"  p202 conversion pixel --type universal --iframe",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		kind, params, err := postbackCodeQuery(cmd)
		if err != nil {
			return err
		}
		iframe, _ := cmd.Flags().GetBool("iframe")
		if iframe && kind != "universal" {
			return validationError("--iframe chooses between the universal pixel's two forms; the %s pixel is an image", kind).
				WithHint("Use --type universal --iframe, or drop --iframe.")
		}
		data, code, err := fetchPostbackCode(params)
		if err != nil {
			return err
		}
		if setupMachineOutput() {
			return render(data)
		}
		noteTokenChanges(code)
		switch {
		case kind == "simple":
			fmt.Fprintln(os.Stderr, "Global tracking pixel (put it on the conversion or thank-you page):")
			fmt.Println(code.Data.Simple.Pixel)
		case kind == "advanced":
			fmt.Fprintln(os.Stderr, "Advanced global tracking pixel (put it on the conversion or thank-you page):")
			fmt.Println(code.Data.Advanced.Pixel)
		case iframe:
			fmt.Fprintln(os.Stderr, "Iframe universal smart pixel (put it on the conversion or thank-you page):")
			fmt.Println(code.Data.Universal.Iframe)
		default:
			fmt.Fprintln(os.Stderr, "JavaScript universal smart pixel (put it on the conversion or thank-you page):")
			fmt.Println(code.Data.Universal.Javascript)
		}
		return nil
	},
}

// noteTokenChanges says on stderr when the server left the postback token
// out of the URLs because this key may not write conversions, and when this
// read replaced a stored token it could not open.
func noteTokenChanges(code *postbackCode) {
	if code.Data.Recovered != "" {
		fmt.Fprintln(os.Stderr, "  "+code.Data.Recovered)
	}
	if code.Data.TokenWithheld != "" {
		fmt.Fprintln(os.Stderr, "  "+code.Data.TokenWithheld)
	}
}

func init() {
	registerPostbackCodeFlags(conversionPostbackURLCmd, []string{"simple", "advanced"},
		"The universal smart pixel has no postback URL; print it with `p202 conversion pixel --type universal`.")
	conversionPostbackURLCmd.Flags().Bool("sid", false, "Name the sub id parameter sid instead of subid, for a network whose postback form takes only sid")
	registerPostbackCodeFlags(conversionPixelCmd, postbackTypes,
		"simple is the image pixel, advanced adds the campaign (--campaign), universal also fires your traffic sources' pixels.")
	conversionPixelCmd.Flags().Bool("iframe", false, "Print the universal pixel's plain iframe instead of its JavaScript tag")
	conversionCmd.AddCommand(conversionPixelCmd)
}
