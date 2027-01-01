-- What a Google Analytics 4 property answers for each purchase: the last ad click by the same browser in that
-- property, no more than 90 days before the purchase. Run once per property in BigQuery, with the daily export on.
-- Replace PROJECT and PROPERTY. Save the result as CSV and give it to export-store.php.
-- Not yet run on a real export: the function was run under Node, the query was not.
-- ad() reads an address as landings.py does: the last of a repeated name that was filled in counts. test_landings.py compares the two.
CREATE TEMP FUNCTION ad(page STRING)
RETURNS STRUCT<click_id_type STRING, click_id STRING, source STRING, medium STRING, campaign STRING, content STRING, term STRING>
LANGUAGE js AS r"""
  var v = {}, query = (String(page || '').split('#')[0].split('?')[1] || '');
  query.split('&').forEach(function (pair) {
    var at = pair.indexOf('='), name = at < 0 ? pair : pair.slice(0, at), value = at < 0 ? '' : pair.slice(at + 1);
    try { name = decodeURIComponent(name); value = decodeURIComponent(value.replace(/\+/g, ' ')).trim(); } catch (e) {}
    if (value && !/^(\{+[^{}]*\}+|__[A-Z0-9_]+__)$/.test(value)) v[name.toLowerCase()] = value;
  });
  var other = ['oppref', 'tblci', 'dicbo', 'aleid', 'yclid', 'vmcid'];
  var types = ['gclid', 'wbraid', 'gbraid', 'dclid', 'msclkid', 'ttclid', 'twclid', 'li_fat_id', 'sccid', 'rdt_cid'].concat(other, ['fbclid', 'epik']);
  var type = types.filter(function (t) { return v[t]; })[0] || '';
  var paid = /(^|[^a-z])(cpc|ppc|cpm|cpv|cpa|cpp|cpl|cpe|cpi|paid[a-z]*|ad|ads|banner|sponsored|retargeting|remarketing|display|pmax|sem)([^a-z]|$)/;
  if (!type && !(v.utm_source && paid.test((v.utm_medium || '').toLowerCase()))) return null;
  return {click_id_type: other.indexOf(type) < 0 ? type : 'other', click_id: type ? v[type] : '', source: v.utm_source || '', medium: v.utm_medium || '',
          campaign: v.utm_campaign || '', content: v.utm_content || '', term: v.utm_term || ''};
""";

WITH events AS (
  SELECT user_pseudo_id AS browser, event_timestamp AS micros, event_name,
    ad((SELECT value.string_value FROM UNNEST(event_params) WHERE key = 'page_location')) AS click,
    COALESCE(NULLIF(ecommerce.transaction_id, '(not set)'),
      (SELECT COALESCE(value.string_value, CAST(value.int_value AS STRING)) FROM UNNEST(event_params) WHERE key = 'transaction_id')) AS transaction_id,
    (SELECT value.string_value FROM UNNEST(event_params) WHERE key = 'currency') AS currency,
    (SELECT COALESCE(value.double_value, value.float_value, CAST(value.int_value AS FLOAT64), SAFE_CAST(value.string_value AS FLOAT64))
       FROM UNNEST(event_params) WHERE key = 'value') AS amount
  FROM `PROJECT.analytics_PROPERTY.events_*`
  WHERE _TABLE_SUFFIX NOT LIKE 'intraday%'
),
purchases AS (
  SELECT transaction_id, browser, micros, currency, amount
  FROM events WHERE event_name = 'purchase' AND transaction_id != ''
  QUALIFY ROW_NUMBER() OVER (PARTITION BY transaction_id ORDER BY micros) = 1
),
refunds AS (
  SELECT transaction_id, SUM(amount) AS amount FROM events WHERE event_name = 'refund' GROUP BY transaction_id
),
clicks AS (
  SELECT p.transaction_id, c.click, c.micros
  FROM purchases p JOIN events c ON c.browser = p.browser
  WHERE c.click IS NOT NULL AND c.micros <= p.micros AND c.micros >= p.micros - 90 * 24 * 3600 * 1000000
  QUALIFY ROW_NUMBER() OVER (PARTITION BY p.transaction_id ORDER BY c.micros DESC) = 1
)
SELECT p.transaction_id,
  IFNULL(c.click.click_id_type, '') AS click_id_type, IFNULL(c.click.click_id, '') AS click_id,
  IFNULL(c.click.source, '') AS source, IFNULL(c.click.medium, '') AS medium, IFNULL(c.click.campaign, '') AS campaign,
  IFNULL(c.click.content, '') AS content, IFNULL(c.click.term, '') AS term,
  IFNULL(FORMAT_TIMESTAMP('%Y-%m-%dT%H:%M:%SZ', TIMESTAMP_MICROS(c.micros)), '') AS clicked_at,
  IF(p.amount IS NULL OR p.currency IS NULL, '', p.currency) AS currency,
  IF(p.amount IS NULL OR p.currency IS NULL, '', FORMAT('%.4f', GREATEST(p.amount - IFNULL(r.amount, 0), 0))) AS net
FROM purchases p
LEFT JOIN clicks c USING (transaction_id)
LEFT JOIN refunds r USING (transaction_id)
ORDER BY p.transaction_id;
