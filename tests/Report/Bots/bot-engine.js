/* The click-log scoring in JavaScript, kept as the reference that
   BotClickModelParityTest compares BotClickModel with. Its paste parser,
   its placement-report scoring and its request text are left out, because
   Prosper202 reads its own clicks and writes its own request. Do not edit
   to make a test pass: a difference is a question for the port. */
'use strict';

function num(v) {
  if (v == null) return NaN;
  let s = String(v).trim();
  if (!s || s === '--' || s === '-' || s === '—') return 0;
  if (/^(true|yes|y)$/i.test(s)) return 1;
  if (/^(false|no|n)$/i.test(s)) return 0;
  const neg = /^\(.*\)$/.test(s) || /^-/.test(s);
  s = s.replace(/[^\d.,]/g, '');
  if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
  else if (/^\d+,\d{1,2}$/.test(s)) s = s.replace(',', '.');
  else s = s.replace(/,/g, '');
  const x = parseFloat(s);
  return isFinite(x) ? (neg ? -x : x) : NaN;
}

const BOT_UA = /bot\b|bot\/|crawl|spider|slurp|headless|phantomjs|puppeteer|playwright|selenium|webdriver|python-requests|python-urllib|aiohttp|httpx|curl\/|wget\/|go-http-client|java\/|okhttp|scrapy|libwww|node-fetch|axios\/|httpclient|lighthouse|pingdom|uptime|preview/i;
const DC = /amazon|aws|ec2|google cloud|googlecloud|gcp|microsoft azure|azure|digitalocean|digital ocean|\bovh|hetzner|linode|akamai connected|vultr|choopa|leaseweb|contabo|\bm247\b|datacamp|cloudflare|oracle cloud|alibaba|aliyun|tencent cloud|scaleway|hostinger|hostwinds|colocrossing|quadranet|psychz|zenlayer|cogent|hurricane electric|data ?cent(er|re)|hosting|\bvps\b|server|cdn77|g-core|gcore|\bproxy\b|\bvpn\b|tor exit/i;
const SIG = {
  botua: { w: 5, label: 'Bot or script user agent' },
  noua: { w: 3, label: 'No user agent' },
  dc: { w: 4, label: 'Data-centre or hosting network' },
  fast: { w: 3, label: 'Clicked again within a minute from the same IP' },
  repeat: { w: 3, label: 'Same IP clicked 3 or more times in a day' },
  sub1: { w: 3, label: 'Left in under a second' },
  sub3: { w: 1, label: 'Left in under 3 seconds' },
  noact: { w: 1, label: 'No activity on the page' },
  hour: { w: 1, label: 'Clicked between 1 and 5 AM' },
  geo: { w: 2, label: 'Outside your target countries' }
};
const verdict = s => s >= 5 ? 'likely' : s >= 3 ? 'suspect' : 'ok';
const isV4 = ip => /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.test(ip) && ip.split('.').every(x => +x <= 255);

function analyse(P, o) {
  o = o || {};
  const targets = String(o.targets || '').toUpperCase().split(/[\s,;]+/).filter(x => /^[A-Z]{2}$/.test(x));
  const cpcIn = num(o.cpc);
  const now = o.now == null ? Date.now() : o.now;
  return analyseLog(P, targets, cpcIn, now);
}

function analyseLog(P, targets, cpcIn, now) {
  const R = P.rows, notChecked = [];
  const has = { ip: P.cols.ip != null, ua: P.cols.ua != null, isp: P.cols.isp != null, session: P.cols.session != null && R.some(r => isFinite(r.session)), pages: P.cols.pages != null, time: R.some(r => r.when), country: P.cols.country != null, conv: P.cols.conv != null, cost: P.cols.cost != null && R.some(r => isFinite(r.cost) && r.cost > 0) };
  if (!has.isp) notChecked.push('Data-centre networks: add an ISP or organisation column (many log tools and IP lookups give one).');
  if (!has.session) notChecked.push('Time on site: add a session length or time on site column.');
  if (!has.ua) notChecked.push('Bot user agents: add a user agent column.');
  if (!has.time) notChecked.push('Repeat clicks and odd hours: add a time column.');
  if (!targets.length) notChecked.push('Countries: type the countries you target to flag clicks from elsewhere.');
  else if (!has.country) notChecked.push('Countries: the log has no country column.');
  if (!has.conv) notChecked.push('Conversions: with a converted column, clicks that bought are cleared.');
  // per IP per day counts and gaps
  const byIpDay = new Map(), byIp = new Map();
  R.forEach((r, i) => {
    r.i = i;
    if (!r.ip) return;
    const k = r.ip + '|' + (r.when ? r.when.day : '');
    if (!byIpDay.has(k)) byIpDay.set(k, []); byIpDay.get(k).push(r);
    if (!byIp.has(r.ip)) byIp.set(r.ip, []); byIp.get(r.ip).push(r);
  });
  for (const list of byIp.values()) {
    const t = list.filter(r => r.when).sort((a, b) => a.when.t - b.when.t);
    for (let j = 1; j < t.length; j++) if (t[j].when.t - t[j - 1].when.t < 60000) { t[j].fastRepeat = true; t[j - 1].fastRepeat = true; }
  }
  const medCost = (() => { const c = R.map(r => r.cost).filter(x => isFinite(x) && x > 0).sort((a, b) => a - b); return c.length ? c[Math.floor(c.length / 2)] : NaN; })();
  const cpc = isFinite(cpcIn) && cpcIn > 0 ? cpcIn : medCost;
  let costKnown = has.cost || (isFinite(cpcIn) && cpcIn > 0);
  for (const r of R) {
    const s = [];
    if (r.ua != null) { if (!r.ua) s.push('noua'); else if (BOT_UA.test(r.ua)) s.push('botua'); }
    if (r.isp && DC.test(r.isp)) s.push('dc');
    if (r.fastRepeat) s.push('fast');
    if (r.ip && (byIpDay.get(r.ip + '|' + (r.when ? r.when.day : '')) || []).length >= 3) s.push('repeat');
    if (isFinite(r.session)) { if (r.session < 1) s.push('sub1'); else if (r.session < 3) s.push('sub3'); }
    if (isFinite(r.pages) && r.pages === 0) s.push('noact');
    if (r.when && r.when.hour >= 1 && r.when.hour < 5) s.push('hour');
    if (targets.length && r.country && /^[A-Z]{2}$/.test(r.country) && !targets.includes(r.country)) s.push('geo');
    let score = s.reduce((a, k) => a + SIG[k].w, 0);
    if (r.conv && !s.includes('botua')) score = Math.max(0, score - 3);
    // an odd hour alone or a short visit alone is never enough
    r.sig = s; r.score = score; r.v = verdict(score);
    r.c = isFinite(r.cost) && r.cost > 0 ? r.cost : isFinite(cpc) ? cpc : 0;
  }
  const sum = (a, f) => a.reduce((x, r) => x + f(r), 0);
  const likely = R.filter(r => r.v === 'likely'), suspect = R.filter(r => r.v === 'suspect');
  // groups
  const group = key => {
    const m = new Map();
    for (const r of R) { const k = key(r); if (!k) continue; if (!m.has(k)) m.set(k, { k, n: 0, likely: 0, suspect: 0, cost: 0, bad: 0, conv: 0, sig: {}, country: new Set(), isp: new Set() }); const g = m.get(k); g.n++; g.cost += r.c; if (r.conv) g.conv++; if (r.v === 'likely') { g.likely++; g.bad += r.c; } if (r.v === 'suspect') g.suspect++; for (const s of r.sig) g.sig[s] = (g.sig[s] || 0) + 1; if (r.country) g.country.add(r.country); if (r.isp) g.isp.add(r.isp); }
    return [...m.values()].sort((a, b) => b.bad - a.bad || b.likely - a.likely || b.n - a.n);
  };
  const ips = group(r => r.ip), places = group(r => r.place);
  const excludeIps = ips.filter(g => g.likely > 0 && g.conv === 0 && g.likely >= g.n / 2).map(g => g.k);
  // collapse to /24 wildcards when 3+ flagged IPv4 share the first three octets
  const blocks = new Map();
  for (const ip of excludeIps) if (isV4(ip)) { const b = ip.split('.').slice(0, 3).join('.'); if (!blocks.has(b)) blocks.set(b, []); blocks.get(b).push(ip); }
  const wild = [...blocks.entries()].filter(([, l]) => l.length >= 3).map(([b, l]) => ({ block: b + '.*', n: l.length, ips: l }));
  const inWild = new Set(wild.flatMap(x => x.ips));
  const ipList = [...wild.map(x => x.block), ...excludeIps.filter(ip => !inWild.has(ip))];
  const excludePlaces = places.filter(g => g.n >= 5 && g.likely / g.n >= 0.5 && g.conv === 0).map(g => g.k);
  const sigCount = {}; for (const r of R) for (const s of r.sig) sigCount[s] = (sigCount[s] || 0) + 1;
  const likelySig = {}; for (const r of likely) for (const s of r.sig) likelySig[s] = (likelySig[s] || 0) + 1;
  const days = R.filter(r => r.when).map(r => r.when.t);
  const from = days.length ? new Date(Math.min(...days)).toISOString().slice(0, 10) : null, to = days.length ? new Date(Math.max(...days)).toISOString().slice(0, 10) : null;
  const oldestAge = days.length ? (now - Math.min(...days)) / 864e5 : null;
  const campaigns = [...new Set(likely.map(r => r.campaign).filter(Boolean))];
  const keywords = [...new Set(likely.map(r => r.keyword).filter(Boolean))].slice(0, 10);
  const clickIds = likely.map(r => r.clickid).filter(Boolean);
  return { mode: 'log', n: R.length, likely: likely.length, suspect: suspect.length, likelyCost: sum(likely, r => r.c), suspectCost: sum(suspect, r => r.c), totalCost: sum(R, r => r.c), costKnown, cpc, conv: R.filter(r => r.conv).length, ips, places, ipList, wild, excludeIps, excludePlaces, sigCount, likelySig, from, to, oldestAge, campaigns, keywords, clickIds, notChecked, targets, has, rows: R, SIG };
}

module.exports = { analyse, num, DC, isV4, SIG };
