package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// Review plans (Analyze › Review Plans): which reports to check, how often,
// and the action points a row is flagged at. The hourly cron runs what is
// due; `run` runs a plan now. /reports/review-plans on the server.

const reviewPlanEndpoint = "reports/review-plans"

// reviewPlanKeys and reviewCheckKeys are the fields a saved plan takes
// (Prosper202\Report\ReviewPlan\PlanBody::PLAN_KEYS and CHECK_KEYS). An
// update built from the current plan keeps only these: the rest of a GET's
// answer (title, where, next_run_at …) is read-only and refused in a body.
var reviewPlanKeys = []string{"name", "target_mode", "target", "monthly_budget", "checks"}
var reviewCheckKeys = []string{"id", "check", "cadence", "lookback_days", "skip_recent_days", "cut_multiple",
	"scale_multiple", "min_cost", "min_conversions", "pace_tolerance_pct"}

// reviewCadences are Cadence::ALL.
var reviewCadences = []string{"once", "weekly", "monthly", "quarterly", "half", "launch"}

// The suggestion's answers (PlanBuilder::TYPES, CHANNELS, PROBLEMS).
var reviewBusinessTypes = []string{"ecom", "saas", "lead", "app", "agent"}
var reviewChannels = []string{"google", "meta", "tiktok", "microsoft", "linkedin"}
var reviewProblems = []string{"waste", "fatigue", "claims", "channel", "tests", "bids", "tracking", "pacing", "bots",
	"retention", "reporting", "scale"}

// reviewPlanQuickFlags build or change a plan; one list, so create and
// update accept the same ones.
var reviewPlanQuickFlags = []string{"name", "target-mode", "target", "monthly-budget", "no-monthly-budget", "check", "remove-check"}

var reviewNumber = regexp.MustCompile(`^[0-9]+(\.[0-9]+)?$`)

var reviewPlanCmd = &cobra.Command{
	Use:     "review-plan",
	Aliases: []string{"review-plans"},
	Short:   "Review plans: scheduled report checks with action points",
	Long: "A review plan names the checks to run (wasted spend, pacing, hours of the day …), how often,\n" +
		"and the target a row is judged against. Due checks run every hour; each run is kept with the\n" +
		"rows it flagged to cut or scale and those to watch: past a point, but not yet past chance.\n\n" +
		"  p202 review-plan suggest --target 40 --from-data            # a plan from your last 30 days\n" +
		"  p202 review-plan suggest --target 40 --from-data --save --name \"Monday review\"\n" +
		"  p202 review-plan create --name \"Weekly\" --target-mode cpa --target 40 --check wasted_spend:weekly\n" +
		"  p202 review-plan run 3                                       # run every check now\n" +
		"  p202 review-plan runs 3 --limit 5                             # what the last runs flagged",
}

func reviewNumberFlag(cmd *cobra.Command, flag string) (json.Number, error) {
	v, _ := cmd.Flags().GetString(flag)
	v = strings.TrimSpace(v)
	if !reviewNumber.MatchString(v) {
		return "", validationError("--%s must be a number, e.g. 40 or 2.5, got %q", flag, v)
	}
	return json.Number(v), nil
}

// reviewCheckSpec reads one --check key:cadence.
func reviewCheckSpec(spec string) (string, string, error) {
	key, cadence, ok := strings.Cut(strings.TrimSpace(spec), ":")
	key, cadence = strings.TrimSpace(key), strings.TrimSpace(cadence)
	if !ok || key == "" || cadence == "" {
		return "", "", validationError("--check %q must be <check>:<cadence>, e.g. wasted_spend:weekly", spec).
			WithHint("`p202 review-plan suggest` lists the checks this install does; cadences: %s.", strings.Join(reviewCadences, ", "))
	}
	if !containsString(reviewCadences, cadence) {
		return "", "", validationError("--check %q: cadence must be one of %s, got %q", spec, strings.Join(reviewCadences, ", "), cadence)
	}
	return key, cadence, nil
}

// readReviewPlanJSON returns the plan given by --plan or --file, or nil
// when neither was set.
func readReviewPlanJSON(cmd *cobra.Command) (map[string]interface{}, error) {
	raw, _ := cmd.Flags().GetString("plan")
	file, _ := cmd.Flags().GetString("file")
	if raw != "" && file != "" {
		return nil, validationError("--plan and --file are mutually exclusive")
	}
	source := "--plan"
	if file != "" {
		source = "--file"
		var data []byte
		var err error
		if file == "-" {
			data, err = io.ReadAll(os.Stdin)
		} else {
			data, err = os.ReadFile(file)
		}
		if err != nil {
			return nil, validationError("reading %s: %v", file, err).WithHint("Pass a readable path, or - to read the plan from stdin.")
		}
		raw = string(data)
	}
	if raw == "" {
		return nil, nil
	}
	var plan map[string]interface{}
	if err := decodeOneJSON([]byte(raw), &plan); errors.Is(err, errTrailingJSON) {
		return nil, validationError("%s holds more than one JSON value: %v", source, err).
			WithHint("A plan is one object: save one plan per command.")
	} else if err != nil || plan == nil {
		return nil, validationError("%s is not a JSON object", source).
			WithHint("A plan is an object, e.g. {\"name\":\"Weekly\",\"target_mode\":\"cpa\",\"target\":40,\"checks\":[{\"check\":\"wasted_spend\",\"cadence\":\"weekly\"}]}; `p202 review-plan suggest` answers one as data.draft.")
	}
	if dup, err := jsonDuplicateKey([]byte(raw), ""); err == nil && dup != "" {
		return nil, validationError("%s gives %s twice; only one would be saved", source, dup)
	}
	return plan, nil
}

// checkReviewPlanFlags refuses a quick flag's bad value before any client
// is built; update reads the plan before it applies them.
func checkReviewPlanFlags(cmd *cobra.Command) error {
	changed := cmd.Flags().Changed
	for _, flag := range []string{"target", "monthly-budget"} {
		if changed(flag) {
			if _, err := reviewNumberFlag(cmd, flag); err != nil {
				return err
			}
		}
	}
	if changed("monthly-budget") && changed("no-monthly-budget") {
		return validationError("--monthly-budget and --no-monthly-budget are mutually exclusive")
	}
	specs, _ := cmd.Flags().GetStringArray("check")
	seen := map[string]bool{}
	for _, spec := range specs {
		key, _, err := reviewCheckSpec(spec)
		if err != nil {
			return err
		}
		if seen[key] {
			return validationError("--check names %s twice: a plan runs each check once", key)
		}
		seen[key] = true
	}
	return nil
}

// applyReviewPlanFlags writes the quick flags that were set into plan (a
// new one, the JSON given, or the current plan on update). Each replaces
// its part and leaves the rest as it was.
func applyReviewPlanFlags(cmd *cobra.Command, plan map[string]interface{}) error {
	changed := cmd.Flags().Changed
	if changed("name") {
		v, _ := cmd.Flags().GetString("name")
		plan["name"] = v
	}
	if changed("target-mode") {
		plan["target_mode"] = enumValue(cmd, "target-mode")
	}
	if changed("target") {
		n, err := reviewNumberFlag(cmd, "target")
		if err != nil {
			return err
		}
		plan["target"] = n
	}
	if changed("monthly-budget") && changed("no-monthly-budget") {
		return validationError("--monthly-budget and --no-monthly-budget are mutually exclusive")
	}
	if changed("monthly-budget") {
		n, err := reviewNumberFlag(cmd, "monthly-budget")
		if err != nil {
			return err
		}
		plan["monthly_budget"] = n
	}
	if changed("no-monthly-budget") {
		plan["monthly_budget"] = nil
	}
	if !changed("check") && !changed("remove-check") {
		return nil
	}
	var checks []interface{}
	if current, ok := plan["checks"].([]interface{}); ok {
		checks = current
	} else if plan["checks"] != nil {
		return validationError("the plan's checks are not a list, so --check and --remove-check cannot change them")
	}
	indexOf := func(key string) int {
		for i, c := range checks {
			if m, ok := c.(map[string]interface{}); ok && m["check"] == key {
				return i
			}
		}
		return -1
	}
	removes, _ := cmd.Flags().GetStringSlice("remove-check")
	for _, key := range removes {
		key = strings.TrimSpace(key)
		i := indexOf(key)
		if i < 0 {
			return validationError("--remove-check %q: the plan has no such check", key).
				WithHint("`p202 review-plan get <id>` lists the plan's checks by name.")
		}
		checks = append(checks[:i], checks[i+1:]...)
	}
	specs, _ := cmd.Flags().GetStringArray("check")
	seen := map[string]bool{}
	for _, spec := range specs {
		key, cadence, err := reviewCheckSpec(spec)
		if err != nil {
			return err
		}
		if seen[key] {
			return validationError("--check names %s twice: a plan runs each check once", key)
		}
		seen[key] = true
		if i := indexOf(key); i >= 0 {
			checks[i].(map[string]interface{})["cadence"] = cadence
			continue
		}
		checks = append(checks, map[string]interface{}{"check": key, "cadence": cadence})
	}
	plan["checks"] = checks
	return nil
}

func reviewQuickFlagsUsed(cmd *cobra.Command) bool {
	for _, f := range reviewPlanQuickFlags {
		if cmd.Flags().Changed(f) {
			return true
		}
	}
	return false
}

// reviewPlanBody keeps a plan's writable fields, and each check's.
func reviewPlanBody(plan map[string]interface{}) map[string]interface{} {
	body := map[string]interface{}{}
	for _, k := range reviewPlanKeys {
		if v, ok := plan[k]; ok {
			body[k] = v
		}
	}
	if checks, ok := body["checks"].([]interface{}); ok {
		kept := make([]interface{}, 0, len(checks))
		for _, c := range checks {
			m, ok := c.(map[string]interface{})
			if !ok {
				kept = append(kept, c)
				continue
			}
			check := map[string]interface{}{}
			for _, k := range reviewCheckKeys {
				if v, ok := m[k]; ok && v != nil {
					check[k] = v
				}
			}
			kept = append(kept, check)
		}
		body["checks"] = kept
	}
	return body
}

// hintReviewPlanError names the command that answers what a refused
// review plan request needed; other failures keep their class hint.
func hintReviewPlanError(err error) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) {
		return err
	}
	switch apiErr.Status {
	case 404:
		return withHint(err, "`p202 review-plan list` shows the plans and their checks' ids.")
	case 403:
		return withHint(err, "Review plans carry cost and income: the key's user needs the access_to_campaign_data permission.")
	case 422:
		fields := make([]string, 0, len(apiErr.FieldErrors))
		for f := range apiErr.FieldErrors {
			fields = append(fields, f)
		}
		sort.Strings(fields)
		for _, field := range fields {
			switch {
			case strings.HasSuffix(field, ".check") || field == "checks":
				return withHint(err, "--check takes <check>:<cadence>; `p202 review-plan suggest` lists the checks this install does.")
			case strings.HasSuffix(field, ".id") || field == "check_id":
				return withHint(err, "`p202 review-plan get <id>` lists the plan's check ids.")
			case field == "budget":
				return withHint(err, "Give --budget (your monthly ad budget), or --from-data to read it from the last 30 days.")
			}
		}
	}
	return err
}

func reviewPlanID(raw string) (string, error) {
	id, err := validateID(raw)
	if err != nil {
		return "", withHint(err, "`p202 review-plan list` shows the plan ids.")
	}
	return id, nil
}

// ── Commands ────────────────────────────────────────────────────────

var reviewPlanSuggestCmd = &cobra.Command{
	Use:   "suggest",
	Short: "Suggest a plan",
	Long: "Answers the checks a plan for your answers holds, how often each runs and why, where this\n" +
		"install does each, and data.draft: the body `create` saves. --save saves the draft at once.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		for flag, param := range map[string]string{"target": "target", "budget": "budget", "aov": "aov"} {
			if cmd.Flags().Changed(flag) {
				n, err := reviewNumberFlag(cmd, flag)
				if err != nil {
					return err
				}
				params[param] = n.String()
			}
		}
		for flag, param := range map[string]string{"type": "type", "mode": "mode", "channels": "channels", "problems": "problems"} {
			if cmd.Flags().Changed(flag) {
				params[param] = enumValue(cmd, flag)
			}
		}
		for _, w := range []struct {
			flag, param string
			min, max    int
		}{{"other-channels", "other_channels", 0, 50}, {"year", "year", 2000, 2100}} {
			if cmd.Flags().Changed(w.flag) {
				v, _ := cmd.Flags().GetString(w.flag)
				n, err := strconv.Atoi(strings.TrimSpace(v))
				if err != nil || n < w.min || n > w.max {
					return validationError("--%s must be a whole number from %d to %d, got %q", w.flag, w.min, w.max, v)
				}
				params[w.param] = strconv.Itoa(n)
			}
		}
		if cmd.Flags().Changed("currency") {
			v, _ := cmd.Flags().GetString("currency")
			params["currency"] = v
		}
		if fromData, _ := cmd.Flags().GetBool("from-data"); fromData {
			params["from_data"] = "1"
		}
		save, _ := cmd.Flags().GetBool("save")
		if !save && (cmd.Flags().Changed("name") || cmd.Flags().Changed("idempotency-key")) {
			return validationError("--name and --idempotency-key name the plan --save saves").WithHint("Add --save, or leave them out to see the suggestion only.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get(reviewPlanEndpoint+"/suggest", params)
		if err != nil {
			return hintReviewPlanError(err)
		}
		if !save {
			return render(data)
		}
		var answer struct {
			Data struct {
				Draft map[string]interface{} `json:"draft"`
			} `json:"data"`
		}
		if err := decodeOneJSON(data, &answer); err != nil {
			return fmt.Errorf("reading the suggestion: %w", err)
		}
		if answer.Data.Draft == nil {
			return validationError("the suggestion has no plan to save: it needs a target").
				WithHint("Add --target: the cost per conversion you aim for (--mode cpa) or the return on ad spend as a multiple (--mode roas).")
		}
		if cmd.Flags().Changed("name") {
			v, _ := cmd.Flags().GetString("name")
			answer.Data.Draft["name"] = v
		}
		idemKey, _ := cmd.Flags().GetString("idempotency-key")
		saved, err := c.PostIdempotent(reviewPlanEndpoint, answer.Data.Draft, idemKey)
		if err != nil {
			return hintReviewPlanError(err)
		}
		return render(saved)
	},
}

var reviewPlanListCmd = &cobra.Command{
	Use:   "list",
	Short: "List plans",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get(reviewPlanEndpoint, nil)
		if err != nil {
			return hintReviewPlanError(err)
		}
		return render(data)
	},
}

var reviewPlanGetCmd = &cobra.Command{
	Use:   "get <id>",
	Short: "Get a review plan",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := reviewPlanID(args[0])
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get(reviewPlanEndpoint+"/"+id, nil)
		if err != nil {
			return hintReviewPlanError(err)
		}
		return render(data)
	},
}

var reviewPlanCreateCmd = &cobra.Command{
	Use:   "create",
	Short: "Save a plan",
	Long: "Build the plan from the quick flags, or pass it as JSON with --plan/--file (- for stdin);\n" +
		"quick flags given with the JSON replace their part of it. Each --check is <check>:<cadence>.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if cmd.Flags().Changed("remove-check") {
			return validationError("--remove-check changes a saved plan; a new plan holds the --check entries given").
				WithHint("Leave the check out of --check (or out of the JSON).")
		}
		if err := checkReviewPlanFlags(cmd); err != nil {
			return err
		}
		plan, err := readReviewPlanJSON(cmd)
		if err != nil {
			return err
		}
		if plan == nil {
			if !reviewQuickFlagsUsed(cmd) {
				return validationError("no plan given").
					WithHint("Pass --name, --target-mode, --target and one or more --check <check>:<cadence>, or the plan as JSON with --file; `p202 review-plan suggest --save` saves a suggested one.")
			}
			plan = map[string]interface{}{}
		}
		if err := applyReviewPlanFlags(cmd, plan); err != nil {
			return err
		}
		for _, need := range []struct{ key, flag string }{{"name", "--name"}, {"target_mode", "--target-mode"}, {"target", "--target"}, {"checks", "--check"}} {
			if _, ok := plan[need.key]; !ok {
				return validationError("the plan has no %s: pass %s", need.key, need.flag).
					WithHint("A plan needs a name, a target mode (cpa or roas), a target and at least one check.")
			}
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		idemKey, _ := cmd.Flags().GetString("idempotency-key")
		data, err := c.PostIdempotent(reviewPlanEndpoint, plan, idemKey)
		if err != nil {
			return hintReviewPlanError(err)
		}
		return render(data)
	},
}

var reviewPlanUpdateCmd = &cobra.Command{
	Use:   "update <id>",
	Short: "Change a plan",
	Long: "The quick flags read the plan and change only their part: --check adds a check or changes\n" +
		"its cadence, --remove-check drops one (with its runs). --plan/--file replace the plan whole:\n" +
		"a check sent with its id keeps its runs and schedule, one left out is deleted.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := reviewPlanID(args[0])
		if err != nil {
			return err
		}
		if err := checkReviewPlanFlags(cmd); err != nil {
			return err
		}
		plan, err := readReviewPlanJSON(cmd)
		if err != nil {
			return err
		}
		quick := reviewQuickFlagsUsed(cmd)
		if plan != nil && quick {
			return validationError("--plan/--file and the quick flags are exclusive on update").
				WithHint("Put every change in the JSON, or change the saved plan with the quick flags alone.")
		}
		if plan == nil && !quick {
			return validationError("no fields specified; pass at least one flag to update").
				WithHint("e.g. --target 35, --check pacing:weekly, --remove-check hours_of_day, or the whole plan with --file.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if plan == nil {
			if err := c.BindTaskReads(); err != nil {
				return err
			}
			current, err := c.Get(reviewPlanEndpoint+"/"+id, nil)
			if err != nil {
				return hintReviewPlanError(err)
			}
			var envelope struct {
				Data map[string]interface{} `json:"data"`
			}
			if err := decodeOneJSON(current, &envelope); err != nil || envelope.Data == nil {
				return withHint(fmt.Errorf("reading review plan %s: the server's response carries no plan to change", id),
					"Pass the whole plan with --plan or --file instead.")
			}
			plan = reviewPlanBody(envelope.Data)
			if err := applyReviewPlanFlags(cmd, plan); err != nil {
				return err
			}
		}
		data, err := c.Put(reviewPlanEndpoint+"/"+id, plan)
		if err != nil {
			return hintReviewPlanError(err)
		}
		return render(data)
	},
}

var reviewPlanDeleteCmd = &cobra.Command{
	Use:   "delete [id]",
	Short: "Delete a review plan",
	Args:  cobra.MaximumNArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		return runBulkOrSingleDelete(cmd, cmd.Flags().Args(), deleteSpec{
			endpoint: reviewPlanEndpoint,
			noun:     "review plan",
			plural:   "review plans",
		})
	},
}

var reviewPlanRunCmd = &cobra.Command{
	Use:   "run <id>",
	Short: "Run a plan now",
	Long: "Runs the checks on the account's own data now, records each run beside the scheduled ones\n" +
		"and answers them: the window read, the status (flagged, clear, failed or due) and the rows\n" +
		"to cut or scale, each with how often a row on target would look as far off, and the rows to\n" +
		"watch. The schedule is left as it was.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := reviewPlanID(args[0])
		if err != nil {
			return err
		}
		body := map[string]interface{}{}
		if cmd.Flags().Changed("check-id") {
			v, _ := cmd.Flags().GetString("check-id")
			n, err := strconv.Atoi(strings.TrimSpace(v))
			if err != nil || n < 1 {
				return validationError("--check-id must be one of the plan's check ids, got %q", v).
					WithHint("`p202 review-plan get %s` lists them.", id)
			}
			body["check_id"] = n
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post(reviewPlanEndpoint+"/"+id+"/run", body)
		if err != nil {
			return hintReviewPlanError(err)
		}
		return render(data)
	},
}

var reviewPlanRunsCmd = &cobra.Command{
	Use:   "runs <id>",
	Short: "Past runs",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := reviewPlanID(args[0])
		if err != nil {
			return err
		}
		params := map[string]string{}
		if cmd.Flags().Changed("check-id") {
			v, _ := cmd.Flags().GetString("check-id")
			n, err := strconv.Atoi(strings.TrimSpace(v))
			if err != nil || n < 1 {
				return validationError("--check-id must be a whole number of at least 1, got %q", v)
			}
			params["check_id"] = strconv.Itoa(n)
		}
		if cmd.Flags().Changed("limit") {
			v, _ := cmd.Flags().GetString("limit")
			n, err := strconv.Atoi(strings.TrimSpace(v))
			if err != nil || n < 1 || n > 500 {
				return validationError("--limit must be a whole number from 1 to 500, got %q", v)
			}
			params["limit"] = strconv.Itoa(n)
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get(reviewPlanEndpoint+"/"+id+"/runs", params)
		if err != nil {
			return hintReviewPlanError(err)
		}
		return render(data)
	},
}

// reviewPlanJSON is the plan's schema for review_plan_create's plan
// argument; review_plan_update's (reviewPlanUpdateJSON) points at
// review_plan_get's answer instead, to keep the deferred tools in budget.
func reviewPlanJSON() map[string]mcpProperty {
	check := mcpProperty{Type: "object", Required: []string{"check", "cadence"}, Properties: map[string]mcpProperty{
		"check":   {Type: "string"},
		"cadence": {Type: "string", Enum: reviewCadences},
	}}
	return map[string]mcpProperty{"plan": {Type: "object", Required: []string{"name", "target_mode", "target", "checks"},
		Description: "The whole plan; review_plan_suggest's data.draft is one.",
		Properties: map[string]mcpProperty{
			"name":           {Type: "string"},
			"target_mode":    {Type: "string", Enum: []string{"cpa", "roas"}},
			"target":         {Type: "number"},
			"monthly_budget": {Type: "number"},
			"checks":         {Type: "array", Items: &check},
		}}}
}

func reviewPlanUpdateJSON() map[string]mcpProperty {
	return map[string]mcpProperty{"plan": {Type: "object",
		Description: "The whole plan, in review_plan_get's shape; a check keeps its runs by keeping its id."}}
}

func registerReviewPlanFlags(cmd *cobra.Command) {
	cmd.Flags().String("plan", "", "The whole plan as JSON")
	cmd.Flags().StringP("file", "F", "", "Read the plan JSON from a file (- for stdin)")
	cmd.Flags().String("name", "", "Plan name (1 to 100 characters)")
	cmd.Flags().String("target-mode", "", "What the target is")
	enumFlag(cmd, "target-mode", newEnum([]string{"cpa", "roas"},
		enumHint("cpa: the target is a cost per conversion; roas: a return on ad spend as a multiple (3 for 300%).")))
	cmd.Flags().String("target", "", "The target, e.g. 40 (cpa) or 3 (roas)")
	cmd.Flags().String("monthly-budget", "", "Monthly ad budget (the pacing check needs one)")
	cmd.Flags().Bool("no-monthly-budget", false, "Remove the monthly budget")
	cmd.Flags().StringArray("check", nil, "<check>:<cadence>, repeat for several; cadences: "+strings.Join(reviewCadences, ", "))
	cmd.Flags().StringSlice("remove-check", nil, "Checks to drop, by name")
}

func init() {
	reviewPlanSuggestCmd.Flags().String("target", "", "Cost per conversion you aim for (--mode cpa), or return on ad spend as a multiple (--mode roas)")
	reviewPlanSuggestCmd.Flags().String("mode", "", "What --target is (default cpa)")
	enumFlag(reviewPlanSuggestCmd, "mode", newEnum([]string{"cpa", "roas"}))
	reviewPlanSuggestCmd.Flags().String("budget", "", "Monthly ad budget (with --from-data, read from the last 30 days when left out)")
	reviewPlanSuggestCmd.Flags().String("aov", "", "Average order value (roas)")
	reviewPlanSuggestCmd.Flags().String("type", "", "Kind of business (default ecom)")
	enumFlag(reviewPlanSuggestCmd, "type", newEnum(reviewBusinessTypes))
	reviewPlanSuggestCmd.Flags().String("channels", "", "Ad channels you run")
	enumFlag(reviewPlanSuggestCmd, "channels", newEnum(reviewChannels, enumList()))
	reviewPlanSuggestCmd.Flags().String("other-channels", "", "How many other channels you run (0-50)")
	reviewPlanSuggestCmd.Flags().String("problems", "", "What you want the plan to catch")
	enumFlag(reviewPlanSuggestCmd, "problems", newEnum(reviewProblems, enumList()))
	reviewPlanSuggestCmd.Flags().String("currency", "", "Three-letter currency code for amounts in the text (default USD, or the account's with --from-data)")
	reviewPlanSuggestCmd.Flags().String("year", "", "The year the plan's dates fall in (default this year)")
	reviewPlanSuggestCmd.Flags().Bool("from-data", false, "Read what you leave out from the account's last 30 days")
	reviewPlanSuggestCmd.Flags().Bool("save", false, "Save the suggested plan (needs --target)")
	reviewPlanSuggestCmd.Flags().String("name", "", "With --save: the plan's name (default \"Review plan\")")
	registerIdempotencyKeyFlag(reviewPlanSuggestCmd)

	registerReviewPlanFlags(reviewPlanCreateCmd)
	registerIdempotencyKeyFlag(reviewPlanCreateCmd)
	registerReviewPlanFlags(reviewPlanUpdateCmd)
	registerDeleteFlags(reviewPlanDeleteCmd, "review plan")

	reviewPlanRunCmd.Flags().String("check-id", "", "Only this check (id from `p202 review-plan get`)")
	reviewPlanRunsCmd.Flags().String("check-id", "", "Only this check's runs (id from `p202 review-plan get`)")
	reviewPlanRunsCmd.Flags().String("limit", "", "Runs to answer (default 50, at most 500)")

	reviewPlanCmd.AddCommand(reviewPlanSuggestCmd, reviewPlanListCmd, reviewPlanGetCmd, reviewPlanCreateCmd, reviewPlanUpdateCmd,
		reviewPlanDeleteCmd, reviewPlanRunCmd, reviewPlanRunsCmd)
	rootCmd.AddCommand(reviewPlanCmd)
}
