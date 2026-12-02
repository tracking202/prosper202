// Runs the claims calculator on the cases in argv[2] (JSON: [{rows, opts}], a row
// {name, conv, rev, spend, view} with null for "not given") and prints what
// check(), shares() and platformOf() answer, nulls where the calculator has NaN.
'use strict';
const engine = require('./claims-calculator.js');
const fin = v => (typeof v === 'number' && isFinite(v) ? v : null);
const cases = JSON.parse(process.argv[2]);
const platformId = name => { const p = engine.platformOf(name); return p && p.id !== 'other' ? p.id : null; };
const nan = v => (v === null ? NaN : v);
const out = cases.map(({ rows, opts }) => {
  const P = { rows: rows.map(r => ({ name: r.name, conv: nan(r.conv), rev: nan(r.rev), spend: nan(r.spend), view: nan(r.view) })) };
  const has = k => P.rows.some(r => r[k] >= 0);
  P.has = { conv: has('conv'), rev: has('rev'), spend: has('spend'), view: has('view') };
  const r = engine.check(P, opts);
  const share = s => (s ? { est: s.est, lo: s.lo, hi: s.hi, ratio: fin(s.ratio), ratioLo: fin(s.ratioLo), ratioHi: fin(s.ratioHi), capped: s.capped } : null);
  return {
    clickOnly: r.clickOnly,
    conv: r.conv,
    rev: r.rev,
    spend: r.spend,
    rows: r.rows.map(x => ({
      c: fin(x.c), revC: fin(x.revC), sc: share(x.sc), sr: share(x.sr),
      cpaClaim: fin(x.cpaClaim), cpaReal: fin(x.cpaReal), cpaRealLo: fin(x.cpaRealLo), cpaRealHi: fin(x.cpaRealHi),
      roasClaim: fin(x.roasClaim), roasReal: fin(x.roasReal), roasRealLo: fin(x.roasRealLo), roasRealHi: fin(x.roasRealHi),
      viewShare: x.viewShare, platform: platformId(x.name),
    })),
  };
});
process.stdout.write(JSON.stringify(out));
