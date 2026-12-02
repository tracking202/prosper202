/* Door 2 engine: split-test truth checker. Pure functions, no DOM. Bayesian beta-binomial with Monte Carlo,
   plus the frequentist view (two-proportion z, Holm-corrected), a sample ratio mismatch check, and a duration plan. */
(function (root) {
'use strict';

// seeded RNG so the same numbers always give the same answer
function rng(seed) { let s = seed >>> 0 || 1; return () => { s ^= s << 13; s >>>= 0; s ^= s >>> 17; s ^= s << 5; s >>>= 0; return s / 4294967296; }; }
function normal(u) { let a, b; do { a = u(); } while (a <= 1e-12); b = u(); return Math.sqrt(-2 * Math.log(a)) * Math.cos(2 * Math.PI * b); }
function gammaSample(k, u) { // Marsaglia-Tsang
  if (k < 1) return gammaSample(k + 1, u) * Math.pow(u(), 1 / k);
  const d = k - 1 / 3, c = 1 / Math.sqrt(9 * d);
  for (;;) { let x, v; do { x = normal(u); v = 1 + c * x; } while (v <= 0); v = v * v * v; const w = u(); if (w < 1 - 0.0331 * x * x * x * x || Math.log(w) < 0.5 * x * x + d * (1 - v + Math.log(v))) return d * v; }
}
function betaSample(a, b, u) {
  if (a > 2000 && b > 2000) { const m = a / (a + b), sd = Math.sqrt(a * b / ((a + b) * (a + b) * (a + b + 1))); return m + sd * normal(u); }
  const x = gammaSample(a, u), y = gammaSample(b, u); return x / (x + y);
}
function lnGamma(z) {
  const g = [676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059, 12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7];
  if (z < 0.5) return Math.log(Math.PI / Math.sin(Math.PI * z)) - lnGamma(1 - z);
  z -= 1; let x = 0.99999999999980993; for (let i = 0; i < 8; i++) x += g[i] / (z + i + 1);
  const t = z + 7.5; return 0.5 * Math.log(2 * Math.PI) + (z + 0.5) * Math.log(t) - t + Math.log(x);
}
function gammaP(a, x) {
  if (x <= 0) return 0;
  if (x < a + 1) { let s = 1 / a, t = s; for (let n = 1; n < 500; n++) { t *= x / (a + n); s += t; if (Math.abs(t) < Math.abs(s) * 1e-14) break; } return Math.min(1, s * Math.exp(-x + a * Math.log(x) - lnGamma(a))); }
  let b = x + 1 - a, c = 1e300, d = 1 / b, h = d;
  for (let i = 1; i < 500; i++) { const an = -i * (i - a); b += 2; d = an * d + b; if (Math.abs(d) < 1e-300) d = 1e-300; c = b + an / c; if (Math.abs(c) < 1e-300) c = 1e-300; d = 1 / d; const del = d * c; h *= del; if (Math.abs(del - 1) < 1e-14) break; }
  return Math.max(0, 1 - Math.exp(-x + a * Math.log(x) - lnGamma(a)) * h);
}
function normCdf(z) { const t = 1 / (1 + 0.2316419 * Math.abs(z)), d = 0.3989422804014327 * Math.exp(-z * z / 2); const p = d * t * (0.319381530 + t * (-0.356563782 + t * (1.781477937 + t * (-1.821255978 + t * 1.330274429)))); return z > 0 ? 1 - p : p; }
function betaLogPdf(x, a, b) { return (a - 1) * Math.log(x) + (b - 1) * Math.log(1 - x) + lnGamma(a + b) - lnGamma(a) - lnGamma(b); }
const quant = (arr, q) => { const i = (arr.length - 1) * q, lo = Math.floor(i), hi = Math.ceil(i); return arr[lo] + (arr[hi] - arr[lo]) * (i - lo); };

/* Parse pasted rows: name, visitors, conversions[, revenue]. Accepts a header row, tabs, commas, semicolons, thousands separators. */
function parsePaste(text) {
  const lines = String(text || '').split(/\r?\n/).map(l => l.trim()).filter(Boolean);
  const out = [];
  for (const l of lines) {
    const cells = l.includes('\t') ? l.split('\t') : l.includes(';') ? l.split(';') : /"/.test(l) ? csvSplit(l) : l.includes(',') ? l.split(',') : l.split(/\s+/);
    const c = cells.map(x => x.trim());
    const pctCell = c.map(x => /%/.test(x));
    const nums = c.map((x, i) => pctCell[i] ? NaN : toNum(x));
    let numIdx = nums.map((n, i) => isFinite(n) ? i : -1).filter(i => i >= 0);
    // "Variant 2  12480  412": a number right after the name that makes visitors < conversions belongs to the name
    while (numIdx.length >= 3 && nums[numIdx[0]] < nums[numIdx[1]] && numIdx[0] > 0 && !isFinite(nums[numIdx[0] - 1]) && !pctCell[numIdx[0] - 1]) { nums[numIdx[0]] = NaN; numIdx = numIdx.slice(1); }
    if (numIdx.length < 2) continue; // header or junk
    const nameCell = c.filter((x, i) => !isFinite(nums[i]) && !pctCell[i] && x).join(' ') || String.fromCharCode(65 + out.length);
    const vals = numIdx.map(i => nums[i]);
    out.push({ name: nameCell, visitors: vals[0], conversions: vals[1], revenue: vals.length > 2 ? vals[2] : null });
  }
  return out;
}
function csvSplit(l) { const out = []; let cur = '', q = false; for (const ch of l) { if (ch === '"') q = !q; else if (ch === ',' && !q) { out.push(cur); cur = ''; } else cur += ch; } out.push(cur); return out; }
function toNum(s) {
  s = String(s == null ? '' : s).replace(/[\s$€£¥%]/g, '');
  if (!s || !/\d/.test(s)) return NaN;
  if (/^-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
  else if (/^-?\d+,\d{1,2}$/.test(s)) s = s.replace(',', '.');
  else s = s.replace(/,/g, '');
  const n = Number(s); return isFinite(n) ? n : NaN;
}

/* Main analysis.
   vs: [{name, visitors, conversions, revenue?}] (first = control)
   o: {days, mde (relative, e.g. 0.05), split ([weights]), draws, conf (0.95)} */
function analyze(vs, o) {
  o = o || {};
  const conf = o.conf || 0.95, mde = o.mde > 0 ? o.mde : 0.1, draws = o.draws || 40000;
  const V = vs.map((v, i) => ({ i, name: String(v.name || String.fromCharCode(65 + i)), n: Math.max(0, Math.round(+v.visitors || 0)), c: Math.max(0, Math.round(+v.conversions || 0)), rev: v.revenue != null && isFinite(+v.revenue) && +v.revenue > 0 ? +v.revenue : null }));
  const problems = [];
  if (V.length < 2) problems.push('Add at least two variants.');
  V.forEach(v => { if (v.c > v.n) problems.push(`${v.name} has more conversions than visitors.`); if (!v.n) problems.push(`${v.name} has no visitors.`); });
  if (problems.length) return { error: true, problems };

  for (const v of V) { v.cr = v.c / v.n; v.a = 1 + v.c; v.b = 1 + v.n - v.c; v.rpv = v.rev != null ? v.rev / v.n : null; v.aov = v.rev != null && v.c ? v.rev / v.c : null; }
  const k = V.length, ctrl = V[0];
  const base = ctrl.cr > 0 ? ctrl.cr : Math.max(1e-6, V.reduce((t, v) => t + v.c, 0) / V.reduce((t, v) => t + v.n, 0));

  // Monte Carlo
  const u = rng(V.reduce((h, v) => (h * 31 + v.n * 7 + v.c) >>> 0, 2166136261));
  const wins = new Array(k).fill(0), loss = new Array(k).fill(0);
  const lifts = V.map(() => new Float64Array(draws));
  const sample = new Float64Array(k);
  for (let d = 0; d < draws; d++) {
    let best = -1, bi = 0;
    for (let j = 0; j < k; j++) { sample[j] = betaSample(V[j].a, V[j].b, u); if (sample[j] > best) { best = sample[j]; bi = j; } }
    wins[bi]++;
    for (let j = 0; j < k; j++) { loss[j] += (best - sample[j]) / base; lifts[j][d] = sample[j] / sample[0] - 1; }
  }
  for (let j = 0; j < k; j++) {
    const v = V[j];
    v.pBest = wins[j] / draws;
    v.expLoss = loss[j] / draws; // relative to the control's rate
    if (j) {
      const L = Array.from(lifts[j]).sort((a, b) => a - b);
      v.lift = ctrl.c > 0 ? v.cr / ctrl.cr - 1 : null;
      v.liftLo = quant(L, (1 - conf) / 2); v.liftHi = quant(L, 1 - (1 - conf) / 2); v.liftMed = quant(L, 0.5);
      v.pBeatCtrl = L.filter(x => x > 0).length / draws;
      v.pInRope = L.filter(x => Math.abs(x) < mde).length / draws;
      // frequentist two-proportion z-test vs control
      const p = (v.c + ctrl.c) / (v.n + ctrl.n), se = Math.sqrt(p * (1 - p) * (1 / v.n + 1 / ctrl.n));
      v.z = se > 0 ? (v.cr - ctrl.cr) / se : 0; v.pValue = 2 * (1 - normCdf(Math.abs(v.z)));
    }
  }
  // Holm correction
  const tests = V.slice(1).sort((a, b) => a.pValue - b.pValue);
  let running = 0; tests.forEach((v, r) => { running = Math.max(running, Math.min(1, v.pValue * (tests.length - r))); v.pHolm = running; });

  // sample ratio mismatch
  const wts = Array.isArray(o.split) && o.split.length === k && o.split.every(x => x > 0) ? o.split : V.map(() => 1);
  const W = wts.reduce((a, b) => a + b, 0), N = V.reduce((t, v) => t + v.n, 0);
  let chi = 0; V.forEach((v, j) => { const e = N * wts[j] / W; v.expected = e; chi += (v.n - e) * (v.n - e) / e; });
  const srmP = 1 - gammaP((k - 1) / 2, chi / 2);
  const srm = { chi, p: srmP, flagged: srmP < 0.001 && N > 200, worst: V.slice().sort((a, b) => Math.abs(b.n / b.expected - 1) - Math.abs(a.n / a.expected - 1))[0] };

  // duration: visitors per variant to detect the larger of (mde, observed lift) at 80% power, alpha 5%, Bonferroni across k-1 comparisons
  const alpha = 0.05 / Math.max(1, k - 1), zA = invNorm(1 - alpha / 2), zB = invNorm(0.8);
  const p1 = ctrl.cr || 1 / (ctrl.n + 2);
  const nFor = rel => { const p2 = p1 * (1 + rel); return Math.ceil((zA + zB) * (zA + zB) * (p1 * (1 - p1) + p2 * (1 - p2)) / ((p2 - p1) * (p2 - p1))); };
  const needMde = nFor(mde);
  const perVar = N / k;
  const days = o.days > 0 ? o.days : null;
  const perDay = days ? N / days : null;
  const daysLeft = n => perDay ? Math.max(0, Math.ceil((n - perVar) * k / perDay)) : null;

  // verdict
  const ch = V.slice(1);
  const best = V.slice().sort((a, b) => b.pBest - a.pBest)[0];
  let verdict;
  if (srm.flagged) verdict = { kind: 'srm', best };
  else if (best.i > 0 && best.pBest >= conf && best.pBeatCtrl >= conf && best.liftLo > 0) verdict = { kind: 'winner', best };
  else if (best.i === 0 && best.pBest >= conf && ch.every(v => v.pBeatCtrl <= 1 - conf)) verdict = { kind: 'control', best };
  else if (ch.every(v => v.pInRope >= conf)) verdict = { kind: 'flat', best };
  else if (k > 2 && best.i > 0 && best.pBeatCtrl >= conf && best.pBest < conf) verdict = { kind: 'beats-ctrl', best }; // beats control, but not yet clearly the best of the challengers
  else verdict = { kind: 'running', best };
  // if the lift we see is real, how much longer to confirm it; and the smallest lift this sample can already detect
  const seen = best.i > 0 && best.lift != null ? Math.abs(best.lift) : ch.reduce((m, v) => Math.max(m, v.lift != null ? Math.abs(v.lift) : 0), 0);
  const seenRel = Math.min(Math.max(seen, 0.005), 1);
  const needSeen = nFor(seenRel);
  verdict.needPerVariant = needSeen;
  verdict.moreVisitors = Math.max(0, Math.ceil((needSeen - perVar) * k));
  verdict.moreDays = daysLeft(needSeen);
  verdict.seenLift = seen;
  verdict.mdeMoreVisitors = Math.max(0, Math.ceil((needMde - perVar) * k));
  verdict.mdeMoreDays = daysLeft(needMde);
  let lo = 0.001, hi = 20; for (let i = 0; i < 60; i++) { const mid = (lo + hi) / 2; if (nFor(mid) > perVar) lo = mid; else hi = mid; }
  verdict.detectableNow = hi;
  const shortRun = days != null && days < 7;
  const fewConv = V.some(v => v.c < 30);
  return { V, ctrl, k, N, conf, mde, srm, verdict, days, perDay, shortRun, fewConv, needMde, hasRevenue: V.every(v => v.rev != null), draws };
}

function invNorm(p) { // Acklam
  const a = [-39.69683028665376, 220.9460984245205, -275.9285104469687, 138.357751867269, -30.66479806614716, 2.506628277459239], b = [-54.47609879822406, 161.5858368580409, -155.6989798598866, 66.80131188771972, -13.28068155288572], c = [-0.007784894002430293, -0.3223964580411365, -2.400758277161838, -2.549732539343734, 4.374664141464968, 2.938163982698783], d = [0.007784695709041462, 0.3224671290700398, 2.445134137142996, 3.754408661907416];
  const pl = 0.02425;
  if (p < pl) { const q = Math.sqrt(-2 * Math.log(p)); return (((((c[0] * q + c[1]) * q + c[2]) * q + c[3]) * q + c[4]) * q + c[5]) / ((((d[0] * q + d[1]) * q + d[2]) * q + d[3]) * q + 1); }
  if (p > 1 - pl) { const q = Math.sqrt(-2 * Math.log(1 - p)); return -(((((c[0] * q + c[1]) * q + c[2]) * q + c[3]) * q + c[4]) * q + c[5]) / ((((d[0] * q + d[1]) * q + d[2]) * q + d[3]) * q + 1); }
  const q = p - 0.5, r = q * q; return (((((a[0] * r + a[1]) * r + a[2]) * r + a[3]) * r + a[4]) * r + a[5]) * q / (((((b[0] * r + b[1]) * r + b[2]) * r + b[3]) * r + b[4]) * r + 1);
}

const api = { analyze, parsePaste, toNum, betaLogPdf, invNorm, gammaP, normCdf };
if (typeof module !== 'undefined' && module.exports) module.exports = api; else root.SplitEngine = api;
})(typeof window !== 'undefined' ? window : this);
