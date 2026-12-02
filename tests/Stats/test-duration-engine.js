/* Test duration planner engine. Pure math, no DOM.
   Sample size for a two-proportion z-test (pooled under the null, unpooled under the alternative; Fleiss, no continuity correction),
   Bonferroni across the comparisons with the control, days rounded up to whole weeks, and the lift-vs-days trade-off. */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.DurationEngine = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  function invNorm(p) { // Acklam, same as the split test engine
    const a = [-39.69683028665376, 220.9460984245205, -275.9285104469687, 138.357751867269, -30.66479806614716, 2.506628277459239], b = [-54.47609879822406, 161.5858368580409, -155.6989798598866, 66.80131188771972, -13.28068155288572], c = [-0.007784894002430293, -0.3223964580411365, -2.400758277161838, -2.549732539343734, 4.374664141464968, 2.938163982698783], d = [0.007784695709041462, 0.3224671290700398, 2.445134137142996, 3.754408661907416];
    const pl = 0.02425;
    if (p < pl) { const q = Math.sqrt(-2 * Math.log(p)); return (((((c[0] * q + c[1]) * q + c[2]) * q + c[3]) * q + c[4]) * q + c[5]) / ((((d[0] * q + d[1]) * q + d[2]) * q + d[3]) * q + 1); }
    if (p > 1 - pl) { const q = Math.sqrt(-2 * Math.log(1 - p)); return -(((((c[0] * q + c[1]) * q + c[2]) * q + c[3]) * q + c[4]) * q + c[5]) / ((((d[0] * q + d[1]) * q + d[2]) * q + d[3]) * q + 1); }
    const q = p - 0.5, r = q * q; return (((((a[0] * r + a[1]) * r + a[2]) * r + a[3]) * r + a[4]) * r + a[5]) * q / (((((b[0] * r + b[1]) * r + b[2]) * r + b[3]) * r + b[4]) * r + 1);
  }
  function normCdf(z) { const t = 1 / (1 + 0.2316419 * Math.abs(z)), d = 0.3989422804014327 * Math.exp(-z * z / 2); const p = d * t * (0.319381530 + t * (-0.356563782 + t * (1.781477937 + t * (-1.821255978 + t * 1.330274429)))); return z > 0 ? 1 - p : p; }

  // settings -> the z values used. comparisons: each challenger against the control
  function zs(o) {
    const k = Math.max(2, Math.round(o.k || 2)), m = o.correction === 'none' ? 1 : k - 1;
    const alpha = Math.min(0.5, Math.max(1e-6, o.alpha || 0.05)), sides = o.sides === 1 ? 1 : 2, power = Math.min(0.999, Math.max(0.5, o.power || 0.8));
    return { k, m, alphaEach: alpha / m, zA: invNorm(1 - alpha / m / sides), zB: invNorm(power), sides, power, alpha };
  }
  // visitors per variant to detect a relative lift `rel` on base rate p1
  function perVariant(p1, rel, o) {
    const z = zs(o || {}), p2 = p1 * (1 + rel);
    if (!(p1 > 0 && p1 < 1) || !(p2 > 0 && p2 < 1) || rel === 0) return Infinity;
    const pb = (p1 + p2) / 2;
    const n = Math.pow(z.zA * Math.sqrt(2 * pb * (1 - pb)) + z.zB * Math.sqrt(p1 * (1 - p1) + p2 * (1 - p2)), 2) / ((p2 - p1) * (p2 - p1));
    return Math.ceil(n);
  }
  // the power you get with n per variant
  function powerAt(p1, rel, n, o) {
    const z = zs(o || {}), p2 = p1 * (1 + rel);
    if (!(p2 > 0 && p2 < 1) || !(n > 0)) return 0;
    const pb = (p1 + p2) / 2;
    return normCdf((Math.abs(p2 - p1) * Math.sqrt(n) - z.zA * Math.sqrt(2 * pb * (1 - pb))) / Math.sqrt(p1 * (1 - p1) + p2 * (1 - p2)));
  }
  // smallest relative lift (upward) detectable with n per variant; null if even the largest possible lift isn't
  function detectable(p1, n, o) {
    if (!(n > 0) || !(p1 > 0 && p1 < 1)) return null;
    const hiMax = (1 / p1 - 1) * 0.999;
    if (perVariant(p1, hiMax, o) > n) return null;
    let lo = 1e-5, hi = hiMax;
    for (let i = 0; i < 70; i++) { const mid = (lo + hi) / 2; if (perVariant(p1, mid, o) > n) lo = mid; else hi = mid; }
    return hi;
  }
  const wk = (n, pd) => Math.max(1, Math.ceil(n / pd / 7 - 1e-9));

  function plan(inp) {
    inp = inp || {};
    const problems = [];
    const k = Math.round(+inp.k || 2), base = +inp.base, mde = +inp.mde, daily = +inp.daily, cost = isFinite(+inp.cost) && +inp.cost > 0 ? +inp.cost : 0;
    if (!(daily > 0) || !isFinite(daily)) problems.push('Enter how many visitors a day reach the test, for example 4,000.');
    if (!(base > 0 && base < 1)) problems.push('Enter the baseline conversion rate as a percentage between 0 and 100, for example 3.2.');
    if (!(mde > 0) || !isFinite(mde)) problems.push('Enter the smallest lift worth finding, as a percentage, for example 10.');
    if (!(k >= 2 && k <= 10)) problems.push('Use between 2 and 10 variants, counting the control.');
    if (!problems.length && base * (1 + mde) >= 1) problems.push(`A ${Math.round(mde * 100)}% lift on a ${+(base * 100).toFixed(2)}% rate would pass 100%. Use a smaller lift.`);
    if (problems.length) return { error: true, problems };

    const o = { k, alpha: +inp.alpha || 0.05, power: +inp.power || 0.8, sides: +inp.sides === 1 ? 1 : 2, correction: inp.correction === 'none' ? 'none' : 'bonferroni' };
    const z = zs(o);
    const perDay = inp.mode === 'per' ? daily : daily / k; // visitors per variant per day
    const totalDay = perDay * k;
    const n = perVariant(base, mde, o);
    const rawDays = n / perDay;
    const weeks = wk(n, perDay);
    const days = weeks * 7;
    const visitorsNeeded = n * k, visitorsPlanned = Math.round(totalDay * days);
    const atPlan = { mde: detectable(base, perDay * days, o), power: powerAt(base, mde, perDay * days, o) };
    const status = weeks <= 4 ? 'ok' : weeks <= 8 ? 'warn' : 'bad';

    // trade-off curve: lift you can detect if you stop after d days
    const dMax = Math.min(364, Math.max(56, Math.ceil(Math.min(days, 364) * 1.5 / 7) * 7));
    const curve = [];
    for (let d = 1; d <= dMax; d++) curve.push({ d, mde: detectable(base, perDay * d, o) });

    // other ways to get an answer sooner
    const alt = {};
    alt.in2 = detectable(base, perDay * 14, o);
    alt.in4 = detectable(base, perDay * 28, o);
    alt.trafficFor4 = Math.ceil(n * k / 28);
    if (k > 2) {
      const n2 = perVariant(base, mde, Object.assign({}, o, { k: 2 })), pd2 = totalDay / 2;
      alt.two = { n: n2, rawDays: n2 / pd2, weeks: wk(n2, pd2) };
    }
    const up = +inp.upstream;
    if (up > base && up < 1 && up * (1 + mde) < 1) {
      const nu = perVariant(up, mde, o);
      alt.upstream = { rate: up, n: nu, rawDays: nu / perDay, weeks: wk(nu, perDay) };
    }
    // looser error rates: test one way only (for an improvement) if two-sided, else accept 10% false positives
    const lo = o.sides === 2 ? { sides: 1 } : o.alpha < 0.1 ? { alpha: 0.1 } : null;
    if (lo) {
      const nl = perVariant(base, mde, Object.assign({}, o, lo));
      alt.loose = { n: nl, rawDays: nl / perDay, weeks: wk(nl, perDay), oneSided: !!lo.sides };
    }

    return {
      k, base, mde, abs: base * mde, perDay, totalDay, n, rawDays, weeks, days, visitorsNeeded, visitorsPlanned,
      cost, costNeeded: visitorsNeeded * cost, costPlanned: visitorsPlanned * cost, atPlan, status, curve, alt,
      settings: { alpha: z.alpha, alphaEach: z.alphaEach, comparisons: z.m, sides: z.sides, power: z.power, correction: o.correction, zA: z.zA, zB: z.zB },
      shortRaw: rawDays < 7
    };
  }

  // ---- fill from a daily export: date, visitors (sessions, users, clicks), conversions ----
  function num(s) {
    s = String(s == null ? '' : s).trim().replace(/^"|"$/g, '');
    if (/^-+$/.test(s)) return 0;
    if (!s || /%$/.test(s)) return NaN;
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
  const MON = { jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5, jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11 };
  function parseDate(s) {
    s = String(s || '').trim().replace(/^"|"$/g, '');
    let m;
    if ((m = s.match(/^(20\d{2})(\d{2})(\d{2})$/))) return Date.UTC(+m[1], +m[2] - 1, +m[3]) / 864e5; // GA4 style 20261101
    if ((m = s.match(/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/))) return Date.UTC(+m[1], +m[2] - 1, +m[3]) / 864e5;
    if ((m = s.match(/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2,4})/))) { let y = +m[3]; if (y < 100) y += 2000; let a = +m[1], b = +m[2]; if (a > 12) [a, b] = [b, a]; return Date.UTC(y, a - 1, b) / 864e5; }
    if ((m = s.match(/^(?:[a-z]+,?\s+)?([a-z]{3})[a-z]*\.?\s+(\d{1,2}),?\s+(\d{4})/i)) && MON[m[1].toLowerCase()] != null) return Date.UTC(+m[3], MON[m[1].toLowerCase()], +m[2]) / 864e5;
    if ((m = s.match(/^(\d{1,2})\s+([a-z]{3})[a-z]*\.?,?\s+(\d{4})/i)) && MON[m[2].toLowerCase()] != null) return Date.UTC(+m[3], MON[m[2].toLowerCase()], +m[1]) / 864e5;
    return NaN;
  }
  const WEEKDAY = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  function parseExport(text) {
    const lines = String(text || '').replace(/\r/g, '').split('\n').filter(l => l.trim() && !/^#/.test(l.trim()));
    if (!lines.length) return { error: true, problems: ['Paste a daily export first: a date, the visitors and the conversions on each line.'] };
    const sample = lines.slice(0, 6).join('\n');
    const delim = sample.includes('\t') ? '\t' : sample.includes(';') ? ';' : sample.includes(',') ? ',' : null;
    const rows = lines.map(l => (delim ? splitLine(l, delim) : l.trim().split(/\s+/)).map(c => c.trim().replace(/^"|"$/g, '')));
    let hi = rows.findIndex(r => r.some(c => /[a-z]{3,}/i.test(c) && !isFinite(parseDate(c))) && r.filter(c => isFinite(num(c))).length < 2);
    if (hi > 3) hi = -1;
    const head = hi >= 0 ? rows[hi].map(c => c.toLowerCase().trim()) : null;
    const find = re => head ? head.findIndex(h => re.test(h)) : -1;
    const iD = find(/^(date|day|reporting starts|period)$|\bdate\b/);
    let iV = find(/^(sessions|users|total users|active users|visitors|unique visitors|visits|clicks|link clicks|landing page views|views)$/);
    if (iV < 0) iV = find(/session|visitor|user|visit|click|landing page view/);
    let iC = find(/^(conversions|purchases|orders|transactions|leads|sign-?ups|key events|results|trials|ecommerce purchases|conv\.?)$/);
    if (iC < 0) iC = find(/conversion(?!.*(rate|value|%))|purchase(?!.*value)|order|transaction|lead|sign-?up|key event|result(?!.*rate)|trial/);
    const used = [], skipped = [];
    for (let r = hi + 1; r < rows.length; r++) {
      const c = rows[r], line = c.join(' ');
      if (/\b(total|totals|grand total|sum|average)\b/i.test(line)) { skipped.push('totals row'); continue; }
      let date, v, cv;
      if (head && iV >= 0 && iC >= 0) { date = iD >= 0 ? parseDate(c[iD]) : NaN; v = num(c[iV]); cv = num(c[iC]); }
      else {
        const d0 = parseDate(c[0]); const nums = (isFinite(d0) ? c.slice(1) : c).map(num).filter(isFinite);
        if (nums.length < 2) { skipped.push('line without two numbers'); continue; }
        date = d0; v = nums[0]; cv = nums[1];
      }
      if (!isFinite(v) || !isFinite(cv) || v <= 0 || cv < 0) { skipped.push('line with no visitors'); continue; }
      if (cv > v) { skipped.push('line with more conversions than visitors'); continue; }
      used.push({ date, v, c: cv });
    }
    if (used.length < 3) return { error: true, problems: ['I need at least three days, one per line, with visitors and conversions.' + (head && (iV < 0 || iC < 0) ? ` I couldn't find a ${iV < 0 ? 'visitors (or sessions, users, clicks)' : 'conversions'} column in the header.` : '')] };
    const V = used.reduce((s, r) => s + r.v, 0), C = used.reduce((s, r) => s + r.c, 0);
    let days = used.length;
    const dated = used.every(r => isFinite(r.date));
    if (dated) days = new Set(used.map(r => r.date)).size;
    let swing = null, busiest = null, quietest = null;
    if (dated && days >= 14) {
      const by = Array.from({ length: 7 }, () => ({ s: 0, n: 0 }));
      used.forEach(r => { const w = ((Math.floor(r.date) + 4) % 7 + 7) % 7; by[w].s += r.v; by[w].n++; });
      if (by.every(b => b.n)) {
        const avg = by.map(b => b.s / b.n), mean = avg.reduce((a, b) => a + b, 0) / 7;
        const hiW = avg.indexOf(Math.max(...avg)), loW = avg.indexOf(Math.min(...avg));
        swing = (avg[hiW] - avg[loW]) / mean; busiest = WEEKDAY[hiW]; quietest = WEEKDAY[loW];
      }
    }
    const why = {}; skipped.forEach(s => why[s] = (why[s] || 0) + 1);
    return {
      rows: used.length, days, visitorsPerDay: V / days, rate: C / V, conversions: C, visitors: V, swing, busiest, quietest,
      skipped: Object.entries(why).map(([what, n]) => ({ what, n })),
      columns: head && iV >= 0 && iC >= 0 ? { visitors: rows[hi][iV], conversions: rows[hi][iC] } : null
    };
  }

  return { invNorm, normCdf, perVariant, powerAt, detectable, plan, parseExport, num };
});
