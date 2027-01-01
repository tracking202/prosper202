package cmd

import (
	"encoding/json"
	"fmt"
	"math"
	"sort"
	"strconv"
	"strings"
	"time"

	"p202/internal/api"
	"p202/internal/forecast"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// forecastMetricEnum is what --metric takes: a timeseries metric column,
// or one of forecastMetricAliases.
var forecastMetricEnum = newEnum(metricColumns, enumAliases(forecastMetricAliases), enumFoldCase())

var forecastQuantiles = []string{"p05", "p10", "p25", "p50", "p75", "p90", "p95"}

// forecastSignedMetrics can legitimately go negative; all other metrics
// are clamped at zero in the forecast output.
var forecastSignedMetrics = map[string]bool{
	"total_net": true,
	"roi":       true,
}

// forecastCountMetrics are count-like series fitted on log1p scale, which
// makes multiplicative growth additive and stabilizes variance.
var forecastCountMetrics = map[string]bool{
	"total_clicks":         true,
	"total_click_throughs": true,
	"total_leads":          true,
}

// forecastCoreMetrics are the metrics RunCoherent consumes and produces.
var forecastCoreMetrics = []string{
	forecast.MetricClicks, forecast.MetricLeads, forecast.MetricIncome,
	forecast.MetricCost, forecast.MetricNet,
}

// forecastCoherentInputs are the observed series RunCoherent consumes; net
// is composed from them, so its own column is only parsed when net is the
// metric requested (its direct fallback needs it).
var forecastCoherentInputs = []string{
	forecast.MetricClicks, forecast.MetricLeads, forecast.MetricIncome, forecast.MetricCost,
}

// forecastDerivedMetrics are composed from driver forecasts (clicks and
// rates) when requested individually, keeping them consistent with what a
// clicks forecast implies.
var forecastDerivedMetrics = map[string]bool{
	forecast.MetricLeads:  true,
	forecast.MetricIncome: true,
	forecast.MetricCost:   true,
	forecast.MetricNet:    true,
}

var forecastMetricAliases = map[string]string{
	"clicks":      "total_clicks",
	"conversions": "total_leads",
	"leads":       "total_leads",
	"revenue":     "total_income",
	"income":      "total_income",
	"cost":        "total_cost",
	"profit":      "total_net",
	"net":         "total_net",
}

var forecastCmd = &cobra.Command{
	Use:   "forecast",
	Short: "Forecast future performance metrics using historical data",
	Long: `Forecast future values for any tracked metric using statistical methods.

Fetches historical time-series data from your Prosper202 instance and projects
it forward using the selected algorithm. Supports linear regression, simple
and weighted moving averages, damped-trend Holt-Winters exponential smoothing,
and an ensemble (the default, alias "auto") that combines the methods weighted
by rolling-backtest accuracy and reports each member's share.

With --seasonal, predictions are modulated by a day-of-week profile learned
from the fetched history itself (re-estimated inside every backtest fold, so
the bands describe the profiled forecast) to account for weekly patterns
(e.g., "Tuesdays always convert better"). Requires --interval day or hour.

Event-aware forecasting (--events, --event-tag) uses stored calendar events and
requires --interval day.

Derived metrics (leads, income, cost, net) requested without --seasonal or
--events are composed from driver forecasts (clicks and the linking rates),
so leads = clicks x click_conv_rate / 100, income = leads x avg_payout, and
net = income - cost hold exactly; --all-metrics forecasts all core metrics
together this way. click_conv_rate is conversions / clicks x 100, as in
p202 report breakeven; it is not the reports' conv_rate (conversions /
click-throughs, which differs on landing-page traffic), and --metric
conv_rate forecasts the reports' conv_rate.

Bounds are empirical quantiles from a rolling backtest (meta "bounds" names
the pair, e.g. p05-p95 (90%)); short histories fall back to Gaussian bounds
(meta "bounds_source"). Short outlier runs such as a tracking outage are
masked from fitting and listed in meta "anomalies_masked"; a detected level
shift is reported as "level_shift_at" and the new regime is fitted. Use
--no-anomaly-mask / --no-level-shift to fit the history exactly as-is.

Examples:
  p202 forecast --metric revenue --horizon 7
  p202 forecast --metric clicks --history last90 --method linear
  p202 forecast --metric profit --horizon 14 --method auto --seasonal
  p202 forecast --all-metrics --horizon 7
  p202 forecast --metric conv_rate --history last30 --interval week --horizon 4
  p202 forecast --metric revenue --aff-campaign-id 5 --horizon 7
  p202 forecast --metric revenue --events --horizon 14
  p202 forecast --metric clicks --events --event-tag us-holidays
  p202 forecast --metric clicks --no-anomaly-mask --json`,
	Aliases: []string{"predict"},
	RunE:    runForecast,
}

func runForecast(cmd *cobra.Command, args []string) error {
	allMetrics, _ := cmd.Flags().GetBool("all-metrics")
	// --metric, --method, --interval and --history were checked against
	// their lists in PersistentPreRunE (enum_flags.go).
	metric := enumValue(cmd, "metric")
	if allMetrics {
		if metric != "" {
			return validationError("--all-metrics forecasts the core metrics together and cannot be combined with --metric")
		}
	} else {
		if metric == "" {
			return validationError("--metric is required; one of: %s", forecastMetricEnum.describe()).WithHint("Or pass --all-metrics to forecast the core metrics together.")
		}
	}

	methodStr, _ := cmd.Flags().GetString("method")
	methodStr = strings.ToLower(strings.TrimSpace(methodStr))
	if methodStr == "" {
		methodStr = "auto"
	}
	method := forecast.Method(methodStr)

	horizon, _ := cmd.Flags().GetInt("horizon")
	if horizon <= 0 {
		horizon = 7
	}
	if horizon > 365 {
		return validationError("--horizon cannot exceed 365")
	}

	interval, _ := cmd.Flags().GetString("interval")
	interval = strings.ToLower(strings.TrimSpace(interval))
	if interval == "" {
		interval = "day"
	}

	// --history is the canonical flag; --period/--days are accepted aliases so
	// the time-window flag name is consistent with the report commands. Because
	// --history carries a non-empty default, only an *explicitly set* alias must
	// win — so resolve by Changed(), not by the default value.
	history := "last90"
	for _, name := range []string{"history", "period", "days"} {
		if cmd.Flags().Changed(name) {
			if v, _ := cmd.Flags().GetString(name); strings.TrimSpace(v) != "" {
				history = strings.TrimSpace(v)
				break
			}
		}
	}

	// reports/timeseries returns at most 2000 buckets ordered oldest-first,
	// so hourly windows longer than last30 (720 buckets) would silently drop
	// the most recent hours — the ones forecasts anchor on.
	if interval == "hour" {
		if !cmd.Flags().Changed("history") && !cmd.Flags().Changed("period") && !cmd.Flags().Changed("days") {
			history = "last30"
		} else {
			switch history {
			case "today", "yesterday", "last7", "last14", "last30", "thismonth", "lastmonth":
			default:
				return validationError("--interval hour supports --history today, yesterday, last7, last14, last30, thismonth or lastmonth; longer windows exceed the API's 2000-bucket limit and would drop the most recent hours")
			}
		}
	}

	smaWindow, _ := cmd.Flags().GetInt("window")
	seasonal, _ := cmd.Flags().GetBool("seasonal")
	if seasonal && interval != "day" && interval != "hour" {
		// Week/month predictions are aggregate buckets containing every
		// weekday; scaling them by the bucket-start day's weight would
		// systematically skew the totals.
		return validationError("--seasonal requires --interval day or hour")
	}
	seasonalMonthly, _ := cmd.Flags().GetBool("seasonal-monthly")
	if seasonalMonthly && interval != "day" {
		// Day-of-month profiles only make sense on daily buckets.
		return validationError("--seasonal-monthly requires --interval day")
	}
	useEvents, _ := cmd.Flags().GetBool("events")
	eventTag, _ := cmd.Flags().GetString("event-tag")
	if (useEvents || eventTag != "") && interval != "day" {
		// Events are calendar-day entities and impact learning operates at day
		// granularity; other intervals would silently produce wrong adjustments.
		return validationError("--events and --event-tag require --interval day")
	}
	if allMetrics && (seasonal || seasonalMonthly || useEvents || eventTag != "") {
		// Seasonal and event adjustment layers operate on a single metric's
		// series; combining them with the coherent multi-metric path would
		// silently skip them for the derived metrics.
		return validationError("--all-metrics cannot be combined with --seasonal, --seasonal-monthly, --events, or --event-tag")
	}
	confidence, _ := cmd.Flags().GetFloat64("confidence")
	if confidence <= 0 || confidence >= 1 {
		confidence = 0.95
	}
	noLevelShift, _ := cmd.Flags().GetBool("no-level-shift")
	noAnomalyMask, _ := cmd.Flags().GetBool("no-anomaly-mask")
	anomalySigma, _ := cmd.Flags().GetFloat64("anomaly-sigma")
	if anomalySigma <= 0 {
		return validationError("--anomaly-sigma must be positive (default %.0f)", forecast.DefaultAnomalySigma)
	}
	anomalyCycles, _ := cmd.Flags().GetInt("anomaly-cycles")
	if anomalyCycles < 1 {
		return validationError("--anomaly-cycles must be at least 1 (default %d)", forecast.DefaultAnomalyCycles)
	}
	if seasonalMonthly && forecastSignedMetrics[metric] {
		// Multiplicative day-of-month profiles are undefined for metrics
		// that cross zero (a near-zero mean yields unbounded multipliers).
		return validationError("--seasonal-monthly is not supported for signed metrics (%s); it needs a non-negative metric", metric)
	}

	// Build API client.
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}

	// Fetch historical time-series data.
	params := collectForecastFilters(cmd)
	params["period"] = history
	params["interval"] = interval

	data, err := c.Get("reports/timeseries", params)
	if err != nil {
		return fmt.Errorf("fetching historical data: %w", err)
	}
	if err := refuseMaskedFigures(data, "p202 forecast"); err != nil {
		return err
	}
	// A cut series is missing its most recent buckets, the ones a forecast
	// anchors on (--history alltime or thisyear by day can pass the cap).
	if w := timeseriesTruncationWarning(data, interval); w != "" {
		return validationError("the --history %s series is longer than the server returns in one response, so its most recent buckets are missing", history).
			WithHint("Use a shorter --history (e.g. last90) or a coarser --interval (week or month).")
	}

	// Revenue in another currency than the account's is in no bucket's total_income, and a bucket that has some has no
	// total_net, epc or roi: a profit forecast without it is the whole cost less part of the revenue.
	others, err := forecastOtherCurrencies(data)
	if err != nil {
		return err
	}
	if others != nil && !allMetrics && forecastNeedsOneCurrency[metric] {
		return validationError("%s can't be forecast: part of the revenue in --history %s is in another currency (%s) and nothing converts it, so what the traffic earned is not known", metric, history, others.said).
			WithHint("Forecast --metric cost, clicks or conversions, which count every currency, or --metric revenue for %s alone. A filter (--aff-campaign-id, --ppc-account-id) or a --history with revenue in one currency has a profit to forecast.", others.account)
	}

	// Build forecast config. Metrics that cannot go negative (counts,
	// amounts, rates) get zero-clipped bounds and quantiles.
	cfg := forecast.Config{
		Method:             method,
		Horizon:            horizon,
		Interval:           forecast.Interval(interval),
		Metric:             metric,
		SMAWindow:          smaWindow,
		ConfidenceLevel:    confidence,
		NonNegative:        !forecastSignedMetrics[metric],
		LogTransform:       forecastCountMetrics[metric],
		DisableLevelShift:  noLevelShift,
		DisableAnomalyMask: noAnomalyMask,
		AnomalySigma:       anomalySigma,
		AnomalyCycles:      anomalyCycles,
	}

	// ── Coherent multi-metric forecasting ─────────────────────────────
	// Parse every core metric from the single response: the requested
	// metric's own series for the direct path, and the companions for the
	// coherent path. Buckets or values the parser rejects are counted and
	// surfaced in the output meta rather than silently dropped.
	wanted := append([]string(nil), forecastCoherentInputs...)
	if !allMetrics {
		inInputs := false
		for _, m := range wanted {
			if m == metric {
				inInputs = true
			}
		}
		if !inInputs {
			wanted = append(wanted, metric)
		}
	}
	parsed, rejected, err := parseTimeseriesMulti(data, wanted)
	if err != nil {
		return withHint(err, "The timeseries request returned nothing usable for --history %s with these filters. Check the window and entity filters with `p202 report timeseries --period %s` (same filters), then retry.", history, history)
	}

	if allMetrics {
		results, rcErr := forecast.RunCoherent(parsed, cfg)
		if rcErr != nil {
			return withHint(validationError("coherent forecast failed: %v", rcErr),
				"One of the core metrics has too little history to compose from. Use a longer --history, or forecast the metric you need on its own with --metric (it falls back to a direct forecast automatically).")
		}
		if others != nil {
			delete(results, forecast.MetricNet)
		}
		output, boErr := buildAllMetricsOutput(results, rejected, confidence)
		if boErr != nil {
			return boErr
		}
		return others.render(cmd, output, forecastAllMetricsCurrencyNote, nil)
	}

	series := parsed[metric]
	if len(series) == 0 {
		available := responseMetricNames(data)
		if len(available) == 0 {
			return validationError("no valid data points found for metric %q", metric).
				WithHint("No bucket in the response carried a numeric %q value. Check `p202 report timeseries --period %s` with the same filters to see which metrics the API returns for this window.", metric, history)
		}
		return validationError("no valid data points found for metric %q (response carried: %s)", metric, strings.Join(available, ", ")).
			WithHint("Pick one of the metrics the response carried with --metric, or widen --history.")
	}
	if len(series) < 3 {
		return validationError("not enough data points (%d) for forecasting — need at least 3", len(series)).
			WithHint("Use a longer --history (e.g. last30 or last90) or a finer --interval; rolling backtests and conformal bands need ~12 points, so aim for at least that.")
	}

	// A derived metric requested on its own (without seasonal or event
	// layers, which operate on the metric's own series) is forecast via
	// ratio decomposition so it stays consistent with what the clicks
	// forecast implies. When that is impossible — companion metrics missing
	// from the response, too-sparse drivers upstream — the direct path
	// serves the forecast and the meta records why composition was skipped.
	coherentFallback := ""
	if forecastDerivedMetrics[metric] && !seasonal && !seasonalMonthly && !useEvents && eventTag == "" {
		results, rcErr := forecast.RunCoherent(parsed, cfg)
		if rcErr == nil && results[metric] != nil {
			result := results[metric]
			if !forecastSignedMetrics[metric] {
				forecast.ClipNonNegative(result.Predictions)
			}
			output, boErr := buildForecastOutput(result, metric, forecastOutputOpts{
				confidence: confidence, rejected: rejected,
			})
			if boErr != nil {
				return boErr
			}
			if metric != forecast.MetricIncome {
				others = nil
			}
			return others.render(cmd, output, forecastRevenueCurrencyNote, forecastBoundKinds(metric))
		}
		coherentFallback = "composition unavailable"
		if rcErr != nil {
			coherentFallback = rcErr.Error()
		}
	}

	// Seasonal profiles are learned from the fetched history inside the
	// engine, re-estimated from each backtest fold's own prefix (with
	// shrinkage by sample count and an autocorrelation gate), so the bands
	// and errors describe the profiled forecast without a held-out day
	// ever contributing to its own multiplier. Hourly forecasts get an
	// hour-of-day profile in addition to the weekday one.
	if seasonal {
		cfg.WeekdayProfile = true
		if interval == "hour" && !forecastSignedMetrics[metric] {
			cfg.HourlyProfile = true
		}
	}
	if seasonalMonthly {
		cfg.MonthDayProfile = true
	}

	// ── Event-aware forecasting pipeline ──────────────────────────────
	var allEvents []forecast.Event
	var learnedImpacts map[string]forecast.LearnedImpact
	var futureEvents []forecast.Event

	if useEvents || eventTag != "" {
		// Fetch all forecast events from the API.
		allEvents, err = fetchAllForecastEvents(c)
		if err != nil {
			return err
		}

		// Filter by tag if specified.
		if eventTag != "" {
			allEvents = filterEventsByTag(allEvents, eventTag)
		}

		if len(allEvents) > 0 {
			// Select past events within the training range.
			trainStart := series[0].T
			trainEnd := series[len(series)-1].T
			pastEvents := forecast.PastEvents(allEvents, trainStart, trainEnd)

			// Learn impacts from historical event data.
			if len(pastEvents) > 0 {
				// LearnEventImpacts needs the unmasked series (actual event-day
				// values); the baseline forecast then trains on the masked series.
				learnedImpacts = forecast.LearnEventImpacts(series, pastEvents, cfg)

				// Mask event days from training data for clean baseline fitting.
				series = forecast.MaskEventDays(series, pastEvents)
				if len(series) < 3 {
					return validationError("after masking event days, only %d data points remain — need at least 3", len(series)).
						WithHint("The event windows cover most of the history. Use a longer --history, narrow the events with --event-tag, or shorten lead/lag days on the events.")
				}

				// Masking may drop the most recent observations, but predictions
				// must still start after the original training end — not inside
				// already-observed (masked) history. Anchoring also keeps the
				// horizon aligned with futureEvents below.
				cfg.Anchor = trainEnd
			}

			// Determine forecast horizon dates (events imply --interval day).
			forecastStart := trainEnd.AddDate(0, 0, 1)
			forecastEnd := trainEnd.AddDate(0, 0, horizon)
			futureEvents = forecast.FutureEvents(allEvents, forecastStart, forecastEnd)
		}
	}

	// Run the baseline forecast on clean data.
	result, err := forecast.Run(series, cfg)
	if err != nil {
		return withHint(fmt.Errorf("forecast failed: %w", err), "Use a longer --history or a coarser --interval so more points are available.")
	}

	// Apply event adjustments to predictions.
	if len(futureEvents) > 0 {
		result.Predictions = forecast.ApplyEventAdjustments(result.Predictions, futureEvents, learnedImpacts)
	}

	// Trending methods can project below zero on declining series; clamp
	// metrics that cannot be negative (clicks, income, rates) at zero.
	if !forecastSignedMetrics[metric] {
		forecast.ClipNonNegative(result.Predictions)
	}
	if coherentFallback != "" {
		// The docs promise a composition label on every derived-metric
		// forecast; a direct fallback is labeled as such with its reason.
		result.Composition = forecast.CompositionDirect
	}

	// Render output.
	output, err := buildForecastOutput(result, metric, forecastOutputOpts{
		seasonal:     seasonal || seasonalMonthly,
		eventsActive: useEvents || eventTag != "",
		futureEvents: futureEvents,
		impacts:      learnedImpacts,
		confidence:   confidence,
		rejected:     rejected,
		fallbackNote: coherentFallback,
	})
	if err != nil {
		return err
	}
	if metric != forecast.MetricIncome {
		others = nil
	}
	return others.render(cmd, output, forecastRevenueCurrencyNote, forecastBoundKinds(metric))
}

// forecastNeedsOneCurrency are the metrics worked out from the revenue as a whole.
var forecastNeedsOneCurrency = map[string]bool{forecast.MetricNet: true, "epc": true, "roi": true}

const (
	forecastRevenueCurrencyNote    = "the forecast is of the revenue in %s alone. The history also holds %s, which nothing converts and the forecast leaves out."
	forecastAllMetricsCurrencyNote = "total_income is the revenue in %s alone, and total_net is left out. The history also holds %s, which nothing converts, so its profit is not known."
)

// forecastOthers is the history's revenue in other currencies than the account's, as the answer lists it.
type forecastOthers struct {
	list    interface{}
	account string
	said    string // "USD 1800, 4 with no currency recorded"
}

// forecastOtherCurrencies reads it from a timeseries answer; nil where all of the revenue is in one currency.
func forecastOtherCurrencies(data []byte) (*forecastOthers, error) {
	var answer map[string]interface{}
	if err := json.Unmarshal(data, &answer); err != nil {
		return nil, fmt.Errorf("invalid timeseries response: %w", err)
	}
	money, err := profileOtherMoney(answer)
	if err != nil {
		return nil, fmt.Errorf("reading the history's currencies: %w", err)
	}
	if len(money) == 0 {
		return nil, nil
	}
	said := make([]string, 0, len(money))
	for _, m := range money {
		amount, _ := m.amount.Float64()
		if m.currency == "" {
			said = append(said, output.FormatNumber(amount)+" with no currency recorded")
		} else {
			said = append(said, m.currency+" "+output.FormatNumber(amount))
		}
	}
	account, _ := answer[summaryCurrencyField].(string)
	if account == "" {
		account = "the account's currency"
	}
	return &forecastOthers{answer[summaryOtherCurrenciesField], account, strings.Join(said, ", ")}, nil
}

// render prints the forecast, with what it leaves out in its meta and in a note under a table.
func (o *forecastOthers) render(cmd *cobra.Command, forecasted []byte, note string, kinds map[string]output.Kind) error {
	if o == nil {
		return renderWithKinds(forecasted, kinds)
	}
	var answer map[string]interface{}
	if err := json.Unmarshal(forecasted, &answer); err != nil {
		return fmt.Errorf("reading the forecast back: %w", err)
	}
	said := fmt.Sprintf(note, o.account, o.said)
	if meta, ok := answer["meta"].(map[string]interface{}); ok {
		meta[summaryOtherCurrenciesField], meta["currency_note"] = o.list, said
	}
	encoded, err := json.Marshal(answer)
	if err != nil {
		return fmt.Errorf("encoding the forecast: %w", err)
	}
	if err := renderWithKinds(encoded, kinds); err != nil {
		return err
	}
	noteForPeople(cmd, "Note: "+said)
	return nil
}

// forecastBoundKinds: the band and quantile columns are in the metric's unit.
func forecastBoundKinds(metric string) map[string]output.Kind {
	return inMetricUnit(metric, append([]string{"lower_bound", "upper_bound"}, forecastQuantiles...)...)
}

// collectForecastFilters gathers entity filter flags.
func collectForecastFilters(cmd *cobra.Command) map[string]string {
	params := map[string]string{}
	for _, f := range []string{"aff_campaign_id", "ppc_account_id", "aff_network_id",
		"ppc_network_id", "landing_page_id", "country_id"} {
		if v, _ := cmd.Flags().GetString(f); v != "" {
			params[f] = v
		}
	}
	return params
}

// parseTimeseries extracts a forecast.Series for one metric from the API
// timeseries response (a thin wrapper over parseTimeseriesMulti).
func parseTimeseries(data []byte, metric string) (forecast.Series, error) {
	parsed, _, err := parseTimeseriesMulti(data, []string{metric})
	if err != nil {
		return nil, err
	}
	if len(parsed[metric]) == 0 {
		return nil, fmt.Errorf("no valid data points found for metric %q", metric)
	}
	return parsed[metric], nil
}

// parseBucketTime extracts a time from a timeseries bucket.
// Tries: "bucket_start" (unix), "bucket" (date string), "period_start".
func parseBucketTime(obj map[string]interface{}) (time.Time, error) {
	// Try unix timestamp fields first.
	for _, key := range []string{"bucket_start", "period_start", "timestamp"} {
		if raw, ok := obj[key]; ok {
			if ts, ok := toUnixTimestamp(raw); ok {
				return time.Unix(ts, 0).UTC(), nil
			}
		}
	}

	// Try date string fields.
	for _, key := range []string{"bucket", "date", "period"} {
		if raw, ok := obj[key].(string); ok && raw != "" {
			for _, layout := range []string{
				"2006-01-02 15:04:05",
				"2006-01-02 15:04", // hour interval: %Y-%m-%d %H:00
				"2006-01-02T15:04:05Z",
				"2006-01-02",
				"2006-01",
			} {
				if t, err := time.Parse(layout, raw); err == nil {
					return t, nil
				}
			}
			// week interval: %x-W%v (e.g. "2026-W03")
			if t, ok := parseISOWeek(raw); ok {
				return t, nil
			}
		}
	}

	return time.Time{}, fmt.Errorf("no parseable time field in bucket")
}

// parseISOWeek parses MySQL's %x-W%v week format (e.g. "2026-W03"),
// returning the Monday of that ISO week.
func parseISOWeek(s string) (time.Time, bool) {
	var year, week int
	if n, err := fmt.Sscanf(s, "%d-W%d", &year, &week); err != nil || n != 2 {
		return time.Time{}, false
	}
	if week < 1 || week > 53 {
		return time.Time{}, false
	}
	// January 4th is always in ISO week 1; walk back to that week's
	// Monday, then advance by (week-1) weeks.
	jan4 := time.Date(year, 1, 4, 0, 0, 0, 0, time.UTC)
	daysSinceMonday := (int(jan4.Weekday()) + 6) % 7
	week1Monday := jan4.AddDate(0, 0, -daysSinceMonday)
	return week1Monday.AddDate(0, 0, (week-1)*7), true
}

// toUnixTimestamp converts an interface to a unix timestamp int64.
func toUnixTimestamp(v interface{}) (int64, bool) {
	switch val := v.(type) {
	case float64:
		return int64(val), true
	case int64:
		return val, true
	case int:
		return int64(val), true
	case string:
		trimmed := strings.TrimSpace(val)
		if trimmed == "" {
			return 0, false
		}
		ts, err := strconv.ParseInt(trimmed, 10, 64)
		if err != nil {
			return 0, false
		}
		return ts, true
	default:
		return 0, false
	}
}

// extractMetricValue pulls the named metric from a timeseries bucket.
func extractMetricValue(obj map[string]interface{}, metric string) (float64, bool) {
	raw, ok := obj[metric]
	if !ok {
		return 0, false
	}
	switch val := raw.(type) {
	case float64:
		return val, true
	case int:
		return float64(val), true
	case int64:
		return float64(val), true
	case string:
		trimmed := strings.TrimSpace(val)
		if trimmed == "" {
			return 0, false
		}
		f, err := strconv.ParseFloat(trimmed, 64)
		if err != nil {
			return 0, false
		}
		return f, true
	default:
		return 0, false
	}
}

// parseTimeseriesMulti extracts one forecast.Series per requested metric
// from a single timeseries response. A bucket whose time cannot be parsed,
// or that carries a present-but-non-numeric value for any requested
// metric, counts once in rejected (however many fields are bad) so the
// caller can surface the loss; the bucket's valid metrics are still kept,
// and a bucket simply lacking a metric is not a rejection.
func parseTimeseriesMulti(data []byte, metrics []string) (map[string]forecast.Series, int, error) {
	var parsed map[string]interface{}
	if err := json.Unmarshal(data, &parsed); err != nil {
		return nil, 0, fmt.Errorf("invalid timeseries response: %w", err)
	}

	rawItems, ok := parsed["data"].([]interface{})
	if !ok {
		return nil, 0, fmt.Errorf("timeseries response missing data array")
	}
	if len(rawItems) == 0 {
		return nil, 0, fmt.Errorf("timeseries returned empty data")
	}

	rejected := 0
	out := make(map[string]forecast.Series, len(metrics))
	for _, raw := range rawItems {
		obj, ok := raw.(map[string]interface{})
		if !ok {
			rejected++
			continue
		}
		t, tErr := parseBucketTime(obj)
		if tErr != nil {
			rejected++
			continue
		}
		rowRejected := false
		for _, m := range metrics {
			if _, present := obj[m]; !present {
				continue
			}
			val, vOk := extractMetricValue(obj, m)
			if !vOk {
				rowRejected = true
				continue
			}
			out[m] = append(out[m], forecast.Point{T: t, V: val})
		}
		if rowRejected {
			rejected++
		}
	}

	for _, m := range metrics {
		sort.Slice(out[m], func(i, j int) bool { return out[m][i].T.Before(out[m][j].T) })
	}
	return out, rejected, nil
}

// responseMetricNames lists every forecastable metric the RAW response carried a
// numeric value for, sorted.
//
// The recovery hint must not use parsedMetricNames: parseTimeseriesMulti only
// populates the metrics it was asked for (the coherent inputs plus the requested
// one), so naming those listed a subset of what would actually work and hid the
// rest of the valid choices from anyone following the hint.
func responseMetricNames(data []byte) []string {
	var parsed map[string]interface{}
	if json.Unmarshal(data, &parsed) != nil {
		return nil
	}
	rawItems, ok := parsed["data"].([]interface{})
	if !ok {
		return nil
	}
	seen := map[string]bool{}
	for _, raw := range rawItems {
		obj, ok := raw.(map[string]interface{})
		if !ok {
			continue
		}
		for _, m := range metricColumns {
			if seen[m] {
				continue
			}
			if _, ok := extractMetricValue(obj, m); ok {
				seen[m] = true
			}
		}
	}
	names := make([]string, 0, len(seen))
	for m := range seen {
		names = append(names, m)
	}
	sort.Strings(names)
	return names
}

// boundsLabel names the band a result's lower/upper pair represents, so a
// consumer never has to know the invocation to interpret it: conformal
// bands snap to the nearest emitted quantile pair (say which, so the
// requested --confidence is not mistaken for it); composed bands pair the
// operands' endpoints at worst case, valid but with no single nominal
// coverage to claim. Gaussian bands carry no label.
func boundsLabel(source string, confidence float64) string {
	lowerName, upperName, coverage := forecast.BoundLevels(confidence)
	switch source {
	case forecast.BoundsConformal:
		return fmt.Sprintf("%s-%s (%.0f%%)", lowerName, upperName, coverage*100)
	case forecast.BoundsComposed:
		return fmt.Sprintf("%s-%s (composed from operand bands, not calibrated)", lowerName, upperName)
	}
	return ""
}

// buildAllMetricsOutput renders the coherent multi-metric forecast: one row
// per date with value/lower/upper columns for each core metric, plus a meta
// block reporting each metric's composition.
func buildAllMetricsOutput(results map[string]*forecast.Result, rejected int, confidence float64) ([]byte, error) {
	clicks := results[forecast.MetricClicks]
	if clicks == nil || len(clicks.Predictions) == 0 {
		return nil, fmt.Errorf("coherent forecast returned no click predictions")
	}

	rows := make([]map[string]interface{}, len(clicks.Predictions))
	for i := range clicks.Predictions {
		row := map[string]interface{}{
			"date": formatPredictionTime(clicks.Predictions[i].T, clicks.Interval),
		}
		for _, m := range forecastCoreMetrics {
			res := results[m]
			if res == nil || i >= len(res.Predictions) {
				continue
			}
			p := res.Predictions[i]
			row[m] = forecastFigure(p.Value)
			row[m+"_lower"] = forecastFigure(p.LowerBound)
			row[m+"_upper"] = forecastFigure(p.UpperBound)
		}
		rows[i] = row
	}

	compositions := map[string]interface{}{}
	dataPoints := map[string]interface{}{}
	maes := map[string]interface{}{}
	rmses := map[string]interface{}{}
	boundsSources := map[string]interface{}{}
	boundsLabels := map[string]interface{}{}
	levelShifts := map[string]interface{}{}
	anomalies := map[string]interface{}{}
	for _, m := range forecastCoreMetrics {
		res := results[m]
		if res == nil {
			continue
		}
		if res.Composition != "" {
			compositions[m] = res.Composition
		}
		// Per metric: a derived metric reports the fewest points any of
		// its drivers was fitted on, which can be below the clicks count.
		dataPoints[m] = res.DataPoints
		// Rolling errors, per metric: compositions are backtested too, so
		// every metric has its own typical error to judge a forecast by.
		// A measured zero is reported as zero; only "never measured" is
		// omitted.
		if res.Backtested() {
			maes[m] = forecastFigure(res.MAE)
			rmses[m] = forecastFigure(res.RMSE)
		}
		if res.BoundsSource != "" {
			boundsSources[m] = res.BoundsSource
		}
		if label := boundsLabel(res.BoundsSource, confidence); label != "" {
			boundsLabels[m] = label
		}
		if res.LevelShiftAt != "" {
			levelShifts[m] = res.LevelShiftAt
		}
		if len(res.AnomaliesMasked) > 0 {
			anomalies[m] = res.AnomaliesMasked
		}
	}

	meta := map[string]interface{}{
		"method":           string(clicks.Method),
		"horizon":          clicks.Horizon,
		"interval":         string(clicks.Interval),
		"data_points_used": dataPoints,
		"composition":      compositions,
	}
	if len(maes) > 0 {
		meta["mae"] = maes
		meta["rmse"] = rmses
	}
	if len(boundsSources) > 0 {
		meta["bounds_source"] = boundsSources
	}
	if len(boundsLabels) > 0 {
		meta["bounds"] = boundsLabels
	}
	if len(levelShifts) > 0 {
		meta["level_shifts"] = levelShifts
	}
	if len(anomalies) > 0 {
		meta["anomalies_masked"] = anomalies
	}
	if len(clicks.Weights) > 0 {
		meta["weights"] = roundWeights(clicks.Weights)
	}
	if rejected > 0 {
		meta["buckets_rejected"] = rejected
	}

	payload, err := json.Marshal(map[string]interface{}{"data": rows, "meta": meta})
	if err != nil {
		return nil, fmt.Errorf("marshalling forecast output: %w", err)
	}
	return payload, nil
}

// forecastOutputOpts carries the run context buildForecastOutput reports in
// the output meta.
type forecastOutputOpts struct {
	seasonal     bool // any seasonal profile requested
	eventsActive bool
	futureEvents []forecast.Event
	impacts      map[string]forecast.LearnedImpact
	confidence   float64
	rejected     int    // response buckets/values the parser rejected
	fallbackNote string // why a derived metric was forecast directly
}

// roundWeights rounds ensemble member weights for display.
func roundWeights(weights map[string]float64) map[string]interface{} {
	out := make(map[string]interface{}, len(weights))
	for m, w := range weights {
		out[m] = roundTo(w, 3)
	}
	return out
}

// buildForecastOutput constructs the JSON output for rendering.
func buildForecastOutput(result *forecast.Result, metric string, opts forecastOutputOpts) ([]byte, error) {
	seasonal, eventsActive, futureEvents, impacts := opts.seasonal, opts.eventsActive, opts.futureEvents, opts.impacts
	lowerName, upperName, _ := forecast.BoundLevels(opts.confidence)
	predictions := make([]map[string]interface{}, len(result.Predictions))
	for i, p := range result.Predictions {
		row := map[string]interface{}{
			"date":        formatPredictionTime(p.T, result.Interval),
			metric:        forecastFigure(p.Value),
			"lower_bound": forecastFigure(p.LowerBound),
			"upper_bound": forecastFigure(p.UpperBound),
		}

		// Conformal runs carry the full quantile set; expose every quantile
		// except the pair already shown as lower/upper. Users can trim
		// columns with --fields.
		if len(p.Quantiles) > 0 {
			for _, q := range forecastQuantiles {
				if q == lowerName || q == upperName {
					continue
				}
				if v, ok := p.Quantiles[q]; ok {
					row[q] = forecastFigure(v)
				}
			}
		}

		// Add trend indicator for first row.
		if i == 0 {
			if result.TrendPct > 0 {
				row["trend"] = fmt.Sprintf("+%.1f%%", result.TrendPct)
			} else {
				row["trend"] = fmt.Sprintf("%.1f%%", result.TrendPct)
			}
		} else {
			row["trend"] = ""
		}

		predictions[i] = row
	}

	// Build metadata.
	meta := map[string]interface{}{
		"method":           string(result.Method),
		"metric":           result.Metric,
		"horizon":          result.Horizon,
		"interval":         string(result.Interval),
		"data_points_used": result.DataPoints,
		"trend_per_period": roundTo(result.Trend, 4),
		"trend_pct":        roundTo(result.TrendPct, 2),
		"seasonal":         seasonal,
		"events_active":    eventsActive,
	}
	if result.Composition != "" {
		meta["composition"] = result.Composition
	}
	if opts.fallbackNote != "" {
		meta["composition_fallback"] = opts.fallbackNote
	}
	if result.LevelShiftAt != "" {
		meta["level_shift_at"] = result.LevelShiftAt
	}
	if len(result.AnomaliesMasked) > 0 {
		meta["anomalies_masked"] = result.AnomaliesMasked
	}
	if seasonal {
		meta["seasonal_applied"] = result.SeasonalApplied
		if len(result.SeasonalProfiles) > 0 {
			meta["seasonal_profiles"] = result.SeasonalProfiles
		}
	}
	if result.BoundsSource != "" {
		meta["bounds_source"] = result.BoundsSource
	}
	if label := boundsLabel(result.BoundsSource, opts.confidence); label != "" {
		meta["bounds"] = label
	}
	if opts.rejected > 0 {
		meta["buckets_rejected"] = opts.rejected
	}
	if result.Backtested() {
		meta["mae"] = forecastFigure(result.MAE)
		meta["rmse"] = forecastFigure(result.RMSE)
	}
	if len(result.Weights) > 0 {
		meta["weights"] = roundWeights(result.Weights)
	}

	if eventsActive && len(futureEvents) > 0 {
		names := make([]string, 0, len(futureEvents))
		seen := map[string]bool{}
		var unquantified []string
		seenUnq := map[string]bool{}
		for _, e := range futureEvents {
			if !seen[e.Name] {
				names = append(names, e.Name)
				seen[e.Name] = true
			}
			// An event only adjusts values when its impact was learned from
			// history or given via expected_impact_pct. We deliberately never
			// invent a magnitude from impact_type alone — flag such events so
			// users know they were seen but did not move the numbers.
			if _, learned := impacts[e.Name]; !learned && e.ExpectedImpactPct == 0 && !seenUnq[e.Name] {
				unquantified = append(unquantified, e.Name)
				seenUnq[e.Name] = true
			}
		}
		sort.Strings(names)
		meta["events_in_horizon"] = names
		if len(unquantified) > 0 {
			sort.Strings(unquantified)
			meta["events_unquantified"] = unquantified
		}
	}

	output := map[string]interface{}{
		"data": predictions,
		"meta": meta,
	}

	payload, err := json.Marshal(output)
	if err != nil {
		return nil, fmt.Errorf("marshalling forecast output: %w", err)
	}
	return payload, nil
}

// formatPredictionTime formats a time for display based on the forecast interval.
func formatPredictionTime(t time.Time, interval forecast.Interval) string {
	switch interval {
	case forecast.IntervalHour:
		return t.Format("2006-01-02 15:04")
	case forecast.IntervalMonth:
		return t.Format("2006-01")
	case forecast.IntervalWeek:
		return t.Format("2006-01-02") + " (wk)"
	default:
		return t.Format("2006-01-02")
	}
}

// forecastFigure is a prediction, bound, quantile or rolling error as --json and --csv carry it: to the 5 decimals
// money is stored at. Rounded to 2, a $0.004 CPC forecast read 0; the table view rounds for display.
func forecastFigure(v float64) float64 {
	return roundTo(v, 5)
}

// roundTo rounds a float to n decimal places.
func roundTo(v float64, n int) float64 {
	pow := 1.0
	for i := 0; i < n; i++ {
		pow *= 10
	}
	return math.Round(v*pow) / pow
}

// maxForecastEventPages caps pagination at 50 pages × 500 events. Hitting it
// means a pathological event count (or a server cursor bug); erroring is
// safer than silently forecasting with a truncated event list.
const maxForecastEventPages = 50

// fetchAllForecastEvents retrieves every forecast event from the API,
// following the list endpoint's pagination cursor across pages.
func fetchAllForecastEvents(c *api.Client) ([]forecast.Event, error) {
	var all []forecast.Event
	params := map[string]string{"limit": "500"}

	for page := 0; page < maxForecastEventPages; page++ {
		data, err := c.Get("forecast-events", params)
		if err != nil {
			return nil, withHint(fmt.Errorf("fetching forecast events: %w", err), "Events come from the forecast-events endpoint; run `p202 forecast-event list` to confirm it works, or drop --events/--event-tag to forecast without the calendar.")
		}

		events, err := parseForecastEvents(data)
		if err != nil {
			return nil, fmt.Errorf("parsing forecast events: %w", err)
		}
		all = append(all, events...)

		cursor := parseListCursor(data)
		if cursor == "" {
			return all, nil
		}
		params = map[string]string{"limit": "500", "cursor": cursor}
	}

	return nil, fmt.Errorf("forecast events exceed %d pages — aborting rather than forecasting with a truncated event list", maxForecastEventPages)
}

// parseListCursor extracts the next-page cursor from a V3 list response,
// returning "" when there are no more pages.
func parseListCursor(data []byte) string {
	var parsed struct {
		Pagination struct {
			Cursor string `json:"cursor"`
		} `json:"pagination"`
	}
	if err := json.Unmarshal(data, &parsed); err != nil {
		return ""
	}
	return parsed.Pagination.Cursor
}

// parseForecastEvents parses the API response from GET /forecast-events into Event structs.
func parseForecastEvents(data []byte) ([]forecast.Event, error) {
	var parsed map[string]interface{}
	if err := json.Unmarshal(data, &parsed); err != nil {
		return nil, fmt.Errorf("invalid forecast events response: %w", err)
	}

	rawItems, ok := parsed["data"].([]interface{})
	if !ok {
		return nil, fmt.Errorf("forecast events response missing data array")
	}

	events := make([]forecast.Event, 0, len(rawItems))
	for _, raw := range rawItems {
		obj, ok := raw.(map[string]interface{})
		if !ok {
			continue
		}

		name, _ := obj["event_name"].(string)
		if name == "" {
			continue
		}

		dateStr, _ := obj["event_date"].(string)
		eventDate, err := parseEventDate(dateStr)
		if err != nil {
			continue
		}

		e := forecast.Event{
			Name:       name,
			Date:       eventDate,
			Recurrence: stringField(obj, "recurrence"),
			ImpactType: stringField(obj, "impact_type"),
			Tags:       stringField(obj, "tags"),
		}

		if idVal, ok := obj["event_id"]; ok {
			if id, ok := toUnixTimestamp(idVal); ok {
				e.ID = int(id)
			}
		}

		if endStr, _ := obj["end_date"].(string); endStr != "" {
			if endDate, err := parseEventDate(endStr); err == nil {
				e.EndDate = endDate
			}
		}

		if v, ok := obj["expected_impact_pct"]; ok {
			switch val := v.(type) {
			case float64:
				e.ExpectedImpactPct = val
			case string:
				if f, err := strconv.ParseFloat(val, 64); err == nil {
					e.ExpectedImpactPct = f
				}
			}
		}

		if v, ok := obj["lead_days"]; ok {
			switch val := v.(type) {
			case float64:
				e.LeadDays = int(val)
			case string:
				if i, err := strconv.Atoi(val); err == nil {
					e.LeadDays = i
				}
			}
		}

		if v, ok := obj["lag_days"]; ok {
			switch val := v.(type) {
			case float64:
				e.LagDays = int(val)
			case string:
				if i, err := strconv.Atoi(val); err == nil {
					e.LagDays = i
				}
			}
		}

		events = append(events, e)
	}

	return events, nil
}

// parseEventDate parses date strings from the API in common formats.
func parseEventDate(s string) (time.Time, error) {
	s = strings.TrimSpace(s)
	if s == "" || s == "0000-00-00" || s == "0000-00-00 00:00:00" {
		return time.Time{}, fmt.Errorf("empty date")
	}
	for _, layout := range []string{
		"2006-01-02 15:04:05",
		"2006-01-02T15:04:05Z",
		"2006-01-02",
	} {
		if t, err := time.Parse(layout, s); err == nil {
			return t, nil
		}
	}
	return time.Time{}, fmt.Errorf("unparseable date: %s", s)
}

// stringField extracts a string value from a map, returning "" if missing.
func stringField(obj map[string]interface{}, key string) string {
	v, _ := obj[key].(string)
	return v
}

// filterEventsByTag keeps only events whose tags field contains at least one
// of the comma-separated tags in the filter string. Matching is case-insensitive.
func filterEventsByTag(events []forecast.Event, tagFilter string) []forecast.Event {
	wantTags := map[string]bool{}
	for _, t := range strings.Split(tagFilter, ",") {
		t = strings.ToLower(strings.TrimSpace(t))
		if t != "" {
			wantTags[t] = true
		}
	}
	if len(wantTags) == 0 {
		return events
	}

	var filtered []forecast.Event
	for _, e := range events {
		for _, t := range strings.Split(e.Tags, ",") {
			t = strings.ToLower(strings.TrimSpace(t))
			if wantTags[t] {
				filtered = append(filtered, e)
				break
			}
		}
	}
	return filtered
}

func init() {
	forecastCmd.Flags().StringP("metric", "m", "", "Metric to forecast")
	enumFlag(forecastCmd, "metric", forecastMetricEnum)
	forecastCmd.Flags().String("method", "auto", "Forecasting method (auto = ensemble)")
	enumFlag(forecastCmd, "method", newEnum(forecast.ValidMethods(), enumFoldCase()))
	forecastCmd.Flags().IntP("horizon", "n", 7, "Number of periods to forecast forward")
	forecastCmd.Flags().StringP("interval", "i", "day", "Forecast granularity")
	enumFlag(forecastCmd, "interval", newEnum(forecast.ValidIntervals(), enumFoldCase()))
	forecastCmd.Flags().String("history", "last90", "Historical data period (aliases: --period, --days)")
	forecastCmd.Flags().String("period", "", "Alias of --history")
	forecastCmd.Flags().String("days", "", "Alias of --history")
	for _, name := range []string{"history", "period", "days"} {
		enumFlag(forecastCmd, name, newEnum(reportPeriods))
	}
	forecastCmd.Flags().Int("window", 0, "SMA/WMA window size (0 = auto-select)")
	forecastCmd.Flags().Bool("all-metrics", false, "Forecast clicks, leads, income, cost, and net together via ratio decomposition (coherent output)")
	forecastCmd.Flags().Bool("seasonal", false, "Apply a day-of-week profile learned from the fetched history (hour interval also gets an hour-of-day profile)")
	forecastCmd.Flags().Bool("seasonal-monthly", false, "Apply day-of-month seasonal adjustment learned from the fetched series (requires --interval day)")
	forecastCmd.Flags().Float64("confidence", 0.95, "Confidence level for prediction bounds; snaps to the nearest band: 0.50 (p25-p75), 0.80 (p10-p90), or 0.90 (p05-p95, also used for 0.95/0.99)")
	forecastCmd.Flags().Bool("no-level-shift", false, "Disable level-shift detection (fit the full history as-is)")
	forecastCmd.Flags().Bool("no-anomaly-mask", false, "Disable transient masking (fit short outlier runs such as tracking outages as data)")
	forecastCmd.Flags().Float64("anomaly-sigma", forecast.DefaultAnomalySigma, "Transient-masking threshold in robust sigma units (lower masks more aggressively)")
	forecastCmd.Flags().Int("anomaly-cycles", forecast.DefaultAnomalyCycles, "Seasonal cycles on each side used as same-weekday/hour references for transient masking")
	forecastCmd.Flags().Bool("events", false, "Enable event-aware forecasting using stored forecast events")
	forecastCmd.Flags().String("event-tag", "", "Filter forecast events by tag (comma-separated, e.g. us-holidays,promos)")

	// Entity filters — same as report commands for consistency.
	for _, f := range [][2]string{
		{"aff_campaign_id", "Filter by campaign ID"},
		{"ppc_account_id", "Filter by traffic source account ID"},
		{"aff_network_id", "Filter by category ID"},
		{"ppc_network_id", "Filter by traffic source ID"},
		{"landing_page_id", "Filter by landing page ID"},
	} {
		forecastCmd.Flags().String(f[0], "", withIDSource(f[0], f[1]))
	}
	forecastCmd.Flags().String("country_id", "", "Filter by country ID (the id of a `p202 report breakdown --breakdown country` row)")

	rootCmd.AddCommand(forecastCmd)
}
