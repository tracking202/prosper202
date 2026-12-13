# Forecast engine development

These instructions require a Prosper202 source checkout. The forecast engine
is internal to the Go CLI module; it is not a separately supported SDK.

## Accuracy and coverage checks

The package ships two synthetic suites that run rolling backtests over the
whole pipeline and print per-series accuracy and band coverage:

```bash
cd go-cli
go test ./internal/forecast/ -run 'TestMeasureSuite|TestMeasureTransientSuite' -v -measure
```

The first covers trends, plateaus, weekly patterns, flat noise, level
shifts, short histories, skewed noise, and multiplicative growth; the second
covers outages, spikes, closed-Sundays, low-volume Poisson counts, and a
weekly pattern with an outage, each measured with masking on and off. The
same suites back the acceptance tests that run on every `go test`, so a
change that degrades accuracy or band calibration fails the build.

---

## Calling the engine within the Go CLI module

The forecaster is a dependency-free package, `p202/internal/forecast`:

```go
result, err := forecast.Run(series, forecast.Config{
    Method:       forecast.MethodAuto,
    Horizon:      7,
    Interval:     forecast.IntervalDay,
    NonNegative:  true,   // clip at zero, enable transient masking
    LogTransform: true,   // count metric
})
// result.Predictions[i].Value / LowerBound / UpperBound / Quantiles["p50"]
// result.Weights, result.LevelShiftAt, result.AnomaliesMasked, result.BoundsSource

results, err := forecast.RunCoherent(map[string]forecast.Series{
    forecast.MetricClicks: clicks, forecast.MetricLeads: leads,
    forecast.MetricIncome: income, forecast.MetricCost: cost,
}, forecast.Config{Horizon: 7, Interval: forecast.IntervalDay})
// results[forecast.MetricNet].Predictions[i].Value == income − cost, exactly
```

`Config` also exposes `SeasonalWeights`, `HourlyWeights`, `MonthDayWeights`,
`ConfidenceLevel`, `Anchor`, `DisableLevelShift`, `DisableAnomalyMask`,
`AnomalySigma`, and `AnomalyCycles`; `Result` mirrors every meta key listed
in the [forecast reference](../../documentation/cli/11-forecasting.md#meta-keys). All fields added since the original engine are additive, so
earlier consumers of `Run` and `Result` keep working unchanged.
