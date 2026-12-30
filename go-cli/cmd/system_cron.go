package cmd

import (
	"encoding/json"
	"fmt"
	"os"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/spf13/cobra"

	"p202/internal/api"
	"p202/internal/output"
)

// cronStaleAfter: 202-cronjobs/index.php is scheduled every minute, so a
// last execution older than this means cron is not ticking.
const cronStaleAfter = 5 * time.Minute

// cronPileUpRows: a truncated type with more rows than this is the
// char(5) bug adding a row every minute. An hourly tier that works keeps at
// most a day of rows (the daily prune), about 25.
const cronPileUpRows = 100

// cronTier names the tier each 202_cronjobs type records. cronjob_type is
// char(5): 'hour' and 'secon' are the scheduler's own names (1.9.55's, and
// 1.9.76's again), and 'secon' gets a row every minute by design.
var cronTier = map[string]string{"hour": "hourly", "secon": "every minute"}

// cronTruncated maps a type cut to char(5) back to the name a server wrote.
// Development builds between 1.9.55 and 1.9.76 wrote 'hourly' (1.9.55 itself
// wrote 'hour'), stored as 'hourl', so their hourly check never matched and
// the tier ran every minute. Their 'second' was stored as 'secon', which is
// also the current name, so only 'hourl' tells the bug apart from a working
// scheduler.
var cronTruncated = map[string]string{"hourl": "hourly"}

// Cron summary statuses.
const (
	cronStatusOK       = "ok"
	cronStatusStale    = "stale"
	cronStatusNeverRan = "never_ran"
)

// cronColumns is the human table: one row per cronjob_type.
var cronColumns = []string{"type", "rows", "last_run", "age"}

type cronTypeSummary struct {
	Type              string  `json:"cronjob_type"`
	Label             string  `json:"label"`
	TruncatedFrom     *string `json:"truncated_from"`
	Rows              int     `json:"rows"`
	LastRun           *string `json:"last_run"`
	LastRunUnix       *int64  `json:"last_run_unix"`
	LastRunAge        *string `json:"last_run_age"`
	LastRunAgeSeconds *int64  `json:"last_run_age_seconds"`
}

// cronSummary is `system cron`'s JSON data object; Jobs and RecentLogs are
// the server's rows, included only with --raw.
type cronSummary struct {
	Status                  string            `json:"status"`
	LastExecution           *string           `json:"last_execution"`
	LastExecutionUnix       *int64            `json:"last_execution_unix"`
	LastExecutionAge        *string           `json:"last_execution_age"`
	LastExecutionAgeSeconds *int64            `json:"last_execution_age_seconds"`
	StaleAfterSeconds       int64             `json:"stale_after_seconds"`
	TotalRows               int               `json:"total_rows"`
	Types                   []cronTypeSummary `json:"types"`
	Warnings                []string          `json:"warnings"`
	Notes                   []string          `json:"notes"`
	TrafficSourcePostbacks  json.RawMessage   `json:"traffic_source_postbacks,omitempty"`
	Jobs                    json.RawMessage   `json:"jobs,omitempty"`
	RecentLogs              json.RawMessage   `json:"recent_logs,omitempty"`
}

// unixOf reads a unix time the API sends as a number or a numeric string.
func unixOf(v interface{}) (int64, bool) {
	switch x := v.(type) {
	case float64:
		return int64(x), true
	case string:
		n, err := strconv.ParseInt(strings.TrimSpace(x), 10, 64)
		return n, err == nil
	}
	return 0, false
}

// formatAge renders a duration as 40s, 3m20s, 3h12m or 2d04h; a negative
// one (a time still ahead) as "in ...".
func formatAge(d time.Duration) string {
	if d < 0 {
		return "in " + formatAge(-d)
	}
	s := int64(d / time.Second)
	switch {
	case s < 60:
		return fmt.Sprintf("%ds", s)
	case s < 3600:
		return fmt.Sprintf("%dm%02ds", s/60, s%60)
	case s < 48*3600:
		return fmt.Sprintf("%dh%02dm", s/3600, s%3600/60)
	}
	return fmt.Sprintf("%dd%02dh", s/86400, s%86400/3600)
}

// cronTime is the human form of a unix time; rfc3339 the JSON form.
func cronTime(unix int64) string {
	return time.Unix(unix, 0).UTC().Format("2006-01-02 15:04:05") + " UTC"
}

func rfc3339(unix int64) string { return time.Unix(unix, 0).UTC().Format(time.RFC3339) }

// summarizeCron groups the 202_cronjobs rows by type and reads the last
// execution from 202_cronjob_logs.
func summarizeCron(jobs, logs []map[string]interface{}, now time.Time) cronSummary {
	sum := cronSummary{
		StaleAfterSeconds: int64(cronStaleAfter / time.Second),
		TotalRows:         len(jobs),
		Types:             []cronTypeSummary{},
		Warnings:          []string{},
		Notes:             []string{},
	}
	byType := map[string]*cronTypeSummary{}
	for _, j := range jobs {
		typ, _ := j["cronjob_type"].(string)
		typ = strings.TrimSpace(typ)
		ts := byType[typ]
		if ts == nil {
			ts = &cronTypeSummary{Type: typ, Label: typ}
			if full, ok := cronTruncated[typ]; ok {
				ts.TruncatedFrom = &full
				ts.Label = fmt.Sprintf("%s (%s, truncated)", typ, full)
			} else if tier, ok := cronTier[typ]; ok {
				ts.Label = fmt.Sprintf("%s (%s)", typ, tier)
			}
			byType[typ] = ts
		}
		ts.Rows++
		if t, ok := unixOf(j["cronjob_time"]); ok && (ts.LastRunUnix == nil || t > *ts.LastRunUnix) {
			ts.LastRunUnix = &t
		}
	}
	for _, ts := range byType {
		if ts.LastRunUnix != nil {
			when, age := rfc3339(*ts.LastRunUnix), now.Sub(time.Unix(*ts.LastRunUnix, 0))
			ageStr, ageSec := formatAge(age), int64(age/time.Second)
			ts.LastRun, ts.LastRunAge, ts.LastRunAgeSeconds = &when, &ageStr, &ageSec
		}
		sum.Types = append(sum.Types, *ts)
	}
	sort.Slice(sum.Types, func(i, k int) bool { return sum.Types[i].Type < sum.Types[k].Type })
	var piled []string
	for _, ts := range sum.Types {
		if ts.TruncatedFrom != nil && ts.Rows > cronPileUpRows {
			piled = append(piled, fmt.Sprintf("%d %s", ts.Rows, ts.Type))
		}
	}
	if len(piled) > 0 {
		sum.Notes = append(sum.Notes, fmt.Sprintf("202_cronjobs holds %s rows: cronjob_type is char(5), so this server's 'hourly' is stored truncated, its already-ran check never matches it, and the hourly tier runs (and adds a row) every minute. A server bug, not a stopped cron: Prosper202 1.9.76 writes 'hour', and the leftover rows go with the next daily prune.", strings.Join(piled, " and ")))
	}

	var last int64
	found := false
	for _, l := range logs {
		if t, ok := unixOf(l["last_execution_time"]); ok && (!found || t > last) {
			last, found = t, true
		}
	}
	if !found {
		sum.Status = cronStatusNeverRan
		sum.Warnings = append(sum.Warnings, "cron has never run: 202_cronjob_logs records no execution")
		sum.Notes = append(sum.Notes, pagePingNote(byType, 0, now)...)
		return sum
	}
	when, age := rfc3339(last), now.Sub(time.Unix(last, 0))
	ageStr, ageSec := formatAge(age), int64(age/time.Second)
	sum.LastExecution, sum.LastExecutionUnix, sum.LastExecutionAge, sum.LastExecutionAgeSeconds = &when, &last, &ageStr, &ageSec
	sum.Status = cronStatusOK
	if age > cronStaleAfter {
		sum.Status = cronStatusStale
		sum.Warnings = append(sum.Warnings, fmt.Sprintf("cron is not ticking: the last execution was %s ago (%s); it runs every minute when scheduled", ageStr, cronTime(last)))
		sum.Notes = append(sum.Notes, pagePingNote(byType, last, now)...)
	}
	return sum
}

// pagePingNote explains a per-minute tier that ran after the last recorded
// execution. From Prosper202 1.9.78 an execution is a scheduler's run (a cron
// job or AutoCron): the ping every signed-in page sends as it loads runs the
// tiers and records none, so a recent 'secon' row with no execution behind it
// is that ping's work, and the cron is still not scheduled.
func pagePingNote(byType map[string]*cronTypeSummary, lastExecution int64, now time.Time) []string {
	minute := byType["secon"]
	if minute == nil || minute.LastRunUnix == nil || *minute.LastRunUnix <= lastExecution {
		return nil
	}
	age := now.Sub(time.Unix(*minute.LastRunUnix, 0))
	if age < 0 || age > cronStaleAfter {
		return nil
	}
	return []string{fmt.Sprintf("the per-minute tier ran %s ago with no execution recorded: a signed-in page's ping runs the tiers as it loads, and from Prosper202 1.9.78 that is not recorded as a cron run, so the work stops when nobody has a page open. Schedule 202-cronjobs/index.php every minute, or turn AutoCron on in Account › Settings.", formatAge(age))}
}

// cronProblemError is the exit-5 finding for a stale or never-run cron.
func cronProblemError(sum cronSummary) error {
	if sum.Status == cronStatusOK {
		return nil
	}
	return partialFailureError("%s", sum.Warnings[0]).
		WithHint("Check that the server's crontab runs Prosper202's cron every minute (`* * * * * php /path/to/prosper202/202-cronjobs/index.php`), then run that command once by hand to see its output; reports and postbacks stall until it runs. `p202 system cron` then shows the new last execution.")
}

// cronSummaryJSON is the summary as --json answers it; one it cannot encode is the server's failure (exit 4).
func cronSummaryJSON(sum cronSummary) ([]byte, error) {
	out, err := json.Marshal(map[string]interface{}{"data": sum})
	if err != nil {
		return nil, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: fmt.Sprintf("the cron summary could not be encoded as JSON (%v)", err),
			Hint:    "The server's cron status holds a value JSON cannot carry. `p202 system cron --raw --table` shows its answer as it came; `p202 system health` checks the server."}
	}
	return out, nil
}

func runSystemCron(cmd *cobra.Command, _ []string) error {
	showRaw, _ := cmd.Flags().GetBool("raw")
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	raw, err := c.Get("system/cron", nil)
	if err != nil {
		return err
	}
	var resp struct {
		Data struct {
			Jobs       json.RawMessage `json:"jobs"`
			RecentLogs json.RawMessage `json:"recent_logs"`
			// Queued traffic-source postbacks left unsent (1.9.80 on).
			Postbacks json.RawMessage `json:"traffic_source_postbacks"`
		} `json:"data"`
	}
	var jobs, logs []map[string]interface{}
	if err := json.Unmarshal(raw, &resp); err != nil {
		return fmt.Errorf("reading the cron status response: %w", err)
	}
	if len(resp.Data.Jobs) > 0 {
		if err := json.Unmarshal(resp.Data.Jobs, &jobs); err != nil {
			return fmt.Errorf("reading the cron status jobs: %w", err)
		}
	}
	if len(resp.Data.RecentLogs) > 0 {
		if err := json.Unmarshal(resp.Data.RecentLogs, &logs); err != nil {
			return fmt.Errorf("reading the cron status logs: %w", err)
		}
	}
	sum := summarizeCron(jobs, logs, systemNow())
	if len(resp.Data.Postbacks) > 0 {
		var postbacks struct {
			Warning *string `json:"warning"`
		}
		if err := json.Unmarshal(resp.Data.Postbacks, &postbacks); err != nil {
			return fmt.Errorf("reading the traffic-source postback queue: %w", err)
		}
		sum.TrafficSourcePostbacks = resp.Data.Postbacks
		if postbacks.Warning != nil && *postbacks.Warning != "" {
			sum.Notes = append(sum.Notes, *postbacks.Warning)
		}
	}

	if jsonOutput || ndjsonOutput {
		if showRaw {
			sum.Jobs, sum.RecentLogs = resp.Data.Jobs, resp.Data.RecentLogs
		}
		out, err := cronSummaryJSON(sum)
		if err != nil {
			return err
		}
		if err := render(out); err != nil {
			return err
		}
		return cronProblemError(sum)
	}
	if showRaw {
		if err := render(raw); err != nil {
			return err
		}
		return cronProblemError(sum)
	}

	rows := make([]map[string]interface{}, 0, len(sum.Types))
	for _, ts := range sum.Types {
		row := map[string]interface{}{"type": ts.Label, "rows": ts.Rows, "last_run": "", "age": ""}
		if ts.LastRunUnix != nil {
			row["last_run"], row["age"] = cronTime(*ts.LastRunUnix), *ts.LastRunAge
		}
		rows = append(rows, row)
	}
	opts := renderOpts()
	if len(opts.Fields) == 0 {
		opts.Fields = cronColumns
	}
	out, err := rowsToJSON(rows)
	if err != nil {
		return err
	}
	if err := output.RenderWith(out, opts); err != nil {
		return err
	}
	if sum.LastExecution != nil {
		ago := *sum.LastExecutionAge + " ago"
		if *sum.LastExecutionAgeSeconds < 0 {
			ago = *sum.LastExecutionAge + ": the server's clock is ahead of this machine's"
		}
		output.Success("Last cron execution: %s (%s); %d row(s) in 202_cronjobs.", cronTime(*sum.LastExecutionUnix), ago, sum.TotalRows)
	}
	for _, n := range sum.Notes {
		fmt.Fprintln(os.Stderr, "Note: "+n)
	}
	return cronProblemError(sum)
}
