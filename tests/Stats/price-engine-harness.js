// Runs the price test calculator's engine on the cases in argv[2] (JSON: [{rows, options}])
// and prints what it answers, in PriceTestAnalysis's names.
'use strict';
const engine = require('./price-test-reference-engine.js');
const cases = JSON.parse(process.argv[2]);
const out = cases.map(({ rows, options }) => {
  const r = engine.analyze(rows, options);
  if (r.error) return { problems: r.problems };
  return {
    prices: r.P.map(p => ({
      price: p.price, refund_share: p.refundShare, buyer_rate: p.cr, buyer_rate_low: p.crLo, buyer_rate_high: p.crHi,
      per_sale: p.perSale, revenue_per_visitor_seen: p.rpvSeen, revenue_per_visitor: p.rpv,
      revenue_per_visitor_low: p.rpvLo, revenue_per_visitor_high: p.rpvHi,
      chance_best: p.pBest, expected_loss: p.expLoss, loss_per_month: p.lossMonth,
      vs_previous: p.vsPrev ? { price_change: p.vsPrev.priceUp, buyer_rate_change: p.vsPrev.buyers } : null,
    })),
    verdict: { kind: r.kind, pick: r.pick },
    more: r.more === null ? null : r.more.factor === null ? { factor: null } : {
      factor: r.more.factor, more_visitors: r.more.extra, more_visitors_per_price: r.more.perPrice,
      pick: r.more.pick, more_days: r.more.days,
    },
    few_sales: r.few,
    uneven: r.uneven,
  };
});
process.stdout.write(JSON.stringify(out));
