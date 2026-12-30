package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// botClickPlatforms are BotClickRequest::platforms(); botClickPlaceBy BotClickAnswer::PLACE_BY; botClickPrints what
// --print writes instead of the table: the review request, the addresses to exclude, the placements to exclude.
var (
	botClickPlatforms = []string{"google", "microsoft", "meta", "tiktok", "other"}
	botClickPlaceBy   = []string{"referer", "c1", "c2", "c3", "c4", "utm_source", "utm_medium", "utm_content", "utm_term"}
	botClickPrints    = []string{"request", "exclusions", "placement-exclusions"}
)

// botClickCountry and botClickCPC are what BotClickAnswer::options() reads as a country code and a cost per click.
var (
	botClickCountry = regexp.MustCompile(`^[A-Za-z]{2}$`)
	botClickCPC     = regexp.MustCompile(`^[0-9]{1,9}(\.[0-9]{1,6})?$`)
)

// BotClickAnswer's limits: the rows listed, the countries --targets names, and an --account's length.
const (
	botClickMaxLimit   = 500
	botClickMaxTargets = 100
	botClickMaxAccount = 64
)

var reportBotClicksCmd = &cobra.Command{
	Use:   "bot-clicks",
	Short: "Score clicks for bot likelihood, with exclusions and a review request",
	Long: "Scores every click in the window (default the last 30 days, at most 200,000 clicks) from what this install\n" +
		"recorded: Prosper202's bot check (5) and the always-filtered list (5), a data-centre or hosting network or a\n" +
		"crawler range (4), another click from the same address within a minute (3), three or more from it in a day (3),\n" +
		"the small hours, 1 to 5 AM in every timezone of the visitor's country (1), a landing page visit that went no further (1), and,\n" +
		"with --targets, a country outside the ones targeted (2). A click scoring 5 or more is a likely bot, 3 or 4\n" +
		"suspect; one that converted loses 3, unless the bot check caught it. A masked address skips the address checks\n" +
		"and is never excluded.\n\n" +
		"The table lists the addresses with likely or suspect clicks, the costliest likely ones first (--placements for\n" +
		"the placements), and a note sums up. Costs are the clicks' own; --cpc prices clicks with none recorded.\n" +
		"--platform picks the ad platform the exclusions and the review request are written for; --print request,\n" +
		"exclusions (the addresses) or placement-exclusions prints that text alone, one entry a line. Nothing is sent and nothing is changed on any platform.",
	Example: "  p202 report bot-clicks --period last7\n" +
		"  p202 report bot-clicks --targets US,CA --cpc 1.20 --platform microsoft\n" +
		"  p202 report bot-clicks --print request --account 123-456-7890",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params, err := botClickParams(cmd)
		if err != nil {
			return err
		}
		print := enumValue(cmd, "print")
		byPlacement, _ := cmd.Flags().GetBool("placements")
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		client, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := client.Get("reports/bot-clicks", params)
		if err != nil {
			return botClickRequestError(client, err)
		}
		if (jsonOutput || ndjsonOutput) && print == "" {
			return render(data)
		}
		var answer botClickAnswer
		dec := json.NewDecoder(strings.NewReader(string(data)))
		dec.UseNumber()
		if err := dec.Decode(&answer); err != nil || answer.Summary == nil || answer.Exclusions == nil || answer.Request == nil {
			if err == nil {
				err = errors.New("no summary, exclusions or request")
			}
			return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: fmt.Sprintf("the bot click report could not be read (%v)", err),
				Hint:    "The server answered something other than a bot click report. Check it with `p202 system health`, or read the answer with --json."}
		}
		if print == "request" && answer.Summary.Likely == 0 {
			// a request about no clicks would ask the platform to review nothing; stdout stays empty to paste from
			fmt.Fprintln(cmd.ErrOrStderr(), "No click scored as a likely bot, so there is no review request to send.")
			return nil
		}
		if print != "" {
			// stdout stays the text alone, to paste; the notice goes beside it, under --json too.
			if notice := botClickScopeNotice(answer); notice != "" {
				fmt.Fprintln(cmd.ErrOrStderr(), notice)
			}
			return printBotClicks(cmd.OutOrStdout(), answer, print)
		}
		rows := answer.Data
		if byPlacement {
			rows = answer.Placements
		}
		table, err := json.Marshal(map[string]interface{}{"data": rows})
		if err != nil {
			return fmt.Errorf("encoding the bot click table: %w", err)
		}
		opts := renderOpts()
		if strings.TrimSpace(fieldsFlag) == "" && !wideOutput && !csvOutput {
			if byPlacement {
				opts.Fields = []string{"placement", "clicks", "likely", "suspect", "likely_cost", "conversions", "exclude"}
			} else {
				opts.Fields = []string{"address", "clicks", "likely", "suspect", "likely_cost", "conversions", "isp", "countries", "exclude"}
			}
		}
		if err := output.RenderWith(table, opts); err != nil {
			return err
		}
		noteForPeople(cmd, botClickNote(answer, byPlacement))
		return nil
	},
}

// botClickParams reads the window, the filters and the command's own flags, refusing before any request what the
// server would refuse.
func botClickParams(cmd *cobra.Command) (map[string]string, error) {
	params := collectReportParams(cmd)
	if cmd.Flags().Changed("targets") {
		v, _ := cmd.Flags().GetString("targets")
		seen := map[string]bool{}
		var codes []string
		for _, entry := range strings.Split(v, ",") {
			code := strings.TrimSpace(entry)
			if code == "" {
				return nil, validationError("invalid --targets: an empty entry between commas in %q", v).
					WithHint("List the countries you target as two-letter codes separated by commas: --targets US,CA,GB.")
			}
			if !botClickCountry.MatchString(code) {
				return nil, validationError("invalid --targets: %q is not a two-letter country code", code).
					WithHint("List the countries you target as two-letter codes separated by commas: --targets US,CA,GB.")
			}
			code = strings.ToUpper(code)
			if !seen[code] {
				seen[code] = true
				codes = append(codes, code)
			}
		}
		if len(codes) > botClickMaxTargets {
			return nil, validationError("invalid --targets: %d countries, at most %d", len(codes), botClickMaxTargets).
				WithHint("Leave --targets out to skip the country check, or name only the countries you buy traffic for.")
		}
		if len(codes) > 0 {
			params["targets"] = strings.Join(codes, ",")
		}
	}
	if cmd.Flags().Changed("cpc") {
		v, _ := cmd.Flags().GetString("cpc")
		v = strings.TrimSpace(v)
		if !botClickCPC.MatchString(v) || strings.Trim(strings.ReplaceAll(v, ".", ""), "0") == "" {
			return nil, validationError("invalid --cpc %q: a cost per click above 0, with up to 6 decimals", v).
				WithHint("Pass a plain number in the account's currency, with no currency sign: --cpc 1.25. It prices only the clicks with no cost recorded.")
		}
		params["cpc"] = v
	}
	if v := enumValue(cmd, "place-by"); v != "" {
		params["place_by"] = v
	}
	if v := enumValue(cmd, "platform"); v != "" {
		params["platform"] = v
	}
	if cmd.Flags().Changed("account") {
		v, _ := cmd.Flags().GetString("account")
		v = strings.TrimSpace(v)
		if v == "" || len([]rune(v)) > botClickMaxAccount || strings.ContainsAny(v, "\r\n\t\x00") {
			return nil, validationError("invalid --account: one line of 1 to %d characters", botClickMaxAccount).
				WithHint("Give the ad account's ID or name as the review request should show it, like --account 123-456-7890; leave it out to fill it in yourself.")
		}
		params["account"] = v
	}
	if cmd.Flags().Changed("limit") {
		v, _ := cmd.Flags().GetString("limit")
		v = strings.TrimSpace(v)
		n, err := strconv.Atoi(v)
		if !isAllDigits(v) || err != nil || n < 1 || n > botClickMaxLimit {
			return nil, validationError("invalid --limit %q: a whole number from 1 to %d", v, botClickMaxLimit).
				WithHint("The addresses and placements listed (default 50); the totals and the exclusions cover every click either way.")
		}
		params["limit"] = v
	}
	return params, nil
}

// botClickRequestError names the upgrade when the server has no bot click report.
func botClickRequestError(c *api.Client, err error) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "report_bot_clicks") && c.CapabilitiesError() == nil {
		return withHint(err, "This server has no bot click report (capabilities features.report_bot_clicks): upgrade Prosper202 to 1.9.81 or later. `p202 report breakdown --breakdown ip --show filtered_bot` lists the clicks its bot check filtered.")
	}
	return err
}

// botClickAnswer is the part of GET /reports/bot-clicks the command reads for people; --json passes the whole answer
// on.
type botClickAnswer struct {
	Data       []map[string]interface{} `json:"data"`
	Placements []map[string]interface{} `json:"placements"`
	Summary    *struct {
		Clicks            int         `json:"clicks"`
		Likely            int         `json:"likely"`
		Suspect           int         `json:"suspect"`
		LikelyCost        json.Number `json:"likely_cost"`
		SuspectCost       json.Number `json:"suspect_cost"`
		CostKnown         bool        `json:"cost_known"`
		LikelyFiltered    int         `json:"likely_already_filtered"`
		FlaggedAddresses  int         `json:"flagged_addresses"`
		FlaggedPlacements int         `json:"flagged_placements"`
		MaskedClicks      int         `json:"masked_clicks"`
	} `json:"summary"`
	NotChecked []string `json:"not_checked"`
	Exclusions *struct {
		Platform    string   `json:"platform"`
		IPs         []string `json:"ips"`
		IPListTotal int      `json:"ip_list_total"`
		PlaceTotal  int      `json:"placements_total"`
		IPMax       int      `json:"ip_max"`
		OverLimit   bool     `json:"over_limit"`
		Placements  []string `json:"placements"`
	} `json:"exclusions"`
	Request *struct {
		Platform     string `json:"platform"`
		PlatformName string `json:"platform_name"`
		Where        string `json:"where"`
		Text         string `json:"text"`
		// AllTrafficSources is BotClickAnswer's all_traffic_sources: the clicks were not narrowed to a traffic
		// source. nil (a server that does not say) reads as true, since the figures cannot be shown to be one
		// platform's.
		AllTrafficSources *bool `json:"all_traffic_sources"`
	} `json:"request"`
	Currency  string `json:"currency"`
	Timezone  string `json:"timezone"`
	Truncated bool   `json:"truncated"`
}

// botClickMoney is an amount in the account's currency, as the note shows it.
func botClickMoney(n json.Number, currency string) string {
	f, err := n.Float64()
	if err != nil {
		return n.String()
	}
	if currency == "" || currency == "USD" {
		return "$" + reasonDollars(f)
	}
	return reasonDollars(f) + " " + currency
}

// botClickScopeNotice is the page's warning above "On <platform>" when the figures cover every traffic source
// the account tracks, naming the flag that narrows them; "" when they were narrowed to one.
func botClickScopeNotice(a botClickAnswer) string {
	if a.Request.AllTrafficSources != nil && !*a.Request.AllTrafficSources {
		return ""
	}
	name := a.Request.PlatformName
	if a.Request.Platform == "other" || name == "" {
		name = "this network"
	}
	return fmt.Sprintf("These figures cover every traffic source you track, not only %s. Pick its traffic source account "+
		"with --ppc-account-id (`p202 ppc-account list`) before you copy the addresses or send the request.", name)
}

// botClickNote is the line under the table: the likely and suspect clicks and their cost, what was listed, what to
// exclude, and what was not checked.
func botClickNote(a botClickAnswer, byPlacement bool) string {
	s := a.Summary
	note := fmt.Sprintf("%d of %d clicks are likely bots", s.Likely, s.Clicks)
	if notice := botClickScopeNotice(a); notice != "" {
		note = notice + " " + note
	}
	if s.CostKnown {
		note += fmt.Sprintf(" (%s)", botClickMoney(s.LikelyCost, a.Currency))
	}
	note += fmt.Sprintf(", %d suspect", s.Suspect)
	if s.CostKnown {
		note += fmt.Sprintf(" (%s)", botClickMoney(s.SuspectCost, a.Currency))
	}
	note += fmt.Sprintf("; %d of the likely ones were already filtered.", s.LikelyFiltered)
	if a.Truncated {
		listed, of, what := len(a.Data), s.FlaggedAddresses, "addresses"
		if byPlacement {
			listed, of, what = len(a.Placements), s.FlaggedPlacements, "placements"
		}
		if listed < of {
			note += fmt.Sprintf(" The %d costliest of %d %s are listed; raise --limit for more.", listed, of, what)
		}
	}
	e := a.Exclusions
	if e.IPMax == 0 {
		note += fmt.Sprintf(" %s has no IP exclusion setting, so the %s are for your records and its support; to exclude there: %s",
			a.Request.PlatformName, botClickCount(e.IPListTotal, "address entry", "address entries"),
			botClickCount(e.PlaceTotal, "placement", "placements"))
	} else {
		note += fmt.Sprintf(" To exclude on %s: %s, %s", a.Request.PlatformName,
			botClickCount(e.IPListTotal, "address entry", "address entries"), botClickCount(e.PlaceTotal, "placement", "placements"))
	}
	if e.OverLimit {
		note += fmt.Sprintf(" (more than the %d it takes; start with the first)", e.IPMax)
	}
	note += "; print them with --print exclusions or placement-exclusions, and the review request with --print request."
	if len(a.NotChecked) > 0 {
		note += " Not checked: " + strings.Join(a.NotChecked, " ")
	}
	return note
}

// botClickCount is n and the noun that goes with it.
func botClickCount(n int, one, many string) string {
	if n == 1 {
		return "1 " + one
	}
	return strconv.Itoa(n) + " " + many
}

// printBotClicks prints the review request, or one exclusion list one entry a line.
func printBotClicks(w io.Writer, a botClickAnswer, what string) error {
	var text string
	switch what {
	case "request":
		text = a.Request.Text
	case "exclusions":
		text = strings.Join(a.Exclusions.IPs, "\n")
	case "placement-exclusions":
		text = strings.Join(a.Exclusions.Placements, "\n")
	}
	if strings.TrimSpace(text) == "" {
		return nil
	}
	_, err := io.WriteString(w, strings.TrimRight(text, "\n")+"\n")
	return err
}

func init() {
	addReportFilters(reportBotClicksCmd)
	reportBotClicksCmd.Flags().String("targets", "", "The countries you target, two-letter codes separated by commas; clicks from others count as a sign")
	reportBotClicksCmd.Flags().String("cpc", "", "A cost per click for the clicks with no cost recorded, in the account's currency")
	reportBotClicksCmd.Flags().String("place-by", "", "What a placement is read from (default referer, the referring domain): {values}")
	enumFlag(reportBotClicksCmd, "place-by", newEnum(botClickPlaceBy, enumFoldCase()))
	reportBotClicksCmd.Flags().String("platform", "", "The ad platform the exclusions and review request are for (default google): {values}")
	enumFlag(reportBotClicksCmd, "platform", newEnum(botClickPlatforms, enumFoldCase()))
	reportBotClicksCmd.Flags().String("account", "", "The ad account's ID or name for the review request (default a placeholder to fill in)")
	reportBotClicksCmd.Flags().StringP("limit", "l", "", "Addresses and placements listed, 1 to 500 (default 50)")
	reportBotClicksCmd.Flags().Bool("placements", false, "List the flagged placements in the table instead of the addresses")
	reportBotClicksCmd.Flags().String("print", "", "Print one text instead of the table: {values}")
	enumFlag(reportBotClicksCmd, "print", newEnum(botClickPrints, enumFoldCase()))
	reportCmd.AddCommand(reportBotClicksCmd)
}
