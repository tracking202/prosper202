package cmd

import (
	"encoding/json"
	"errors"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

var attributionCmd = &cobra.Command{
	Use:   "attribution",
	Short: "Multi-touch attribution: models, credit reports and journeys over your own clicks, plus platform-signed postbacks (SKAdNetwork, AdAttributionKit)",
}

// attributionModelTypes is the server's model enum (Prosper202\Attribution\ModelType).
// tests/Attribution/ModelListIsTheEnumTest fails if the two ever differ, so
// the CLI can never offer a model the engine cannot compute.
var attributionModelTypes = []string{"last_touch", "first_touch", "linear", "time_decay", "position_based"}

// attributionDimensions is the server's report dimension list
// (Prosper202\Attribution\AttributionReports::dimensions), checked the same way.
var attributionCohorts = []string{"conversion", "click"}

var attributionDimensions = []string{"campaign", "traffic_source", "landing_page", "keyword", "c1", "c2", "c3", "c4", "country", "device", "day"}

// attributionPeriods are the reports' periods: AttributionController takes
// TimeBound::PERIODS, as every report does.
var attributionPeriods = reportPeriods

// attributionModelStatuses are Prosper202\Attribution\Model's statuses.
var attributionModelStatuses = []string{"active", "inactive"}

var positiveIntPattern = regexp.MustCompile(`^[1-9][0-9]*$`)

// keysPattern is a comma-separated list of row keys without spaces (what the server accepts for keys).
var keysPattern = regexp.MustCompile(`^[^\s,]{1,64}(,[^\s,]{1,64})*$`)

// wholeNumberPattern is 0 or a positive whole number without leading zeros (what the server accepts for offset).
var wholeNumberPattern = regexp.MustCompile(`^(0|[1-9][0-9]*)$`)

func containsString(list []string, v string) bool {
	for _, s := range list {
		if s == v {
			return true
		}
	}
	return false
}

// --- Model subcommands ---

var attrModelCmd = &cobra.Command{
	Use:   "model",
	Short: "Manage attribution models (every account has one default; credits are computed for every active model)",
}

var attrModelListCmd = &cobra.Command{
	Use:   "list",
	Short: "List attribution models",
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		if v, _ := cmd.Flags().GetString("type"); v != "" {
			params["type"] = v
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("attribution/models", params)
		if err != nil {
			return err
		}
		return render(data)
	},
}

var attrModelGetCmd = &cobra.Command{
	Use:   "get <id>",
	Short: "Get an attribution model",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if !positiveIntPattern.MatchString(args[0]) {
			return validationError("model id must be a positive whole number, got %q", args[0]).
				WithHint("Run `p202 attribution model list` to find model ids.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("attribution/models/"+args[0], nil)
		if err != nil {
			return err
		}
		return render(data)
	},
}

// attributionModelBody reads the definition flags shared by create and
// update into the request body, as the types the API takes. A value that is
// not what its flag says is refused here, naming the flag, before any
// client is built.
func attributionModelBody(cmd *cobra.Command) (map[string]interface{}, error) {
	body := map[string]interface{}{}
	if v, _ := cmd.Flags().GetString("model-name"); v != "" {
		body["model_name"] = v
	}
	if v, _ := cmd.Flags().GetString("model-type"); v != "" {
		body["model_type"] = v
	}
	if v, _ := cmd.Flags().GetString("weighting-config"); v != "" {
		var parsed map[string]interface{}
		if err := json.Unmarshal([]byte(v), &parsed); err != nil || parsed == nil {
			return nil, validationError("invalid --weighting-config: a JSON object is required").
				WithHint(`time_decay takes '{"half_life_hours":48}', position_based '{"first_weight":0.4,"last_weight":0.4}'; the other types take none. Quote it so the shell keeps it intact.`)
		}
		body["weighting_config"] = parsed
	}
	if cmd.Flags().Changed("lookback-days") {
		n, _ := cmd.Flags().GetInt("lookback-days")
		if n < 1 || n > 365 {
			return nil, validationError("invalid --lookback-days %d; a whole number of days from 1 to 365", n)
		}
		body["lookback_days"] = n
	}
	if v, _ := cmd.Flags().GetString("status"); v != "" {
		body["status"] = v
	}
	if on, _ := cmd.Flags().GetBool("default"); on {
		body["is_default"] = true
	}
	return body, nil
}

var attrModelCreateCmd = &cobra.Command{
	Use:   "create",
	Short: "Create an attribution model; its credits are computed for existing conversions by the next worker run",
	RunE: func(cmd *cobra.Command, args []string) error {
		body, err := attributionModelBody(cmd)
		if err != nil {
			return err
		}
		if body["model_name"] == nil {
			return validationError("required flag --model-name is missing")
		}
		if body["model_type"] == nil {
			return validationError("required flag --model-type is missing; valid: %s", strings.Join(attributionModelTypes, ", "))
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		idemKey, _ := cmd.Flags().GetString("idempotency-key")
		data, err := c.PostIdempotent("attribution/models", body, idemKey)
		if err != nil {
			return err
		}
		return render(data)
	},
}

var attrModelUpdateCmd = &cobra.Command{
	Use:   "update <id>",
	Short: "Update an attribution model (changing its type resets its weighting config to that type's defaults)",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if !positiveIntPattern.MatchString(args[0]) {
			return validationError("model id must be a positive whole number, got %q", args[0]).
				WithHint("Run `p202 attribution model list` to find model ids.")
		}
		body, err := attributionModelBody(cmd)
		if err != nil {
			return err
		}
		if len(body) == 0 {
			return validationError("no fields specified; pass at least one of --model-name, --model-type, --weighting-config, --lookback-days, --status, --default")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Put("attribution/models/"+args[0], body)
		if err != nil {
			return err
		}
		return render(data)
	},
}

var attrModelDeleteCmd = &cobra.Command{
	Use:   "delete <id>",
	Short: "Delete an attribution model and its credits (not the default); supports --ids for bulk",
	Args:  deleteArgsValidator,
	RunE: func(cmd *cobra.Command, args []string) error {
		err := bulkOrSingleDelete(cmd, "attribution/models", "attribution model")
		var apiErr *api.APIError
		if asAPIError(err, &apiErr) && apiErr.Status == 409 {
			return withHint(err, "The default model cannot be deleted. Make another model the default first: `p202 attribution model update <other-id> --default`.")
		}
		return err
	},
}

// --- Reports ---

// attributionRangeParams validates the shared range flags.
func attributionRangeParams(cmd *cobra.Command, params map[string]string) error {
	period, _ := cmd.Flags().GetString("period")
	from, _ := cmd.Flags().GetString("time-from")
	to, _ := cmd.Flags().GetString("time-to")
	if period != "" && (from != "" || to != "") {
		return validationError("--period and --time-from/--time-to are exclusive").
			WithHint("Use --period last30, or an explicit range: --time-from 2026-10-01 --time-to 2026-10-07.")
	}
	if period != "" {
		params["period"] = period
	}
	for _, bound := range [][2]string{{"time-from", from}, {"time-to", to}} {
		if bound[1] == "" {
			continue
		}
		if !isRangeBound(bound[1]) {
			return validationError("invalid --%s %q: a date (2026-10-01), a time with its offset (2026-10-01T09:30:00Z) or unix seconds", bound[0], bound[1]).
				WithHint("A date is a day in the account's timezone: --time-from starts at its first second, --time-to ends at its last.")
		}
		params[strings.ReplaceAll(bound[0], "-", "_")] = bound[1]
	}
	return nil
}

func registerAttributionRangeFlags(cmd *cobra.Command) {
	cmd.Flags().String("period", "", "Range (default: the last 30 days): {values}")
	enumFlag(cmd, "period", newEnum(attributionPeriods))
	cmd.Flags().String("time-from", "", timeFromHelp)
	cmd.Flags().String("time-to", "", timeToHelp)
}

// attributionSourceFlags adds the traffic source filters to a request.
func attributionSourceFlags(cmd *cobra.Command, params map[string]string) error {
	for _, f := range [][3]string{{"ppc-network-id", "ppc_network_id", "traffic source"}, {"ppc-account-id", "ppc_account_id", "traffic source account"}} {
		v, _ := cmd.Flags().GetString(f[0])
		if v == "" {
			continue
		}
		if !positiveIntPattern.MatchString(v) {
			return validationError("invalid --%s %q: a %s id, a positive whole number", f[0], v, f[2]).
				WithHint("Run `%s` to find the id.", idSources[f[1]])
		}
		params[f[1]] = v
	}
	return nil
}

// refusedAttributionFlags hints a 422 from a server that predates some of the
// flags sent, naming every one it refused so one read of the error is enough.
func refusedAttributionFlags(err error, params map[string]string) error {
	var refused []string
	for _, p := range []string{"offset", "cohort", "keys", "ppc_network_id", "ppc_account_id"} {
		if params[p] != "" && refusesParam(err, p) {
			refused = append(refused, "--"+strings.ReplaceAll(p, "_", "-"))
		}
	}
	if len(refused) == 0 {
		return err
	}
	if len(refused) > 1 {
		return withHint(err, "This server predates %s; drop them to read the report it has.", strings.Join(refused, " and "))
	}
	switch refused[0] {
	case "--offset":
		return withHint(err, "This server can't page the attribution report yet (it predates offset); drop --offset to get the first --limit rows.")
	case "--cohort":
		return withHint(err, "This server can't count by click date yet (it predates --cohort); drop --cohort to read the sales made in the range.")
	case "--keys":
		return withHint(err, "This server can't pick rows by key yet (it predates --keys); drop --keys and page with --limit and --offset.")
	}
	return withHint(err, "This server can't narrow attribution to one traffic source yet (1.9.83 and later). Upgrade it, or drop %s: without it a value used on two sources is one row for both, and --group-by traffic_source gives each source account's own row.", refused[0])
}

var attrBreakdownCmd = &cobra.Command{
	Use:   "breakdown",
	Short: "Attributed conversions, revenue, cost and ROI by a click dimension; --compare-model puts two models side by side",
	Long: `Attributed conversions (sum of credit) and revenue for conversions in the range, grouped by a
dimension of the credited clicks; clicks and cost from the dimension's own clicks; and assisted
conversions (journeys where the dimension had a touch before the converting click).

Cost is what the ad platform billed for the clicks the spend ledger has, and their CPC otherwise,
as in the reports; spend_ledger in the JSON answer says how far the spend data reaches.

Without --model the report is "effective": each conversion under its campaign's model override
when that model is active, otherwise the account default. --model and --compare-model take a
model's id, or a type (first_touch) for the account's first active model of that type.

--group-by traffic_source gives one row per traffic source account (` + "`p202 ppc-account list`" + `).

--cohort click reads credits and assists by the date of the click they land on instead of the
sale's date: each row is what its own clicks in the range earned (whenever they converted) against
their cost, the population the classic reports count.

Rows come back by attributed revenue (the --model side), highest first, then by key. --sort orders
them by another field, compare_attributed_revenue and the other --compare-model fields included,
and --limit then keeps the first ones. It sorts the 1000 rows with the most attributed revenue, and
says so when there are more.

A row's key is an id and its name is the readable value: a campaign, landing page or keyword id;
the traffic source account's id under traffic_source; the id Prosper202 gave the value under c1-c4
(not the text the link carried); a country or device type id; the date, YYYY-MM-DD, under day; and
0 for none. --keys takes keys. To pick rows by their text, filter on name:
  p202 attribution breakdown --group-by c1 --limit 1000 --json | jq '.data[] | select(.name == "summer-video")'

A c1-c4 value used on two traffic sources is one row for both; --ppc-network-id or
--ppc-account-id counts one source's clicks only.`,
	Example: `  p202 attribution breakdown --group-by traffic_source --time-from 2026-10-01 --time-to 2026-10-07
  p202 attribution breakdown --group-by c1 --model last_touch --compare-model first_touch --sort compare_attributed_revenue
  p202 attribution breakdown --group-by c1 --ppc-network-id 3`,
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		params["group_by"] = enumValue(cmd, "group-by")
		refs, err := attributionModelRefs(cmd)
		if err != nil {
			return err
		}
		for _, ref := range refs {
			// The id once a type is resolved; until then the flag only counts as given.
			params[ref.param] = ref.id + ref.modelType
		}
		if v, _ := cmd.Flags().GetString("limit"); v != "" {
			if n, err := strconv.Atoi(v); err != nil || n > attributionPage || !positiveIntPattern.MatchString(v) {
				return validationError("invalid --limit %q; 1 to 1000", v).WithHint("Pass a row count from 1 to 1000.")
			}
			params["limit"] = v
		}
		if v, _ := cmd.Flags().GetString("offset"); v != "" {
			// The server refuses leading zeros, so the CLI does too.
			if !wholeNumberPattern.MatchString(v) {
				return validationError("invalid --offset %q: a whole number, 0 or more", v).
					WithHint("Rows come in attributed-revenue order; page with --limit 1000 --offset 0, then 1000, 2000, ... while rows remain (meta.groups is the total).")
			}
			params["offset"] = v
		}
		if v := enumValue(cmd, "cohort"); v != "" {
			params["cohort"] = v
		}
		if cmd.Flags().Changed("keys") {
			v, _ := cmd.Flags().GetString("keys")
			if !keysPattern.MatchString(v) || strings.Count(v, ",") >= attributionPage {
				return validationError("invalid --keys %q: a comma-separated list of 1 to 1000 row keys, no spaces", v).
					WithHint("Keys are data[].key from an earlier breakdown: dimension ids, 0 for none, a date under --group-by day. The readable value is data[].name.")
			}
			params["keys"] = v
		}
		if err := attributionSourceFlags(cmd, params); err != nil {
			return err
		}
		if err := attributionRangeParams(cmd, params); err != nil {
			return err
		}
		sorting, err := attributionSortFlags(cmd, params)
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		note, err := resolveAttributionModels(c, refs)
		if err != nil {
			return err
		}
		for _, ref := range refs {
			params[ref.param] = ref.id
		}
		data, err := c.Get("attribution/reports/breakdown", params)
		if err != nil {
			var apiErr *api.APIError
			if asAPIError(err, &apiErr) && apiErr.Status == 409 {
				return withHint(err, "That model is inactive or invalid, so it has no credits. Check it with `p202 attribution model get <id>` and fix or activate it with `p202 attribution model update`.")
			}
			return refusedAttributionFlags(err, params)
		}
		if sorting != nil {
			var unseen string
			if data, unseen, err = sorting.apply(data); err != nil {
				return err
			}
			note = strings.TrimSpace(note + " " + capitalize(unseen))
		}
		if note == "" && keysMatchedNothing(data, params) {
			note = "no row has those keys. A key is an id (a date under --group-by day), and the readable value is in name: run it without --keys to see both."
		}
		if err := renderNoted(cmd, data, note); err != nil {
			return err
		}
		notePagedRows(cmd, data)
		return nil
	},
}

// keysMatchedNothing: --keys was given and the answer has no rows.
func keysMatchedNothing(data []byte, params map[string]string) bool {
	var resp struct {
		Data []json.RawMessage `json:"data"`
	}
	return params["keys"] != "" && json.Unmarshal(data, &resp) == nil && len(resp.Data) == 0
}

var attrJourneysCmd = &cobra.Command{
	Use:   "journeys",
	Short: "Journey metrics: overall one-touch share (one_touch_share), length distribution, time to convert, share by browser",
	Long: `The shape of the journeys behind the conversions in the range. The fields, in data:

  conversions, one_touch   conversions with a journey, and those with a single click
  one_touch_share          the overall share of one-click conversions, 0 to 1 (0.62 is 62%)
  average_touches          clicks per conversion
  length_distribution      conversions by number of clicks
  time_to_convert          conversions by the time from the first click to the sale
  one_touch_by_browser     the same share for each converting browser, as its own one_touch_share
  recent_conversions       the newest 25; read one with ` + "`p202 attribution journey <conv_id>`" + `

To compare two periods, run it once for each and compare one_touch_share; there is no compare flag.
` + "`p202 attribution journeys list`" + ` lists the conversions a traffic source had a click in.`,
	Example: `  p202 attribution journeys --time-from 2026-10-05 --time-to 2026-10-11 --json | jq .data.one_touch_share
  p202 attribution journeys --time-from 2026-09-28 --time-to 2026-10-04 --json | jq .data.one_touch_share`,
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		if err := attributionRangeParams(cmd, params); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("attribution/reports/journeys", params)
		if err != nil {
			return err
		}
		return render(data)
	},
}

var attrJourneyCmd = &cobra.Command{
	Use:   "journey <conv_id>",
	Short: "One conversion's journey: its touches, the identity signals that linked them, and every model's credit",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if !positiveIntPattern.MatchString(args[0]) {
			return validationError("conversion id must be a positive whole number, got %q", args[0]).
				WithHint("Run `p202 conversion list` to find conversion ids.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("attribution/conversions/"+args[0]+"/journey", nil)
		if err != nil {
			return err
		}
		return render(data)
	},
}

var attrQueueCmd = &cobra.Command{
	Use:   "queue",
	Short: "The attribution worker's backlog: conversions waiting, failing (with the error), and why each was queued",
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		if cmd.Flags().Changed("limit") {
			n, _ := cmd.Flags().GetInt("limit")
			if n < 1 || n > 500 {
				return validationError("invalid --limit %d; 1 to 500", n)
			}
			params["limit"] = strconv.Itoa(n)
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("attribution/queue", params)
		if err != nil {
			return err
		}
		return render(data)
	},
}

var attrRetryCmd = &cobra.Command{
	Use:   "retry",
	Short: "Try failed attribution work again now: failed conversions, visitor merges and model changes are made due and the worker run once",
	Long: `Try the account's failed attribution work again now.

Every conversion, visitor merge and model change that failed is made due at
once and the attribution worker is run once, briefly. The answer says how
many of each were made due (made_due), what became of the run (worker: ran,
busy when another run held the lock and takes them next, failed when the run
itself failed and the cron job's next run takes them, idle when nothing was
waiting on a failure, waiting when it was asked less than 30 seconds ago, with
retry_after_seconds) and the backlog as it now stands (queue, as
"p202 attribution queue" shows it).

Read why something fails first with "p202 attribution queue": each failing
row carries last_error. Fix what it names, then run this.`,
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("attribution/queue/retry", map[string]interface{}{})
		if err != nil {
			if api.MayHaveRun(err) {
				return withHint(err, "The failed work may have been run again: `p202 attribution queue` shows what still fails and why. Look there before running this again; if the server itself is failing, check `p202 system health`.")
			}
			return withHint(err, "%s", strings.TrimSpace("Nothing was run again. "+api.HintFor(err)))
		}
		return render(data)
	},
}

// asAPIError is errors.As for *api.APIError, nil-safe.
func asAPIError(err error, target **api.APIError) bool {
	if err == nil {
		return false
	}
	return errors.As(err, target)
}

func init() {

	attrModelListCmd.Flags().StringP("type", "t", "", "Filter by type")
	enumFlag(attrModelListCmd, "type", newEnum(attributionModelTypes))

	for _, c := range []*cobra.Command{attrModelCreateCmd, attrModelUpdateCmd} {
		c.Flags().String("model-name", "", "Model name")
		c.Flags().String("model-type", "", "Type")
		c.Flags().String("weighting-config", "", `Weighting config JSON object. Defaults: time_decay {"half_life_hours":48}, position_based {"first_weight":0.4,"last_weight":0.4}; the other types take none`)
		c.Flags().Int("lookback-days", 30, "Days before a conversion whose clicks can earn credit, 1-365")
		c.Flags().String("status", "", "Only an active model gets credit")
		c.Flags().Bool("default", false, "Make this the account default model")
	}
	attrModelCreateCmd.Flags().Lookup("model-name").Usage = "Model name (required)"
	attrModelCreateCmd.Flags().Lookup("model-type").Usage = "Type (required)"
	attrModelCreateCmd.Flags().Lookup("status").Usage = "Status (default: active); only an active model gets credit"
	for _, c := range []*cobra.Command{attrModelCreateCmd, attrModelUpdateCmd} {
		enumFlag(c, "model-type", newEnum(attributionModelTypes))
		enumFlag(c, "status", newEnum(attributionModelStatuses))
	}

	registerDeleteFlags(attrModelDeleteCmd, "model")
	registerIdempotencyKeyFlag(attrModelCreateCmd)

	attrModelCmd.AddCommand(attrModelListCmd, attrModelGetCmd, attrModelCreateCmd, attrModelUpdateCmd, attrModelDeleteCmd)

	attrBreakdownCmd.Flags().String("group-by", "campaign", "Dimension; traffic_source is one row per traffic source account")
	enumFlag(attrBreakdownCmd, "group-by", newEnum(attributionDimensions))
	attrBreakdownCmd.Flags().String("model", "", "Model id (from `p202 attribution model list`) or type, e.g. last_touch, for its first active model (default: each campaign's override, else the account default)")
	attrBreakdownCmd.Flags().String("compare-model", "", "A second model, side by side: an id (from `p202 attribution model list`) or a type, e.g. first_touch")
	attrBreakdownCmd.Flags().String("limit", "", "Rows, 1-1000 (default 100); --sort orders them first")
	attrBreakdownCmd.Flags().StringP("sort", "s", "", "Sort by, among the 1000 rows with the most attributed revenue; compare_ fields need --compare-model (default: attributed_revenue, then key)")
	enumFlag(attrBreakdownCmd, "sort", newEnum(attributionSorts, enumFoldCase(), enumAliases(map[string]string{
		"revenue": "attributed_revenue", "conversions": "attributed_conversions", "assists": "assisted_conversions",
		"compare_revenue": "compare_attributed_revenue", "compare_conversions": "compare_attributed_conversions"})))
	attrBreakdownCmd.Flags().String("sort-dir", "", "Sort direction (default: highest first; A to Z for name and key)")
	enumFlag(attrBreakdownCmd, "sort-dir", sortDirEnum())
	attrBreakdownCmd.Flags().String("ppc-network-id", "", withIDSource("ppc_network_id", "Count only this traffic source's clicks"))
	attrBreakdownCmd.Flags().String("ppc-account-id", "", withIDSource("ppc_account_id", "Count only this traffic source account's clicks"))
	attrBreakdownCmd.Flags().String("offset", "", "Rows to skip, for paging past --limit (meta.groups is the total; needs a server with attribution paging)")
	attrBreakdownCmd.Flags().String("cohort", "", "conversion: the sales made in the range (default); click: what the range's clicks earned, as the classic reports count. Values: {values}")
	enumFlag(attrBreakdownCmd, "cohort", newEnum(attributionCohorts))
	attrBreakdownCmd.Flags().String("keys", "", "Only these rows: up to 1000 row keys (data[].key), comma-separated. A key is an id: the campaign, landing page, keyword, country or device type's; the traffic source account's for traffic_source; the value's id, not its text, for c1-c4; YYYY-MM-DD for day; 0 for none. The text is in name")
	registerAttributionRangeFlags(attrBreakdownCmd)
	registerAttributionRangeFlags(attrJourneysCmd)
	attrQueueCmd.Flags().Int("limit", 50, "Rows of the backlog to list, 1-500")

	attributionCmd.AddCommand(attrModelCmd, attrBreakdownCmd, attrJourneysCmd, attrJourneyCmd, attrQueueCmd, attrRetryCmd)
	rootCmd.AddCommand(attributionCmd)
	addOutputHelp(attrBreakdownCmd, attrJourneysCmd, attrJourneyCmd)
}
