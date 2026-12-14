// Runs the reference hour-by-day model on cells read from stdin as JSON
// ({cells: [[{S, C, V, A}x24] x rows], opt}; A the share of a cell's
// sales already in) and prints what
// HourByDayModelParityTest compares.
'use strict';
const E = require('./hour-by-day-engine.js');
let input = '';
process.stdin.on('data', d => { input += d; });
process.stdin.on('end', () => {
  const cases = JSON.parse(input);
  const out = cases.map(({ cells, opt }) => {
    let S = 0, C = 0, V = 0;
    for (const row of cells) for (const c of row) { S += c.S; C += c.C; V += c.V; }
    const M = E.model({ cells, S, C, V, hasValue: V > 0 }, opt);
    if (M.error) return { error: M.error };
    return {
      metric: M.metric, target: M.target, aC: M.aC, aH: M.aH, aD: M.aD,
      grid: M.grid.map(row => row.map(c => ({ est: c.est, estLo: c.estLo, estHi: c.estHi, pLose: c.pLose, pWin: c.pWin, pDown: c.pDown, pUp: c.pUp, lost: c.lost, rel: c.rel, off: c.off, adj: c.adj }))),
      sched: M.sched.map(b => b.map(x => ({ from: x.from, to: x.to, off: x.off, adj: x.adj }))),
      losers: M.losers.length, winners: M.winners.length, thin: M.thin, offH: M.offH,
      google: E.googleText(M), microsoft: E.microsoftText(M), onHours: E.onHours(M),
    };
  });
  process.stdout.write(JSON.stringify(out));
});
