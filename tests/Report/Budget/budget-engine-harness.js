// Runs the reference engine (budget-reference-engine.js) on the cases in the file argv[2] (JSON: [{groups, last,
// has_revenue, options}]) and prints its plans in BudgetPlanner's shape.
// Non-finite numbers are printed as strings, which JSON cannot carry.
'use strict';
const fs = require('fs');
const engine = require('./budget-reference-engine.js');
const num = x => (typeof x === 'number' && !isFinite(x) ? String(x) : x);
const pick = (o, keys) => Object.fromEntries(keys.filter(k => o[k] !== undefined).map(k => [k, num(o[k])]));
const cases = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const out = cases.map(({ groups, last, has_revenue, options }) => {
  const opts = {};
  for (const k of ['goal', 'step', 'budget', 'recent', 'draws', 'seed']) if (options[k] != null) opts[k] = options[k];
  const p = engine.plan({ camps: groups, last, hasRev: has_revenue }, opts);
  return Object.assign(
    pick(p, ['goal', 'step', 'budget', 'curTotal', 'fixed', 'sameY', 'nextY', 'endY', 'gain', 'gainRaw', 'bias', 'gainEnd', 'gainLo', 'gainHi', 'pBetter', 'spread', 'moved', 'steps', 'fits']),
    {
      camps: p.camps.map(c => Object.assign(
        pick(c, ['name', 'state', 'cur', 'spend', 'conv', 'rev', 'y', 'base', 'next', 'end', 'lo', 'hi', 'prior', 'avgNow', 'flat', 'outside', 'margNow', 'margNext', 'margEnd']),
        c.fit ? { fit: Object.assign(pick(c.fit, ['a', 'b', 'm', 'phi', 'n', 'own', 'sdx', 'sMin', 'sMax']), { cov: c.fit.cov.map(r => r.map(num)) }) } : {},
        c.curve ? { curve: pick(c.curve, ['A', 'b']) } : {}
      )),
    }
  );
});
process.stdout.write(JSON.stringify(out));
