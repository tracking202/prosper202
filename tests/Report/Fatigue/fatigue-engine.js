/* Fatigue engine: which ads are wearing out, how fast, and when each one crosses your target cost per sale. Pure math, no DOM. */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.FatigueEngine = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  // ---- distributions ----
  function normCdf(z) { const t = 1 / (1 + 0.2316419 * Math.abs(z)); const d = 0.3989423 * Math.exp(-z * z / 2); const p = d * t * (0.3193815 + t * (-0.3565638 + t * (1.781478 + t * (-1.821256 + t * 1.330274)))); return z > 0 ? 1 - p : p; }
  function lgamma(x) { const c = [76.18009172947146, -86.50532032941677, 24.01409824083091, -1.231739572450155, 0.1208650973866179e-2, -0.5395239384953e-5]; let y = x, t = x + 5.5; t -= (x + 0.5) * Math.log(t); let s = 1.000000000190015; for (const k of c) s += k / ++y; return -t + Math.log(2.5066282746310005 * s / x); }
  function betacf(a, b, x) {
    const qab = a + b, qap = a + 1, qam = a - 1; let c = 1, d = 1 - qab * x / qap; if (Math.abs(d) < 1e-30) d = 1e-30; d = 1 / d; let h = d;
    for (let m = 1; m <= 200; m++) {
      const m2 = 2 * m; let aa = m * (b - m) * x / ((qam + m2) * (a + m2));
      d = 1 + aa * d; if (Math.abs(d) < 1e-30) d = 1e-30; c = 1 + aa / c; if (Math.abs(c) < 1e-30) c = 1e-30; d = 1 / d; h *= d * c;
      aa = -(a + m) * (qab + m) * x / ((a + m2) * (qap + m2));
      d = 1 + aa * d; if (Math.abs(d) < 1e-30) d = 1e-30; c = 1 + aa / c; if (Math.abs(c) < 1e-30) c = 1e-30; d = 1 / d; const del = d * c; h *= del;
      if (Math.abs(del - 1) < 1e-10) break;
    }
    return h;
  }
  function ibeta(a, b, x) {
    if (x <= 0) return 0; if (x >= 1) return 1;
    const bt = Math.exp(lgamma(a + b) - lgamma(a) - lgamma(b) + a * Math.log(x) + b * Math.log(1 - x));
    return x < (a + 1) / (a + b + 2) ? bt * betacf(a, b, x) / a : 1 - bt * betacf(b, a, 1 - x) / b;
  }
  // Student t cumulative probability
  function tCdf(t, df) { if (!isFinite(t)) return t > 0 ? 1 : 0; if (df > 200) return normCdf(t); const p = 0.5 * ibeta(df / 2, 0.5, df / (df + t * t)); return t > 0 ? 1 - p : p; }

  // ---- reading exports ----
  const DAY = 864e5;
  const MON = { jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5, jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11 };
  // date text -> days since epoch (UTC), or NaN. dayFirst reads 03/04/2026 as 3 April.
  function parseDate(s, dayFirst) {
    s = String(s || '').trim().replace(/^"|"$/g, '');
    let m;
    if ((m = s.match(/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/))) return Date.UTC(+m[1], +m[2] - 1, +m[3]) / DAY;
    if ((m = s.match(/^(\d{1,2})([\/.\-])(\d{1,2})\2(\d{2,4})/))) {
      let y = +m[4]; if (y < 100) y += 2000; let a = +m[1], b = +m[3];
      if (dayFirst || a > 12 || m[2] === '.') [a, b] = [b, a];
      if (a < 1 || a > 12 || b < 1 || b > 31) return NaN;
      return Date.UTC(y, a - 1, b) / DAY;
    }
    if ((m = s.match(/^(?:[a-z]+,?\s+)?([a-z]{3})[a-z]*\.?\s+(\d{1,2}),?\s+(\d{4})/i)) && MON[m[1].toLowerCase()] != null) return Date.UTC(+m[3], MON[m[1].toLowerCase()], +m[2]) / DAY;
    if ((m = s.match(/^(?:[a-z]+,?\s+)?(\d{1,2})\s+([a-z]{3})[a-z]*\.?,?\s+(\d{4})/i)) && MON[m[2].toLowerCase()] != null) return Date.UTC(+m[3], MON[m[2].toLowerCase()], +m[1]) / DAY;
    return NaN;
  }
  // number text -> number. "--" and blanks are 0. decComma: the file uses a comma for decimals (semicolon-separated exports).
  function num(s, decComma) {
    s = String(s == null ? '' : s).trim().replace(/^"|"$/g, '').trim();
    if (!s || s === '--' || s === '-' || s === '—' || /^n\/?a$/i.test(s)) return 0;
    if (/%$/.test(s)) return NaN;
    const neg = /^\(.*\)$/.test(s) || /^-/.test(s);
    s = s.replace(/[^0-9.,]/g, '');
    if (!s) return NaN;
    if (decComma) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^\d{1,3}(\.\d{3}){2,}(,\d+)?$/.test(s) || /^\d{1,3}(\.\d{3})+,\d+$/.test(s)) s = s.replace(/\./g, '').replace(',', '.'); // 1.234.567 or 1.234,56
    else if (/^\d+,\d{1,2}$/.test(s)) s = s.replace(',', '.'); // 12,5
    else s = s.replace(/,/g, '');
    const n = parseFloat(s); return isFinite(n) ? (neg ? -n : n) : NaN;
  }
  function splitLine(line, delim) {
    if (delim === '\t') return line.split('\t');
    const out = []; let cur = '', q = false;
    for (let i = 0; i < line.length; i++) { const c = line[i]; if (c === '"') { if (q && line[i + 1] === '"') { cur += '"'; i++; } else q = !q; } else if (c === delim && !q) { out.push(cur); cur = ''; } else cur += c; }
    out.push(cur); return out;
  }
  const delimOf = L => L.includes('\t') ? '\t' : (splitLine(L, ';').length > splitLine(L, ',').length ? ';' : ',');
  const clean = h => String(h || '').toLowerCase().replace(/^﻿/, '').replace(/^"|"$/g, '').replace(/\s+/g, ' ').trim();

  // header names as ad platforms export them; exact names first, in order of preference
  const COLS = {
    date: ['day', 'date', 'reporting starts', 'date start', 'stat time day', 'by day', 'gregorian date', 'start date (in utc)', 'start date', 'time period'],
    ad: ['ad name', 'ad', 'creative name', 'creative', 'ad title', 'video name', 'asset name', 'asset', 'ad id', 'creative id'],
    impr: ['impressions', 'impr.', 'impr', 'impression'],
    clicks: ['link clicks', 'clicks (destination)', 'outbound clicks', 'clicks', 'clicks (all)', 'interactions'],
    spend: ['amount spent (usd)', 'amount spent', 'cost', 'spend', 'total spent', 'total cost', 'cost (usd)'],
    conv: ['purchases', 'website purchases', 'conversions', 'conv.', 'complete payment', 'total conversions', 'sales', 'leads', 'results', 'all conv.'],
    freq: ['frequency', 'avg. frequency', 'average frequency']
  };
  const LOOSE = { spend: /^(amount spent|cost|spend|total spent)( \(|$)/, conv: /^(purchases|conversions|complete payment)( \(|$)/, clicks: /^link clicks/ };
  function mapHeader(cells) {
    const h = cells.map(clean), map = {}, used = new Set();
    for (const [k, names] of Object.entries(COLS)) {
      let i = -1;
      for (const n of names) { i = h.findIndex((x, j) => x === n && !used.has(j)); if (i >= 0) break; }
      if (i < 0 && LOOSE[k]) i = h.findIndex((x, j) => LOOSE[k].test(x) && !used.has(j));
      if (i >= 0) { map[k] = i; used.add(i); }
    }
    return map;
  }

  // text -> { ads: [{name, days:[{d, impr, clicks, spend, conv, freq}]}], hasSpend, hasConv, hasFreq, first, last, nDays, read, problems } or { error, problems }
  function parse(text) {
    const lines = String(text || '').replace(/\r/g, '').split('\n').filter(l => l.trim());
    if (!lines.length) return { error: true, problems: ['Paste a daily export with one row per ad per day.'] };
    let hi = -1, map = null, delim = '\t', head = null;
    for (let i = 0; i < Math.min(lines.length, 25); i++) {
      const dl = delimOf(lines[i]), cells = splitLine(lines[i], dl), m = mapHeader(cells);
      if (m.impr != null && m.clicks != null) { hi = i; map = m; delim = dl; head = cells.map(c => c.trim().replace(/^"|"$/g, '')); break; }
    }
    if (!map) return { error: true, problems: ['I couldn’t find the column names. The first row should name the columns, for example: Day, Ad name, Impressions, Link clicks, Amount spent (USD), Purchases.'] };
    if (map.date == null) return { error: true, problems: ['There’s no date column. Export with a breakdown by day, so each ad has one row per day.'] };
    const decComma = delim === ';';
    const rows = lines.slice(hi + 1).map(L => splitLine(L, delim).map(x => x.trim().replace(/^"|"$/g, '').trim()));
    // day-first dates (31/10/2026) if any date in the column can only be read that way
    const dayFirst = rows.some(c => { const m = String(c[map.date] || '').match(/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-]\d{2,4}/); return m && +m[1] > 12; });
    const byAd = new Map(); let skipped = 0, total = 0, totals = 0;
    for (const c of rows) {
      if (c.every(x => !x)) continue;
      const lead = c.filter(Boolean).slice(0, 2).join(' ');
      if (/^(total|grand total|summary|totals)\b/i.test(lead) || /^total:/i.test(c[map.date] || '') || (map.ad != null && /^total\b/i.test(c[map.ad] || ''))) { totals++; continue; }
      const d = parseDate(c[map.date], dayFirst);
      if (!isFinite(d)) { if (/^(--|)$/.test(c[map.date] || '')) { totals++; continue; } skipped++; continue; }
      const name = map.ad != null ? (c[map.ad] || '(no name)') : 'All ads';
      const impr = num(c[map.impr], decComma), clicks = num(c[map.clicks], decComma);
      if (!isFinite(impr) || !isFinite(clicks) || impr < 0 || clicks < 0) { skipped++; continue; }
      const sp = map.spend != null ? num(c[map.spend], decComma) : NaN, cv = map.conv != null ? num(c[map.conv], decComma) : NaN, fq = map.freq != null ? num(c[map.freq], decComma) : NaN;
      if (!byAd.has(name)) byAd.set(name, new Map());
      const days = byAd.get(name), prev = days.get(d);
      if (prev) { prev.impr += impr; prev.clicks += clicks; prev.spend += isFinite(sp) ? sp : 0; prev.conv += isFinite(cv) ? cv : 0; if (isFinite(fq)) prev.freq = Math.max(prev.freq || 0, fq); prev.merged = true; }
      else days.set(d, { d, impr, clicks, spend: isFinite(sp) ? sp : 0, conv: isFinite(cv) ? cv : 0, freq: isFinite(fq) ? fq : NaN });
      total++;
    }
    if (!total) return { error: true, problems: ['No rows with a date, impressions and clicks were found under the header.'] };
    const problems = [];
    const ads = [...byAd.entries()].map(([name, m]) => ({ name, days: [...m.values()].sort((a, b) => a.d - b.d) }));
    ads.forEach(a => a.days.forEach(r => { if (r.clicks > r.impr) r.clicks = r.impr; }));
    const merged = ads.some(a => a.days.some(r => r.merged));
    const allDays = new Set(); ads.forEach(a => a.days.forEach(r => allDays.add(r.d)));
    if (allDays.size < 3) return { error: true, problems: ['This export covers fewer than 3 days. Export at least two weeks with a breakdown by day.'] };
    if (skipped) problems.push(`${skipped} row${skipped === 1 ? ' was' : 's were'} skipped because the date or numbers couldn’t be read.`);
    if (map.ad == null) problems.push('There’s no ad name column, so everything is read as one ad. Add the ad name to the export to compare ads.');
    if (merged) problems.push('Some ads have more than one row for the same day (the same ad in several ad sets or placements). Those rows were added together.');
    const sorted = [...allDays].sort((a, b) => a - b);
    const used = k => map[k] != null ? head[map[k]] : null;
    return {
      ads, hasSpend: map.spend != null && ads.some(a => a.days.some(r => r.spend > 0)), hasConv: map.conv != null && ads.some(a => a.days.some(r => r.conv > 0)), hasFreq: map.freq != null,
      first: sorted[0], last: sorted[sorted.length - 1], nDays: sorted.length, rows: total, skipped, totals, dayFirst,
      read: { date: used('date'), ad: used('ad'), impr: used('impr'), clicks: used('clicks'), spend: used('spend'), conv: used('conv'), freq: used('freq') }, problems
    };
  }

  // ---- models ----
  // Quasi-Poisson regression of clicks on day with log(impressions) as offset: log E[clicks] = log(impr) + off + a + b (t - tc),
  // off being a row's own fixed offset (0 when it has none).
  // The variance is scaled by the Pearson dispersion (phi), so day-to-day swings wider than Poisson widen the error instead of hiding.
  // halfLife: each day weighs half as much as the day halfLife days newer (sandwich variance, the degrees of freedom the weights leave).
  // drift: the account's lag-one correlation of its swings; the variance above Poisson is widened by (1 + drift) / (1 - drift).
  function fitDecay(rows, halfLife, drift, prior) {
    halfLife = halfLife || 0; drift = drift || 0;
    const R = rows.filter(r => r.impr > 0), n = R.length;
    if (n < 3) return null;
    const newest = Math.max(...R.map(r => r.t));
    const w = []; let sw = 0, sw2 = 0, st = 0;
    R.forEach((r, k) => { w[k] = halfLife > 0 ? Math.pow(0.5, (newest - r.t) / halfLife) : 1; sw += w[k]; sw2 += w[k] * w[k]; st += w[k] * r.t; });
    const tc = st / sw;
    const Y = R.reduce((s, r) => s + r.clicks, 0), N = R.reduce((s, r) => s + r.impr, 0);
    if (Y <= 0) return null;
    let a = Math.log(Y / N), b = 0, settled = false; // a fit that does not settle has no estimate
    for (let it = 0; it < 60; it++) {
      let s0 = 0, s1 = 0, s2 = 0, g0 = 0, g1 = 0;
      R.forEach((r, k) => { const x = r.t - tc, mu = r.impr * Math.exp((r.off || 0) + a + b * x); s0 += w[k] * mu; s1 += w[k] * mu * x; s2 += w[k] * mu * x * x; g0 += w[k] * (r.clicks - mu); g1 += w[k] * (r.clicks - mu) * x; });
      const det = s0 * s2 - s1 * s1; if (!(det > 0)) break;
      const da = (s2 * g0 - s1 * g1) / det, db = (s0 * g1 - s1 * g0) / det;
      const k = Math.abs(db) > 0.3 ? 0.3 / Math.abs(db) : 1; // damp large steps, keeping the Newton direction
      a += da * k; b += db * k;
      if (Math.abs(da) < 1e-10 && Math.abs(db) < 1e-10) { settled = true; break; }
    }
    if (!settled) return null;
    let s0 = 0, s1 = 0, s2 = 0, m0 = 0, m1 = 0, m2 = 0, chi = 0;
    R.forEach((r, k) => {
      const x = r.t - tc, mu = r.impr * Math.exp((r.off || 0) + a + b * x);
      s0 += w[k] * mu; s1 += w[k] * mu * x; s2 += w[k] * mu * x * x;
      m0 += w[k] * w[k] * mu; m1 += w[k] * w[k] * mu * x; m2 += w[k] * w[k] * mu * x * x;
      chi += w[k] * (r.clicks - mu) * (r.clicks - mu) / Math.max(mu, 1e-9);
    });
    const det = s0 * s2 - s1 * s1;
    const nEff = sw * sw / sw2; let df = nEff - 2; // the days the weights amount to: n when every weight is 1
    let disp = df > 0 ? chi / sw * nEff / df : 1;
    const pw = (prior && prior.phiWeight) || 0; // the account's dispersion, as that many days' worth of weight
    if (pw > 0) { disp = (Math.max(0, df) * disp + pw * prior.phi) / (Math.max(0, df) + pw); df += pw; }
    const phi = Math.max(1, disp);
    const share = disp > 1 ? 1 - 1 / disp : 0;
    const widen = 1 + share * ((1 + drift) / (1 - drift) - 1);
    const v = det > 0 ? Math.max(0, (s1 * s1 * m0 - 2 * s1 * s0 * m1 + s0 * s0 * m2) / (det * det)) : Infinity; // J^-1 M J^-1: s0 / det when every weight is 1
    const se = det > 0 ? Math.sqrt(v * phi * widen) : Infinity;
    return { a, b, se, tc, phi, n, df: Math.max(1, df) };
  }

  // How far the account's swings carry over into the next day: the lag-one correlation of each fitted ad's Pearson residuals,
  // pooled against their variance above Poisson, between 0 and 0.8; a fitted level and slope pull it down by about 2/n, added back.
  function drift(ads) {
    let cov = 0, excess = 0;
    for (const ad of ads) {
      if (!ad.fit) continue;
      const f = ad.fit, n = ad.win.length;
      let ss = 0, cc = 0, prev = null;
      for (const r of ad.win) {
        const mu = r.impr * Math.exp(r.off + f.a + f.b * (r.t - f.tc)), e = (r.clicks - mu) / Math.sqrt(Math.max(mu, 1e-9));
        ss += e * e; if (prev !== null) cc += e * prev; prev = e;
      }
      cov += cc + 2 / n * ss; excess += Math.max(0, ss - n);
    }
    return excess > 0 ? Math.max(0, Math.min(0.8, cov / excess)) : 0;
  }

  // Each fitted ad against the rest of the account, day by day: its rate over the others' that same day (leaving itself out,
  // no other ad weighing more than the median ad's events), fitted as its own trend is. A season or shared swing cancels; its own wear does not.
  function againstAccount(mature, drift) {
    if (mature.length < 3) return;
    const events = new Map(mature.map(a => [a, sum(a.win, 'clicks')]));
    const sorted = [...events.values()].sort((p, q) => p - q), median = sorted[Math.floor(sorted.length / 2)];
    const byDay = new Map();
    for (const a of mature) {
      const rate = events.get(a) / sum(a.win, 'impr'), scale = Math.min(1, median / events.get(a));
      for (const r of a.win) { if (!byDay.has(r.d)) byDay.set(r.d, []); byDay.get(r.d).push([a, scale * r.clicks, scale * r.impr * rate]); }
    }
    for (const a of mature) {
      let others = 0;
      const rows = a.win.map(r => {
        let y = 0, e = 0, k = 0;
        for (const [o, yo, eo] of byDay.get(r.d)) if (o !== a) { y += yo; e += eo; k++; }
        others = Math.max(others, k);
        return { t: r.t, impr: r.impr * (y + 2) / (e + 2), clicks: r.clicks }; // two events' worth either side keeps a quiet day near even
      });
      if (others < 2) continue;
      const f = fitDecay(rows, HALF_LIFE, drift);
      if (!f) continue;
      a.rel = f.b; a.relWeek = Math.exp(7 * f.b) - 1;
      a.pFaster = tCdf(-f.b / f.se, f.df);
      a.acctWeek = Math.exp(7 * (a.fit.b - f.b)) - 1;
    }
  }

  // The account's weekday cycle, as an offset on every ad's log click rate by weekday (day number mod 7): each day's departure
  // of the fitted ads from their trends (weighted by how little noise of its own each carries), averaged over the days of each
  // weekday, and drawn toward none by how much the weekdays differ beyond what those days' spread explains. Empty with fewer
  // than two ads read (one ad's own weekdays cannot be told from its noise) or fewer than two of each weekday.
  function weekdays(ads) {
    const num = new Map(), den = new Map();
    let read = 0;
    for (const ad of ads) {
      if (!ad.fit) continue;
      const f = ad.fit, r = new Map();
      for (const row of ad.win) { const mu = row.impr * Math.exp(row.off + f.a + f.b * (row.t - f.tc)); r.set(row.d, Math.log((row.clicks + 0.5) / (mu + 0.5))); }
      const n = r.size;
      if (n < 7) continue;
      const m = [...r.values()].reduce((s, x) => s + x, 0) / n;
      let v = 0; for (const x of r.values()) v += (x - m) ** 2;
      const w = 1 / Math.max(v / (n - 1), 1e-4);
      read++;
      for (const [d, x] of r) { num.set(d, (num.get(d) || 0) + w * (x - m)); den.set(d, (den.get(d) || 0) + w); }
    }
    if (read < 2) return new Map();
    const by = new Map();
    for (const [d, x] of num) { const k = d % 7; if (!by.has(k)) by.set(k, []); by.get(k).push(x / den.get(d)); }
    if (by.size < 7) return new Map();
    const mean = new Map();
    let ss = 0, df = 0;
    for (const [k, xs] of by) {
      if (xs.length < 2) return new Map();
      const m = xs.reduce((s, x) => s + x, 0) / xs.length;
      mean.set(k, m);
      for (const x of xs) ss += (x - m) ** 2;
      df += xs.length - 1;
    }
    const s2 = ss / df, grand = [...mean.values()].reduce((s, x) => s + x, 0) / 7;
    let between = 0, noise = 0;
    for (const [k, m] of mean) { between += (m - grand) ** 2; noise += s2 / by.get(k).length; }
    const tau2 = Math.max(0, between / 6 - noise / 7);
    if (tau2 <= 0) return new Map();
    const out = new Map();
    for (const [k, m] of mean) out.set(k, tau2 / (tau2 + s2 / by.get(k).length) * (m - grand));
    const c = [...out.values()].reduce((s, x) => s + x, 0) / 7;
    for (const [k, x] of out) out.set(k, x - c);
    return out;
  }

  // The swing all ads shared on each day (a weekend, a holiday, a slow day on the platform), as an offset on each ad's log
  // click rate: the other fitted ads' departures from their trends that day, each weighted by how little noise of its own it
  // carries, shrunk by how much of their swings the ads share (the average covariance of two ads' departures over the days
  // both ran, at least five). A straight-line drift in an ad's offsets is left out of them: a slide the whole account shares
  // stays in each ad's trend, for accountSlope() to weigh. No offsets when the ads share nothing or fewer than two are fitted.
  function sharedDays(ads) {
    const res = new Map();
    ads.forEach((ad, i) => {
      if (!ad.fit) return;
      const f = ad.fit, r = new Map();
      for (const row of ad.win) { const mu = row.impr * Math.exp(row.off + f.a + f.b * (row.t - f.tc)); r.set(row.d, Math.log((row.clicks + 0.5) / (mu + 0.5))); }
      res.set(i, r);
    });
    if (res.size < 2) return new Map();
    const vari = new Map();
    for (const [i, r] of res) {
      const xs = [...r.values()], m = xs.reduce((s, x) => s + x, 0) / xs.length;
      let v = 0; for (const x of xs) v += (x - m) ** 2;
      vari.set(i, v / Math.max(1, xs.length - 2));
    }
    let cs = 0, cw = 0;
    const keys = [...res.keys()];
    for (let x = 0; x < keys.length; x++) for (let y = x + 1; y < keys.length; y++) {
      const ri = res.get(keys[x]), rj = res.get(keys[y]), both = [...ri.keys()].filter(d => rj.has(d)), n = both.length;
      if (n < 5) continue;
      let mi = 0, mj = 0; for (const d of both) { mi += ri.get(d); mj += rj.get(d); } mi /= n; mj /= n;
      let c = 0; for (const d of both) c += (ri.get(d) - mi) * (rj.get(d) - mj);
      cs += c; cw += n - 1;
    }
    const shared = cw > 0 ? Math.max(0, cs / cw) : 0;
    if (shared <= 0) return new Map();
    const own = new Map(); for (const [i, v] of vari) own.set(i, Math.max(0.25 * v, v - shared, 1e-4)); // each ad's own noise beyond the shared swing
    const offs = new Map();
    for (const [i, r] of res) {
      const o = new Map();
      for (const d of r.keys()) {
        let num = 0, den = 0;
        for (const [j, rj] of res) { if (j === i || !rj.has(d)) continue; num += rj.get(d) / own.get(j); den += 1 / own.get(j); }
        o.set(d, den > 0 ? shared / (shared + 1 / den) * (num / den) : 0);
      }
      // its straight-line drift, by least squares over its days (counted from its first)
      const d0 = o.keys().next().value, n = o.size;
      let sx = 0, sy = 0, sxx = 0, sxy = 0;
      for (const [d, v] of o) { const t = d - d0; sx += t; sy += v; sxx += t * t; sxy += t * v; }
      const det = n * sxx - sx * sx, q = det > 0 ? (n * sxy - sx * sy) / det : 0, p = (sy - q * sx) / n;
      for (const [d, v] of o) o.set(d, v - p - q * (d - d0));
      offs.set(i, o);
    }
    return offs;
  }

  // The account's slope, read from every fitted ad's trend at once. Most of the time an account isn't moving: the prior is
  // 80% no change, 20% a slope around it (normal, sd 0.02 a day, on a grid of 0.001 from -0.08 to 0.04). Each ad's trend is
  // the account's plus its own: half the time none (normal about the account's, its error and 0.003 a day besides), half the
  // time some (wear up to halving in a week, four times as likely as a rise of up to 30% a week, each blurred by its error).
  // An account whose ads mostly fall together reads as falling; one ad wearing out doesn't move it. -> { b: mean, v: variance }
  function accountSlope(mature) {
    if (!mature.length) return { b: 0, v: 0 };
    const still = 0.8, sd = 0.02, tau = 0.003, lo = Math.log(0.5) / 7, hi = Math.log(1.3) / 7;
    const own = (w, s) => 0.8 * ((normCdf((0 - w) / s) - normCdf((lo - w) / s)) / -lo) + 0.2 * ((normCdf((hi - w) / s) - normCdf((0 - w) / s)) / hi);
    const lik = c => {
      let l = 0;
      for (const a of mature) {
        const b = a.fit.b, s = a.fit.se, v = s * s + tau * tau, none = Math.exp(-0.5 * (b - c) ** 2 / v) / Math.sqrt(2 * Math.PI * v);
        l += Math.log(0.5 * none + 0.5 * own(b - c, s) + 1e-300);
      }
      return l;
    };
    const l0 = lik(0), grid = [];
    let mx = l0;
    for (let c = -0.08; c <= 0.04001; c += 0.001) { const l = lik(c); grid.push([c, l]); mx = Math.max(mx, l); }
    let tot = still * Math.exp(l0 - mx), m1 = 0, m2 = 0;
    for (const [c, l] of grid) {
      const w = (1 - still) * 0.001 * Math.exp(-0.5 * c * c / (sd * sd)) / (sd * Math.sqrt(2 * Math.PI)) * Math.exp(l - mx);
      tot += w; m1 += w * c; m2 += w * c * c;
    }
    const b = m1 / tot;
    return { b, v: Math.max(0, m2 / tot - b * b) };
  }

  // One count's Poisson deviance against its expectation.
  function devianceOf(y, mu) { const m = Math.max(mu, 1e-12); return 2 * ((y > 0 ? y * Math.log(y / m) : 0) - (y - m)); }
  // One shape for shapeFit(): the rows' log click rate fitted on g(day), unweighted -> { b, v: its variance before dispersion, D: deviance, chi }
  function shapeOne(rows, g) {
    const at = rows.map(r => ({ t: g(r.tt), impr: r.impr, clicks: r.clicks, off: r.off }));
    const f = fitDecay(at);
    if (!f) return null;
    let dev = 0, chi = 0, s0 = 0, s1 = 0, s2 = 0;
    for (const r of at) {
      const x = r.t - f.tc, m = r.impr * Math.exp(r.off + f.a + f.b * x);
      dev += devianceOf(r.clicks, m); chi += (r.clicks - m) ** 2 / Math.max(m, 1e-9); s0 += m; s1 += m * x; s2 += m * x * x;
    }
    const det = s0 * s2 - s1 * s1;
    return { b: f.b, v: det > 0 ? s0 / det : Infinity, D: dev, chi };
  }
  // An ad's own slope now, averaged over the shapes wear takes (Bayesian model averaging): flat (no wear; it adds no chance
  // of falling), a straight line, flat until a day and falling after it for at least three days, and falling then easing
  // off (at 3%, 6%, 10%, 15% or 20% a day). The account's slope (slopeOff, with its variance slopeVar) is taken out first.
  // Each shape weighs its quasi-Poisson fit against a slope prior of N(0, 0.03^2) a day (Laplace), with prior weights flat 1,
  // line 4, falling-from-a-day 1 and easing 4, each split over its days or rates. The dispersion is read from the
  // best-fitting shape (a level that steps down and stays is among those read, weighing nothing) and widened by drift as
  // fitDecay() widens it. -> { b: posterior mean, se, pDown: its chance of being below 0 }
  function shapeFit(win, drift, slopeOff, slopeVar, learned) {
    slopeOff = slopeOff || 0; slopeVar = slopeVar || 0;
    const n = win.length;
    if (n < 5) return null;
    const d0 = win[0].d, dl = win[n - 1].d, dn = dl - d0;
    let y = 0, e = 0;
    const rows = win.map(r => { const off = (r.off || 0) + slopeOff * (r.d - dl); y += r.clicks; e += r.impr * Math.exp(off); return { tt: r.d - d0, impr: r.impr, clicks: r.clicks, off }; });
    if (y <= 0) return null;
    const a0 = Math.log(y / e);
    let flat = 0; for (const r of rows) flat += devianceOf(r.clicks, r.impr * Math.exp(r.off + a0));
    const models = [{ fam: 'flat', D: flat }];
    const lin = shapeOne(rows, t => t);
    if (!lin) return null;
    models.push({ fam: 'lin', cf: 1, ...lin });
    for (let k = 1; k <= dn - 3; k++) { const h = shapeOne(rows, t => Math.max(0, t - k)); if (h) models.push({ fam: 'hinge', cf: 1, ...h }); }
    for (let k = 3; k <= dn - 6; k++) { const h = shapeOne(rows, t => Math.min(t, k)); if (h) models.push({ fam: 'level', ...h }); }
    for (const kd of [0.03, 0.06, 0.1, 0.15, 0.2]) { const h = shapeOne(rows, t => (1 - Math.exp(-kd * t)) / kd); if (h) models.push({ fam: 'decel', cf: Math.exp(-kd * dn), ...h }); } // the slope now: the fitted one eased by the days since the start
    let best = null; for (const m of models) if (m.fam !== 'flat' && (best === null || m.D < best.D)) best = m;
    const pw = (learned && learned.phiWeight) || 0;
    const phi = pw > 0 ? Math.max(1, (best.chi + pw * learned.phi) / (Math.max(1, n - 3) + pw)) : Math.max(1, best.chi / Math.max(1, n - 3)), share = 1 - 1 / phi, phiW = phi * (1 + share * ((1 + drift) / (1 - drift) - 1));
    const prior = { flat: 1, lin: 4, hinge: 1, decel: 4 }, count = {};
    for (const m of models) count[m.fam] = (count[m.fam] || 0) + 1;
    const tau2 = ((learned && learned.tau) || 0.03) ** 2, lw = new Map();
    let mx = -Infinity;
    models.forEach((m, i) => {
      if (prior[m.fam] == null) return;
      let l = -m.D / (2 * phiW) + Math.log(prior[m.fam] / count[m.fam]);
      if (m.fam !== 'flat') { const v = m.v * phiW; l += -0.5 * m.b ** 2 / (v + tau2) + 0.5 * Math.log(v / (v + tau2)); }
      lw.set(i, l); mx = Math.max(mx, l);
    });
    let w = 0, mean = 0, m2 = 0, pd = 0;
    for (const [i, l] of lw) {
      const m = models[i], wi = Math.exp(l - mx);
      w += wi;
      if (m.fam === 'flat') continue;
      const v = m.v * phiW, pm = m.cf * m.b * tau2 / (tau2 + v), pv = m.cf * m.cf * v * tau2 / (tau2 + v) + slopeVar;
      mean += wi * pm; m2 += wi * (pv + pm * pm); pd += wi * tCdf((0 - pm) / Math.sqrt(pv), Math.max(1, n - 3));
    }
    mean /= w;
    return { b: mean, se: Math.sqrt(Math.max(0, m2 / w - mean * mean)), pDown: pd / w };
  }

  // An ad falls on its own when it is at least 97% sure to be falling at least 7% a week; it is wearing when today's read and yesterday's both say so.
  // opts.fall ({ chance: 0.5 to 0.999, week: -0.5 to 0 }) moves the bar, as a learner chooses it for an account.
  const OWN_FALL_CHANCE = 0.97, OWN_FALL_WEEK = -0.07;
  const fallOf = opts => {
    const f = (opts && opts.fall) || {};
    return {
      chance: typeof f.chance === 'number' && f.chance >= 0.5 && f.chance <= 0.999 ? f.chance : OWN_FALL_CHANCE,
      week: typeof f.week === 'number' && f.week >= -0.5 && f.week <= 0 ? f.week : OWN_FALL_WEEK
    };
  };
  const fallsOnItsOwn = (own, fall) => own.pDown >= fall.chance && own.week <= fall.week;
  // opts.prior: an account's own prior, as a learner sets it (tau: an own slope's spread a day; phi and phiWeight: the
  // account's dispersion and the days' worth of weight it carries in each ad's; weekday: seven log offsets by (day + 4) % 7)
  const priorOf = opts => {
    const p = (opts && opts.prior) || {};
    const num = (v, lo, hi, d) => typeof v === 'number' && v >= lo && v <= hi ? v : d;
    const weekday = [0, 0, 0, 0, 0, 0, 0];
    if (Array.isArray(p.weekday) && p.weekday.length === 7) p.weekday.forEach((v, i) => { weekday[i] = num(v, -1, 1, 0); });
    return { tau: num(p.tau, 0.005, 0.2, 0.03), phi: num(p.phi, 1, 50, 1), phiWeight: num(p.phiWeight, 0, 60, 0), weekday };
  };

  // Shared trend across ads: each ad keeps its own level, all share one slope (fixed-effects Poisson, levels profiled out).
  function fitCommon(groups) {
    const G = groups.map(g => g.filter(r => r.impr > 0)).filter(g => g.length >= 3 && g.reduce((s, r) => s + r.clicks, 0) > 0);
    if (G.length < 2) return null;
    let b = 0;
    const pass = () => {
      let score = 0, inf = 0, chi = 0, n = 0;
      for (const g of G) {
        let Y = 0, E = 0; for (const r of g) { Y += r.clicks; E += r.impr * Math.exp(b * r.x); }
        const a = Math.log(Y / E); let m0 = 0, m1 = 0, m2 = 0;
        for (const r of g) { const mu = r.impr * Math.exp(a + b * r.x); score += (r.clicks - mu) * r.x; m0 += mu; m1 += mu * r.x; m2 += mu * r.x * r.x; chi += (r.clicks - mu) * (r.clicks - mu) / Math.max(mu, 1e-9); n++; }
        inf += m2 - m1 * m1 / m0;
      }
      return { score, inf, chi, n };
    };
    let p;
    for (let it = 0; it < 60; it++) { p = pass(); if (!(p.inf > 0)) return null; const db = Math.max(-0.3, Math.min(0.3, p.score / p.inf)); b += db; if (Math.abs(db) < 1e-10) break; }
    p = pass();
    if (!(p.inf > 0)) return null;
    const df = Math.max(1, p.n - G.length - 1), phi = Math.max(1, p.chi / df);
    return { b, se: Math.sqrt(phi / p.inf), df, phi, ads: G.length };
  }

  const WINDOW = 28; // days of each ad's own most recent data the trend reads
  const HALF_LIFE = 7; // a day weighs half as much as the day a week newer
  const sum = (rs, k) => rs.reduce((s, r) => s + (r[k] || 0), 0);
  // the impression-weighted share of the account's clicks per impression at the hours these days showed (1 = its average)
  const mixOf = rs => { let w = 0, n = 0; rs.forEach(r => { if (r.mix > 0) { w += r.impr * r.mix; n += r.impr; } }); return n > 0 ? w / n : null; };
  // opts: { target: cost per sale, lead: days you need to get a new ad live, salesSettled: the last day whose sales are all in }
  // Sales reach a click's own day as they arrive, so the newest days are short of sales still to come. With salesSettled, the
  // sale rate, cost per sale and target leave out the days after it; the click-rate trend still reads every day.
  function analyze(D, opts) {
    opts = opts || {};
    const lead = isFinite(opts.lead) && opts.lead >= 0 ? Math.min(60, Math.round(opts.lead)) : 5;
    const fall = fallOf(opts), prior = priorOf(opts);
    const salesSettled = Number.isFinite(opts.salesSettled) ? opts.salesSettled : null;
    const tot = { impr: 0, clicks: 0, spend: 0, conv: 0, revenue: 0 }, sold = { impr: 0, clicks: 0, spend: 0, conv: 0, revenueUnits: 0, hasRevenue: false };
    D.ads.forEach(a => a.days.forEach(r => {
      tot.impr += r.impr; tot.clicks += r.clicks; tot.spend += r.spend || 0; tot.conv += r.conv || 0; tot.revenue += r.revenue || 0;
      if (salesSettled == null || r.d <= salesSettled) { sold.impr += r.impr; sold.clicks += r.clicks; sold.spend += r.spend || 0; sold.conv += r.conv || 0; const revenue = r.revenue || 0; const units = Math.sign(revenue) * Math.round(Math.abs(revenue) * 100000); sold.revenueUnits += units; sold.hasRevenue ||= units !== 0; }
    }));
    const pooledCvr = D.hasConv && sold.clicks > 0 ? sold.conv / sold.clicks : null;
    // events that are the sales (opts.events 'sales'): the rate is the sale rate, and it is what is pulled toward the account's
    const pooledRate = opts.events === 'sales' && D.hasConv && sold.impr > 0 && sold.clicks > 0 ? sold.clicks / sold.impr : null;
    const avgCpa = D.hasConv && D.hasSpend && sold.conv > 0 && sold.spend > 0 ? sold.spend / sold.conv : null;
    const userTarget = isFinite(opts.target) && opts.target > 0;
    // without a target of your own: what a sale brings in, the cost per sale past which an ad loses money; with no revenue,
    // 20% above your average cost per sale, so an ad that is merely average isn't 'over target'
    const revenuePerSale = D.hasConv && sold.conv > 0 && sold.hasRevenue ? sold.revenueUnits / 100000 / sold.conv : null;
    const targetBasis = !(D.hasConv && D.hasSpend) ? null : userTarget ? 'yours' : revenuePerSale > 0 ? 'break_even' : sold.hasRevenue && sold.revenueUnits <= 0 ? 'nonpositive_revenue' : !sold.hasRevenue && avgCpa != null ? 'above_average' : null;
    const target = targetBasis === 'yours' ? opts.target : targetBasis === 'break_even' ? revenuePerSale : targetBasis === 'above_average' ? avgCpa * 1.2 : null;
    // the window split where two flat levels fit it best (each at least 3 days, the days' shared offsets taken out), when the
    // later level is surely (95%) at most half the earlier one and the launch rate: a decay fitted through a step reads the
    // flat level after it as no trend, so the worse the drop, the less it would be flagged
    const stepDown = (win, launchCtr, slope = 0, slopeVar = 0, slopeFrom = 0) => {
      const n = win.length, S = 3;
      if (n < 2 * S) return null;
      const e = win.map(r => r.clicks), x = win.map(r => r.impr * Math.exp((r.off || 0) + slope * (r.d - win[0].d)));
      const pe = [0], px = [0], pi = [0];
      win.forEach((r, k) => { pe.push(pe[k] + e[k]); px.push(px[k] + x[k]); pi.push(pi[k] + r.impr); });
      const ll = (ev, ex) => ev > 0 ? ev * Math.log(ev / ex) : 0;
      let best = null, bestLl = -Infinity;
      for (let k = S; k <= n - S; k++) {
        const eb = pe[k], xb = px[k], ea = pe[n] - eb, xa = px[n] - xb;
        if (!(xb > 0 && xa > 0)) continue;
        const l = ll(eb, xb) + ll(ea, xa);
        if (l > bestLl) { bestLl = l; best = k; }
      }
      if (best == null || !(pe[best] > 0)) return null;
      const eb = pe[best], xb = px[best], ea = pe[n] - eb, xa = px[n] - xb;
      let chi = 0;
      e.forEach((ev, k) => { const mu = x[k] * (k < best ? eb / xb : ea / xa); if (mu > 0) chi += (ev - mu) ** 2 / mu; });
      const phi = Math.max(1, chi / (n - 2));
      let dAfter = 0, dBefore = 0;
      win.forEach((r, k) => { if (k < best) dBefore += r.d / best; else dAfter += r.d / (n - best); });
      const ratio = ((ea + 0.5) / xa) / ((eb + 0.5) / xb), se = Math.sqrt(phi * (1 / (ea + 0.5) + 1 / (eb + 0.5)) + slopeVar * (dAfter - dBefore) ** 2);
      if (!(Math.log(ratio) + 1.6449 * se <= Math.log(0.5))) return null;
      const after = ea / (pi[n] - pi[best]);
      if (launchCtr != null && !(after <= 0.5 * launchCtr * Math.exp(slope * (dAfter - slopeFrom)))) return null;
      return { drop: 1 - (ea / xa) / (eb / xb), day: win[best].d };
    };
    // how far the last 7 days fell from the first 3 days the ad ran, when surely (95%) to half or less: a fall from a launch
    // before the window, or one no single step inside it describes
    const launchFall = (early, recent, phi, shift = 0, shiftVar = 0) => {
      if (!early.length || !recent.length || recent[0].d <= early[early.length - 1].d) return null;
      const el = sum(early, 'clicks'), nl = sum(early, 'impr'), er = sum(recent, 'clicks'), nr = sum(recent, 'impr');
      if (!(el > 0 && nl > 0 && nr > 0)) return null;
      const ratio = ((er + 0.5) / nr) / ((el + 0.5) / nl) * Math.exp(-shift), se = Math.sqrt(Math.max(1, phi) * (1 / (er + 0.5) + 1 / (el + 0.5)) + shiftVar);
      if (!(Math.log(ratio) + 1.6449 * se <= Math.log(0.5))) return null;
      return 1 - (er / nr) / (el / nl) * Math.exp(-shift);
    };
    // a step down or a fall from launch read on the ad's own rate: the account's slope (and its variance) taken out over the
    // trend window it was measured on, never stretched back to a launch before it, so an account sliding as a whole does not
    // read as each of its ads worn out
    const wornOnItsOwn = (o, account) => {
      const early = o.days.slice(0, 3), recent = o.win.slice(-7), day = rows => rows.reduce((s, r) => s + r.d, 0) / Math.max(1, rows.length);
      const from = Math.max(day(early), o.win[0].d); // the account's slope is only known over the window
      o.stepDrop = null; o.stepDay = null; o.launchFell = null;
      const step = stepDown(o.win, o.launchCtr, account.b, account.v, from);
      if (step) { o.stepDrop = step.drop; o.stepDay = step.day; return; }
      const gap = day(recent) - from;
      o.launchFell = launchFall(early, recent, o.fit.phi, account.b * gap, account.v * gap * gap);
    };
    const readAd = (D, ad, drift, off, settledSales) => {
      const act = ad.days.filter(r => r.impr > 0).map(r => ({ ...r }));
      const t0 = act.length ? act[0].d : 0;
      act.forEach(r => { r.t = r.d - t0; r.x = r.d - D.first; });
      const last = act.length ? act[act.length - 1].d : null;
      const win = act.filter(r => r.d > last - WINDOW), r7 = act.filter(r => r.d > D.last - 7); // the report's last 7 days, not the ad's
      // the hours it showed at: each day against the mix of its last week, so a move to hours that click less is not wear
      const mixed = win.length > 0 && win.every(r => r.mix > 0), mixNow = mixed ? mixOf(r7) : null;
      win.forEach(r => { r.known = prior.weekday[(r.d + 4) % 7]; r.hour = mixNow != null ? Math.log(r.mix / mixNow) : 0; r.off = (off.has(r.d) ? off.get(r.d) : 0) + r.hour + r.known; });
      const mixThen = mixNow != null ? mixOf(win.filter(r => r.d < win[0].d + 7)) : null;
      // the days whose sales are all in, and their last week: what the sale rate and cost per sale read
      const sale = settledSales == null ? act : act.filter(r => r.d <= settledSales);
      const saleEnd = settledSales == null ? D.last : Math.min(settledSales, D.last), s7 = sale.filter(r => r.d > saleEnd - 7);
      const o = {
        name: ad.name, days: act, win, first: act.length ? t0 : null, last, launched: act.length > 0 && t0 > D.first, ageDays: act.length ? last - t0 + 1 : 0, activeDays: act.length,
        stopped: last != null && last < D.last - 2,
        impr: sum(act, 'impr'), clicks: sum(act, 'clicks'), spend: sum(act, 'spend'), conv: sum(act, 'conv'),
        spend7: sum(r7, 'spend'), impr7: sum(r7, 'impr'), clicks7: sum(r7, 'clicks'), conv7: sum(r7, 'conv'),
        mixChange: mixNow != null && mixThen != null ? mixNow / mixThen - 1 : null, overSure: false
      };
      const early = act.slice(0, 3), eI = sum(early, 'impr');
      o.launchCtr = eI > 0 ? sum(early, 'clicks') / eI : null;
      o.ctr7 = o.impr7 > 0 ? o.clicks7 / o.impr7 : null;
      o.cpm7 = D.hasSpend && o.impr7 > 0 ? o.spend7 / o.impr7 * 1000 : null;
      o.cpa7 = D.hasSpend && D.hasConv && sum(s7, 'conv') > 0 ? sum(s7, 'spend') / sum(s7, 'conv') : null;
      const fr = act.filter(r => isFinite(r.freq) && r.freq > 0);
      o.freqNow = fr.length ? fr.slice(-3).reduce((s, r) => s + r.freq, 0) / Math.min(3, fr.length) : null;
      o.freqStart = fr.length ? fr.slice(0, 3).reduce((s, r) => s + r.freq, 0) / Math.min(3, fr.length) : null;
      o.freqUp = o.freqNow != null && o.freqStart != null && o.freqNow > o.freqStart * 1.25 && o.freqNow >= 1.5;
      if (!act.length) { o.status = 'thin'; o.why = 'No impressions'; return o; }
      if (o.stopped) { o.status = 'off'; o.why = 'Stopped before the export ends'; return o; }
      const wClicks = sum(win, 'clicks'), wImpr = sum(win, 'impr');
      if (win.length < 5 || wClicks < 30 || wImpr < 2000) { o.status = 'thin'; o.why = win.length < 5 ? `Only ${win.length} day${win.length === 1 ? '' : 's'} running` : `Only ${Math.round(wClicks)} clicks in the last ${WINDOW} days`; return o; }
      // one day holding most of the clicks at five times the rest's rate reads as growth or collapse: not judged
      const peak = win.reduce((p, r) => (p == null || r.clicks > p.clicks ? r : p), null);
      if (peak && peak.clicks > 0.5 * wClicks && !(wClicks - peak.clicks > 0 && wImpr - peak.impr > 0 && peak.clicks / peak.impr < 5 * (wClicks - peak.clicks) / (wImpr - peak.impr))) { o.status = 'thin'; o.why = `One day holds ${Math.round(peak.clicks)} of its ${Math.round(wClicks)} clicks in the last ${WINDOW} days: too uneven to read a trend`; return o; }
      const f = fitDecay(win, HALF_LIFE, drift, prior);
      if (!f) { o.status = 'thin'; o.why = 'No clicks to read'; return o; }
      o.fit = f;
      const tl = win[win.length - 1].t;
      o.ctrAt = t => Math.exp(f.a + f.b * (t - f.tc));
      o.ctrNow = o.ctrAt(tl);
      o.ctrFrom = o.ctrAt(win[0].t); // fitted click rate at the start of the window
      if (o.ctrNow > 10 * o.ctrFrom || Math.exp(7 * f.b) > 10) { delete o.fit; delete o.ctrAt; delete o.ctrNow; delete o.ctrFrom; o.status = 'thin'; o.why = 'Its click rate climbs more than tenfold: a new start or a few uneven days, not a trend to read yet'; return o; } // a step extrapolated, not a trend
      // the whole click rate's trend, the account's movement in it: what the cost per sale follows, so the crossing is read from it
      o.rateWeek = Math.exp(7 * f.b) - 1;
      o.ratePDown = tCdf(-f.b / f.se, f.df);
      o.falling = o.ratePDown >= 0.9 && o.rateWeek <= -0.05;
      o.drop = o.launchCtr ? 1 - o.ctrNow / o.launchCtr : null;
      const step = stepDown(win, o.launchCtr);
      o.stepDrop = step ? step.drop : null; o.stepDay = step ? step.day : null;
      o.launchFell = step ? null : launchFall(early, win.slice(-7), f.phi);
      // conversion rate per click, pulled toward the account's rate with 5 conversions' worth of weight
      o.cvr = pooledCvr ? (sum(sale, 'conv') + 5) / (sum(sale, 'clicks') + 5 / pooledCvr) : null;
      if (o.cvr != null && pooledRate != null) { const e = sum(sale, 'clicks'), x = sum(sale, 'impr'); o.cvr = e > 0 && x > 0 ? ((e + 5) / (x + 5 / pooledRate)) / (e / x) : 1; }
      o.cpaNow = o.cpm7 != null && o.cvr ? o.cpm7 / (1000 * o.ctrNow * o.cvr) : null;
      o.crossIn = null; o.crossLo = null; o.crossHi = null; o.overSure = false;
      if (o.cpaNow != null && target) {
        if (o.cpaNow >= target) {
          o.crossIn = 0;
          // surely over: even its last 7 days' sales at their high end (95%) would cost more than the target
          const sc = sum(s7, 'conv'), high = (sc + 0.5) * Math.exp(1.6449 * Math.sqrt(f.phi / (sc + 0.5)));
          o.overSure = sum(s7, 'spend') > target * high;
        }
        else if (o.falling) {
          const gap = Math.log(target / o.cpaNow), at = b => b < 0 ? gap / -b : Infinity, cap = x => x > 90 ? Infinity : Math.max(1, Math.ceil(x));
          o.crossIn = cap(at(f.b)); o.crossLo = cap(at(f.b - 1.2816 * f.se)); o.crossHi = cap(at(f.b + 1.2816 * f.se));
        }
      }
      o.crossDate = o.crossIn != null && isFinite(o.crossIn) ? last + o.crossIn : null;
      o.status = 'holding';
      return o;
    };
    // every ad read, and each fitted one judged on its own wear: the slope of its click rate now once the days all ads shared
    // and the account's slope are taken out, averaged over the shapes wear takes
    const judge = (D, settledSales) => {
      const read = (drift, offs) => D.ads.map((ad, k) => readAd(D, ad, drift, offs.get(k) || new Map(), settledSales));
      // read once to measure how far the account's swings carry over, then again with the trends' errors widened by it;
      // then both again with the days every ad shared taken out
      let drift_ = drift(read(0, new Map()));
      let ads = read(drift_, new Map());
      // the account's weekday cycle first, read over the whole window; then what each day shared beyond it
      const week = weekdays(ads), offs = new Map();
      if (week.size) {
        D.ads.forEach((ad, k) => offs.set(k, new Map(ad.days.map(r => [r.d, week.get(r.d % 7)]))));
        drift_ = drift(read(0, offs));
        ads = read(drift_, offs);
      }
      for (const [k, o] of sharedDays(ads)) {
        if (!offs.has(k)) offs.set(k, new Map());
        const m = offs.get(k);
        for (const [d, v] of o) m.set(d, (m.get(d) || 0) + v);
      }
      drift_ = drift(read(0, offs));
      ads = read(drift_, offs);
      const mature = ads.filter(a => a.fit);
      const account = accountSlope(mature);
      const stepAccount = mature.length < 2 ? { b: 0, v: 0 } : account; // one fitted ad: the account's slope is its own
      for (const a of mature) {
        const f = a.fit;
        let own = shapeFit(a.win, drift_, account.b, account.v, prior);
        if (!own) { const b = f.b - account.b, se = Math.sqrt(f.se * f.se + account.v); own = { b, se, pDown: tCdf(-b / se, f.df) }; } // no shape to average: its trend less the account's
        own.week = Math.exp(7 * own.b) - 1;
        a.own = own;
        wornOnItsOwn(a, stepAccount);
      }
      return { ads, drift: drift_, mature, account };
    };
    // the data as it stood on a day: every ad's days up to it
    const through = (D, day) => ({ ...D, ads: D.ads.map(a => ({ ...a, days: a.days.filter(r => r.d <= day) })), last: day });
    const now = judge(D, salesSettled);
    // yesterday's read: the same model on the days up to the day before the ad's newest one. An ad is wearing out only when
    // both reads find it falling on its own, so one uneven day doesn't flag it; an ad with no impressions on the newest day is
    // confirmed by the read before its own last day, not by the same days read twice.
    const lastOf = new Map();
    for (const ad of D.ads) for (const r of ad.days) if (r.impr > 0) lastOf.set(ad.name, Math.max(lastOf.has(ad.name) ? lastOf.get(ad.name) : r.d, r.d));
    const reads = new Map(), fellBefore = new Map();
    for (const a of now.mature) {
      const back = 1 + D.last - (lastOf.has(a.name) ? lastOf.get(a.name) : D.last), day = D.last - back;
      if (!reads.has(day)) {
        const fell = new Map();
        for (const b of judge(through(D, day), salesSettled == null ? null : salesSettled - back).ads) if (b.own) fell.set(b.name, fallsOnItsOwn(b.own, fall));
        reads.set(day, fell);
      }
      fellBefore.set(a.name, reads.get(day).get(a.name) || false);
    }
    const ads = now.ads, mature = now.mature, accountDrift = now.drift;
    const accountWeek = Math.exp(7 * now.account.b) - 1;
    // wearing when today's read and yesterday's both find it falling on its own, worn when it is also surely (95%) falling and
    // down 30% from launch or over the target, or when its rate stepped down to half or less and stayed there (the slope after a
    // step is flat, so it is never 'falling'); one past the target that is neither is over_target; one falling only with the
    // account is holding, and says so
    for (const o of mature) {
      const own = o.own;
      o.week = own.week; // its own change in CTR per week, beyond the account's
      o.weekLo = Math.exp(7 * (own.b - 1.2816 * own.se)) - 1; o.weekHi = Math.exp(7 * (own.b + 1.2816 * own.se)) - 1;
      o.pDown = own.pDown;
      o.pUp = 1 - o.pDown;
      o.withAccount = false;
      const fallsToday = fallsOnItsOwn(own, fall);
      o.declining = fallsToday && (fellBefore.get(o.name) || false);
      const past = o.crossIn === 0 ? '; past the target' : '';
      const withAccount = !fallsToday && o.falling && accountWeek <= -0.05; // falls as the account's ads do, not on its own
      if (o.declining && o.pDown >= 0.95 && ((o.drop != null && o.drop >= 0.3) || o.crossIn === 0)) o.status = 'worn';
      else if (o.stepDay != null) { o.status = 'worn'; o.why = `Stepped down ${Math.round(100 * o.stepDrop)}% on ${new Date(o.stepDay * DAY).toISOString().slice(0, 10)} and has stayed down${past}`; }
      else if (o.launchFell != null) { o.status = 'worn'; o.why = `Its last 7 days are ${Math.round(100 * o.launchFell)}% below its first 3 days${past}`; }
      else if (o.declining) o.status = 'wearing';
      else if (o.overSure && (fallsToday || !withAccount)) { o.status = 'over_target'; o.why = fallsToday ? 'Past the target, and falling on its own on today’s read; a second day in a row confirms it' : 'Past the target, though its click rate is not falling on its own: it costs too much, not wearing out'; }
      else if (o.pUp >= 0.9 && o.week >= 0.05) o.status = 'rising';
      else {
        o.status = 'holding';
        if (fallsToday) o.why = 'Falling on its own on today’s read; a second day in a row confirms it';
        else if (withAccount) { o.withAccount = true; o.why = `Its click rate falls with the whole account, not on its own${past}`; }
        else if (o.crossIn === 0) o.why = 'Its cost per sale now is past the target, but not surely: its last 7 days’ sales could bring it under';
      }
    }

    // the whole account's trend, to show beside the ads
    const common = fitCommon(mature.map(a => a.win));
    if (common) {
      common.week = Math.exp(7 * common.b) - 1;
      common.pDown = tCdf(-common.b / common.se, common.df);
    }
    againstAccount(mature, accountDrift);
    const tired = mature.filter(a => a.status === 'worn' || a.status === 'wearing');
    // nearly every ad falls (60% of the judged ones), and so does the account: the account, not the ads, is the likelier cause
    const allFalling = !!(mature.length >= 3 && mature.filter(a => a.falling).length / mature.length >= 0.6 && common && common.pDown >= 0.9 && common.week <= -0.05);

    // refresh queue: when the replacement should be live (cross date minus your lead time), most urgent first
    const today = D.last;
    for (const a of ads) {
      a.startBy = null;
      if (!['worn', 'over_target', 'wearing'].includes(a.status) || a.withAccount) continue;
      let by;
      if (a.status !== 'wearing' || a.crossIn === 0) by = today + 1;
      else if (a.crossDate != null) by = Math.max(today + 1, a.crossDate - lead);
      else { // no target to cross: have the new one ready before CTR falls another 20%
        const dt = a.fit.b < 0 ? Math.log(0.8) / a.fit.b : 60; by = Math.max(today + 1, Math.round(a.last + Math.min(60, dt) - lead));
      }
      a.startBy = by;
    }
    const RANK = { worn: 0, over_target: 1, wearing: 2, holding: 3, rising: 4, thin: 5, off: 6 };
    ads.sort((x, y) => RANK[x.status] - RANK[y.status] || (x.withAccount ? 1 : 0) - (y.withAccount ? 1 : 0) || (x.startBy || 1e9) - (y.startBy || 1e9) || (y.spend7 || y.impr7) - (x.spend7 || x.impr7));
    const queue = ads.filter(a => a.startBy != null);
    const out = {
      ads, queue, target, targetAuto: !userTarget && target != null, targetBasis, revenuePerSale, avgCpa, pooledCvr, tot, lead, common, allFalling, drift: accountDrift, today,
      mature: mature.length, tired: tired.length, worn: tired.filter(a => a.status === 'worn').length,
      spendTired7: tired.reduce((s, a) => s + (a.spend7 || 0), 0), spend7: ads.reduce((s, a) => s + (a.spend7 || 0), 0)
    };
    // extra spend last week for the same clicks, because tired ads' CTR is below where it started (assumes the same CPM)
    out.wearCost7 = D.hasSpend ? tired.reduce((s, a) => a.launchCtr && a.ctr7 && a.ctr7 < a.launchCtr ? s + (a.spend7 || 0) * (1 - a.ctr7 / a.launchCtr) : s, 0) : null;
    return out;
  }

  return { parse, analyze, fitDecay, fitCommon, shapeFit, parseDate, num, normCdf, tCdf, COLS, WINDOW, HALF_LIFE, DAY };
});
