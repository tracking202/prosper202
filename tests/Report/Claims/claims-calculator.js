/* Claims calculator: add up what each ad platform claims, compare it to your own sales, and estimate each platform's de-duplicated share. Pure math, no DOM. */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.ClaimsEngine = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  function num(s, decComma) {
    s = String(s == null ? '' : s).trim().replace(/^"|"$/g, '').trim();
    if (!s || s === '--' || s === '-' || s === '—' || /^n\/?a$/i.test(s)) return NaN;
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
  const clean = h => String(h || '').toLowerCase().replace(/^﻿/, '').replace(/^"|"$/g, '').replace(/\s+/g, ' ').trim();

  // what each platform counts by default (checked against each platform's own docs, Dec 2026); null where we couldn't confirm a default
  const PLATFORMS = [
    { id: 'meta', re: /meta|facebook|instagram|\bfb\b|\big\b/i, name: 'Meta', window: '7-day click, 1-day engage-through, 1-day view', view: true },
    { id: 'google', re: /google|adwords|youtube|pmax|performance max/i, name: 'Google Ads', window: '30-day click; 3-day engaged view and 1-day view on video and display', view: true },
    { id: 'tiktok', re: /tik ?tok/i, name: 'TikTok', window: '7-day click, 1-day view', view: true },
    { id: 'linkedin', re: /linked ?in/i, name: 'LinkedIn', window: '30-day click, 7-day view', view: true },
    { id: 'microsoft', re: /microsoft|bing/i, name: 'Microsoft Ads', window: null, view: false },
    { id: 'other', re: /./, name: null, window: null, view: false }
  ];
  const platformOf = name => PLATFORMS.find(p => p.re.test(name));

  const COLS = {
    name: ['platform', 'channel', 'source', 'network', 'ad platform', 'name', 'campaign'],
    conv: ['conversions', 'claimed conversions', 'reported conversions', 'purchases', 'results', 'orders', 'sales', 'leads', 'conv.', 'signups', 'sign-ups', 'trials'],
    rev: ['revenue', 'claimed revenue', 'reported revenue', 'conv. value', 'conversion value', 'purchases conversion value', 'purchase value', 'value'],
    spend: ['spend', 'cost', 'amount spent', 'amount spent (usd)', 'total spent'],
    view: ['view-through', 'view-through conv.', 'view-through conversions', 'view-through conv', 'view through', 'view conversions', 'of which view-through', 'vtc'],
    mine: ['your count', 'your tracking', 'tracked', 'backend', 'your orders', 'store count', 'utm', 'last click', 'first party']
  };
  function mapHeader(cells) {
    const h = cells.map(clean), map = {}, used = new Set();
    for (const k of ['name', 'view', 'mine', 'rev', 'spend', 'conv']) {
      let i = -1;
      for (const n of COLS[k]) { i = h.findIndex((x, j) => x === n && !used.has(j)); if (i >= 0) break; }
      if (i < 0) for (const n of COLS[k]) { i = h.findIndex((x, j) => !used.has(j) && x.includes(n) && !/per |\/|rate|roas|cost per|cpa/.test(x)); if (i >= 0) break; }
      if (i >= 0) { map[k] = i; used.add(i); }
    }
    return map;
  }

  // text -> { rows: [{name, conv, rev, spend, view, mine}], has: {...}, problems } or { error, problems }
  function parse(text) {
    const lines = String(text || '').replace(/\r/g, '').split('\n').filter(l => l.trim());
    if (!lines.length) return { error: true, problems: ['Paste what each platform reports: one line per platform with its name and conversions, and revenue if you have it.'] };
    const delim = lines.slice(0, 3).join('\n').includes('\t') ? '\t' : (splitLine(lines[0], ';').length > splitLine(lines[0], ',').length ? ';' : ',');
    const decComma = delim === ';';
    let map = null, start = 0;
    const first = splitLine(lines[0], delim);
    if (first.some(c => /[a-z]{3,}/i.test(c)) && first.slice(1).every(c => !isFinite(num(c, decComma)))) {
      map = mapHeader(first); start = 1;
      if (map.conv == null && map.rev == null) return { error: true, problems: ['I couldn’t find a conversions or revenue column. Name the columns, for example: Platform, Conversions, Revenue, Spend.'] };
      if (map.name == null) map.name = [0, 1, 2, 3, 4].find(i => !Object.values(map).includes(i));
    }
    const rows = [], problems = []; let skipped = 0;
    for (const L of lines.slice(start)) {
      const c = splitLine(L, delim).map(x => x.trim().replace(/^"|"$/g, '').trim());
      let r;
      if (map) r = { name: c[map.name] || '', conv: map.conv != null ? num(c[map.conv], decComma) : NaN, rev: map.rev != null ? num(c[map.rev], decComma) : NaN, spend: map.spend != null ? num(c[map.spend], decComma) : NaN, view: map.view != null ? num(c[map.view], decComma) : NaN, mine: map.mine != null ? num(c[map.mine], decComma) : NaN };
      else { // no header: name, conversions, revenue, spend
        const nums = c.slice(1).map(x => num(x, decComma));
        r = { name: c[0], conv: nums[0], rev: nums[1], spend: nums[2], view: NaN, mine: NaN };
      }
      if (!r.name || /^(total|sum|grand total|all)\b/i.test(r.name)) { if (r.name) continue; skipped++; continue; }
      if (!(r.conv >= 0) && !(r.rev >= 0)) { skipped++; continue; }
      const old = rows.find(x => x.name.toLowerCase() === r.name.toLowerCase());
      if (old) { for (const k of ['conv', 'rev', 'spend', 'view', 'mine']) if (r[k] >= 0) old[k] = (old[k] >= 0 ? old[k] : 0) + r[k]; continue; }
      rows.push(r);
    }
    if (!rows.length) return { error: true, problems: ['No platform lines with numbers were found. Put one platform per line: its name, then its conversions, then revenue and spend if you have them.'] };
    if (skipped) problems.push(`${skipped} line${skipped === 1 ? ' was' : 's were'} skipped because the numbers couldn’t be read.`);
    rows.forEach(r => { r.p = platformOf(r.name); if (r.view >= 0 && r.conv >= 0 && r.view > r.conv) { r.view = r.conv; problems.push(`${r.name}: view-through was more than its conversions, so it was capped.`); } });
    const has = k => rows.some(r => r[k] >= 0);
    return { rows, has: { conv: has('conv'), rev: has('rev'), spend: has('spend'), view: has('view'), mine: has('mine') }, problems };
  }

  // ---- de-duplication without user-level data ----
  // claims c_i against a pool of N real sales. p_i = c_i / N is the share of real sales platform i says it drove.
  // Three ways the claims could overlap; each gives each platform an equal split of every sale it shares.
  // P(K = k) for K = number of other platforms claiming a sale, each independently with p_j
  function poibin(ps) { let d = [1]; for (const p of ps) { const n = new Array(d.length + 1).fill(0); d.forEach((v, k) => { n[k] += v * (1 - p); n[k + 1] += v * p; }); d = n; } return d; }
  function shares(claims, N) {
    const m = claims.length, p = claims.map(c => N > 0 ? Math.min(1, Math.max(0, c) / N) : 0);
    // independent: whether one platform claims a sale says nothing about another
    const ind = p.map((pi, i) => { const d = poibin(p.filter((_, j) => j !== i)); return N * pi * d.reduce((a, v, k) => a + v / (k + 1), 0); });
    // nested: the smaller platforms' sales are also claimed by every bigger one (the most overlap possible)
    const ord = p.map((v, i) => [v, i]).sort((a, b) => a[0] - b[0]), nest = new Array(m).fill(0);
    let prev = 0; ord.forEach(([v], k) => { const layer = N * (v - prev) / (m - k); for (let r = k; r < m; r++) nest[ord[r][1]] += layer; prev = v; });
    // spread: as little overlap as the totals allow
    const S = p.reduce((a, v) => a + v, 0), spread = p.map(v => N * (S <= 1 ? v : v / S));
    const lo = ind.map((v, i) => Math.min(v, nest[i], spread[i])), hi = ind.map((v, i) => Math.max(v, nest[i], spread[i]));
    const unclaimed = N * p.reduce((a, v) => a * (1 - v), 1);
    return { p, ind, nest, spread, lo, hi, unclaimed, capped: claims.map(c => c > N) };
  }

  // opts: { orders, revenue, other: orders from sources that aren't these platforms, otherRev, clickOnly }
  function check(P, opts) {
    opts = opts || {};
    const rows = P.rows.map(r => ({ ...r }));
    const clickOnly = !!opts.clickOnly && P.has.view;
    rows.forEach(r => { r.c = r.conv >= 0 ? Math.max(0, r.conv - (clickOnly && r.view >= 0 ? r.view : 0)) : NaN; r.revC = r.rev >= 0 ? (clickOnly && r.view >= 0 && r.conv > 0 ? r.rev * (1 - r.view / r.conv) : r.rev) : NaN; });
    const out = { rows, clickOnly, problems: [] };
    const conv = rows.filter(r => r.c >= 0), rev = rows.filter(r => r.revC >= 0);
    const orders = opts.orders > 0 ? opts.orders : null, revenue = opts.revenue > 0 ? opts.revenue : null;
    const other = opts.other > 0 ? opts.other : 0, otherRev = opts.otherRev > 0 ? opts.otherRev : (revenue && orders && other ? revenue * other / orders : 0);
    if (orders && other >= orders) out.problems.push('Sales from other sources are as many as all your sales, so there’s nothing left for the ad platforms. Check the numbers.');
    const run = (list, key, total, oth, out_) => {
      if (!total || !list.length) return null;
      const pool = Math.max(0, total - oth), claims = list.map(r => r[key]), sum = claims.reduce((a, v) => a + v, 0);
      const sh = shares(claims, pool);
      list.forEach((r, i) => { r[out_] = { est: sh.ind[i], lo: sh.lo[i], hi: sh.hi[i], ratio: sh.ind[i] > 0 ? r[key] / sh.ind[i] : null, ratioLo: sh.hi[i] > 0 ? r[key] / sh.hi[i] : null, ratioHi: sh.lo[i] > 0 ? r[key] / sh.lo[i] : null, capped: sh.capped[i] }; });
      return { total, pool, other: oth, sum, ratio: sum / total, ratioPool: pool > 0 ? sum / pool : null, unclaimed: sh.unclaimed, credited: sh.ind.reduce((a, v) => a + v, 0) };
    };
    out.conv = run(conv, 'c', orders, other, 'sc');
    out.rev = run(rev, 'revC', revenue, otherRev, 'sr');
    rows.forEach(r => {
      if (r.spend > 0) {
        if (r.c > 0) r.cpaClaim = r.spend / r.c;
        if (r.sc && r.sc.est > 0) { r.cpaReal = r.spend / r.sc.est; r.cpaRealLo = r.sc.hi > 0 ? r.spend / r.sc.hi : null; r.cpaRealHi = r.sc.lo > 0 ? r.spend / r.sc.lo : null; }
        if (r.revC >= 0) r.roasClaim = r.revC / r.spend;
        if (r.sr) { r.roasReal = r.sr.est / r.spend; r.roasRealLo = r.sr.lo / r.spend; r.roasRealHi = r.sr.hi / r.spend; }
      }
      r.viewShare = r.view >= 0 && r.conv > 0 ? r.view / r.conv : null;
    });
    const sp = rows.reduce((a, r) => a + (r.spend > 0 ? r.spend : 0), 0);
    out.spend = sp > 0 ? sp : null;
    return out;
  }

  return { parse, check, shares, poibin, num, PLATFORMS, platformOf };
});
