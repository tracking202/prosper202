// Runs the test duration planner's engine on the inputs in argv[2] (JSON: a list of plan()
// inputs) and prints what it answers, in TestSizing's names.
'use strict';
const engine = require('./test-duration-engine.js');
const opt = (o) => ({ visitors_needed_per_variant: o.n, exact_days: o.rawDays, weeks: o.weeks });
const out = JSON.parse(process.argv[2]).map((inp) => {
  const r = engine.plan(inp);
  if (r.error) return { problems: r.problems };
  const faster = {
    detectable_lift_in_2_weeks: r.alt.in2,
    detectable_lift_in_4_weeks: r.alt.in4,
    visitors_per_day_for_4_weeks: r.alt.trafficFor4,
  };
  if (r.alt.two) faster.two_variants = opt(r.alt.two);
  if (r.alt.upstream) faster.upstream = Object.assign({ rate: r.alt.upstream.rate }, opt(r.alt.upstream));
  if (r.alt.loose) faster.looser = Object.assign(opt(r.alt.loose), { one_sided: r.alt.loose.oneSided });
  return {
    variants: r.k, baseline_rate: r.base, mde: r.mde, absolute_lift: r.abs,
    visitors_per_day: r.totalDay, visitors_per_variant_per_day: r.perDay,
    visitors_needed_per_variant: r.n, exact_days: r.rawDays, weeks: r.weeks, days: r.days,
    visitors_needed: r.visitorsNeeded, visitors_planned: r.visitorsPlanned,
    cost_per_visitor: r.cost, cost_needed: r.costNeeded, cost_planned: r.costPlanned,
    at_planned_end: { detectable_lift: r.atPlan.mde, power: r.atPlan.power },
    status: r.status, shorter_than_a_week: r.shortRaw,
    curve: r.curve.map((c) => ({ day: c.d, detectable_lift: c.mde })),
    faster,
    settings: {
      alpha: r.settings.alpha, alpha_each: r.settings.alphaEach, comparisons: r.settings.comparisons,
      sides: r.settings.sides, power: r.settings.power, correction: r.settings.correction,
      z_alpha: r.settings.zA, z_beta: r.settings.zB,
    },
  };
});
process.stdout.write(JSON.stringify(out));
