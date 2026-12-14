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

  // weekday pattern: each day against the 7 days around it (each weekday once), averaged by weekday, pulled toward the others by empirical Bayes; v is each factor's spread in log terms, k how many values it fitted
  function weekdayPattern(rows) {
    const f = [1, 1, 1, 1, 1, 1, 1], v = [0, 0, 0, 0, 0, 0, 0], n = rows.length;
    if (n < 7) return { f, n: 0, v, k: 0 };
    const ratios = [[], [], [], [], [], [], []];
    for (let i = 3; i <= n - 4; i++) {
      let loc = 0; for (let j = i - 3; j <= i + 3; j++) loc += rows[j].spend / 7;
      if (loc > 0) ratios[dow(rows[i].date)].push(rows[i].spend / loc);
    }
    const cnt = ratios.map(r => r.length), mean = []; let ss = 0, df = 0;
    ratios.forEach((rs, w) => { mean[w] = rs.length ? rs.reduce((a, b) => a + b, 0) / rs.length : 1; for (const x of rs) ss += (x - mean[w]) ** 2; df += Math.max(0, rs.length - 1); });
    if (df === 0 || Math.min(...cnt) === 0) return { f, n: Math.min(...cnt), v, k: 0 };
    const s2 = ss / df, grand = mean.reduce((a, b) => a + b, 0) / 7; let between = 0, noise = 0;
    for (let w = 0; w < 7; w++) { between += (mean[w] - grand) ** 2 / 6; noise += s2 / cnt[w] / 7; }
    const tau2 = Math.max(0, between - noise); let k = 0;
    for (let w = 0; w < 7; w++) { const vw = s2 / cnt[w], keep = tau2 + vw > 0 ? tau2 / (tau2 + vw) : 1; f[w] = grand + keep * (mean[w] - grand); v[w] = keep * vw; k += keep * 6 / 7; }
    const m = f.reduce((a, b) => a + b, 0) / 7;
    for (let w = 0; w < 7; w++) { f[w] /= m; v[w] = v[w] / (m * m) / Math.max(1e-6, f[w] * f[w]); }
    return { f, n: Math.min(...cnt), v, k };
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

  // ---- the spend model: exponential smoothing with a damped trend on log(spend / weekday share) ----
  const PHI = 0.92, FIT_DAYS = 28, RATE_DAYS = 42, HISTORY_DAYS = 63, OUTLIER = 3.5;
  const ALPHAS = [0.01, 0.016, 0.025, 0.04, 0.063, 0.1, 0.16, 0.25, 0.4, 0.63, 1.0], BETAS = [0, 0.05, 0.15, 0.3], BETA_PRIOR = [0.5, 0.5 / 3, 0.5 / 3, 0.5 / 3];
  const dow = d => ((d % 7) + 11) % 7;
  const median = a => quant(a, 0.5);
  function pass(zs, dates, l, alpha, beta) {
    let b = 0; const e = [];
    for (let i = 0; i < zs.length; i++) {
      if (i > 0) for (let d = dates[i - 1] + 1; d < dates[i]; d++) { l += PHI * b; b *= PHI; }
      const err = zs[i] - (l + PHI * b); e.push(err);
      l = l + PHI * b + alpha * err; b = PHI * b + beta * err;
    }
    return { l, b, e };
  }
  // the starting level with the least squared one-day-ahead error: the errors are affine in it, so two passes find it
  function smooth(zs, dates, alpha, beta) {
    const a0 = pass(zs, dates, 0, alpha, beta), a1 = pass(zs, dates, 1, alpha, beta);
    let ec = 0, cc = 0; for (let i = 0; i < a0.e.length; i++) { const c = a1.e[i] - a0.e[i]; ec += a0.e[i] * c; cc += c * c; }
    const run = pass(zs, dates, cc > 0 ? -ec / cc : zs[0], alpha, beta);
    let sse = 0; for (const e of run.e) sse += e * e;
    return { l: run.l, b: run.b, sse, cc, dl: a1.l - a0.l, db: a1.b - a0.b };
  }
  function spendFit(covered, through, f, pk = 6) {
    let zeroW = 0, allW = 0;
    for (const r of covered.slice(-FIT_DAYS)) { const w = Math.pow(0.5, (through - r.date) / 7); allW += w; if (!(r.spend > 0)) zeroW += w; }
    const p0 = allW > 0 ? zeroW / allW : 0;
    const zs = [], dates = [];
    for (const r of covered) if (r.spend > 0) { zs.push(Math.log(r.spend / f[dow(r.date)])); dates.push(r.date); }
    const n = zs.length;
    if (!n) return { l: 0, b: 0, alpha: 0, beta: 0, sigma: 0.3, nu: 2, p0: 1, positive: false, level: 0, outliers: new Map(), fits: [] };
    // lone odd days: each day against the median of its neighbours; two in a row off the same way are a change, kept
    const keep = new Array(n).fill(true), outliers = new Map();
    if (n >= 7) {
      const dev = zs.map((z, i) => { const near = []; for (let j = Math.max(0, i - 3); j <= Math.min(n - 1, i + 3); j++) if (j !== i && Math.abs(dates[j] - dates[i]) <= 3) near.push(zs[j]); return near.length ? z - median(near) : 0; });
      const scale = Math.max(0.05, 1.4826 * median(dev.map(Math.abs)));
      const off = dev.map(d => Math.abs(d) > OUTLIER * scale ? (d > 0 ? 1 : -1) : 0);
      // a run of days off the same way: one day, or two the days after went back from, is odd; a longer run, or two still going at the end, is a change
      for (let i = 0; i < n;) {
        let j = i;
        if (off[i] !== 0) {
          while (j + 1 < n && off[j + 1] === off[i] && dates[j + 1] === dates[j] + 1) j++;
          if (j === i || (j === i + 1 && j < n - 1)) for (let k = i; k <= j; k++) keep[k] = false;
        }
        i = j + 1;
      }
    }
    const kz = [], kd = []; zs.forEach((z, i) => { if (keep[i]) { kz.push(z); kd.push(dates[i]); } });
    const m = kz.length;
    // every pair on the grid, weighted by its likelihood and the trend prior; each simulated month draws one
    let fits = [];
    if (m >= 10) { for (const alpha of ALPHAS) BETAS.forEach((share, bi) => fits.push(Object.assign(smooth(kz, kd, alpha, alpha * share), { alpha, beta: alpha * share, prior: BETA_PRIOR[bi] }))); }
    else fits.push(Object.assign(smooth(kz, kd, 0.3, 0), { alpha: 0.3, beta: 0, prior: 1 }));
    let best = 0; const logL = [];
    fits.forEach((fit, j) => { logL[j] = -(m - 1) / 2 * Math.log(Math.max(fit.sse, 1e-12)) - 0.5 * Math.log(Math.max(fit.cc, 1e-12)) + Math.log(fit.prior); if (logL[j] > logL[best]) best = j; });
    let total = 0;
    fits = fits.map((fit, j) => {
      const sigma = m >= 10 ? Math.max(0.02, Math.sqrt(fit.sse / (m - 1 - pk))) : 0.3;
      let l = fit.l, b = fit.b, dl = fit.dl, db = fit.db; for (let d = kd[m - 1] + 1; d <= through; d++) { l += PHI * b; b *= PHI; dl += PHI * db; db *= PHI; }
      total += Math.exp(logL[j] - logL[best]);
      return { l, b, alpha: fit.alpha, beta: fit.beta, sigma, cum: total, dl, db, cc: Math.max(fit.cc, 1e-12) };
    });
    fits.forEach(fit => { fit.cum /= total; });
    const top = fits[best];
    keep.forEach((k, i) => { if (!k) outliers.set(dates[i], Math.exp(top.l) * f[dow(dates[i])]); });
    return { l: top.l, b: top.b, alpha: top.alpha, beta: top.beta, sigma: top.sigma, nu: Math.max(2, m - 1 - pk), p0, positive: true, level: (1 - p0) * Math.exp(top.l + top.sigma * top.sigma / 2), outliers, fits };
  }

  // ---- the forecast ----
  // P.rows: one per day, oldest first, each before today: {date, spend, conv, rev, complete?, toCome?, toComeVar?, revToCome?}.
  // o.today (default: the day after the last row), o.spendThrough: the last day whose spend is complete (default yesterday).
  function forecast(P, o) {
    o = o || {};
    const platform = RULES[o.platform] ? o.platform : 'none', rule = RULES[platform];
    const runs = o.runs || 2000;
    const all = P.rows, today = o.today != null ? o.today : all[all.length - 1].date + 1, last = today - 1;
    const T = ymd(today), dim = daysIn(T.y, T.m), monthStart = today - (T.day - 1);
    const byDate = new Map(all.map(r => [r.date, r])), filled = []; let gaps = 0;
    const first = Math.max(all[0].date, last - (HISTORY_DAYS - 1));
    for (let d = first; d <= last; d++) {
      const r = byDate.get(d);
      if (r) filled.push({ date: d, spend: r.spend, conv: r.conv, rev: P.hasRev && r.rev != null ? r.rev : null, complete: r.complete !== false, toCome: r.toCome || 0, toComeVar: r.toComeVar || 0, revToCome: r.revToCome || 0, gap: false });
      else { filled.push({ date: d, spend: 0, conv: 0, rev: P.hasRev ? 0 : null, complete: true, toCome: 0, toComeVar: 0, revToCome: 0, gap: true }); if (d >= monthStart) gaps++; }
    }
    const elapsed = T.day - 1, left = dim - elapsed;
    // the days whose spend is complete; with fewer than 7 there is nothing to fit on, so every day is read as recorded
    let through = o.spendThrough != null ? Math.min(last, o.spendThrough) : last, coverageIgnored = false;
    if (through < first + 6) { coverageIgnored = through < last; through = last; }
    const covered = filled.filter(r => r.date <= through), estimated = filled.filter(r => r.date > through);
    let mtdSpend = 0, mtdKnown = 0, mtdConv = 0, mtdToCome = 0, mtdToComeVar = 0, mtdRev = 0, mtdRevToCome = 0;
    for (const r of filled) {
      if (r.date < monthStart) continue;
      mtdSpend += r.spend; if (r.date <= through) mtdKnown += r.spend;
      mtdConv += r.conv; mtdToCome += r.toCome; mtdToComeVar += r.toComeVar; mtdRev += r.rev || 0; mtdRevToCome += r.revToCome;
    }
    if (!P.hasRev) mtdRev = null;

    let pat = weekdayPattern(covered), fit = spendFit(covered, through, pat.f, pat.k);
    if (fit.outliers.size) { pat = weekdayPattern(covered.map(r => fit.outliers.has(r.date) ? Object.assign({}, r, { spend: fit.outliers.get(r.date) }) : r)); fit = spendFit(covered, through, pat.f, pat.k); }
    const f = pat.f, fv = pat.v || [0, 0, 0, 0, 0, 0, 0], last7 = covered.slice(-7), pace7 = last7.reduce((s, r) => s + r.spend, 0) / last7.length;

    // sales per dollar over the days whose spend is complete: each day's sales seen plus those still to come
    const cw = covered.slice(-RATE_DAYS).map(r => ({ r, w: Math.pow(0.5, (last - r.date) / 14) }));
    let A = 0, B = 0; for (const x of cw) { A += x.w * (x.r.conv + x.r.toCome); B += x.w * x.r.spend; }
    const rate = B > 0 ? A / B : 0;
    let disp = 1;
    if (rate > 0) { let chi = 0, k = 0; for (const { r } of cw) { const e = r.spend * rate; if (e > 0.5) { chi += (r.conv + r.toCome - e) ** 2 / e; k++; } } if (k > 3) disp = Math.min(10, Math.max(1, chi / (k - 1))); }
    const earned = cw.reduce((s, x) => s + x.w * ((x.r.rev || 0) + x.r.revToCome), 0);
    const roas = P.hasRev && B > 0 && earned > 0 ? earned / B : null;

    // the simulated days: those whose spend is not complete (what they recorded is a floor), then the days left
    const recorded = new Map(estimated.map(r => [r.date, r.spend]));
    const fut = []; for (let d = through + 1; d <= last + left; d++) fut.push({ date: d, dow: dow(d), h: d - through, floor: recorded.has(d) ? recorded.get(d) : null });
    const daily = o.dailyBudget || 0;
    const cap = daily > 0 && rule.day ? rule.day * daily : Infinity;
    const mcap = daily > 0 && rule.month ? rule.month(dim) * daily : Infinity;

    const R = rng(2166136261 ^ Math.round(mtdKnown * 7) ^ (left << 9)), nu = fit.nu;
    const simS = new Float64Array(runs), simC = new Float64Array(runs), simF = new Float64Array(runs), simE = new Float64Array(runs), cum = new Map();
    let capped = 0;
    const tcShape = mtdToComeVar > mtdToCome * 1.0001 && mtdToCome > 0 ? mtdToCome * mtdToCome / (mtdToComeVar - mtdToCome) : null;
    for (let k = 0; k < runs; k++) {
      let one = { l: 0, b: 0, alpha: 0, beta: 0, sigma: 0 };
      if (fit.positive) { const pick = R(); for (one of fit.fits) if (pick <= one.cum) break; }
      const sd = one.sigma * Math.sqrt(nu / (2 * gamma(R, nu / 2)));
      // the weekday pattern is an estimate too: each run draws one
      const fr = f.slice(); let lg = 0;
      for (let w = 0; w < 7; w++) { fr[w] = f[w] * Math.exp(Math.sqrt(fv[w]) * gauss(R)); lg += Math.log(fr[w]) - Math.log(f[w]); }
      for (let w = 0; w < 7; w++) fr[w] /= Math.exp(lg / 7);
      let l = one.l, b = one.b, tot = mtdKnown, est = 0, hit = false;
      // the starting level is known only to sd / sqrt(cc): each run draws it
      if (fit.positive) { const shift = sd / Math.sqrt(one.cc) * gauss(R); l += one.dl * shift; b += one.db * shift; }
      for (const day of fut) {
        const e = sd * gauss(R), z = l + PHI * b + e;
        l = l + PHI * b + one.alpha * e; b = PHI * b + one.beta * e;
        let s = !fit.positive || (fit.p0 > 0 && R() < fit.p0) ? 0 : Math.exp(z) * fr[day.dow];
        if (day.floor !== null) s = Math.max(s, day.floor);
        else if (s > cap) { s = cap; hit = true; }
        if (day.date >= monthStart) {
          if (day.floor === null && tot + s > mcap) { s = Math.max(0, mcap - tot); hit = true; }
          tot += s; if (day.date <= last) est += s;
        }
        if (day.date >= today) { if (!cum.has(day.date)) cum.set(day.date, new Float64Array(runs)); cum.get(day.date)[k] = tot; }
      }
      if (hit) capped++;
      simS[k] = tot; simE[k] = est; simF[k] = tot - mtdKnown - est;
      const r = rate > 0 ? gamma(R, (A + 0.5) / disp) / (B / disp) : 0;
      let tc = 0; if (mtdToCome > 0) tc = poisson(R, tcShape !== null ? gamma(R, tcShape) * mtdToCome / tcShape : mtdToCome);
      simC[k] = mtdConv + tc + poisson(R, r * simF[k]);
    }
    const q = a => ({ lo: quant(a, 0.1), mid: quant(a, 0.5), hi: quant(a, 0.9) });
    const spend = q(simS), conv = q(simC);
    const estSpend = estimated.length ? simE.reduce((s, v) => s + v, 0) / runs : 0;
    const path = fut.filter(d => d.date >= today).map(d => Object.assign({ date: d.date }, q(cum.get(d.date))));
    const budget = o.budget > 0 ? o.budget : null, target = o.target > 0 ? o.target : null;
    let pOver = null; if (budget) { let c = 0; for (const v of simS) if (v > budget * 1.0005) c++; pOver = c / runs; }
    const cpa = conv.mid > 0 ? spend.mid / conv.mid : null;

    // ---- the plan for the days left, from what the month has spent and the sales it has, those still to come included ----
    const spentSoFar = mtdKnown + estSpend, convSoFar = mtdConv + mtdToCome;
    const plan = { left };
    if (budget) {
      plan.remaining = budget - spentSoFar; plan.perDay = plan.remaining / left;
      plan.change = pace7 > 0 ? plan.perDay / pace7 - 1 : null;
      const days = fut.filter(d => d.date >= today), fm = days.reduce((s, d) => s + f[d.dow], 0) / days.length;
      plan.days = days.map(d => ({ date: d.date, dow: d.dow, spend: Math.max(0, plan.perDay) * f[d.dow] / fm }));
      if (rule.day) plan.dayCap = rule.day * Math.max(0, plan.perDay);
      if (platform === 'google' || platform === 'microsoft') plan.monthCap = spentSoFar + Math.max(0, plan.perDay) * left;
    }
    if (daily > 0) { plan.util = pace7 / daily; plan.limited = plan.util >= 0.85; }

    // ---- target cost per sale: diminishing returns c(s) = c0 (s / s0)^b, b from days whose sales are in, pulled toward 0.7 ----
    let el = { b: 0.7, lo: 0.5, hi: 0.9, fromData: false };
    const pts = covered.slice(-RATE_DAYS).filter(r => r.spend > 0 && r.complete);
    if (pts.length >= 10 && rate > 0) {
      const xs2 = pts.map(r => Math.log(r.spend)), ys2 = pts.map(r => Math.log(r.conv + 0.5));
      const mx = xs2.reduce((a, b) => a + b, 0) / xs2.length, sdx = Math.sqrt(xs2.reduce((s, v) => s + (v - mx) ** 2, 0) / xs2.length);
      if (sdx > 0.08) {
        const wf = wls(xs2, ys2, pts.map(() => 1)), pv = 1 / 0.04, dv = wf.seB > 0 ? 1 / wf.seB ** 2 : 0;
        const bp = (0.7 * pv + wf.b * dv) / (pv + dv), sp = Math.sqrt(1 / (pv + dv));
        el = { b: Math.min(1, Math.max(0.2, bp)), lo: Math.min(1, Math.max(0.15, bp - 1.2816 * sp)), hi: Math.min(1, Math.max(0.25, bp + 1.2816 * sp)), fromData: true, raw: wf.b };
      }
    }
    const tgt = {};
    if (target && rate > 0 && pace7 > 0) {
      const s0 = pace7, c0 = pace7 * rate, perDay = plan.perDay;
      const monthCpa = (s, b) => (spentSoFar + left * s) / (convSoFar + left * c0 * Math.pow(s / s0, b));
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
      tgt.marginal = 1 / (rate * el.b);
      if (perDay != null && perDay > 0) { tgt.monthCpaAtBudget = monthCpa(perDay, el.b); tgt.convAtBudget = convSoFar + left * c0 * Math.pow(perDay / s0, el.b); }
      if (tgt.s != null) { tgt.monthCpaAtS = monthCpa(tgt.s, el.b); tgt.convAtS = convSoFar + left * c0 * Math.pow(tgt.s / s0, el.b); tgt.spendAtS = spentSoFar + left * tgt.s; }
      tgt.extrap = perDay != null && (perDay > 1.5 * s0 || perDay < 0.5 * s0);
      // The target sets the daily budget only where the budget's pace misses it and a lower spend meets it.
      if (perDay != null) tgt.use = perDay > 0 && tgt.monthCpaAtBudget > target && tgt.s != null && tgt.s < perDay ? tgt.s : null;
    }

    return {
      month: { y: T.y, m: T.m, dim, elapsed, left, last, start: monthStart },
      mtd: { spend: mtdSpend, known: mtdKnown, estimated: estSpend, conv: mtdConv, toCome: mtdToCome, rev: mtdRev, revToCome: P.hasRev ? mtdRevToCome : null },
      all: filled, gaps, through, coverageIgnored, outliers: [...fit.outliers.keys()].sort((a, b) => a - b),
      pattern: { f, n: pat.n }, level: fit.level, slope: fit.b, sigma: fit.sigma, alpha: fit.alpha, beta: fit.beta, p0: fit.p0, pace7, rate, disp, roas,
      spend, conv, cpa, path, budget, target, pOver, capped: capped / runs, cap, mcap, plan, el, tgt, rule: platform,
      revenue: roas != null ? { mid: mtdRev + mtdRevToCome + quant(simF, 0.5) * roas, roas } : null
    };
  }

  return { RULES, parse, forecast, parseDate, num, ymd, daysIn, weekdayPattern, quant, wls, spendFit };
});
