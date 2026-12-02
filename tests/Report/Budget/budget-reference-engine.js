/* Budget returns reference engine: fit a diminishing-returns curve per campaign and move the same budget to where the next dollar earns most. Pure math, no DOM. */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.BudgetEngine = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  // ---- reading exports ----
  const DAY = 864e5;
  const MON = { jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5, jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11 };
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
  function num(s, decComma) {
    s = String(s == null ? '' : s).trim().replace(/^"|"$/g, '').trim();
    if (!s || s === '--' || s === '-' || s === '—' || /^n\/?a$/i.test(s)) return 0;
    if (/%$/.test(s)) return NaN;
    const neg = /^\(.*\)$/.test(s) || /^-/.test(s);
    s = s.replace(/[^0-9.,]/g, '');
    if (!s) return NaN;
    if (decComma) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^\d{1,3}(\.\d{3}){2,}(,\d+)?$/.test(s) || /^\d{1,3}(\.\d{3})+,\d+$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^\d+,\d{1,2}$/.test(s)) s = s.replace(',', '.');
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

  const COLS = {
    date: ['day', 'date', 'reporting starts', 'date start', 'stat time day', 'by day', 'gregorian date', 'start date (in utc)', 'start date', 'time period'],
    camp: ['campaign', 'campaign name', 'campaign_name', 'ad set name', 'ad group name', 'ad group', 'line item', 'channel', 'name'],
    spend: ['amount spent (usd)', 'amount spent', 'cost', 'spend', 'total spent', 'total cost', 'cost (usd)'],
    conv: ['purchases', 'website purchases', 'conversions', 'conv.', 'complete payment', 'total conversions', 'leads', 'results', 'sales', 'orders', 'all conv.'],
    rev: ['conv. value', 'conversion value', 'conversions value', 'total conversion value', 'purchases conversion value', 'website purchases conversion value', 'purchase value', 'complete payment value', 'total complete payment value', 'revenue', 'all conv. value']
  };
  const LOOSE = { spend: /^(amount spent|cost|spend|total spent)( \(|$)/, rev: /(conversion value|conv\. value|revenue|purchase value)( \(|$)/, conv: /^(purchases|conversions|leads)( \(|$)/ };
  function mapHeader(cells) {
    const h = cells.map(clean), map = {}, used = new Set();
    for (const k of ['date', 'camp', 'spend', 'rev', 'conv']) {
      let i = -1;
      for (const n of COLS[k]) { i = h.findIndex((x, j) => x === n && !used.has(j)); if (i >= 0) break; }
      if (i < 0 && LOOSE[k]) i = h.findIndex((x, j) => LOOSE[k].test(x) && !/per |\/|rate|roas|cost per|cpa/.test(x) && !used.has(j));
      if (i >= 0) { map[k] = i; used.add(i); }
    }
    return map;
  }

  function parse(text) {
    const lines = String(text || '').replace(/\r/g, '').split('\n').filter(l => l.trim());
    if (!lines.length) return { error: true, problems: ['Paste a daily export with one row per campaign per day.'] };
    let hi = -1, map = null, delim = '\t', head = null;
    for (let i = 0; i < Math.min(lines.length, 25); i++) {
      const dl = delimOf(lines[i]), cells = splitLine(lines[i], dl), m = mapHeader(cells);
      if (m.spend != null && (m.conv != null || m.rev != null)) { hi = i; map = m; delim = dl; head = cells.map(c => c.trim().replace(/^"|"$/g, '')); break; }
    }
    if (!map) return { error: true, problems: ['I couldn’t find the column names. The first row should name the columns, for example: Day, Campaign, Cost, Conversions, Conv. value.'] };
    if (map.date == null) return { error: true, problems: ['There’s no date column. Export with a breakdown by day, so each campaign has one row per day.'] };
    const decComma = delim === ';';
    const rows = lines.slice(hi + 1).map(L => splitLine(L, delim).map(x => x.trim().replace(/^"|"$/g, '').trim()));
    const dayFirst = rows.some(c => { const m = String(c[map.date] || '').match(/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-]\d{2,4}/); return m && +m[1] > 12; });
    const by = new Map(); let skipped = 0, total = 0, totals = 0;
    for (const c of rows) {
      if (c.every(x => !x)) continue;
      const lead = c.filter(Boolean).slice(0, 2).join(' ');
      if (/^(total|grand total|summary|totals)\b/i.test(lead) || /^total:/i.test(c[map.date] || '') || (map.camp != null && /^total\b/i.test(c[map.camp] || ''))) { totals++; continue; }
      const d = parseDate(c[map.date], dayFirst);
      if (!isFinite(d)) { if (/^(--|)$/.test(c[map.date] || '')) { totals++; continue; } skipped++; continue; }
      const name = map.camp != null ? (c[map.camp] || '(no name)') : 'All campaigns';
      const sp = num(c[map.spend], decComma), cv = map.conv != null ? num(c[map.conv], decComma) : NaN, rv = map.rev != null ? num(c[map.rev], decComma) : NaN;
      if (!isFinite(sp) || sp < 0 || (map.conv != null && !(cv >= 0)) || (map.rev != null && !(rv >= 0))) { skipped++; continue; }
      if (!by.has(name)) by.set(name, new Map());
      const m = by.get(name), prev = m.get(d);
      if (prev) { prev.spend += sp; prev.conv += cv || 0; prev.rev += rv || 0; }
      else m.set(d, { d, spend: sp, conv: cv || 0, rev: rv || 0 });
      total++;
    }
    if (!total) return { error: true, problems: ['No rows with a date and spend were found under the header.'] };
    const camps = [...by.entries()].map(([name, m]) => ({ name, days: [...m.values()].sort((a, b) => a.d - b.d) }));
    const all = new Set(); camps.forEach(c => c.days.forEach(r => all.add(r.d)));
    if (all.size < 7) return { error: true, problems: ['This export covers fewer than 7 days. Export at least 4 weeks with a breakdown by day; the curves need days with different spend.'] };
    if (camps.length < 2) return { error: true, problems: ['Only one campaign was found. Moving budget needs at least two. Include a campaign name column, one row per campaign per day.'] };
    const problems = [];
    if (skipped) problems.push(`${skipped} row${skipped === 1 ? ' was' : 's were'} skipped because the date or numbers couldn’t be read.`);
    const sorted = [...all].sort((a, b) => a - b);
    const used = k => map[k] != null ? head[map[k]] : null;
    const hasRev = map.rev != null && camps.some(c => c.days.some(r => r.rev > 0)), hasConv = map.conv != null && camps.some(c => c.days.some(r => r.conv > 0));
    return { camps, hasRev, hasConv, first: sorted[0], last: sorted[sorted.length - 1], nDays: sorted.length, rows: total, totals, skipped, read: { date: used('date'), camp: used('camp'), spend: used('spend'), conv: used('conv'), rev: used('rev') }, problems };
  }

  // ---- the curve: outcome per day = A * spend^beta, fitted as a quasi-Poisson regression on log(spend) ----
  // A prior on beta (how fast returns fall off) keeps the curve sensible when daily spend barely moved.
  const PRIOR = { mean: 0.6, sd: 0.3 };
  // counts: a count's spread is at least Poisson's; money's floor is a share of its mean a day
  function fitCurve(pts, prior, counts) {
    counts = counts !== false;
    prior = prior || PRIOR;
    const P = pts.filter(p => p.s > 0 && p.y >= 0), n = P.length;
    if (n < 5) return null;
    const Y = P.reduce((a, p) => a + p.y, 0); if (!(Y > 0)) return null;
    const m = P.reduce((a, p) => a + Math.log(p.s), 0) / n;
    const X = P.map(p => Math.log(p.s) - m), sdx = Math.sqrt(X.reduce((a, x) => a + x * x, 0) / n);
    const ip = 1 / (prior.sd * prior.sd);
    let a = Math.log(Y / n), b = prior.mean, phi = counts ? 1 : Y / n, cov = null;
    const phiFloor = counts ? 1 : 1e-6 * Y / n;
    for (let pass = 0; pass < 3; pass++) {
      for (let it = 0; it < 80; it++) {
        let s0 = 0, s1 = 0, s2 = 0, g0 = 0, g1 = 0;
        P.forEach((p, i) => { const x = X[i], mu = Math.exp(a + b * x); s0 += mu; s1 += mu * x; s2 += mu * x * x; g0 += p.y - mu; g1 += (p.y - mu) * x; });
        const h00 = s0 / phi, h01 = s1 / phi, h11 = s2 / phi + ip, G0 = g0 / phi, G1 = g1 / phi - (b - prior.mean) * ip;
        const det = h00 * h11 - h01 * h01; if (!(det > 0)) break;
        let da = (h11 * G0 - h01 * G1) / det, db = (h00 * G1 - h01 * G0) / det;
        const k = Math.max(Math.abs(da), Math.abs(db)) > 1 ? 1 / Math.max(Math.abs(da), Math.abs(db)) : 1;
        a += da * k; b += db * k;
        if (Math.abs(da) < 1e-10 && Math.abs(db) < 1e-10) break;
      }
      let chi = 0, s0 = 0, s1 = 0, s2 = 0;
      P.forEach((p, i) => { const x = X[i], mu = Math.exp(a + b * x); chi += (p.y - mu) * (p.y - mu) / Math.max(mu, 1e-9); s0 += mu; s1 += mu * x; s2 += mu * x * x; });
      phi = Math.max(phiFloor, chi / Math.max(1, n - 2));
      const h00 = s0 / phi, h01 = s1 / phi, h11 = s2 / phi + ip, det = h00 * h11 - h01 * h01;
      cov = det > 0 ? [[h11 / det, -h01 / det], [-h01 / det, h00 / det]] : null;
    }
    if (!cov) return null;
    // share of what we know about beta that came from this campaign's own days (0 = all prior, 1 = all data)
    const own = Math.max(0, Math.min(1, 1 - cov[1][1] * ip));
    return { a, b, m, cov, phi, n, own, sdx, sMin: Math.min(...P.map(p => p.s)), sMax: Math.max(...P.map(p => p.s)) };
  }
  const BMIN = 0.05, BMAX = 0.95;
  const curveOf = (a, b, m) => { const bb = Math.min(BMAX, Math.max(BMIN, b)); return { A: Math.exp(a - bb * m), b: bb }; };
  const f = (c, s) => s > 0 ? c.A * Math.pow(s, c.b) : 0;
  const fp = (c, s) => s > 0 ? c.A * c.b * Math.pow(s, c.b - 1) : Infinity;

  // equalise marginal return: maximise sum f_i(s_i), sum s_i = B, lo_i <= s_i <= hi_i (concave, so bisection on the shared marginal return)
  function allocate(curves, lo, hi, B) {
    const n = curves.length, sLo = lo.reduce((a, x) => a + x, 0), sHi = hi.reduce((a, x) => a + x, 0);
    if (B <= sLo) return lo.slice(); if (B >= sHi) return hi.slice();
    const at = lam => curves.map((c, i) => { if (!c || c.A <= 0) return lo[i]; const s = Math.pow(lam / (c.A * c.b), 1 / (c.b - 1)); return Math.min(hi[i], Math.max(lo[i], s)); });
    let L = -60, H = 60; // log lambda
    for (let it = 0; it < 200; it++) { const mid = (L + H) / 2, tot = at(Math.exp(mid)).reduce((a, x) => a + x, 0); if (tot > B) L = mid; else H = mid; }
    const s = at(Math.exp((L + H) / 2));
    // spread any rounding left over across campaigns not at a bound
    const gap = B - s.reduce((a, x) => a + x, 0), free = s.map((x, i) => x > lo[i] + 1e-9 && x < hi[i] - 1e-9);
    const nf = free.filter(Boolean).length; if (nf) for (let i = 0; i < n; i++) if (free[i]) s[i] += gap / nf;
    return s;
  }

  function rng(seed) { let x = seed >>> 0 || 1; return () => (x = (x * 1664525 + 1013904223) >>> 0) / 4294967296; }
  function gauss(r) { return Math.sqrt(-2 * Math.log(r() || 1e-12)) * Math.cos(2 * Math.PI * r()); }
  function quant(arr, q) { const a = arr.slice().sort((x, y) => x - y); const i = (a.length - 1) * q, j = Math.floor(i); return a[j] + (a[Math.min(a.length - 1, j + 1)] - a[j]) * (i - j); }

  // opts: { goal: 'rev'|'conv', step: max change per campaign as a share (0.2), budget: total per day (default: current), recent: days for the current budget (7), draws }
  function plan(D, opts) {
    opts = opts || {};
    const goal = opts.goal === 'conv' || !D.hasRev ? 'conv' : 'rev';
    const step = isFinite(opts.step) && opts.step > 0 ? Math.min(1, opts.step) : 0.2;
    const recent = opts.recent || 7, NDRAW = opts.draws || 400;
    // Status-quo prior: before looking at the bends, assume today's split is roughly right, i.e. every campaign's next dollar
    // earns the same. Since marginal = bend x average return, that sets each campaign's expected bend to (shared marginal / its average).
    // A campaign's own days then overrule it as far as they can. Shrinking every bend toward one shared number instead would
    // push money toward whatever has the best average return (often brand or retargeting), the classic mistake.
    const pre = D.camps.map(c => {
      const last = c.days.filter(r => r.d > D.last - recent), cur = last.reduce((a, r) => a + r.spend, 0) / recent;
      const sp = c.days.reduce((a, r) => a + r.spend, 0), y = c.days.reduce((a, r) => a + (goal === 'rev' ? r.rev : r.conv), 0);
      return { cur, avg: sp > 0 && y > 0 ? y / sp : null };
    });
    const wsum = pre.reduce((a, x) => a + (x.avg ? x.cur : 0), 0);
    const inv = wsum > 0 ? pre.reduce((a, x) => a + (x.avg ? x.cur / wsum / x.avg : 0), 0) : 0;
    const mbar = inv > 0 ? PRIOR.mean / inv : null;
    const C = D.camps.map((c, ci) => {
      const cur = pre[ci].cur;
      const o = { name: c.name, days: c.days, cur, spend: c.days.reduce((a, r) => a + r.spend, 0), conv: c.days.reduce((a, r) => a + r.conv, 0), rev: c.days.reduce((a, r) => a + r.rev, 0) };
      o.y = c.days.reduce((a, r) => a + (goal === 'rev' ? r.rev : r.conv), 0);
      if (cur <= 0) { o.state = 'paused'; o.why = `No spend in the last ${recent} days`; return o; }
      const pts = c.days.filter(r => r.spend > 0).map(r => ({ s: r.spend, y: goal === 'rev' ? r.rev : r.conv }));
      if (pts.length < 7) { o.state = 'held'; o.why = `Only ${pts.length} days with spend`; return o; }
      if (!(o.y > 0)) { o.state = 'none'; o.why = goal === 'rev' ? 'No revenue in this export' : 'No conversions in this export'; return o; }
      const prior = { mean: mbar && pre[ci].avg ? Math.min(0.95, Math.max(0.1, mbar / pre[ci].avg)) : PRIOR.mean, sd: PRIOR.sd };
      const fit = fitCurve(pts, prior, goal !== 'rev');
      if (!fit) { o.state = 'held'; o.why = 'The curve couldn’t be fitted'; return o; }
      o.prior = prior.mean;
      o.fit = fit; o.curve = curveOf(fit.a, fit.b, fit.m); o.state = 'fit';
      o.avgNow = f(o.curve, cur) / cur;
      o.flat = fit.own < 0.35; // its own days say little about the bend, so it stays near "today is about right"
      o.outside = cur > fit.sMax * 1.15 || cur < fit.sMin * 0.85;
      return o;
    });
    const curTotal = C.reduce((a, c) => a + c.cur, 0);
    const B0 = isFinite(opts.budget) && opts.budget > 0 ? opts.budget : curTotal;
    const live = C.filter(c => c.cur > 0);
    const flex = c => c.state === 'fit' || c.state === 'none';
    const fixed = live.reduce((a, c) => a + (flex(c) ? 0 : c.cur), 0), curFlex = curTotal - fixed;
    const B = Math.max(fixed, B0);
    // today's budgets scaled to the new total: the baseline every change is measured from
    const scale = curFlex > 0 ? (B - fixed) / curFlex : 1;
    const base = live.map(c => flex(c) ? c.cur * scale : c.cur);
    // where it would settle with no step limit
    // (each campaign kept within half its lowest and 1.5x its highest day seen, and 0.2x to 3x of today: the curve isn't known far outside what it has seen)
    const endLo = live.map((c, i) => c.state === 'fit' ? Math.min(base[i], Math.max(base[i] * 0.2, c.fit.sMin * 0.5)) : c.state === 'none' ? 0 : base[i]);
    const endHi = live.map((c, i) => c.state === 'fit' ? Math.max(base[i], Math.min(base[i] * 3, c.fit.sMax * 1.5)) : base[i]);
    // no step, the first included, goes past what the best split may reach: the curve isn't known there
    const lo = live.map((c, i) => flex(c) ? Math.max(endLo[i], base[i] * (1 - step)) : base[i]);
    const hi = live.map((c, i) => c.state === 'fit' ? Math.min(endHi[i], base[i] * (1 + step)) : base[i]);
    const curves = live.map(c => c.curve || null);
    const nFit = live.filter(c => c.state === 'fit').length;
    const s = nFit >= 2 ? allocate(curves, lo, hi, B) : base.slice(); // with fewer than two curves there is nothing to compare
    live.forEach((c, i) => { c.base = base[i]; c.next = s[i]; if (c.fit) c.outside = [c.cur, c.base, c.next].some(x => x > c.fit.sMax * 1.15 || x < c.fit.sMin * 0.85); });
    C.forEach(c => { if (c.next == null) { c.next = 0; c.base = 0; } });
    const end = nFit >= 2 ? allocate(curves, endLo, endHi, B) : base.slice();
    live.forEach((c, i) => { c.end = end[i]; });
    const val = (cs, ss) => cs.reduce((a, c, i) => a + (c ? f(c, ss[i]) : 0), 0);
    // ---- uncertainty: redo the plan under curves drawn from each fit's error ----
    // The plan was picked as the best split under the fitted curves, so its gain judged by those same curves is flattering
    // (the winner's curse: noise that happens to favour a move looks like a real gain). Each draw below also plays the
    // same game in reverse: treat the draw as the estimate and today's fit as the truth, and see how much the draw's own
    // best split overstates its gain. The average overstatement is taken off every gain we report.
    const r = rng(opts.seed || 7), drawsS = live.map(() => []), planGains = [], optim = [];
    for (let k = 0; k < NDRAW; k++) {
      const cv = live.map(c => {
        if (!c.fit) return null;
        const [[v00, v01], [, v11]] = c.fit.cov, l00 = Math.sqrt(v00), l10 = v01 / l00, l11 = Math.sqrt(Math.max(0, v11 - l10 * l10));
        const z0 = gauss(r), z1 = gauss(r); return curveOf(c.fit.a + l00 * z0, c.fit.b + l10 * z0 + l11 * z1, c.fit.m);
      });
      const sk = nFit >= 2 ? allocate(cv, lo, hi, B) : base.slice();
      sk.forEach((x, i) => drawsS[i].push(x));
      planGains.push(val(cv, s) - val(cv, base)); // our plan, judged by a curve that might be the true one
      optim.push((val(cv, sk) - val(cv, base)) - (val(curves, sk) - val(curves, base)));
    }
    live.forEach((c, i) => { c.lo = quant(drawsS[i], 0.1); c.hi = quant(drawsS[i], 0.9); });
    const sameY = val(curves, base), nextY = val(curves, s), endY = val(curves, end);
    live.forEach(c => { if (c.curve) { c.margNow = fp(c.curve, c.base); c.margNext = fp(c.curve, c.next); c.margEnd = fp(c.curve, c.end); } });
    const fits = live.filter(c => c.curve), margs = fits.map(c => c.margNow);
    const spread = margs.length >= 2 ? Math.max(...margs) / Math.min(...margs) : 1;
    const bias = Math.max(0, optim.reduce((a, x) => a + x, 0) / NDRAW);
    for (let k = 0; k < NDRAW; k++) planGains[k] -= bias;
    const pBetter = planGains.filter(g => g > 0).length / NDRAW;
    const moved = live.reduce((a, c) => a + Math.abs(c.next - c.base), 0) / 2;
    // how many steps of this size until it settles
    let steps = 0;
    if (nFit >= 2 && endY - sameY > sameY * 0.002) {
      let cur = base.slice();
      for (; steps < 12; steps++) {
        const nx = allocate(curves, cur.map((x, i) => flex(live[i]) ? Math.max(endLo[i], x * (1 - step)) : x), cur.map((x, i) => live[i].state === 'fit' ? Math.min(endHi[i], x * (1 + step)) : x), B);
        const d = nx.reduce((a, x, i) => a + Math.abs(x - cur[i]), 0); cur = nx; if (d < B * 0.01) break;
      }
    }
    return {
      camps: C, goal, step, budget: B, curTotal, fixed, sameY, nextY, endY, gain: nextY - sameY - bias, gainRaw: nextY - sameY, bias, gainEnd: Math.max(0, endY - sameY - bias),
      gainLo: quant(planGains, 0.1), gainHi: quant(planGains, 0.9), pBetter, spread, moved, steps, fits: fits.length
    };
  }

  return { parse, plan, fitCurve, allocate, curveOf, f, fp, parseDate, num, PRIOR, DAY };
});
