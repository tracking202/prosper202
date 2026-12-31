// Runs the fatigue engine on the cases read from standard input (JSON: [{data, options}])
// and prints what it answers, each ad in the order the engine sorts them.
// argv[2], when given, names another copy of the engine to run.
'use strict';
const engine = require(process.argv[2] ? require('path').resolve(process.argv[2]) : './fatigue-engine.js');
const num = v => (typeof v === 'number' && !isFinite(v)) ? (v > 0 ? 'INF' : '-INF') : v;
const cases = JSON.parse(require('fs').readFileSync(0, 'utf8'));
const out = cases.map(({ data, options }) => {
  const r = engine.analyze(data, options);
  const keys = ['name', 'status', 'first', 'last', 'activeDays', 'impr', 'clicks', 'spend', 'conv', 'spend7', 'impr7', 'clicks7', 'conv7',
    'launchCtr', 'ctr7', 'cpm7', 'cpa7', 'ctrNow', 'ctrFrom', 'week', 'weekLo', 'weekHi', 'pDown', 'pUp', 'drop', 'cvr', 'cpaNow',
    'rateWeek', 'ratePDown', 'falling', 'declining', 'crossIn', 'crossLo', 'crossHi', 'crossDate', 'rel', 'relWeek', 'pFaster', 'withAccount', 'startBy', 'stepDrop', 'stepDay', 'launchFell', 'overSure', 'mixChange'];
  return {
    ads: r.ads.map(a => {
      const row = {};
      for (const k of keys) row[k] = a[k] === undefined ? null : num(a[k]);
      row.fit = a.fit ? { a: a.fit.a, b: a.fit.b, se: num(a.fit.se), tc: a.fit.tc, phi: a.fit.phi, n: a.fit.n, df: a.fit.df } : null;
      return row;
    }),
    summary: {
      target: r.target, targetAuto: r.targetAuto, targetBasis: r.targetBasis, revenuePerSale: r.revenuePerSale, avgCpa: r.avgCpa, pooledCvr: r.pooledCvr, lead: r.lead, allFalling: r.allFalling, drift: r.drift,
      today: r.today, mature: r.mature, tired: r.tired, worn: r.worn, spendTired7: r.spendTired7, spend7: r.spend7, wearCost7: r.wearCost7,
      common: r.common ? { b: r.common.b, se: r.common.se, df: r.common.df, phi: r.common.phi, ads: r.common.ads, week: r.common.week, pDown: r.common.pDown } : null,
    },
    tcdf: (options.probes || []).map(([t, df]) => engine.tCdf(t, df)),
  };
});
process.stdout.write(JSON.stringify(out));
