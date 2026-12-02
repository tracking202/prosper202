/* Door 12's model, as the advent-calendar page runs it, kept as the
   reference that HourByDayModelParityTest compares the PHP port with.
   Copied from the door's engine; its export parser is left out, because
   Prosper202 reads the cells from its own clicks. Do not edit to make a
   test pass: a difference is a question for the port. */
'use strict';
const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

function lnGamma(z) {
  const c = [0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059, 12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7];
  if (z < 0.5) return Math.log(Math.PI / Math.sin(Math.PI * z)) - lnGamma(1 - z);
  z -= 1; let x = c[0]; for (let i = 1; i < 9; i++) x += c[i] / (z + i);
  const t = z + 7.5; return 0.5 * Math.log(2 * Math.PI) + (z + 0.5) * Math.log(t) - t + Math.log(x);
}
function gammaP(a, x) {
  if (!(x > 0)) return 0; if (!isFinite(x)) return 1;
  if (x < a + 1) { let sum = 1 / a, del = sum, ap = a; for (let n = 0; n < 1000; n++) { ap++; del *= x / ap; sum += del; if (Math.abs(del) < Math.abs(sum) * 1e-13) break; } return Math.min(1, sum * Math.exp(-x + a * Math.log(x) - lnGamma(a))); }
  let b = x + 1 - a, c = 1e300, d = 1 / b, h = d;
  for (let i = 1; i < 1000; i++) { const an = -i * (i - a); b += 2; d = an * d + b; if (Math.abs(d) < 1e-300) d = 1e-300; c = b + an / c; if (Math.abs(c) < 1e-300) c = 1e-300; d = 1 / d; const del = d * c; h *= del; if (Math.abs(del - 1) < 1e-13) break; }
  return Math.max(0, 1 - Math.exp(-x + a * Math.log(x) - lnGamma(a)) * h);
}
function gammaQ(p, a, b) {
  let lo = 0, hi = Math.max(1, (a + 10 * Math.sqrt(a) + 10)) / b;
  for (let i = 0; i < 80; i++) { const mid = (lo + hi) / 2; if (gammaP(a, mid * b) < p) lo = mid; else hi = mid; }
  return (lo + hi) / 2;
}
function ebStrength(items, lo, hi) {
  let num = 0, den = 0, v = 0;
  for (const it of items) if (it.E > 0) { num += it.E * it.E; den += (it.C - it.E) * (it.C - it.E) - it.E; v += 2 * it.E * it.E + it.E; }
  if (!(num > 0)) return hi;
  den -= Math.sqrt(v);
  if (den <= 0) return hi;
  return Math.min(hi, Math.max(lo, num / den));
}

function model(P, opt) {
  opt = opt || {};
  const metric = opt.metric === 'roas' && P.hasValue ? 'roas' : 'cpa';
  const rows = P.cells.length, R = P.C / P.S, AOV = P.C > 0 ? P.V / P.C : 0;
  if (!(P.C > 0)) return { error: 'There are no conversions in this export, so every hour looks the same. Pick a longer date range.' };
  const accCpa = P.S / P.C, accRoas = P.V / P.S;
  let target = Number(opt.target), targetSet = isFinite(target) && target > 0;
  if (!targetSet) target = metric === 'cpa' ? accCpa : accRoas;
  const hourT = Array.from({ length: 24 }, (_, h) => { let S = 0, C = 0; for (let d = 0; d < rows; d++) { S += P.cells[d][h].S; C += P.cells[d][h].C; } return { S, C, E: S * R }; });
  const dayT = Array.from({ length: rows }, (_, d) => { let S = 0, C = 0; for (let h = 0; h < 24; h++) { S += P.cells[d][h].S; C += P.cells[d][h].C; } return { S, C, E: S * R }; });
  const aH = ebStrength(hourT, 2, 200), aD = rows > 1 ? ebStrength(dayT, 2, 200) : 200;
  const hEff = hourT.map(x => (x.C + aH) / (x.E + aH)), dEff = rows > 1 ? dayT.map(x => (x.C + aD) / (x.E + aD)) : [1];
  let m = []; let expo = 0;
  for (let d = 0; d < rows; d++) { m[d] = []; for (let h = 0; h < 24; h++) { m[d][h] = R * hEff[h] * dEff[d]; expo += P.cells[d][h].S * m[d][h]; } }
  const k = expo > 0 ? P.C / expo : 1; for (let d = 0; d < rows; d++) for (let h = 0; h < 24; h++) m[d][h] *= k;
  const items = []; for (let d = 0; d < rows; d++) for (let h = 0; h < 24; h++) items.push({ C: P.cells[d][h].C, E: P.cells[d][h].S * m[d][h] });
  const aC = ebStrength(items, 2, 200);
  const n0 = 5;
  const cap = opt.cap != null ? opt.cap : 0.5;
  const grid = [];
  for (let d = 0; d < rows; d++) {
    grid[d] = [];
    for (let h = 0; h < 24; h++) {
      const c = P.cells[d][h], prior = m[d][h];
      const w0 = 1 / (1 / aC + 1 / (hourT[h].C + aH) + (rows > 1 ? 1 / (dayT[d].C + aD) : 0));
      const a = c.C + w0, b = c.S + w0 / prior;
      const rate = a / b, aov = metric === 'roas' ? (c.V + n0 * AOV) / (c.C + n0) : AOV;
      const lo = gammaQ(0.1, a, b), hi = gammaQ(0.9, a, b);
      let pLose, est, estLo, estHi, raw, rel;
      if (metric === 'cpa') { pLose = gammaP(a, b / target); est = 1 / rate; estLo = 1 / hi; estHi = 1 / lo; raw = c.C > 0 ? c.S / c.C : null; rel = rate / R; }
      else { pLose = aov > 0 ? gammaP(a, b * target / aov) : 1; est = rate * aov; estLo = lo * aov; estHi = hi * aov; raw = c.S > 0 ? c.V / c.S : null; rel = (rate * aov) / (R * AOV); }
      const lost = metric === 'cpa' ? c.S - c.S * rate * target : c.S - c.S * rate * aov / target;
      const pWin = metric === 'cpa' ? 1 - gammaP(a, b * R) : aov > 0 ? 1 - gammaP(a, b * R * AOV / aov) : 0;
      grid[d][h] = { d, h, pWin, S: c.S, C: c.C, V: c.V, K: c.K, any: !!c.any, rate, est, estLo, estHi, raw, rel, pLose, lost, prior: metric === 'cpa' ? 1 / prior : prior * aov };
    }
  }
  const round5 = x => Math.round(x * 20) / 20;
  for (const row of grid) for (const c of row) {
    let adj = round5(Math.max(-0.9, Math.min(cap, c.rel - 1)));
    if (Math.abs(adj) < 0.1) adj = 0;
    if (adj > 0 && c.pWin < 0.8) adj = 0;
    const deep = metric === 'cpa' ? c.est >= 2 * target : c.est <= target / 2;
    c.off = c.pLose >= 0.9 && deep;
    c.adj = c.off ? null : adj;
  }
  const sched = grid.map(row => blocks(row, 6));
  sched.forEach((b, d) => b.forEach(x => { for (let h = x.from; h < x.to; h++) { grid[d][h].off = x.off; grid[d][h].adj = x.off ? null : x.adj; } }));
  const flat = grid.flat(), spend = P.S;
  const losers = flat.filter(c => c.pLose >= 0.8 && c.S > 0).sort((x, y) => y.lost - x.lost);
  const loseSpend = losers.reduce((s, c) => s + c.S, 0), loseLost = losers.reduce((s, c) => s + Math.max(0, c.lost), 0);
  const winners = flat.filter(c => c.pLose <= 0.2 && c.S > 0);
  const thin = flat.filter(c => c.C < 3).length;
  const offH = sched.reduce((s, b) => s + b.filter(x => x.off).reduce((t, x) => t + x.to - x.from, 0), 0);
  const offSpend = flat.filter(c => c.off).reduce((s, c) => s + c.S, 0);
  return { metric, target, targetSet, accCpa, accRoas, R, AOV, rows, grid, sched, losers, loseSpend, loseLost, winners, thin, cells: flat.length, aC, aH, aD, spend, offH, offSpend, cap, hEff, dEff };
}

function blocks(row, max) {
  let runs = [];
  for (const c of row) {
    const key = c.off ? 'off' : c.adj, last = runs[runs.length - 1];
    if (last && last.key === key) { last.to = c.h + 1; last.S += c.S; last.w.push(c); }
    else runs.push({ key, from: c.h, to: c.h + 1, S: c.S, off: c.off, adj: c.adj, w: [c] });
  }
  const on = () => runs.filter(r => !r.off).length;
  const val = r => r.off ? -1 : r.adj;
  let guard = 0;
  while (on() > max && runs.length > 1 && guard++ < 200) {
    let best = -1, bc = Infinity;
    for (let i = 0; i < runs.length - 1; i++) { const a = runs[i], b = runs[i + 1], cost = Math.abs(val(a) - val(b)) * Math.min(a.S + 1e-9, b.S + 1e-9); if (cost < bc) { bc = cost; best = i; } }
    const a = runs[best], b = runs[best + 1], w = a.w.concat(b.w), S = a.S + b.S;
    const off = a.off && b.off;
    let adj = off ? null : Math.round((w.reduce((s, c) => s + (c.off ? -0.9 : c.adj) * (c.S + 1e-6), 0) / w.reduce((s, c) => s + c.S + 1e-6, 0)) * 20) / 20;
    if (adj != null && Math.abs(adj) < 0.1) adj = 0;
    runs.splice(best, 2, { key: off ? 'off' : adj, from: a.from, to: b.to, S, off, adj, w });
    runs = runs.reduce((acc, r) => { const l = acc[acc.length - 1]; if (l && l.key === r.key) { l.to = r.to; l.S += r.S; l.w = l.w.concat(r.w); } else acc.push(r); return acc; }, []);
  }
  return runs.map(r => ({ from: r.from, to: r.to, off: r.off, adj: r.adj, S: r.S }));
}

function clock(h) { if (h === 24 || h === 0) return '12:00 AM'; if (h === 12) return '12:00 PM'; return h < 12 ? `${h}:00 AM` : `${h - 12}:00 PM`; }
const pct = a => (a > 0 ? '+' : a < 0 ? '−' : '') + Math.round(Math.abs(a) * 100) + '%';
function dayName(M, d) { return M.rows === 1 ? 'Every day' : DAYS[d]; }
function googleText(M) {
  const L = [];
  M.sched.forEach((b, d) => {
    const days = M.rows === 1 ? DAYS : [DAYS[d]];
    for (const dn of days) for (const x of b) if (!x.off) L.push(`${dn}\t${clock(x.from)}\t${clock(x.to)}\t${pct(x.adj).replace('−', '-')}`);
  });
  return 'Day\tFrom\tTo\tBid adjustment\n' + L.join('\n');
}
function microsoftText(M) {
  const L = ['Target\tFrom Hour\tFrom Minute\tTo Hour\tTo Minute\tBid Adjustment'];
  M.sched.forEach((b, d) => {
    const days = M.rows === 1 ? DAYS : [DAYS[d]];
    for (const dn of days) for (const x of b) if (!x.off) L.push(`${dn}\t${x.from}\t0\t${x.to}\t0\t${Math.round(x.adj * 100)}`);
  });
  return L.join('\n');
}
function onHours(M) {
  const L = [];
  M.sched.forEach((b, d) => {
    const on = [];
    for (const x of b) if (!x.off) { const l = on[on.length - 1]; if (l && l.to === x.from) l.to = x.to; else on.push({ from: x.from, to: x.to }); }
    const txt = !on.length ? 'off all day' : on.length === 1 && on[0].from === 0 && on[0].to === 24 ? 'all day' : on.map(x => `${clock(x.from)} to ${clock(x.to)}`).join(', ');
    L.push(`${dayName(M, d)}: ${txt}`);
  });
  return L.join('\n');
}

module.exports = { DAYS, model, blocks, googleText, microsoftText, onHours, clock, pct, gammaP, gammaQ, ebStrength, lnGamma };
