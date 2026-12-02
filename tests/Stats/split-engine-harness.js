// Runs the split test checker's engine on the cases in argv[2] (JSON: [{versions, options}])
// and prints what it answers, in SplitTestAnalysis's names.
'use strict';
const engine = require('./split-test-checker-engine.js');
const kinds = { 'beats-ctrl': 'beats_control' };
const cases = JSON.parse(process.argv[2]);
const out = cases.map(({ versions, options }) => {
  const r = engine.analyze(versions, options);
  if (r.error) return { problems: r.problems };
  return {
    versions: r.V.map(v => {
      const row = { name: v.name, chance_best: v.pBest, expected_loss: v.expLoss, expected_visitors: v.expected };
      if (v.i > 0) {
        Object.assign(row, {
          lift: v.lift, lift_low: v.liftLo, lift_high: v.liftHi, lift_median: v.liftMed,
          chance_beats_control: v.pBeatCtrl, chance_within_mde: v.pInRope,
          z: v.z, p_value: v.pValue, p_value_holm: v.pHolm,
        });
      }
      return row;
    }),
    sample_ratio: { chi_square: r.srm.chi, p_value: r.srm.p, mismatch: r.srm.flagged, furthest_off: r.srm.worst.name },
    plan: {
      observed_lift: r.verdict.seenLift,
      visitors_needed_per_version: r.verdict.needPerVariant,
      more_visitors: r.verdict.moreVisitors,
      more_days: r.verdict.moreDays,
      visitors_needed_per_version_for_mde: r.needMde,
      more_visitors_for_mde: r.verdict.mdeMoreVisitors,
      more_days_for_mde: r.verdict.mdeMoreDays,
      detectable_lift_now: r.verdict.detectableNow,
    },
    verdict: { kind: kinds[r.verdict.kind] || r.verdict.kind, best: r.verdict.best.name },
    warnings: [].concat(r.shortRun ? ['short_run'] : [], r.fewConv ? ['few_conversions'] : []),
  };
});
process.stdout.write(JSON.stringify(out));
