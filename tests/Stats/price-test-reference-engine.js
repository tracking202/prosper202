/* Price test calculator engine. Pure math, no DOM.
   Each price's conversion rate gets a Beta(1 + sales, 1 + visitors - sales) posterior (and refunds, if counted, a Beta too).
   Monte Carlo draws of revenue per visitor = rate x (price x (1 - refund share) - cost per sale) give the chance each price is best
   and the expected revenue lost by choosing it. Same beta-binomial set-up as the split test checker. */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.PriceTestEngine = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  function rng(seed) { let s = seed >>> 0 || 1; return () => { s ^= s << 13; s >>>= 0; s ^= s >>> 17; s ^= s << 5; s >>>= 0; return s / 4294967296; }; }
  function normal(u) { let a; do { a = u(); } while (a <= 1e-12); return Math.sqrt(-2 * Math.log(a)) * Math.cos(2 * Math.PI * u()); }
  function gammaSample(k, u) { // Marsaglia-Tsang
    if (k < 1) return gammaSample(k + 1, u) * Math.pow(u(), 1 / k);
    const d = k - 1 / 3, c = 1 / Math.sqrt(9 * d);
    for (;;) { let x, v; do { x = normal(u); v = 1 + c * x; } while (v <= 0); v = v * v * v; const w = u(); if (w < 1 - 0.0331 * x * x * x * x || Math.log(w) < 0.5 * x * x + d * (1 - v + Math.log(v))) return d * v; }
  }
  function betaSample(a, b, u) {
    if (a > 2000 && b > 2000) { const m = a / (a + b), sd = Math.sqrt(a * b / ((a + b) * (a + b) * (a + b + 1))); return Math.min(1, Math.max(0, m + sd * normal(u))); }
    const x = gammaSample(a, u), y = gammaSample(b, u); return x / (x + y);
  }
  const quant = (arr, q) => { const i = (arr.length - 1) * q, lo = Math.floor(i), hi = Math.ceil(i); return arr[lo] + (arr[hi] - arr[lo]) * (i - lo); };

  // ---- parsing ----
  function num(s) {
    s = String(s == null ? '' : s).trim().replace(/^"|"$/g, '');
    if (/^-+$/.test(s)) return 0;
    if (!s) return NaN;
    if (/^-?\d+(\.\d+)?e[+-]?\d+$/i.test(s)) { const e = Number(s); return isFinite(e) ? e : NaN; }
    s = s.replace(/[^0-9.,\-]/g, '');
    if (!/\d/.test(s)) return NaN;
    if (/^-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^-?\d+,\d{1,2}$/.test(s)) s = s.replace(',', '.');
    else s = s.replace(/,/g, '');
    const n = parseFloat(s); return isFinite(n) ? n : NaN;
  }
  function splitLine(line, delim) {
    if (delim !== ',') return line.split(delim);
    const out = []; let cur = '', q = false;
    for (let i = 0; i < line.length; i++) { const c = line[i]; if (c === '"') { if (q && line[i + 1] === '"') { cur += '"'; i++; } else q = !q; } else if (c === ',' && !q) { out.push(cur); cur = ''; } else cur += c; }
    out.push(cur); return out;
  }

  function parse(text) {
    const lines = String(text || '').replace(/\r/g, '').split('\n').filter(l => l.trim() && !/^#/.test(l.trim()));
    if (!lines.length) return { error: true, problems: ['Paste one row per price: the price, its visitors and its sales.'] };
    const sample = lines.slice(0, 6).join('\n');
    // tabs, semicolons or quoted CSV split on their delimiter. Otherwise commas count as a delimiter only if every line splits
    // into the same 3+ fields with no spaced numbers inside, so "29 4,100 164" splits on spaces and 4,100 stays one number.
    const head6 = lines.slice(0, 6);
    const commaOK = () => { const f = head6.map(l => splitLine(l, ',')); return f.every(x => x.length >= 3 && x.length === f[0].length) && !f.some(x => x.some(c => /\d\s+\d/.test(c))); };
    const delim = sample.includes('\t') ? '\t' : sample.includes(';') ? ';' : sample.includes(',') && (/"/.test(sample) || commaOK()) ? ',' : null;
    const rows = lines.map(l => (delim ? splitLine(l, delim) : l.trim().split(/\s+/)).map(c => c.trim().replace(/^"|"$/g, '')));
    const isHead = r => r.some(c => /[a-z]{3,}/i.test(c)) && r.filter(c => isFinite(num(c))).length < 2;
    let hi = rows.findIndex(isHead); if (hi > 2) hi = -1;
    const head = hi >= 0 ? rows[hi].map(c => c.toLowerCase().trim()) : null;
    const find = re => head ? head.findIndex(h => re.test(h)) : -1;
    let iP = find(/price|amount|plan|tier|cost to buyer/), iV = find(/visitor|session|user|view|visit|click|traffic|reach/), iC = find(/conversion(?!.*(rate|%))|purchase(?!.*value)|order|sale(?!s? ?rate)|buyer|sign-?up|subscri|customer|paid|checkout/), iR = find(/refund|chargeback|cancel/);
    const refundIsRate = iR >= 0 && /rate|%|share|pct|percent/.test(head[iR]);
    const used = [], skipped = [];
    for (let r = hi + 1; r < rows.length; r++) {
      const c = rows[r];
      if (/\b(total|totals|grand total|sum|all prices)\b/i.test(c.join(' '))) { skipped.push('totals row'); continue; }
      let price, v, cv, ref = null, refRate = false;
      if (head && iP >= 0 && iV >= 0 && iC >= 0) {
        price = num(c[iP]); v = num(c[iV]); cv = num(c[iC]);
        if (iR >= 0 && c[iR] != null && String(c[iR]).trim() !== '') { ref = num(c[iR]); refRate = refundIsRate || /%/.test(c[iR]); }
      } else {
        const cells = c.filter(x => x !== '');
        const nums = cells.map(x => ({ n: num(x), pct: /%/.test(x) })).filter(x => isFinite(x.n));
        if (nums.length < 3) { skipped.push('line without a price, visitors and sales'); continue; }
        price = nums[0].n; v = nums[1].n; cv = nums[2].n;
        if (nums[3]) { ref = nums[3].n; refRate = nums[3].pct; }
      }
      if (!(price > 0) || !(v > 0) || !(cv >= 0) || !isFinite(price) || !isFinite(v) || !isFinite(cv)) { skipped.push('line with a missing price, visitors or sales'); continue; }
      if (cv > v) { skipped.push('line with more sales than visitors'); continue; }
      let refund = null;
      if (ref != null && isFinite(ref) && ref >= 0) {
        if (refRate) refund = { rate: Math.min(1, ref / 100) };
        else if (ref < 1 && !Number.isInteger(ref)) refund = { rate: ref };
        else if (ref <= cv) refund = { count: Math.round(ref) };
        else skipped.push('refund count higher than sales (ignored)');
      }
      used.push({ price, n: Math.round(v), c: Math.round(cv), refund });
    }
    // same price twice: add them up
    const by = new Map(); let merged = 0;
    for (const u of used) {
      const k = u.price.toFixed(2);
      if (!by.has(k)) { by.set(k, Object.assign({}, u)); continue; }
      merged++; const t = by.get(k); t.n += u.n; t.c += u.c;
      if (t.refund && u.refund && t.refund.count != null && u.refund.count != null) t.refund = { count: t.refund.count + u.refund.count };
      else if (t.refund || u.refund) t.refund = null;
    }
    const out = [...by.values()].sort((a, b) => a.price - b.price);
    const why = {}; skipped.forEach(s => why[s] = (why[s] || 0) + 1);
    const res = { rows: out, merged, skipped: Object.entries(why).map(([what, n]) => ({ what, n })), headed: !!head };
    if (out.length < 2) return Object.assign(res, { error: true, problems: [out.length ? 'I found only one price. Paste at least two, one per line.' : 'I couldn’t read any prices. Paste one row per price: the price, its visitors and its sales, like 29, 4100, 164.'] });
    return res;
  }

  // ---- analysis ----
  function core(rows, o, draws, seed) {
    const k = rows.length, cost = o.cost > 0 ? o.cost : 0, u = rng(seed);
    const A = rows.map(r => {
      const ra = r.refund && r.refund.count != null ? 1 + r.refund.count : null, rb = ra != null ? 1 + r.c - r.refund.count : null;
      return { a: 1 + r.c, b: 1 + r.n - r.c, ra, rb, rate: r.refund && r.refund.rate != null ? r.refund.rate : 0, price: r.price };
    });
    const rpv = A.map(() => new Float64Array(draws)), cr = A.map(() => new Float64Array(draws));
    const wins = new Array(k).fill(0), loss = new Array(k).fill(0);
    const s = new Float64Array(k);
    for (let d = 0; d < draws; d++) {
      let best = -Infinity, bi = 0;
      for (let j = 0; j < k; j++) {
        const a = A[j], th = betaSample(a.a, a.b, u), rf = a.ra != null ? betaSample(a.ra, a.rb, u) : a.rate;
        s[j] = th * (a.price * (1 - rf) - cost); cr[j][d] = th; rpv[j][d] = s[j];
        if (s[j] > best) { best = s[j]; bi = j; }
      }
      wins[bi]++;
      for (let j = 0; j < k; j++) loss[j] += best - s[j];
    }
    return { rpv, cr, pBest: wins.map(w => w / draws), expLoss: loss.map(l => l / draws) };
  }
  function verdictOf(rows, c, o) {
    const means = c.rpv.map(a => { let t = 0; for (let i = 0; i < a.length; i++) t += a[i]; return t / a.length; });
    let pick = 0; c.expLoss.forEach((l, j) => { if (l < c.expLoss[pick]) pick = j; });
    const scale = Math.max(Math.abs(means[pick]), 1e-9);
    const kind = c.pBest[pick] >= o.conf ? 'clear' : c.expLoss[pick] <= o.tol * scale ? 'safe' : 'open';
    return { pick, kind, means };
  }

  function analyze(rows, o) {
    o = Object.assign({ cost: 0, draws: 40000, conf: 0.95, tol: 0.01, monthly: 0 }, o || {});
    if (!rows || rows.length < 2) return { error: true, problems: ['Add at least two prices.'] };
    const k = rows.length, N = rows.reduce((t, r) => t + r.n, 0);
    const seed = rows.reduce((h, r) => (h * 31 + r.n * 7 + r.c * 13 + Math.round(r.price * 100)) >>> 0, 2166136261);
    const c = core(rows, o, o.draws, seed), v = verdictOf(rows, c, o);
    const P = rows.map((r, j) => {
      const R = Array.from(c.rpv[j]).sort((a, b) => a - b), C = Array.from(c.cr[j]).sort((a, b) => a - b);
      const refundShare = r.refund ? (r.refund.count != null ? r.refund.count / Math.max(1, r.c) : r.refund.rate) : 0;
      return {
        price: r.price, n: r.n, c: r.c, refund: r.refund, refundShare, cr: r.c / r.n,
        crLo: quant(C, 0.05), crHi: quant(C, 0.95),
        perSale: r.price * (1 - refundShare) - (o.cost > 0 ? o.cost : 0),
        rpvSeen: r.c / r.n * (r.price * (1 - refundShare) - (o.cost > 0 ? o.cost : 0)),
        rpv: v.means[j], rpvLo: quant(R, 0.05), rpvHi: quant(R, 0.95),
        pBest: c.pBest[j], expLoss: c.expLoss[j], lossMonth: o.monthly > 0 ? c.expLoss[j] * o.monthly : null
      };
    });
    // change in buyers between neighbouring prices
    for (let j = 1; j < k; j++) { const a = P[j - 1], b = P[j]; b.vsPrev = { priceUp: b.price / a.price - 1, buyers: a.cr > 0 ? b.cr / a.cr - 1 : null }; }
    // how much more traffic until the call can be made, if the rates seen so far hold
    let more = null;
    if (v.kind === 'open') {
      more = { factor: null };
      for (const m of [1.25, 1.5, 2, 3, 4, 6, 8, 12, 16, 24, 32]) {
        const scaled = rows.map(r => ({ price: r.price, n: r.n * m, c: r.c * m, refund: r.refund && r.refund.count != null ? { count: r.refund.count * m } : r.refund }));
        const cs = core(scaled, o, 6000, seed + Math.round(m * 100)), vs = verdictOf(scaled, cs, o);
        if (vs.kind !== 'open') { more = { factor: m, extra: Math.ceil((m - 1) * N), perPrice: Math.ceil((m - 1) * N / k), pick: vs.pick, days: o.daily > 0 ? Math.ceil((m - 1) * N / o.daily) : null }; break; }
      }
    }
    const few = P.filter(p => p.c < 10).map(p => p.price);
    const uneven = Math.max(...P.map(p => p.n)) > 1.5 * Math.min(...P.map(p => p.n));
    return { P, k, N, pick: v.pick, kind: v.kind, conf: o.conf, tol: o.tol, cost: o.cost > 0 ? o.cost : 0, monthly: o.monthly, more, few, uneven, draws: o.draws };
  }

  return { parse, analyze, num };
});
