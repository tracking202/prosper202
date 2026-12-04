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
  // Quasi-Poisson regression of clicks on day with log(impressions) as offset: log E[clicks] = log(impr) + a + b (t - tc).
  // The variance is scaled by the Pearson dispersion (phi), so day-to-day swings wider than Poisson widen the error instead of hiding.
  // halfLife: each day weighs half as much as the day halfLife days newer (sandwich variance, the degrees of freedom the weights leave).
  // drift: the account's lag-one correlation of its swings; the variance above Poisson is widened by (1 + drift) / (1 - drift).
  function fitDecay(rows, halfLife, drift) {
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
      R.forEach((r, k) => { const x = r.t - tc, mu = r.impr * Math.exp(a + b * x); s0 += w[k] * mu; s1 += w[k] * mu * x; s2 += w[k] * mu * x * x; g0 += w[k] * (r.clicks - mu); g1 += w[k] * (r.clicks - mu) * x; });
      const det = s0 * s2 - s1 * s1; if (!(det > 0)) break;
      const da = (s2 * g0 - s1 * g1) / det, db = (s0 * g1 - s1 * g0) / det;
      const k = Math.abs(db) > 0.3 ? 0.3 / Math.abs(db) : 1; // damp large steps, keeping the Newton direction
      a += da * k; b += db * k;
      if (Math.abs(da) < 1e-10 && Math.abs(db) < 1e-10) { settled = true; break; }
    }
    if (!settled) return null;
    let s0 = 0, s1 = 0, s2 = 0, m0 = 0, m1 = 0, m2 = 0, chi = 0;
    R.forEach((r, k) => {
      const x = r.t - tc, mu = r.impr * Math.exp(a + b * x);
      s0 += w[k] * mu; s1 += w[k] * mu * x; s2 += w[k] * mu * x * x;
      m0 += w[k] * w[k] * mu; m1 += w[k] * w[k] * mu * x; m2 += w[k] * w[k] * mu * x * x;
      chi += w[k] * (r.clicks - mu) * (r.clicks - mu) / Math.max(mu, 1e-9);
    });
    const det = s0 * s2 - s1 * s1;
    const nEff = sw * sw / sw2, df = nEff - 2; // the days the weights amount to: n when every weight is 1
    const disp = df > 0 ? chi / sw * nEff / df : 1;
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
        const mu = r.impr * Math.exp(f.a + f.b * (r.t - f.tc)), e = (r.clicks - mu) / Math.sqrt(Math.max(mu, 1e-9));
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
  // opts: { target: cost per sale, lead: days you need to get a new ad live }
  function analyze(D, opts) {
    opts = opts || {};
    const lead = isFinite(opts.lead) && opts.lead >= 0 ? Math.min(60, Math.round(opts.lead)) : 5;
    const tot = { impr: 0, clicks: 0, spend: 0, conv: 0 };
    D.ads.forEach(a => a.days.forEach(r => { tot.impr += r.impr; tot.clicks += r.clicks; tot.spend += r.spend || 0; tot.conv += r.conv || 0; }));
    const pooledCvr = D.hasConv && tot.clicks > 0 ? tot.conv / tot.clicks : null;
    const avgCpa = D.hasConv && D.hasSpend && tot.conv > 0 && tot.spend > 0 ? tot.spend / tot.conv : null;
    const userTarget = isFinite(opts.target) && opts.target > 0;
    // without a target of your own: 20% above your average cost per sale, so an ad that is merely average isn't 'over target'
    const target = D.hasConv && D.hasSpend ? (userTarget ? opts.target : avgCpa != null ? avgCpa * 1.2 : null) : null;
    const readAd = (ad, drift) => {
      const act = ad.days.filter(r => r.impr > 0).map(r => ({ ...r }));
      const t0 = act.length ? act[0].d : 0;
      act.forEach(r => { r.t = r.d - t0; r.x = r.d - D.first; });
      const last = act.length ? act[act.length - 1].d : null;
      const win = act.filter(r => r.d > last - WINDOW), r7 = act.filter(r => r.d > last - 7);
      const o = {
        name: ad.name, days: act, win, first: act.length ? t0 : null, last, launched: act.length > 0 && t0 > D.first, ageDays: act.length ? last - t0 + 1 : 0, activeDays: act.length,
        stopped: last != null && last < D.last - 2,
        impr: sum(act, 'impr'), clicks: sum(act, 'clicks'), spend: sum(act, 'spend'), conv: sum(act, 'conv'),
        spend7: sum(r7, 'spend'), impr7: sum(r7, 'impr'), clicks7: sum(r7, 'clicks'), conv7: sum(r7, 'conv')
      };
      const early = act.slice(0, 3), eI = sum(early, 'impr');
      o.launchCtr = eI > 0 ? sum(early, 'clicks') / eI : null;
      o.ctr7 = o.impr7 > 0 ? o.clicks7 / o.impr7 : null;
      o.cpm7 = D.hasSpend && o.impr7 > 0 ? o.spend7 / o.impr7 * 1000 : null;
      o.cpa7 = D.hasSpend && D.hasConv && o.conv7 > 0 ? o.spend7 / o.conv7 : null;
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
      const f = fitDecay(win, HALF_LIFE, drift);
      if (!f) { o.status = 'thin'; o.why = 'No clicks to read'; return o; }
      o.fit = f;
      const tl = win[win.length - 1].t;
      o.ctrAt = t => Math.exp(f.a + f.b * (t - f.tc));
      o.ctrNow = o.ctrAt(tl);
      o.ctrFrom = o.ctrAt(win[0].t); // fitted click rate at the start of the window
      if (o.ctrNow > 10 * o.ctrFrom || Math.exp(7 * f.b) > 10) { delete o.fit; delete o.ctrAt; delete o.ctrNow; delete o.ctrFrom; o.status = 'thin'; o.why = 'Its click rate climbs more than tenfold: a new start or a few uneven days, not a trend to read yet'; return o; } // a step extrapolated, not a trend
      o.week = Math.exp(7 * f.b) - 1; // change in CTR per week
      o.weekLo = Math.exp(7 * (f.b - 1.2816 * f.se)) - 1; o.weekHi = Math.exp(7 * (f.b + 1.2816 * f.se)) - 1;
      o.pDown = tCdf(-f.b / f.se, f.df);
      o.pUp = 1 - o.pDown;
      o.drop = o.launchCtr ? 1 - o.ctrNow / o.launchCtr : null;
      // conversion rate per click, pulled toward the account's rate with 5 conversions' worth of weight
      o.cvr = pooledCvr ? (o.conv + 5) / (o.clicks + 5 / pooledCvr) : null;
      o.cpaNow = o.cpm7 != null && o.cvr ? o.cpm7 / (1000 * o.ctrNow * o.cvr) : null;
      o.declining = o.pDown >= 0.9 && o.week <= -0.05;
      o.crossIn = null; o.crossLo = null; o.crossHi = null;
      if (o.cpaNow != null && target) {
        if (o.cpaNow >= target) o.crossIn = 0;
        else if (o.declining) {
          const gap = Math.log(target / o.cpaNow), at = b => b < 0 ? gap / -b : Infinity, cap = x => x > 90 ? Infinity : Math.max(1, Math.ceil(x));
          o.crossIn = cap(at(f.b)); o.crossLo = cap(at(f.b - 1.2816 * f.se)); o.crossHi = cap(at(f.b + 1.2816 * f.se));
        }
      }
      o.crossDate = o.crossIn != null && isFinite(o.crossIn) ? last + o.crossIn : null;
      if (o.declining && o.pDown >= 0.95 && ((o.drop != null && o.drop >= 0.3) || o.crossIn === 0)) o.status = 'worn';
      else if (o.declining) o.status = 'wearing';
      else if (o.pUp >= 0.9 && o.week >= 0.05) o.status = 'rising';
      else { o.status = 'holding'; if (o.crossIn === 0) o.overNotTired = true; }
      return o;
    };
    // read once to measure how far the account's swings carry over, then again with the trends' errors widened by it
    const accountDrift = drift(D.ads.map(ad => readAd(ad, 0)));
    const ads = D.ads.map(ad => readAd(ad, accountDrift));

    // the whole account's trend, so a seasonal or audience-wide slide isn't blamed on each ad
    const mature = ads.filter(a => a.fit);
    const common = fitCommon(mature.map(a => a.win));
    if (common) {
      common.week = Math.exp(7 * common.b) - 1;
      common.pDown = tCdf(-common.b / common.se, common.df);
    }
    againstAccount(mature, accountDrift);
    const tired = mature.filter(a => a.status === 'worn' || a.status === 'wearing');
    const allFalling = !!(mature.length >= 3 && tired.length / mature.length >= 0.6 && common && common.pDown >= 0.9 && common.week <= -0.05);
    // falling with the account: the rest fell at least 5% a week beside it, most of the other judged ads (60%) fell too,
    // and it is not surely (90%) falling faster than they are
    for (const a of tired) {
      const falling = mature.filter(o => o !== a && o.fit.b < 0).length;
      a.withAccount = !!(a.pFaster != null && a.acctWeek <= -0.05 && falling / (mature.length - 1) >= 0.6 && a.pFaster < 0.9);
    }

    // refresh queue: when the replacement should be live (cross date minus your lead time), most urgent first
    const today = D.last;
    for (const a of ads) {
      a.startBy = null;
      if ((a.status !== 'worn' && a.status !== 'wearing') || a.withAccount) continue;
      let by;
      if (a.status === 'worn' || a.crossIn === 0) by = today + 1;
      else if (a.crossDate != null) by = Math.max(today + 1, a.crossDate - lead);
      else { // no target to cross: have the new one ready before CTR falls another 20%
        const dt = a.fit.b < 0 ? Math.log(0.8) / a.fit.b : 60; by = Math.max(today + 1, Math.round(a.last + Math.min(60, dt) - lead));
      }
      a.startBy = by;
    }
    const RANK = { worn: 0, wearing: 1, holding: 2, rising: 3, thin: 4, off: 5 };
    ads.sort((x, y) => RANK[x.status] - RANK[y.status] || (x.withAccount ? 1 : 0) - (y.withAccount ? 1 : 0) || (x.startBy || 1e9) - (y.startBy || 1e9) || (y.spend7 || y.impr7) - (x.spend7 || x.impr7));
    const queue = ads.filter(a => a.status === 'worn' || a.status === 'wearing');
    const out = {
      ads, queue, target, targetAuto: !userTarget && target != null, avgCpa, pooledCvr, tot, lead, common, allFalling, drift: accountDrift, today,
      mature: mature.length, tired: tired.length, worn: tired.filter(a => a.status === 'worn').length,
      spendTired7: tired.reduce((s, a) => s + (a.spend7 || 0), 0), spend7: ads.reduce((s, a) => s + (a.spend7 || 0), 0)
    };
    // extra spend last week for the same clicks, because tired ads' CTR is below where it started (assumes the same CPM)
    out.wearCost7 = D.hasSpend ? tired.reduce((s, a) => a.launchCtr && a.ctr7 && a.ctr7 < a.launchCtr ? s + (a.spend7 || 0) * (1 - a.ctr7 / a.launchCtr) : s, 0) : null;
    return out;
  }

  return { parse, analyze, fitDecay, fitCommon, parseDate, num, normCdf, tCdf, COLS, WINDOW, HALF_LIFE, DAY };
});
