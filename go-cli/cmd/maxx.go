package cmd

import (
	"encoding/json"
	"fmt"
	"math"
	"net/http"
	"os"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"
	"p202/internal/config"

	"github.com/spf13/cobra"
)

// Maxx, the landing page optimizer, run from this install (/api/v3/maxx):
// sites (the domains tests run on) and experiments (the tests), made,
// changed, published and paused at Maxx with the install's Prosper202
// customer API key. Every write takes --dry-run; the experiment writes but
// pause and archive need --expected-version, the version last read.

var (
	maxxSiteKeyPattern       = regexp.MustCompile(`^[a-z0-9]{2,8}_[A-Za-z0-9]{8,64}$`)
	maxxExperimentKeyPattern = regexp.MustCompile(`^exp_[A-Za-z0-9]{8,64}$`)
	maxxWarmFromPattern      = regexp.MustCompile(`^[a-z0-9_:]{1,32}$`)
	maxxAlgorithms           = newEnum([]string{"fast", "auto", "deep", "contextual"},
		enumHint("fast learns quickest; auto picks for you; deep models more; contextual (beta) personalizes by visitor context."))
)

const (
	maxxSiteListHint       = "`p202 maxx site list` shows your Maxx sites and their keys (p202_…)."
	maxxExperimentListHint = "`p202 maxx experiment list` shows your Maxx experiments and their keys (exp_…)."
	maxxKeyHint            = "Maxx is reached with this install's Prosper202 customer API key: save a current one in Personal settings."
	// maxxJSONMax bounds a JSON flag: a test's sections are far smaller than
	// the server's 1 MB request limit.
	maxxJSONMax = 512 * 1024
)

// maxxFailure scopes a hint to the answer it is true of: the list for a 404,
// the key for a 409 about it, reading again for a stale version.
func maxxFailure(err error, notFound string) error {
	return withStatusHint(err,
		statusHint{http.StatusNotFound, "", notFound},
		statusHint{http.StatusUnprocessableEntity, "expected_version", "`p202 maxx experiment get <key>` shows its version; pass it as --expected-version."})
}

// maxxWriteFailure is maxxFailure for a write. The server answers 500
// (write_committed) when the write was sent and its answer lost, so it may
// have landed: read it before sending it again. A 503 is Maxx not reached
// or down, so nothing was done. A 409 is Maxx's refusal (a stale version,
// the experiment's state, the plan, or the install's key), named in the
// message.
func maxxWriteFailure(err error, notFound, readAgain string) error {
	return withStatusHint(maxxFailure(err, notFound),
		statusHint{http.StatusConflict, "", "Maxx refused it, for the reason in the message: on a version conflict " + readAgain +
			" and retry with its version. For the key: " + maxxKeyHint},
		statusHint{http.StatusInternalServerError, "", "It may have been applied: " + readAgain + " before sending it again."},
		statusHint{http.StatusServiceUnavailable, "", "Nothing was done; send it again after the wait the message names."})
}

var maxxCmd = &cobra.Command{
	Use:   "maxx",
	Short: "Maxx landing page tests: sites, experiments, publish, pause, results",
	Long: "Maxx tests sections of your landing pages and learns which variant converts. Sites and experiments\n" +
		"live at Maxx and are reached with this install's Prosper202 customer API key (Personal settings).\n" +
		"Maxx Starter reads tests; Maxx Pro, Scale, Agency and Prosper202 Pro (which includes Starter)\n" +
		"also make, change and publish them.\n" +
		"Every write takes --dry-run, which says what would be sent and sends nothing.\n\n" +
		"  p202 maxx site list\n" +
		"  p202 maxx experiment create --site-key p202_… --name \"Banner test\" --url-rules '[…]' --sections '[…]'\n" +
		"  p202 maxx experiment get exp_…                         (its version)\n" +
		"  p202 maxx experiment publish exp_… --expected-version 3 --dry-run\n" +
		"  p202 maxx experiment stats exp_… --days 14\n" +
		"  p202 maxx experiment results exp_…                     (which variant is winning)",
}

var maxxSiteCmd = &cobra.Command{Use: "site", Short: "Maxx sites: the domains tests run on, their snippet and postback URL"}
var maxxExperimentCmd = &cobra.Command{Use: "experiment", Short: "Maxx experiments: create, change, publish, pause, archive, delete, results"}

func maxxSiteArg(key string) error {
	if !maxxSiteKeyPattern.MatchString(key) {
		return validationError("%q is not a Maxx site key (p202_…)", key).WithHint("%s", maxxSiteListHint)
	}
	return nil
}

func maxxExperimentArg(key string) error {
	if !maxxExperimentKeyPattern.MatchString(key) {
		return validationError("%q is not a Maxx experiment key (exp_…)", key).WithHint("%s", maxxExperimentListHint)
	}
	return nil
}

func maxxDryRun(cmd *cobra.Command) bool {
	dry, _ := cmd.Flags().GetBool("dry-run")
	return dry
}

// maxxPost sends one POST write, with ?dry_run=1 when asked.
func maxxPost(cmd *cobra.Command, path string, body map[string]interface{}, notFound, readAgain string) error {
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	var params map[string]string
	if maxxDryRun(cmd) {
		params = map[string]string{"dry_run": "1"}
	}
	data, err := c.PostUpdate(path, params, body)
	if err != nil {
		return maxxWriteFailure(err, notFound, readAgain)
	}
	return render(data)
}

func maxxGet(path string, params map[string]string, notFound string) error {
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := c.Get(path, params)
	if err != nil {
		return maxxFailure(err, notFound)
	}
	return render(data)
}

// maxxJSONFlag reads a flag whose value is one JSON document, refusing text
// that is not exactly one value, a key given twice, and a value of the wrong
// kind, by the flag's name.
func maxxJSONFlag(cmd *cobra.Command, flag, kind, example string) (interface{}, error) {
	raw, _ := cmd.Flags().GetString(flag)
	raw = strings.TrimSpace(raw)
	if len(raw) > maxxJSONMax {
		return nil, validationError("--%s is over %d KB", flag, maxxJSONMax/1024).WithHint("Check that --%s holds the %s and nothing else.", flag, kind)
	}
	var v interface{}
	if err := decodeOneJSON([]byte(raw), &v); err != nil {
		return nil, validationError("--%s is not one JSON value: %v", flag, err).WithHint("For example --%s '%s'.", flag, example)
	}
	if dup, err := jsonDuplicateKey([]byte(raw), flag); err == nil && dup != "" {
		return nil, validationError("--%s gives %s twice; only one would be kept", flag, dup).WithHint("Give each key once.")
	}
	ok := false
	switch kind {
	case "list":
		_, ok = v.([]interface{})
	case "object":
		_, ok = v.(map[string]interface{})
	case "object or null":
		_, ok = v.(map[string]interface{})
		ok = ok || v == nil
	}
	if !ok {
		return nil, validationError("--%s must be a JSON %s", flag, kind).WithHint("For example --%s '%s'.", flag, example)
	}
	return v, nil
}

const (
	maxxURLRulesExample = `[{"type":"exact","value":"https://example.com/offer"}]`
	maxxSectionsExample = `[{"id":"banner","selector":"#banner","variants":[{"id":"control"},{"id":"bottom","html":"…"}]}]`
	maxxGoalExample     = `{"type":"conversion"}`
	maxxSegmentsExample = `{"type":"auto"}`
)

// maxxExperimentBody gathers the experiment fields the flags give, each only
// when set, so an update changes only what was named.
func maxxExperimentBody(cmd *cobra.Command) (map[string]interface{}, error) {
	body := map[string]interface{}{}
	if cmd.Flags().Changed("name") {
		name, _ := cmd.Flags().GetString("name")
		if strings.TrimSpace(name) == "" {
			return nil, validationError("--name must not be empty").WithHint("Name the test for what it changes, e.g. \"Banner top vs bottom\".")
		}
		body["name"] = name
	}
	for _, f := range []struct{ flag, field, kind, example string }{
		{"url-rules", "url_rules", "list", maxxURLRulesExample},
		{"sections", "sections", "list", maxxSectionsExample},
		{"goal", "goal", "object", maxxGoalExample},
		{"segments", "segments", "object or null", maxxSegmentsExample},
	} {
		if !cmd.Flags().Changed(f.flag) {
			continue
		}
		v, err := maxxJSONFlag(cmd, f.flag, f.kind, f.example)
		if err != nil {
			return nil, err
		}
		body[f.field] = v
	}
	if cmd.Flags().Changed("attribution-window-hours") {
		h, _ := cmd.Flags().GetInt("attribution-window-hours")
		if h < 1 {
			return nil, validationError("--attribution-window-hours must be 1 or more").WithHint("The default, 168 (a week), credits slow funnels too.")
		}
		body["attribution_window_hours"] = h
	}
	if v := enumValue(cmd, "algorithm"); v != "" {
		body["algorithm"] = v
	}
	return body, nil
}

// maxxExpectedVersion adds --expected-version to body; required says
// whether the write needs it.
func maxxExpectedVersion(cmd *cobra.Command, key string, body map[string]interface{}, required bool) error {
	if !cmd.Flags().Changed("expected-version") {
		if required {
			return validationError("--expected-version is required: the experiment's version as you last read it").
				WithHint("`p202 maxx experiment get %s` shows it (version), so a change made since is not overwritten.", key)
		}
		return nil
	}
	v, _ := cmd.Flags().GetInt("expected-version")
	if v < 0 {
		return validationError("--expected-version must be 0 or more").WithHint("`p202 maxx experiment get %s` shows it.", key)
	}
	body["expected_version"] = v
	return nil
}

func maxxReadAgain(key string) string {
	return "`p202 maxx experiment get " + key + "` shows what stands now"
}

// ── Sites ───────────────────────────────────────────────────────────────

var maxxSiteListCmd = &cobra.Command{
	Use:   "list",
	Short: "List sites, snippets and postback URLs",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		return maxxGet("maxx/sites", nil, maxxKeyHint)
	},
}

var maxxSiteCreateCmd = &cobra.Command{
	Use:   "create --name <name> [--primary-domain example.com] [--allowed-origin https://example.com]",
	Short: "Create a site: snippet and postback URL",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		name, _ := cmd.Flags().GetString("name")
		if strings.TrimSpace(name) == "" {
			return validationError("--name is required").WithHint("Name the site for its domain, e.g. --name \"example.com\".")
		}
		body := map[string]interface{}{"name": name}
		if cmd.Flags().Changed("primary-domain") {
			d, _ := cmd.Flags().GetString("primary-domain")
			body["primary_domain"] = d
		}
		if origins, _ := cmd.Flags().GetStringArray("allowed-origin"); len(origins) > 0 {
			for _, o := range origins {
				if !strings.HasPrefix(o, "https://") && !strings.HasPrefix(o, "http://") {
					return validationError("--allowed-origin %q is not an origin", o).WithHint("An origin is the scheme and host: https://example.com.")
				}
			}
			body["allowed_origins"] = origins
		}
		return maxxPost(cmd, "maxx/sites", body, maxxSiteListHint, "`p202 maxx site list` shows whether it was made")
	},
}

var maxxSiteSeenCmd = &cobra.Command{
	Use:   "seen <site-key>",
	Short: "When the site's snippet was last seen",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := maxxSiteArg(args[0]); err != nil {
			return err
		}
		return maxxGet("maxx/sites/"+args[0]+"/seen", nil, maxxSiteListHint)
	},
}

func maxxSiteActionCmd(action, short string) *cobra.Command {
	return &cobra.Command{
		Use:   action + " <site-key>",
		Short: short,
		Args:  cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			if err := maxxSiteArg(args[0]); err != nil {
				return err
			}
			body := map[string]interface{}{}
			if action == "connect" {
				u, _ := cmd.Flags().GetString("install-url")
				if u == "" {
					profile, _, err := config.LoadProfileWithName("")
					if err != nil {
						return err
					}
					u = profile.URL
				}
				if !strings.HasPrefix(u, "https://") && !strings.HasPrefix(u, "http://") {
					return validationError("--install-url %q is not an http(s) address", u).WithHint("Give this install's address, e.g. --install-url https://track.example.com.")
				}
				body["install_url"] = strings.TrimRight(u, "/")
			}
			return maxxPost(cmd, "maxx/sites/"+args[0]+"/"+action, body, maxxSiteListHint, "`p202 maxx site list` shows the site as it stands")
		},
	}
}

var (
	maxxSiteRotateIngestCmd = maxxSiteActionCmd("rotate-ingest", "New postback token; the old URL stops counting")
	maxxSiteRevokeCmd       = maxxSiteActionCmd("revoke", "Revoke a site (no un-revoke)")
	maxxSiteConnectCmd      = maxxSiteActionCmd("connect", "Connect a site to this install")
)

// ── Experiments ─────────────────────────────────────────────────────────

var maxxExperimentListCmd = &cobra.Command{
	Use:   "list",
	Short: "List experiments: key, status, version",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		return maxxGet("maxx/experiments", nil, maxxKeyHint)
	},
}

func maxxExperimentReadCmd(use, short, suffix string, flags func(cmd *cobra.Command) (map[string]string, error)) *cobra.Command {
	return &cobra.Command{
		Use:   use + " <experiment-key>",
		Short: short,
		Args:  cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			if err := maxxExperimentArg(args[0]); err != nil {
				return err
			}
			var params map[string]string
			if flags != nil {
				var err error
				if params, err = flags(cmd); err != nil {
					return err
				}
			}
			return maxxGet("maxx/experiments/"+args[0]+suffix, params, maxxExperimentListHint)
		},
	}
}

func maxxIntParam(cmd *cobra.Command, params map[string]string, flag, name string, min, max int, hint string) error {
	if !cmd.Flags().Changed(flag) {
		return nil
	}
	v, _ := cmd.Flags().GetInt(flag)
	if v < min || v > max {
		return validationError("--%s must be %d to %d", flag, min, max).WithHint("%s", hint)
	}
	params[name] = strconv.Itoa(v)
	return nil
}

var (
	maxxExperimentGetCmd     = maxxExperimentReadCmd("get", "One experiment: version, rules, sections, goal", "", nil)
	maxxExperimentChangesCmd = maxxExperimentReadCmd("changes", "Who changed an experiment, dashboard edits included", "/changes",
		func(cmd *cobra.Command) (map[string]string, error) {
			params := map[string]string{}
			if err := maxxIntParam(cmd, params, "since-id", "since_id", 0, math.MaxInt32, "Pass the id of the last change you read to get only newer ones."); err != nil {
				return nil, err
			}
			return params, maxxIntParam(cmd, params, "limit", "limit", 1, 500, "At most 500; continue with --since-id.")
		})
	maxxExperimentStatsCmd = maxxExperimentReadCmd("stats", "Daily results by variant", "/stats",
		func(cmd *cobra.Command) (map[string]string, error) {
			params := map[string]string{}
			return params, maxxIntParam(cmd, params, "days", "days", 1, 180, "Maxx keeps 180 days of daily results.")
		})
	maxxExperimentSourcesCmd = maxxExperimentReadCmd("sources", "Results by Prosper202 traffic source account", "/sources",
		func(cmd *cobra.Command) (map[string]string, error) {
			params := map[string]string{}
			return params, maxxIntParam(cmd, params, "days", "days", 1, 180, "Maxx keeps 180 days of daily results.")
		})
	maxxExperimentResultsCmd  = maxxExperimentResultsCommand()
	maxxExperimentInsightsCmd = maxxExperimentReadCmd("insights", "Segments worth splitting a test by", "/insights", nil)
	maxxExperimentLiveCmd     = maxxExperimentReadCmd("live", "Today's live counters", "/live", nil)
)

// maxxExperimentResultsCommand reads an experiment as a split test, per section.
func maxxExperimentResultsCommand() *cobra.Command {
	cmd := maxxExperimentReadCmd("results", "Which variant is winning, and the days left", "/results",
		func(cmd *cobra.Command) (map[string]string, error) {
			params := map[string]string{}
			if err := maxxIntParam(cmd, params, "days", "days", 1, 180, "Maxx keeps 180 days of daily results."); err != nil {
				return nil, err
			}
			return params, splitTestSettings(cmd, params)
		})
	cmd.Long = "Each section's variants as a split test: the chance each converts best, the conversion rate given up\n" +
		"by keeping it if it does not (expected loss), its lift over the section's control with an interval,\n" +
		"the verdict in one sentence and the days left. Maxx moves traffic toward the variants that are\n" +
		"winning, so there is no sample ratio check or z-test, and the days left come from the slowest\n" +
		"variant still in the running at its traffic of the last 7 days. A call waits for a week, 30\n" +
		"conversions per variant between them and the visitors to confirm it (verdict.held). A comparison\n" +
		"requires Maxx to confirm that the measurements are settled and from the current setup.\n\n" +
		"  p202 maxx experiment results exp_… --confidence 90"
	cmd.Flags().Int("days", 180, "Days back to read (1-180)")
	cmd.Flags().String("confidence", "", "How sure a verdict must be, as a percent below 100 (default 95; 90 and 99 are common)")
	cmd.Flags().String("mde", "", "The smallest difference worth finding, as a percent of the control's rate (default 10)")
	return cmd
}

var maxxExperimentCreateCmd = &cobra.Command{
	Use:   "create --site-key <p202_…> --name <name> [--url-rules JSON] [--sections JSON] [--goal JSON]",
	Short: "Create an experiment (a draft until published)",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		site, _ := cmd.Flags().GetString("site-key")
		if err := maxxSiteArg(site); err != nil {
			return err
		}
		if !cmd.Flags().Changed("name") {
			return validationError("--name is required").WithHint("Name the test for what it changes, e.g. --name \"Banner top vs bottom\".")
		}
		body, err := maxxExperimentBody(cmd)
		if err != nil {
			return err
		}
		body["site_key"] = site
		return maxxPost(cmd, "maxx/experiments", body, maxxSiteListHint, "`p202 maxx experiment list` shows whether it was made")
	},
}

var maxxExperimentUpdateCmd = &cobra.Command{
	Use:   "update <experiment-key> --expected-version <n> [--name …] [--url-rules JSON] [--sections JSON] [--segments JSON] …",
	Short: "Change only the fields given",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		key := args[0]
		if err := maxxExperimentArg(key); err != nil {
			return err
		}
		body, err := maxxExperimentBody(cmd)
		if err != nil {
			return err
		}
		if cmd.Flags().Changed("site-key") {
			site, _ := cmd.Flags().GetString("site-key")
			if err := maxxSiteArg(site); err != nil {
				return err
			}
			body["site_key"] = site
		}
		if clear, _ := cmd.Flags().GetBool("clear-segments"); clear {
			if cmd.Flags().Changed("segments") {
				return validationError("--clear-segments and --segments both given").WithHint("Give one: --clear-segments ends segmentation, --segments sets it.")
			}
			body["segments"] = nil
		}
		if cmd.Flags().Changed("segments-warm-from") {
			w, _ := cmd.Flags().GetString("segments-warm-from")
			if w == "" {
				body["segments_warm_from"] = nil
			} else if !maxxWarmFromPattern.MatchString(w) {
				return validationError("--segments-warm-from %q is not an insight's warm_from", w).
					WithHint("`p202 maxx experiment insights %s` gives it (suggestion.warm_from); send it with the matching --segments.", key)
			} else {
				body["segments_warm_from"] = w
			}
		}
		if len(body) == 0 {
			return validationError("nothing to change").WithHint("Give at least one of --name, --url-rules, --sections, --segments, --clear-segments, --goal, --attribution-window-hours, --algorithm, --site-key, --segments-warm-from.")
		}
		if err := maxxExpectedVersion(cmd, key, body, true); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		var data []byte
		if maxxDryRun(cmd) {
			data, err = c.PatchDryRun("maxx/experiments/"+key, body)
		} else {
			data, err = c.Patch("maxx/experiments/"+key, body)
		}
		if err != nil {
			return maxxWriteFailure(err, maxxExperimentListHint, maxxReadAgain(key))
		}
		return render(data)
	},
}

func maxxExperimentPartCmd(part, short, kind, example string) *cobra.Command {
	return &cobra.Command{
		Use:   "set-" + part + " <experiment-key> --" + part + " JSON --expected-version <n>",
		Short: short,
		Args:  cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			key := args[0]
			if err := maxxExperimentArg(key); err != nil {
				return err
			}
			if !cmd.Flags().Changed(part) {
				return validationError("--%s is required", part).WithHint("For example --%s '%s'.", part, example)
			}
			v, err := maxxJSONFlag(cmd, part, kind, example)
			if err != nil {
				return err
			}
			body := map[string]interface{}{part: v}
			if err := maxxExpectedVersion(cmd, key, body, true); err != nil {
				return err
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			var data []byte
			if maxxDryRun(cmd) {
				data, err = c.PutDryRun("maxx/experiments/"+key+"/"+part, body)
			} else {
				data, err = c.Put("maxx/experiments/"+key+"/"+part, body)
			}
			if err != nil {
				return maxxWriteFailure(err, maxxExperimentListHint, maxxReadAgain(key))
			}
			return render(data)
		},
	}
}

var (
	maxxExperimentSetSectionsCmd = maxxExperimentPartCmd("sections", "Replace the sections and variants", "list", maxxSectionsExample)
	maxxExperimentSetGoalCmd     = maxxExperimentPartCmd("goal", "Set what counts as a win", "object", maxxGoalExample)
)

func maxxExperimentStatusCmd(action, short string, versionRequired bool) *cobra.Command {
	return &cobra.Command{
		Use:   action + " <experiment-key>",
		Short: short,
		Args:  cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			key := args[0]
			if err := maxxExperimentArg(key); err != nil {
				return err
			}
			body := map[string]interface{}{}
			if err := maxxExpectedVersion(cmd, key, body, versionRequired); err != nil {
				return err
			}
			return maxxPost(cmd, "maxx/experiments/"+key+"/"+action, body, maxxExperimentListHint, maxxReadAgain(key))
		},
	}
}

var (
	maxxExperimentPublishCmd = maxxExperimentStatusCmd("publish", "Publish: visitors see the variants", true)
	maxxExperimentPauseCmd   = maxxExperimentStatusCmd("pause", "Pause: visitors get the control page", false)
	maxxExperimentArchiveCmd = maxxExperimentStatusCmd("archive", "Archive an experiment (it stops for good)", false)
)

var maxxExperimentDeleteCmd = &cobra.Command{
	Use:   "delete [experiment-key]",
	Short: "Delete a draft or archived experiment",
	Args:  cobra.MaximumNArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		keys := args
		if ids, _ := cmd.Flags().GetString("ids"); strings.TrimSpace(ids) != "" {
			if len(args) > 0 {
				return validationError("give one key or --ids, not both").WithHint("`p202 maxx experiment delete exp_…`, or --ids exp_…,exp_… for several.")
			}
			keys = nil
			for _, k := range strings.Split(ids, ",") {
				if k = strings.TrimSpace(k); k != "" {
					keys = append(keys, k)
				}
			}
		}
		if len(keys) == 0 {
			return validationError("an experiment key is required").WithHint("%s", maxxExperimentListHint)
		}
		for _, k := range keys {
			if err := maxxExperimentArg(k); err != nil {
				return err
			}
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if maxxDryRun(cmd) || api.StagedMode() {
			for _, k := range keys {
				var data []byte
				if maxxDryRun(cmd) {
					data, err = c.DeletePreview("maxx/experiments/" + k)
				} else {
					data, err = c.DeleteReturning("maxx/experiments/" + k)
				}
				if err != nil {
					return maxxFailure(err, maxxExperimentListHint)
				}
				if err := render(data); err != nil {
					return err
				}
			}
			return nil
		}
		if force, _ := cmd.Flags().GetBool("force"); !force {
			ok, err := confirmAction(cmd, "Delete Maxx experiment %s? Its results go with it", strings.Join(keys, ", "))
			if err != nil {
				return err
			}
			if !ok {
				fmt.Fprintln(os.Stderr, "Cancelled.")
				return nil
			}
		}
		deleted := []string{}
		for _, k := range keys {
			if err := c.Delete("maxx/experiments/" + k); err != nil {
				if len(deleted) > 0 {
					fmt.Fprintf(os.Stderr, "Deleted %s before this one failed.\n", strings.Join(deleted, ", "))
				}
				return maxxWriteFailure(err, maxxExperimentListHint, "`p202 maxx experiment list` shows whether "+k+" is still there")
			}
			deleted = append(deleted, k)
		}
		out, err := json.Marshal(map[string]interface{}{"data": map[string]interface{}{"deleted": deleted}})
		if err != nil {
			return err
		}
		return render(out)
	},
}

var maxxExperimentEditLinkCmd = &cobra.Command{
	Use:   "edit-link <experiment-key>",
	Short: "Link to the on-page editor (saves drafts only)",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := maxxExperimentArg(args[0]); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.PostUpdate("maxx/experiments/"+args[0]+"/edit-link", nil, map[string]interface{}{})
		if err != nil {
			return maxxFailure(err, maxxExperimentListHint)
		}
		return render(data)
	},
}

func init() {
	for _, c := range []*cobra.Command{maxxSiteCreateCmd, maxxSiteRotateIngestCmd, maxxSiteRevokeCmd, maxxSiteConnectCmd,
		maxxExperimentCreateCmd, maxxExperimentUpdateCmd, maxxExperimentSetSectionsCmd, maxxExperimentSetGoalCmd,
		maxxExperimentPublishCmd, maxxExperimentPauseCmd, maxxExperimentArchiveCmd} {
		c.Flags().Bool("dry-run", false, "Say what would be sent to Maxx; send nothing")
	}
	registerDeleteFlags(maxxExperimentDeleteCmd, "experiment key (exp_…)")

	maxxSiteCreateCmd.Flags().String("name", "", "What to call the site (required)")
	maxxSiteCreateCmd.Flags().String("primary-domain", "", "The site's domain, e.g. example.com")
	maxxSiteCreateCmd.Flags().StringArray("allowed-origin", nil, "An origin the snippet may run on, e.g. https://example.com (repeatable)")
	maxxSiteConnectCmd.Flags().String("install-url", "", "This install's address (default the one p202 is configured with)")

	for _, c := range []*cobra.Command{maxxExperimentCreateCmd, maxxExperimentUpdateCmd} {
		c.Flags().String("name", "", "What to call the experiment")
		c.Flags().String("url-rules", "", "JSON list of the pages it runs on, e.g. "+maxxURLRulesExample)
		c.Flags().String("sections", "", "JSON list of the sections it changes, each with its variants")
		c.Flags().String("goal", "", "JSON object: what counts as a win, e.g. "+maxxGoalExample+" (payout needs Maxx Pro)")
		c.Flags().String("segments", "", "JSON object: how visitors are split, e.g. "+maxxSegmentsExample+"; null clears it")
		c.Flags().Int("attribution-window-hours", 168, "How long a conversion still credits the variant seen (default a week)")
		c.Flags().String("algorithm", "", "How Maxx learns: one of {values}")
		enumFlag(c, "algorithm", maxxAlgorithms)
		c.Flags().String("site-key", "", "The site's key (p202_…, from `p202 maxx site list`)")
	}
	maxxExperimentUpdateCmd.Flags().Bool("clear-segments", false, "End segmentation: every visitor in one pool (the same as --segments null)")
	maxxExperimentUpdateCmd.Flags().String("segments-warm-from", "", "An insight's warm_from, sent with the matching --segments; empty cancels one not yet pushed")

	for _, c := range []*cobra.Command{maxxExperimentUpdateCmd, maxxExperimentSetSectionsCmd, maxxExperimentSetGoalCmd, maxxExperimentPublishCmd} {
		c.Flags().Int("expected-version", 0, "The experiment's version as last read (required; `p202 maxx experiment get` shows it)")
	}
	for _, c := range []*cobra.Command{maxxExperimentPauseCmd, maxxExperimentArchiveCmd} {
		c.Flags().Int("expected-version", 0, "The experiment's version as last read (default the current one)")
	}
	maxxExperimentSetSectionsCmd.Flags().String("sections", "", "JSON list of every section and its variants; it replaces what the experiment has")
	maxxExperimentSetGoalCmd.Flags().String("goal", "", "JSON object: what counts as a win, e.g. "+maxxGoalExample)

	maxxExperimentChangesCmd.Flags().Int("since-id", 0, "Only changes after this one (an id from an earlier `p202 maxx experiment changes`)")
	maxxExperimentChangesCmd.Flags().Int("limit", 200, "Changes to return (1-500)")
	maxxExperimentStatsCmd.Flags().Int("days", 30, "Days of results (1-180)")
	maxxExperimentSourcesCmd.Flags().Int("days", 30, "Days of results (1-180)")

	maxxSiteCmd.AddCommand(maxxSiteListCmd, maxxSiteCreateCmd, maxxSiteSeenCmd, maxxSiteRotateIngestCmd, maxxSiteRevokeCmd, maxxSiteConnectCmd)
	maxxExperimentCmd.AddCommand(maxxExperimentListCmd, maxxExperimentGetCmd, maxxExperimentCreateCmd, maxxExperimentUpdateCmd,
		maxxExperimentSetSectionsCmd, maxxExperimentSetGoalCmd, maxxExperimentPublishCmd, maxxExperimentPauseCmd,
		maxxExperimentArchiveCmd, maxxExperimentDeleteCmd, maxxExperimentChangesCmd, maxxExperimentStatsCmd,
		maxxExperimentSourcesCmd, maxxExperimentResultsCmd, maxxExperimentInsightsCmd, maxxExperimentLiveCmd, maxxExperimentEditLinkCmd)
	maxxCmd.AddCommand(maxxSiteCmd, maxxExperimentCmd)
	rootCmd.AddCommand(maxxCmd)
}

// ── MCP ─────────────────────────────────────────────────────────────────

// maxxWriteNote is on every Maxx write tool.
const maxxWriteNote = "It changes it at Maxx at once: call it with dry_run true first and show the user what would be sent. " +
	"A proposal-only connection's call is proposed for the user to apply."

func maxxSiteKeyArg() mcpArg {
	return mcpArg{Name: "site_key", Description: "The Maxx site's key (p202_…, from maxx_site_list).", Required: true, Pattern: maxxSiteKeyPattern, Form: "a Maxx site key such as p202_…"}
}

func maxxExperimentKeyArg() mcpArg {
	return mcpArg{Name: "key", Description: "The Maxx experiment's key (exp_…, from maxx_experiment_list).", Required: true, Pattern: maxxExperimentKeyPattern, Form: "a Maxx experiment key such as exp_…"}
}

// maxxWords adds the words every Maxx task is also asked in.
func maxxWords(words ...string) []string {
	return append(words, "maxx", "landing page optimizer")
}

func maxxSectionsSchema() mcpProperty {
	open := true
	return mcpProperty{Type: "array", Description: "Every section the test changes, each with its id, the CSS selector it changes and its variants (the first is the control).",
		Items: &mcpProperty{Type: "object", AdditionalProperties: &open}}
}

func maxxGoalSchema() mcpProperty {
	open := true
	return mcpProperty{Type: "object", AdditionalProperties: &open, Description: `What counts as a win: {"type":"conversion"}; payout needs Maxx Pro.`}
}

func maxxExperimentJSON() map[string]mcpProperty {
	open := true
	return map[string]mcpProperty{
		"url-rules": {Type: "array", Description: `The pages the test runs on, e.g. [{"type":"exact","value":"https://example.com/offer"}].`,
			Items: &mcpProperty{Type: "object", AdditionalProperties: &open}},
		"sections": maxxSectionsSchema(),
		"goal":     maxxGoalSchema(),
		"segments": {Type: "object", AdditionalProperties: &open, Description: `How visitors are split: {"type":"auto"} lets Maxx find the split; one dimension with names and rules otherwise.`},
	}
}

// maxxExperimentKeyArgOptional is the delete's key, which --ids may give instead.
func maxxExperimentKeyArgOptional() mcpArg {
	a := maxxExperimentKeyArg()
	a.Description = "The Maxx experiment's key (exp_…, from maxx_experiment_list); or give ids for several."
	a.Required = false
	return a
}
