/* The hour-by-day model in JavaScript, kept as the reference that
   HourByDayModelParityTest compares the PHP port with. Its export parser
   is left out, because Prosper202 reads the cells from its own clicks. Do
   not edit to make a test pass: a difference is a question for the port.
   The priors' strengths are weighed over a grid rather than plugged in, and
   a bid moves only on a sure 10% difference, as HourByDayCalibrationTest
   measures; the original engine's plug-in strengths left thin hours' ranges
   too narrow and moved bids on chance. */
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
function digamma(x) { let r = 0; while (x < 6) { r -= 1 / x; x += 1; } const f = 1 / (x * x); return r + Math.log(x) - 0.5 / x - f * (1 / 12 - f * (1 / 120 - f * (1 / 252 - f * (1 / 240 - f / 132)))); }
function trigamma(x) { let r = 0; while (x < 6) { r += 1 / (x * x); x += 1; } const f = 1 / (x * x); return r + 1 / x + f / 2 + (f / x) * (1 / 6 - f * (1 / 30 - f * (1 / 42 - f / 30))); }
function lnNegBin(c, mean, w) { return lnGamma(c + w) - lnGamma(w) + w * Math.log(w / (w + mean)) + (c > 0 ? c * Math.log(mean / (w + mean)) : 0); }
// The strengths a (spread 1/a) a pattern is weighed over, and a log-logistic
// prior on the spread with median SPREAD.
const SPREAD = 0.25;
const STRENGTHS = Array.from({ length: 31 }, (_, j) => 0.25 * 10 ** (j * 0.2));
function strengthWeights(items) {
  const log = STRENGTHS.map(a => {
    const v = 1 / a; let ll = Math.log(v) - 2 * Math.log(1 + v / SPREAD);
    for (const it of items) if (it.E > 0) ll += lnNegBin(it.C, it.E, 1 / ((1 + (it.S || 0)) * v + (it.V || 0)));
    return ll;
  });
  const top = Math.max(...log), w = log.map(l => Math.exp(l - top)), sum = w.reduce((s, x) => s + x, 0);
  return w.map(x => x / sum);
}
function logEffect(C, E, weights) {
  E = Math.max(0, E); C = Math.max(0, C);
  const means = []; let mean = 0, v = 0;
  STRENGTHS.forEach((a, j) => { if (weights[j] < 1e-9) return; means[j] = digamma(C + a) - Math.log(E + a); mean += weights[j] * means[j]; v += weights[j] * trigamma(C + a); });
  means.forEach((m, j) => { if (m !== undefined) v += weights[j] * (m - mean) ** 2; });
  return [mean, v];
}
const typical = w => 1 / STRENGTHS.reduce((s, a, j) => s + w[j] / a, 0);

function model(P, opt) {
  opt = opt || {};
  const metric = opt.metric === 'roas' && P.hasValue ? 'roas' : 'cpa';
  const rows = P.cells.length;
  // E: exposure times the share of its sales already in (A, 1 if left out)
  for (const row of P.cells) for (const c of row) c.E = c.S * (c.A == null ? 1 : c.A);
  const SE = P.cells.flat().reduce((s, c) => s + c.E, 0);
  if (!(P.C > 0)) return { error: 'There are no conversions in this export, so every hour looks the same. Pick a longer date range.' };
  const AOV = P.V / P.C;
  // U: what the model counts, sales or revenue in units of the order value
  // times its dispersion (mean square over squared mean), which vary about
  // as a Poisson count does
  let spread = 0;
  for (const row of P.cells) for (const c of row) spread += (c.V - c.C * AOV) ** 2;
  const unit = metric === 'roas' ? AOV * (1 + spread / P.C / (AOV * AOV)) : 1;
  for (const row of P.cells) for (const c of row) c.U = metric === 'roas' ? c.V / unit : c.C;
  const R = (metric === 'roas' ? P.V / unit : P.C) / SE;
  const accCpa = SE / P.C, accRoas = P.V / SE;
  let target = Number(opt.target), targetSet = isFinite(target) && target > 0;
  if (!targetSet) target = metric === 'cpa' ? accCpa : accRoas;
  const H = new Array(24).fill(1), D = new Array(rows).fill(1);
  const hC = [], hE = [], dC = [], dE = [];
  let hW = null, dW = null;
  for (let pass = 0; pass < 3; pass++) {
    for (let h = 0; h < 24; h++) { hC[h] = 0; hE[h] = 0; for (let d = 0; d < rows; d++) { hC[h] += P.cells[d][h].U; hE[h] += P.cells[d][h].E * R * D[d]; } }
    hW = strengthWeights(hC.map((C, h) => ({ C, E: hE[h] })));
    for (let h = 0; h < 24; h++) { const [m, v] = logEffect(hC[h], hE[h], hW); H[h] = Math.exp(m + v / 2); }
    if (rows > 1) {
      for (let d = 0; d < rows; d++) { dC[d] = 0; dE[d] = 0; for (let h = 0; h < 24; h++) { dC[d] += P.cells[d][h].U; dE[d] += P.cells[d][h].E * R * H[h]; } }
      dW = strengthWeights(dC.map((C, d) => ({ C, E: dE[d] })));
      for (let d = 0; d < rows; d++) { const [m, v] = logEffect(dC[d], dE[d], dW); D[d] = Math.exp(m + v / 2); }
    }
  }
  const m = [], V = []; let expo = 0;
  for (let d = 0; d < rows; d++) {
    m[d] = []; V[d] = [];
    for (let h = 0; h < 24; h++) {
      const c = P.cells[d][h], e = c.E * R;
      const [mh, vh] = logEffect(hC[h] - c.U, hE[h] - e * D[d], hW);
      const [md, vd] = rows > 1 ? logEffect(dC[d] - c.U, dE[d] - e * H[h], dW) : [0, 0];
      m[d][h] = R * Math.exp(mh + md + (vh + vd) / 2); V[d][h] = vh + vd; expo += c.E * m[d][h];
    }
  }
  const k = expo > 0 ? R * SE / expo : 1;
  const hSq = new Array(24).fill(0), hSum = new Array(24).fill(0), dSq = new Array(rows).fill(0), dSum = new Array(rows).fill(0);
  for (let d = 0; d < rows; d++) for (let h = 0; h < 24; h++) { m[d][h] *= k; const e = P.cells[d][h].E * m[d][h]; hSq[h] += e * e; hSum[h] += e; dSq[d] += e * e; dSum[d] += e; }
  const share = [], items = [];
  for (let d = 0; d < rows; d++) {
    share[d] = [];
    for (let h = 0; h < 24; h++) {
      const e = P.cells[d][h].E * m[d][h];
      share[d][h] = rows > 1 ? (hSq[h] - e * e) / Math.max(1e-12, (hSum[h] - e) ** 2) + (dSq[d] - e * e) / Math.max(1e-12, (dSum[d] - e) ** 2) : 0;
      items.push({ C: P.cells[d][h].U, E: e, V: V[d][h], S: share[d][h] });
    }
  }
  const cW = rows > 1 ? strengthWeights(items) : null;
  const MARGIN = 0.1, SURE = 0.9;
  const cap = opt.cap != null ? opt.cap : 0.5;
  const grid = [];
  for (let d = 0; d < rows; d++) {
    grid[d] = [];
    for (let h = 0; h < 24; h++) {
      const c = P.cells[d][h], prior = m[d][h];
      let inv = V[d][h]; if (cW) STRENGTHS.forEach((s, j) => { inv += cW[j] * (1 + share[d][h]) / s; });
      const w0 = 1 / Math.max(1e-9, inv);
      const a = c.U + w0, b = c.E + w0 / prior;
      const rate = a / b, lo = gammaQ(0.1, a, b), hi = gammaQ(0.9, a, b);
      const pWin = 1 - gammaP(a, b * R), pDown = gammaP(a, b * R * (1 - MARGIN)), pUp = 1 - gammaP(a, b * R * (1 + MARGIN)), rel = rate / R;
      let pLose, est, estLo, estHi, raw, lost;
      if (metric === 'cpa') { pLose = gammaP(a, b / target); est = 1 / rate; estLo = 1 / hi; estHi = 1 / lo; raw = c.C > 0 ? c.S / c.C : null; lost = c.S - c.S * rate * target; }
      else { pLose = gammaP(a, b * target / unit); est = rate * unit; estLo = lo * unit; estHi = hi * unit; raw = c.S > 0 ? c.V / c.S : null; lost = c.S - c.S * est / target; }
      grid[d][h] = { d, h, pWin, pDown, pUp, S: c.S, C: c.C, V: c.V, K: c.K, any: !!c.any, rate, est, estLo, estHi, raw, rel, pLose, lost, prior: metric === 'cpa' ? 1 / prior : prior * unit };
    }
  }
  const round5 = x => Math.round(x * 20) / 20;
  const capStep = Math.floor(cap * 20) / 20;
  for (const row of grid) for (const c of row) {
    let adj = round5(Math.max(-0.9, Math.min(capStep, c.rel - 1)));
    // a bid moves only where the hour is 9 in 10 likely to be 10% or more
    // off the average in that direction
    if (Math.abs(adj) < 0.1 || (adj < 0 && c.pDown < SURE) || (adj > 0 && c.pUp < SURE)) adj = 0;
    const deep = metric === 'cpa' ? c.est >= 2 * target : c.est <= target / 2;
    c.off = c.pLose >= SURE && deep;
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
  return { metric, target, targetSet, accCpa, accRoas, R, AOV, rows, grid, sched, losers, loseSpend, loseLost, winners, thin, cells: flat.length, aC: cW ? typical(cW) : null, aH: typical(hW), aD: rows > 1 ? typical(dW) : null, spend, offH, offSpend, cap, H, D };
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

module.exports = { DAYS, model, blocks, googleText, microsoftText, onHours, clock, pct, gammaP, gammaQ, strengthWeights, logEffect, lnGamma };
