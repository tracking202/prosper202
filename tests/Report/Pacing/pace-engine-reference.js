/* Reference engine: month-end pacing forecast and the daily budget that lands on budget and on target. Pure math, no DOM. */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.PaceEngine = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  // ---- platform budget rules (checked against each platform's own help pages, Dec 2026) ----
  // Google Ads: a day can spend up to 2x the average daily budget; a month up to 30.4x. After a mid-month change,
  //   the month's limit becomes spend so far + new daily budget x days left (support.google.com/google-ads/answer/10487143).
  // Microsoft Advertising: overspend usually under 100% above the daily budget; monthly limit = daily budget x days in the month;
  //   after a change, month-to-date spend + daily budget x days left (learn.microsoft.com/advertising/guides/budget-bid-strategies).
  // Meta: an ad set may spend up to 25% more than its daily budget on some days (Marketing API budgets overview). No monthly limit stated.
  const RULES = {
    google: { label: 'Google Ads', day: 2, month: () => 30.4, note: 'A day can spend up to 2 times the average daily budget, and a month up to 30.4 times it. Change the budget mid-month and the rest of the month is capped at the new daily budget times the days left.' },
    microsoft: { label: 'Microsoft Ads', day: 2, month: dim => dim, note: 'A day usually spends less than 2 times the daily budget. A month is capped at the daily budget times the days in the month. Change it mid-month and the cap becomes spend so far plus the new daily budget times the days left.' },
    meta: { label: 'Meta', day: 1.25, month: null, note: 'Meta’s developer docs say an ad set can spend up to 25% more than its daily budget on some days, and less on others. Ads Manager shows the allowance for your account under the budget field. No monthly cap is stated for daily budgets.' },
    none: { label: 'Other', day: null, month: null, note: 'No platform caps applied.' }
  };

  // ---- parsing ----
  const MON = { jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5, jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11 };
  function parseDate(s) {
    s = String(s || '').trim().replace(/^"|"$/g, '');
    let m;
    if ((m = s.match(/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/))) return Date.UTC(+m[1], +m[2] - 1, +m[3]) / 864e5;
    if ((m = s.match(/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2,4})/))) { let y = +m[3]; if (y < 100) y += 2000; let a = +m[1], b = +m[2]; if (a > 12) [a, b] = [b, a]; return Date.UTC(y, a - 1, b) / 864e5; }
    if ((m = s.match(/^(?:[a-z]+,?\s+)?([a-z]{3})[a-z]*\.?\s+(\d{1,2}),?\s+(\d{4})/i)) && MON[m[1].toLowerCase()] != null) return Date.UTC(+m[3], MON[m[1].toLowerCase()], +m[2]) / 864e5;
    if ((m = s.match(/^(\d{1,2})\s+([a-z]{3})[a-z]*\.?,?\s+(\d{4})/i)) && MON[m[2].toLowerCase()] != null) return Date.UTC(+m[3], MON[m[2].toLowerCase()], +m[1]) / 864e5;
    return NaN;
  }
  function num(s) {
    s = String(s == null ? '' : s).trim().replace(/^"|"$/g, '');
    if (/^(--|-|—|n\/a)$/i.test(s)) return 0;
    if (!s || /%$/.test(s)) return NaN;
    const neg = /^\(.*\)$/.test(s) || /^-/.test(s);
    s = s.replace(/[^0-9.,]/g, '');
    if (!s) return NaN;
    if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^\d+,\d{1,2}$/.test(s)) s = s.replace(',', '.');
    else s = s.replace(/,/g, '');
    const n = parseFloat(s); return isFinite(n) ? (neg ? -n : n) : NaN;
  }
  function splitLine(line, delim) {
    if (delim !== ',' && delim !== ';') return line.split(delim);
    const out = []; let cur = '', q = false;
    for (let i = 0; i < line.length; i++) { const c = line[i]; if (c === '"') { if (q && line[i + 1] === '"') { cur += '"'; i++; } else q = !q; } else if (c === delim && !q) { out.push(cur); cur = ''; } else cur += c; }
    out.push(cur); return out;
  }
  function table(text) {
    const lines = String(text || '').replace(/\r/g, '').split('\n').filter(l => l.trim());
    if (!lines.length) return [];
    const sample = lines.slice(0, 6).join('\n');
    const delim = sample.includes('\t') ? '\t' : sample.includes(';') ? ';' : sample.includes(',') ? ',' : null;
    return lines.map(l => (delim ? splitLine(l, delim) : l.trim().split(/\s{2,}/).length > 1 ? l.trim().split(/\s{2,}/) : l.trim().split(/\s+/)).map(c => c.trim().replace(/^"|"$/g, '')));
  }

  // daily rows: date, spend, conversions, revenue (optional). Rows with the same date are added up (campaign-level exports).
  function parse(text) {
    const rows = table(text);
    if (!rows.length) return { error: 'Paste your daily numbers: a date, the spend and the conversions on each line.' };
    let head = null, start = 0;
    // skip report title lines above the header (Google Ads puts two there)
    for (let i = 0; i < Math.min(rows.length, 5); i++) {
      if (rows[i].length >= 2 && rows[i].some(c => /^(day|date|reporting starts|cost|spend|amount spent)/i.test(c))) { head = rows[i].map(c => c.toLowerCase()); start = i + 1; break; }
    }
    const find = re => head ? head.findIndex(h => re.test(h)) : -1;
    const iD = find(/^(day|date|reporting starts|reporting date|time period)|\bdate\b/);
    const iS = find(/^(cost|spend|amount spent|spent)\b|amount spent/);
    let iC = find(/^(conversions|conv\.?$|results|purchases$|sales$|orders|leads|sign-?ups|trials|all conv)/);
    let iR = find(/conv\.? value|conversion value|revenue|purchases? (conversion )?value|^value$|sales amount/);
    if (head && iC < 0) iC = head.findIndex((h, j) => j !== iS && j !== iR && /conversion|result|purchase|lead/.test(h) && !/rate|cost|value|per/.test(h));
    if (iR === iC) iR = -1;
    if (head && iS < 0) return { error: 'I couldn’t find a spend column. Name it Cost, Spend or Amount spent, or paste without a header: date, spend, conversions.' };
    const map = new Map(); let skipped = 0, merged = 0, undated = 0;
    for (let r = start; r < rows.length; r++) {
      const c = rows[r];
      if (/^(total|grand total|sum)\b/i.test(c[0] || '') || /\btotal\b/i.test(c.slice(0, 2).join(' '))) { skipped++; continue; }
      let d, s, v = NaN, rev = NaN;
      if (head) { d = parseDate(c[iD >= 0 ? iD : 0]); s = num(c[iS]); v = iC >= 0 ? num(c[iC]) : NaN; rev = iR >= 0 ? num(c[iR]) : NaN; }
      else {
        d = parseDate(c[0]);
        const nums = c.slice(1).map(num).filter(isFinite);
        s = nums.length ? nums[0] : NaN; if (nums.length >= 2) v = nums[1]; if (nums.length >= 3) rev = nums[2];
      }
      if (!isFinite(d)) { undated++; continue; }
      if (!isFinite(s) || s < 0) { skipped++; continue; }
      const o = map.get(d) || { date: d, spend: 0, conv: 0, rev: 0, hasConv: false, hasRev: false, n: 0 };
      o.spend += s; if (isFinite(v) && v >= 0) { o.conv += v; o.hasConv = true; } if (isFinite(rev) && rev >= 0) { o.rev += rev; o.hasRev = true; }
      if (o.n) merged++; o.n++;
      map.set(d, o);
    }
    const list = [...map.values()].sort((a, b) => a.date - b.date);
    if (!list.length) return { error: undated ? 'No dates found. Each line needs a date (like 2026-12-01 or Dec 1, 2026), then the spend, then conversions.' : 'No daily rows found. Each line needs a date, the spend and the conversions.' };
    const hasConv = list.some(o => o.hasConv), hasRev = list.every(o => o.hasRev) && list.some(o => o.rev > 0);
    return { rows: list.map(o => ({ date: o.date, spend: o.spend, conv: o.conv, rev: hasRev ? o.rev : null })), hasConv, hasRev, skipped, undated, merged, header: !!head };
  }

  // ---- small helpers ----
  const ymd = d => { const t = new Date(d * 864e5); return { y: t.getUTCFullYear(), m: t.getUTCMonth(), day: t.getUTCDate(), dow: t.getUTCDay() }; };
  const daysIn = (y, m) => new Date(Date.UTC(y, m + 1, 0)).getUTCDate();
  function rng(seed) { let x = (seed >>> 0) || 1; return () => { x ^= x << 13; x >>>= 0; x ^= x >> 17; x ^= x << 5; x >>>= 0; return (x + 0.5) / 4294967296; }; }
  function gauss(r) { const u = r(), v = r(); return Math.sqrt(-2 * Math.log(u)) * Math.cos(2 * Math.PI * v); }
  function gamma(r, k) { // Marsaglia-Tsang, rate 1
    if (k < 1) return gamma(r, k + 1) * Math.pow(r(), 1 / k);
    const d = k - 1 / 3, c = 1 / Math.sqrt(9 * d);
    for (;;) { let x, v; do { x = gauss(r); v = 1 + c * x; } while (v <= 0); v = v * v * v; const u = r(); if (u < 1 - 0.0331 * x ** 4 || Math.log(u) < 0.5 * x * x + d * (1 - v + Math.log(v))) return d * v; }
  }
  function poisson(r, l) { if (!(l > 0)) return 0; if (l > 40) return Math.max(0, Math.round(l + Math.sqrt(l) * gauss(r))); const L = Math.exp(-l); let k = 0, p = 1; do { k++; p *= r(); } while (p > L); return k - 1; }
  function quant(arr, q) { const a = Float64Array.from(arr).sort(); if (!a.length) return NaN; const i = (a.length - 1) * q, lo = Math.floor(i); return a[lo] + (a[Math.min(a.length - 1, lo + 1)] - a[lo]) * (i - lo); }

  // weekday pattern: each day's spend against its own +-3 day neighbourhood, averaged by weekday, pulled toward 1
  function weekdayPattern(rows) {
    const f = [1, 1, 1, 1, 1, 1, 1];
    if (rows.length < 7) return { f, n: 0 };
    const sum = [0, 0, 0, 0, 0, 0, 0], cnt = [0, 0, 0, 0, 0, 0, 0];
    rows.forEach((r, i) => {
      let s = 0, k = 0; for (let j = Math.max(0, i - 3); j <= Math.min(rows.length - 1, i + 3); j++) { s += rows[j].spend; k++; }
      const loc = s / k; if (loc <= 0) return;
      const w = ymd(r.date).dow; sum[w] += r.spend / loc; cnt[w]++;
    });
    const K = 2; for (let w = 0; w < 7; w++) f[w] = (sum[w] + K) / (cnt[w] + K);
    const m = f.reduce((a, b) => a + b, 0) / 7; for (let w = 0; w < 7; w++) f[w] /= m;
    return { f, n: Math.min(...cnt) };
  }

  // weighted least squares line y = a + b x (a is the value at x = 0)
  function wls(xs, ys, ws) {
    let W = 0, mx = 0, my = 0; for (let i = 0; i < xs.length; i++) { W += ws[i]; mx += ws[i] * xs[i]; my += ws[i] * ys[i]; }
    mx /= W; my /= W; let sxx = 0, sxy = 0; for (let i = 0; i < xs.length; i++) { sxx += ws[i] * (xs[i] - mx) ** 2; sxy += ws[i] * (xs[i] - mx) * (ys[i] - my); }
    const b = sxx > 0 ? sxy / sxx : 0, a = my - b * mx; let rss = 0; for (let i = 0; i < xs.length; i++) rss += ws[i] * (ys[i] - a - b * xs[i]) ** 2;
    const W2 = ws.reduce((s, w) => s + w * w, 0), neff = W * W / W2, s2 = rss / W * neff / Math.max(1, neff - 2);
    const sxxN = sxx / W * neff;
    return { a, b, seB: sxxN > 0 ? Math.sqrt(s2 / sxxN) : 0, seA: Math.sqrt(s2 * (1 / neff + (mx * mx) / (sxxN || 1e9))) };
  }

  // ---- the forecast ----
  function forecast(P, o) {
    o = o || {};
    const rule = RULES[o.platform] || RULES.none;
    const all = P.rows, last = all[all.length - 1].date, L = ymd(last), dim = daysIn(L.y, L.m), monthStart = Date.UTC(L.y, L.m, 1) / 864e5;
    const notes = [];
    // fill gaps with zero-spend days (a missing row in an export means nothing was spent)
    const filled = [], byDate = new Map(all.map(r => [r.date, r])); let gaps = 0;
    const first = Math.max(all[0].date, last - 62);
    for (let d = first; d <= last; d++) { const r = byDate.get(d); if (r) filled.push(r); else { filled.push({ date: d, spend: 0, conv: 0, rev: P.hasRev ? 0 : null, gap: true }); if (d >= monthStart) gaps++; } }
    if (all[0].date < last - 62) notes.push('Only the last 63 days were used. Older rows are ignored.');
    if (gaps) notes.push(`${gaps} day${gaps === 1 ? '' : 's'} this month had no row, so ${gaps === 1 ? 'it counts' : 'they count'} as $0 spent.`);
    const mtd = filled.filter(r => r.date >= monthStart);
    const elapsed = L.day, left = dim - L.day;
    const mtdSpend = mtd.reduce((s, r) => s + r.spend, 0), mtdConv = mtd.reduce((s, r) => s + r.conv, 0), mtdRev = P.hasRev ? mtd.reduce((s, r) => s + (r.rev || 0), 0) : null;
    if (all[0].date > monthStart) notes.push(`Your rows start on day ${ymd(all[0].date).day} of the month. Days before that are missing, so spend so far may be too low. Paste from the 1st.`);

    const pat = weekdayPattern(filled), f = pat.f;
    // level and trend of weekday-adjusted spend over the last 21 days; recent days count more (half-life 7 days)
    const use = filled.slice(-21), xs = [], ys = [], ws = [];
    use.forEach(r => { const x = r.date - last; xs.push(x); ys.push(r.spend / f[ymd(r.date).dow]); ws.push(Math.pow(0.5, -x / 7)); });
    let level, slope = 0, seL, seS = 0, sigma = 0.3;
    if (use.length >= 4) {
      const fit = wls(xs, ys, ws), shrink = use.length / (use.length + 7);
      level = Math.max(0, fit.a); slope = fit.b * shrink; seS = fit.seB * shrink; seL = fit.seA;
      const res = []; use.forEach((r, i) => { const fv = fit.a + fit.b * xs[i]; if (r.spend > 0 && fv > 0) res.push(Math.log(ys[i] / fv)); });
      if (res.length > 2) { const m = res.reduce((a, b) => a + b, 0) / res.length; sigma = Math.sqrt(res.reduce((a, b) => a + (b - m) ** 2, 0) / (res.length - 1)); }
    } else { level = ys.reduce((a, b) => a + b, 0) / ys.length; seL = level * 0.3; }
    sigma = Math.min(1, Math.max(0.04, sigma));
    seL = Math.max(seL || 0, level * sigma / Math.sqrt(Math.max(1, use.length)));
    seL = Math.min(seL, level); // the level's error is held to the level: exp(gauss * seL / level) overflows otherwise
    const last7 = filled.slice(-7), pace7 = last7.reduce((s, r) => s + r.spend, 0) / last7.length;
    const PHI = 0.92, damp = h => PHI * (1 - Math.pow(PHI, h)) / (1 - PHI);

    // conversions per dollar; recent days count more (half-life 14 days); overdispersion from the day-to-day spread
    const cw = filled.slice(-42).map(r => ({ r, w: Math.pow(0.5, (last - r.date) / 14) }));
    const A = cw.reduce((s, x) => s + x.w * x.r.conv, 0), B = cw.reduce((s, x) => s + x.w * x.r.spend, 0);
    const rate = B > 0 ? A / B : 0;
    let disp = 1;
    if (rate > 0) { let chi = 0, k = 0; for (const { r } of cw) { const e = r.spend * rate; if (e > 0.5) { chi += (r.conv - e) ** 2 / e; k++; } } if (k > 3) disp = Math.min(10, Math.max(1, chi / (k - 1))); }
    const earned = cw.reduce((s, x) => s + x.w * (x.r.rev || 0), 0);
    const roas = P.hasRev && B > 0 && earned > 0 ? earned / B : null;

    // the days left in the month
    const fut = []; for (let h = 1; h <= left; h++) { const d = last + h; fut.push({ date: d, dow: ymd(d).dow, h }); }
    const cap = o.dailyBudget > 0 && rule.day ? rule.day * o.dailyBudget : Infinity;
    const mcap = o.dailyBudget > 0 && rule.month ? rule.month(dim) * o.dailyBudget : Infinity;

    const N = 2000, R = rng(2166136261 ^ Math.round(mtdSpend * 7) ^ (left << 9)), simS = new Float64Array(N), simC = new Float64Array(N), cum = fut.map(() => new Float64Array(N));
    let capped = 0;
    for (let k = 0; k < N; k++) {
      const lv = level > 0 ? level * Math.exp(gauss(R) * seL / level) : 0, sl = slope + gauss(R) * seS;
      let tot = mtdSpend, hit = false;
      for (let i = 0; i < fut.length; i++) {
        const m = Math.max(0.05 * level, lv + sl * damp(fut[i].h)) * f[fut[i].dow];
        let s = m * Math.exp(gauss(R) * sigma - sigma * sigma / 2);
        if (s > cap) { s = cap; hit = true; }
        if (tot + s > mcap) { s = Math.max(0, mcap - tot); hit = true; }
        tot += s; cum[i][k] = tot;
      }
      if (hit) capped++;
      simS[k] = tot;
      const r = rate > 0 ? gamma(R, (A + 0.5) / disp) / (B / disp) : 0;
      simC[k] = mtdConv + poisson(R, r * (tot - mtdSpend));
    }
    const q = a => ({ lo: quant(a, 0.1), mid: quant(a, 0.5), hi: quant(a, 0.9) });
    const spend = left ? q(simS) : { lo: mtdSpend, mid: mtdSpend, hi: mtdSpend };
    const conv = left ? q(simC) : { lo: mtdConv, mid: mtdConv, hi: mtdConv };
    const path = fut.map((d, i) => ({ date: d.date, lo: quant(cum[i], 0.1), mid: quant(cum[i], 0.5), hi: quant(cum[i], 0.9) }));
    const budget = o.budget > 0 ? o.budget : null, target = o.target > 0 ? o.target : null;
    let pOver = null;
    if (budget) { if (!left) pOver = mtdSpend > budget ? 1 : 0; else { let c = 0; for (const v of simS) if (v > budget * 1.0005) c++; pOver = c / N; } }
    const cpa = conv.mid > 0 ? spend.mid / conv.mid : null;

    // ---- the plan for the days left ----
    const plan = { left };
    if (budget && left > 0) {
      plan.remaining = budget - mtdSpend; plan.perDay = plan.remaining / left;
      plan.change = pace7 > 0 ? plan.perDay / pace7 - 1 : null;
      const fm = fut.reduce((s, d) => s + f[d.dow], 0) / fut.length;
      plan.days = fut.map(d => ({ date: d.date, dow: d.dow, spend: Math.max(0, plan.perDay) * f[d.dow] / fm }));
      if (rule.day) plan.dayCap = rule.day * Math.max(0, plan.perDay);
      if (o.platform === 'google' || o.platform === 'microsoft') plan.monthCap = mtdSpend + Math.max(0, plan.perDay) * left;
    }
    if (o.dailyBudget > 0) { plan.util = pace7 / o.dailyBudget; plan.limited = plan.util >= 0.85; }

    // ---- target cost per sale: diminishing returns c(s) = c0 (s / s0)^b; b from day-level data, pulled toward 0.7 ----
    let el = { b: 0.7, lo: 0.5, hi: 0.9, fromData: false };
    const pts = filled.slice(-42).filter(r => r.spend > 0);
    if (pts.length >= 10 && rate > 0) {
      const xs2 = pts.map(r => Math.log(r.spend)), ys2 = pts.map(r => Math.log(r.conv + 0.5));
      const mx = xs2.reduce((a, b) => a + b, 0) / xs2.length, sdx = Math.sqrt(xs2.reduce((s, v) => s + (v - mx) ** 2, 0) / xs2.length);
      if (sdx > 0.08) {
        const fit = wls(xs2, ys2, pts.map(() => 1)), pv = 1 / 0.04, dv = fit.seB > 0 ? 1 / fit.seB ** 2 : 0;
        const bp = (0.7 * pv + fit.b * dv) / (pv + dv), sp = Math.sqrt(1 / (pv + dv));
        el = { b: Math.min(1, Math.max(0.2, bp)), lo: Math.min(1, Math.max(0.15, bp - 1.2816 * sp)), hi: Math.min(1, Math.max(0.25, bp + 1.2816 * sp)), fromData: true, raw: fit.b };
      }
    }
    const tgt = {};
    if (target && left > 0 && rate > 0 && pace7 > 0) {
      const s0 = pace7, c0 = pace7 * rate;
      const perDay = plan.perDay;
      const monthCpa = (s, b) => (mtdSpend + left * s) / (mtdConv + left * c0 * Math.pow(s / s0, b));
      // Not monotonic in s: the spends meeting the target are an interval, solve() answers its top.
      const lo = 0.3 * s0, hi = Math.max(3 * s0, perDay != null && perDay > 0 ? perDay : 0);
      const grid = []; for (let i = 0; i <= 270; i++) grid.push(lo + (hi - lo) * i / 270);
      const solve = b => { let best = null; for (const s of grid) { if (monthCpa(s, b) <= target) best = s; } return best; };
      tgt.s0 = s0; tgt.s = solve(el.b); tgt.sLo = solve(el.lo); tgt.sHi = solve(el.hi);
      const reach = perDay != null && perDay > 0 ? grid.filter(s => s <= perDay).concat([perDay]) : grid;
      tgt.best = Infinity; tgt.bestS = null;
      for (const s of reach) { const v = monthCpa(s, el.b); if (v < tgt.best) { tgt.best = v; tgt.bestS = s; } }
      tgt.capHit = tgt.s != null && tgt.s >= hi * 0.999;
      tgt.monthCpaAtPace = monthCpa(s0, el.b);
      tgt.marginal = rate > 0 ? 1 / (rate * el.b) : null; // cost of the next sale at today's pace
      if (perDay > 0) { tgt.monthCpaAtBudget = monthCpa(perDay, el.b); tgt.convAtBudget = mtdConv + left * c0 * Math.pow(perDay / s0, el.b); }
      if (tgt.s != null) { tgt.monthCpaAtS = monthCpa(tgt.s, el.b); tgt.convAtS = mtdConv + left * c0 * Math.pow(tgt.s / s0, el.b); tgt.spendAtS = mtdSpend + left * tgt.s; }
      tgt.extrap = perDay != null && (perDay > 1.5 * s0 || perDay < 0.5 * s0);
      // The target sets the daily budget only where the budget's pace misses it and a lower spend meets it.
      if (perDay != null) tgt.use = perDay > 0 && tgt.monthCpaAtBudget > target && tgt.s != null && tgt.s < perDay ? tgt.s : null;
    }

    return {
      month: { y: L.y, m: L.m, dim, elapsed, left, last, start: monthStart },
      mtd: { spend: mtdSpend, conv: mtdConv, rev: mtdRev }, all: filled,
      pattern: { f, n: pat.n }, level, slope, sigma, pace7, rate, disp, roas,
      spend, conv, cpa, path, budget, target, pOver, capped: capped / N, cap, mcap, plan, el, tgt, notes, rule, hasConv: P.hasConv, hasRev: P.hasRev,
      revenue: roas != null ? { mid: mtdRev + (spend.mid - mtdSpend) * roas, roas } : null
    };
  }

  return { RULES, parse, forecast, parseDate, num, ymd, daysIn, weekdayPattern, quant, wls };
});
