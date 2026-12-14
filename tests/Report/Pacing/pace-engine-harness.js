// Runs the JavaScript reference engine on the cases in the file argv[2] (JSON: [{rows, hasRev, opts}], a row
// {date, spend, conv, rev, complete?, toCome?, toComeVar?, revToCome?} with date in days since 1970-01-01, opts
// with today and spendThrough as day numbers) and prints its forecast,
// null where it has Infinity (an uncapped limit). NaN is never an answer, so it fails the run.
'use strict';
const fs = require('fs');
const engine = require('./pace-engine-reference.js');
const clean = v => {
  if (Number.isNaN(v)) throw new Error('the reference answered NaN');
  if (typeof v === 'number') return isFinite(v) ? v : null;
  if (Array.isArray(v) || ArrayBuffer.isView(v)) return Array.from(v, clean);
  if (v && typeof v === 'object') { const o = {}; for (const k of Object.keys(v)) if (v[k] !== undefined) o[k] = clean(v[k]); return o; }
  return v;
};
const cases = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const out = cases.map(({ rows, hasRev, opts }) => {
  const r = engine.forecast({ rows, hasConv: true, hasRev }, opts);
  return clean({
    month: r.month, mtd: r.mtd, gaps: r.gaps, through: r.through, coverageIgnored: r.coverageIgnored, outliers: r.outliers,
    pattern: r.pattern, level: r.level, slope: r.slope, sigma: r.sigma, alpha: r.alpha, beta: r.beta, p0: r.p0,
    pace7: r.pace7, rate: r.rate, disp: r.disp, roas: r.roas,
    spend: r.spend, conv: r.conv, cpa: r.cpa, path: r.path, budget: r.budget, target: r.target, pOver: r.pOver,
    capped: r.capped, cap: r.cap, mcap: r.mcap, plan: r.plan, el: r.el, tgt: r.tgt, revenue: r.revenue,
  });
});
process.stdout.write(JSON.stringify(out));
