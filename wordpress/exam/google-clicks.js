// Google Ads > Tools > Bulk actions > Scripts. Paste, set DAYS, run, and download the file it puts in Google Drive.
// Writes clicks.csv as FORMAT.md describes it, from click_view: Google's own record, one day per query, 90 days back.
// The query is Google's documented one; the script itself has not been run on a live account yet.
const DAYS = 90;

function main() {
  const zone = AdsApp.currentAccount().getTimeZone();
  const lines = [['gclid', 'click_date', 'campaign_id', 'campaign_name', 'ad_group_id', 'ad_id']];
  const seen = {};
  for (let back = DAYS; back >= 1; back--) {
    const day = Utilities.formatDate(new Date(Date.now() - back * 86400000), zone, 'yyyy-MM-dd');
    const rows = AdsApp.search(
      `SELECT click_view.gclid, click_view.ad_group_ad, campaign.id, campaign.name, ad_group.id, segments.date
       FROM click_view WHERE segments.date = '${day}'`);
    while (rows.hasNext()) {
      const r = rows.next();
      const gclid = r.clickView.gclid;
      if (!gclid || seen[gclid]) continue;
      seen[gclid] = true;
      // 'customers/1/adGroupAds/22~333' -> '333'
      const ad = r.clickView.adGroupAd ? String(r.clickView.adGroupAd).split(/[~\/]/).pop() : '';
      lines.push([gclid, day, r.campaign.id, r.campaign.name, r.adGroup && r.adGroup.id || '', ad]);
    }
  }
  const text = lines.map(row => row.map(cell).join(',')).join('\n') + '\n';
  const file = DriveApp.createFile('clicks-' + AdsApp.currentAccount().getCustomerId() + '.csv', text, 'text/csv');
  Logger.log(`${lines.length - 1} clicks in ${file.getUrl()}`);
}

function cell(value) {
  const text = String(value == null ? '' : value).replace(/[\r\n\t]+/g, ' ').trim();
  return /[",]/.test(text) ? '"' + text.replace(/"/g, '""') + '"' : text;
}
