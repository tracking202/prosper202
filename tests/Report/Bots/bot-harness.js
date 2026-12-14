// Runs the reference scoring on click logs read from stdin as JSON
// ([{rows: [{ip, t, isp, country, place, conv, cost, campaign, keyword}], targets, cpc}])
// and prints what BotClickModelParityTest compares. t is seconds, read as UTC;
// a row's hour, when given, is the hour the engine reads.
'use strict';
const E = require('./bot-engine.js');
let input = '';
process.stdin.on('data', d => { input += d; });
process.stdin.on('end', () => {
  const cases = JSON.parse(input);
  const out = cases.map(({ rows, targets, cpc }) => {
    const R = rows.map(r => {
      const D = new Date(r.t * 1000);
      return {
        ip: r.ip, when: { day: D.toISOString().slice(0, 10), hour: r.hour == null ? D.getUTCHours() : r.hour, t: r.t * 1000 },
        ua: null, country: r.country, isp: r.isp, place: r.place, session: NaN, pages: NaN,
        conv: r.conv, cost: r.cost == null ? NaN : r.cost, campaign: r.campaign, clickid: '', keyword: r.keyword,
      };
    });
    const cols = { ip: 0, time: 1, country: 2, isp: 3, place: 4, conv: 5, campaign: 7, keyword: 8 };
    if (rows.some(r => r.cost != null)) cols.cost = 6;
    const A = E.analyse({ mode: 'log', rows: R, cols }, { targets: targets.join(','), cpc: cpc == null ? '' : String(cpc), now: 0 });
    const g = x => ({ k: x.k, n: x.n, likely: x.likely, suspect: x.suspect, cost: x.cost, bad: x.bad, conv: x.conv, sig: x.sig, country: [...x.country], isp: [...x.isp] });
    return {
      n: A.n, likely: A.likely, suspect: A.suspect, likelyCost: A.likelyCost, suspectCost: A.suspectCost, totalCost: A.totalCost,
      costKnown: A.costKnown, conv: A.conv, ips: A.ips.filter(x => x.likely + x.suspect > 0).map(g), places: A.places.filter(x => x.likely + x.suspect > 0).map(g),
      ipList: A.ipList, wild: A.wild.map(w => ({ block: w.block, addresses: w.ips })), allIps: A.ips.map(x => x.k), excludeIps: A.excludeIps, excludePlaces: A.excludePlaces,
      sigCount: A.sigCount, likelySig: A.likelySig, from: A.from, to: A.to, campaigns: A.campaigns, keywords: A.keywords,
    };
  });
  process.stdout.write(JSON.stringify(out));
});
