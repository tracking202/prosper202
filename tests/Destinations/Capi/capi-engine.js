/* Conversion payload engine: server-side conversion payloads for Google (Data Manager API and Google Ads API), Meta Conversions API,
   TikTok Events API and LinkedIn Conversions API, plus a checker for pasted payloads. Pure logic, no DOM, no network. */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.CapiEngine = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  /* ---------------- SHA-256 (fallback when crypto.subtle isn't there; also used by tests) ---------------- */
  const K = [0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da, 0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967, 0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070, 0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2];
  function utf8(s) {
    const out = [];
    for (let i = 0; i < s.length; i++) {
      let c = s.charCodeAt(i);
      if (c >= 0xd800 && c < 0xdc00 && i + 1 < s.length) { const d = s.charCodeAt(i + 1); if (d >= 0xdc00 && d < 0xe000) { c = 0x10000 + ((c - 0xd800) << 10) + (d - 0xdc00); i++; } }
      if (c < 0x80) out.push(c);
      else if (c < 0x800) out.push(0xc0 | c >> 6, 0x80 | c & 63);
      else if (c < 0x10000) out.push(0xe0 | c >> 12, 0x80 | c >> 6 & 63, 0x80 | c & 63);
      else out.push(0xf0 | c >> 18, 0x80 | c >> 12 & 63, 0x80 | c >> 6 & 63, 0x80 | c & 63);
    }
    return out;
  }
  function sha256(str) {
    const b = utf8(String(str)), l = b.length * 8;
    b.push(0x80); while (b.length % 64 !== 56) b.push(0);
    for (let i = 7; i >= 0; i--) b.push(i >= 4 ? 0 : (l >>> (i * 8)) & 255);
    const h = [0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19], w = new Array(64);
    const r = (x, n) => (x >>> n) | (x << (32 - n));
    for (let o = 0; o < b.length; o += 64) {
      for (let i = 0; i < 16; i++) w[i] = (b[o + i * 4] << 24) | (b[o + i * 4 + 1] << 16) | (b[o + i * 4 + 2] << 8) | b[o + i * 4 + 3];
      for (let i = 16; i < 64; i++) { const s0 = r(w[i - 15], 7) ^ r(w[i - 15], 18) ^ (w[i - 15] >>> 3), s1 = r(w[i - 2], 17) ^ r(w[i - 2], 19) ^ (w[i - 2] >>> 10); w[i] = (w[i - 16] + s0 + w[i - 7] + s1) | 0; }
      let [a, bb, c, d, e, f, g, hh] = h;
      for (let i = 0; i < 64; i++) {
        const t1 = (hh + (r(e, 6) ^ r(e, 11) ^ r(e, 25)) + ((e & f) ^ (~e & g)) + K[i] + w[i]) | 0;
        const t2 = ((r(a, 2) ^ r(a, 13) ^ r(a, 22)) + ((a & bb) ^ (a & c) ^ (bb & c))) | 0;
        hh = g; g = f; f = e; e = (d + t1) | 0; d = c; c = bb; bb = a; a = (t1 + t2) | 0;
      }
      h[0] = (h[0] + a) | 0; h[1] = (h[1] + bb) | 0; h[2] = (h[2] + c) | 0; h[3] = (h[3] + d) | 0; h[4] = (h[4] + e) | 0; h[5] = (h[5] + f) | 0; h[6] = (h[6] + g) | 0; h[7] = (h[7] + hh) | 0;
    }
    return h.map(x => (x >>> 0).toString(16).padStart(8, '0')).join('');
  }
  const isHex64 = s => typeof s === 'string' && /^[0-9a-f]{64}$/.test(s);
  const isHex64i = s => typeof s === 'string' && /^[0-9a-fA-F]{64}$/.test(s);

  /* ---------------- normalising ---------------- */
  const t = s => String(s == null ? '' : s).trim();
  const N = {
    // Meta, TikTok, LinkedIn: trim and lowercase. Google: also drop dots and +tag before @ for gmail.com / googlemail.com.
    email(s, google) {
      let e = t(s).toLowerCase().replace(/\s+/g, '');
      if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(e)) return '';
      if (google) { const [u, d] = e.split('@'); if (d === 'gmail.com' || d === 'googlemail.com') e = u.split('+')[0].replace(/\./g, '') + '@' + d; }
      return e;
    },
    // returns E.164 with + ('+447700900123'), or '' if it can't be made into one
    phone(s, cc) {
      const x = t(s).replace(/\(0\)/g, '');
      if (!x) return '';
      const lead = x.replace(/[^\d+]/g, '');
      const plus = /^\+/.test(lead) || /^00/.test(lead);
      let d = x.replace(/[^\d]/g, '');
      if (/^00/.test(lead)) d = d.replace(/^00/, '');
      cc = String(cc || '').replace(/\D/g, '');
      if (!plus) {
        if (cc === '1' && d.length === 11 && d[0] === '1') { /* already has the 1 */ }
        else if (cc) d = cc + d.replace(/^0+/, '');
        else return '';
      }
      if (d.length < 8 || d.length > 15 || d[0] === '0') return '';
      return '+' + d;
    },
    // Meta: lowercase, no punctuation; keeps letters with accents
    metaName: s => t(s).toLowerCase().replace(/[^\p{L}\p{N}\s-]/gu, '').replace(/\s+/g, ' ').trim(),
    // Google: lowercase, trimmed, no prefix like Mrs. or suffix like Jr.
    googleGiven: s => t(s).toLowerCase().replace(/^(mr|mrs|ms|miss|mx|dr|prof)\.?\s+/i, '').trim(),
    googleFamily: s => t(s).toLowerCase().replace(/,?\s+(jr|sr|ii|iii|iv|phd|md)\.?$/i, '').trim(),
    country: s => { const c = t(s).toLowerCase(); return /^[a-z]{2}$/.test(c) ? c : ''; },
    metaZip(s, country) { let z = t(s).toLowerCase().replace(/[\s-]/g, ''); if ((country || '') === 'us') z = z.replace(/\D/g, '').slice(0, 5); return z; },
    googleZip(s, country) {
      const z = t(s).toUpperCase();
      if ((country || '') === 'us') { const m = z.replace(/\s/g, '').match(/^(\d{5})-?(\d{4})?$/); return m ? m[1] + (m[2] ? '-' + m[2] : '') : z.replace(/\D/g, '').slice(0, 5); }
      return z.replace(/\s+/g, ' ');
    }
  };

  const EVENTS = {
    purchase: { label: 'Purchase', meta: 'Purchase', tiktok: 'Purchase' },
    lead: { label: 'Lead', meta: 'Lead', tiktok: 'SubmitForm' },
    signup: { label: 'Sign-up', meta: 'CompleteRegistration', tiktok: 'CompleteRegistration' },
    trial: { label: 'Trial start', meta: 'StartTrial', tiktok: 'StartTrial' },
    subscribe: { label: 'Subscription', meta: 'Subscribe', tiktok: 'Subscribe' }
  };
  const WHERE = {
    website: { label: 'On the website', meta: 'website', tiktok: 'web' },
    phone: { label: 'By phone', meta: 'phone_call', tiktok: 'offline' },
    store: { label: 'In a store', meta: 'physical_store', tiktok: 'offline' },
    crm: { label: 'Later, in the CRM', meta: 'system_generated', tiktok: 'crm' }
  };
  const META_ACTION = ['email', 'website', 'app', 'phone_call', 'chat', 'physical_store', 'system_generated', 'business_messaging', 'other'];
  const TT_STANDARD = ['AddPaymentInfo', 'AddToCart', 'AddToWishlist', 'ApplicationApproval', 'CompleteRegistration', 'Contact', 'CustomizeProduct', 'Download', 'FindLocation', 'InitiateCheckout', 'Purchase', 'Schedule', 'Search', 'StartTrial', 'SubmitApplication', 'SubmitForm', 'Subscribe', 'ViewContent'];

  /* ---------------- time ---------------- */
  function parseOffset(o) { const m = /^([+-])(\d{1,2}):?(\d{2})?$/.exec(t(o) || '+00:00'); if (!m || +m[2] > 14) return NaN; return (m[1] === '-' ? -1 : 1) * (+m[2] * 60 + +(m[3] || 0)); }
  // {date:'2026-12-14', time:'15:07', offset:'-05:00'} -> epoch ms, or NaN
  function toMs(date, time, offset) {
    const d = /^(\d{4})-(\d{2})-(\d{2})$/.exec(t(date)), h = /^(\d{1,2}):(\d{2})(?::(\d{2}))?$/.exec(t(time) || '00:00'), off = parseOffset(offset);
    if (!d || !h || !isFinite(off) || +d[2] < 1 || +d[2] > 12 || +d[3] < 1 || +d[3] > 31 || +h[1] > 23 || +h[2] > 59) return NaN;
    const ms = Date.UTC(+d[1], +d[2] - 1, +d[3], +h[1], +h[2], +(h[3] || 0));
    if (new Date(ms).getUTCDate() !== +d[3]) return NaN;
    return ms - off * 60000;
  }
  const pad = n => String(n).padStart(2, '0');
  function offStr(min) { const s = min < 0 ? '-' : '+', a = Math.abs(min); return s + pad(Math.floor(a / 60)) + ':' + pad(a % 60); }
  // wall time at that offset: '2026-12-14T15:07:00-05:00' (RFC 3339) or '2026-12-14 15:07:00-05:00' (Google Ads API)
  function wall(ms, offMin, sep) { const d = new Date(ms + offMin * 60000); return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()) + sep + pad(d.getUTCHours()) + ':' + pad(d.getUTCMinutes()) + ':' + pad(d.getUTCSeconds()) + offStr(offMin); }
  const money = v => { if (v == null || t(v) === '') return null; const x = typeof v === 'number' ? v : parseFloat(String(v).replace(/[^\d.\-]/g, '')); return isFinite(x) && /\d/.test(String(v)) ? Math.round(x * 100) / 100 : NaN; };

  /* ---------------- build ---------------- */
  // I: the form. H: string -> sha256 hex. now: epoch ms.
  function build(I, H, now) {
    H = H || sha256; now = now == null ? Date.now() : now;
    const ev = EVENTS[I.event] || EVENTS.purchase, where = WHERE[I.where] || WHERE.website, web = (I.where || 'website') === 'website';
    const problems = [], warn = [];
    const ms = toMs(I.date, I.time, I.offset), offMin = parseOffset(I.offset);
    if (!isFinite(ms)) problems.push('The event time isn’t a real date and time. Use a date like 2026-12-14, a time like 15:07 and an offset like -05:00.');
    const ageDays = isFinite(ms) ? (now - ms) / 864e5 : 0;
    if (isFinite(ms) && ms > now + 5 * 60000) warn.push('The event time is in the future. Platforms reject or ignore events dated after they arrive.');
    let value = money(I.value);
    const currency = t(I.currency).toUpperCase();
    if (value !== null && !isFinite(value)) { problems.push('The value isn’t a number. Type it like 129.90, with no currency sign.'); value = null; }
    if (value != null && !/^[A-Z]{3}$/.test(currency)) problems.push('Add a three-letter currency code such as USD or EUR. A value without a currency is dropped or misread.');
    const orderId = t(I.orderId), eventId = t(I.eventId) || orderId;
    const country = N.country(I.country);
    if (t(I.country) && !country) warn.push('The country should be a two-letter code such as US or GB, so it was left out.');
    const emG = N.email(I.email, true), em = N.email(I.email, false);
    if (t(I.email) && !em) warn.push('The email doesn’t look like an email address, so it was left out.');
    const phE = N.phone(I.phone, I.cc);
    if (t(I.phone) && !phE) warn.push('The phone number couldn’t be put in international format. Start it with + and the country code, or fill in the country calling code.');
    const fnM = N.metaName(I.first), lnM = N.metaName(I.last), gGiven = N.googleGiven(I.first), gFamily = N.googleFamily(I.last);
    const zipM = N.metaZip(I.zip, country), zipG = N.googleZip(I.zip, country);
    const ext = t(I.externalId), ip = t(I.ip), ua = t(I.ua), url = t(I.url);
    const gclid = t(I.gclid), gbraid = t(I.gbraid), wbraid = t(I.wbraid), fbclid = t(I.fbclid), fbp = t(I.fbp), ttclid = t(I.ttclid), ttp = t(I.ttp), lifat = t(I.lifat);
    const clickMs = t(I.clickDate) ? toMs(I.clickDate, I.clickTime || '00:00', I.offset) : NaN;
    let fbc = t(I.fbc), fbcBuilt = false;
    if (!fbc && fbclid) { fbc = 'fb.1.' + Math.round(isFinite(clickMs) ? clickMs : isFinite(ms) ? ms : now) + '.' + fbclid; fbcBuilt = true; }

    const out = { problems, warn, ageDays, eventId, platforms: {} };
    const field = (f, given, sent, how, hashed) => ({ f, given: t(given), sent, how, hashed: !!hashed });

    /* ---- Meta ---- */
    if (I.meta) {
      const ud = {}, F = [], notes = [];
      if (em) { ud.em = [H(em)]; F.push(field('user_data.em', I.email, em, 'Trimmed and lowercased, then SHA-256', true)); }
      if (phE) { const d = phE.slice(1); ud.ph = [H(d)]; F.push(field('user_data.ph', I.phone, d, 'Digits only with the country code; no +, symbols or leading zeros. Then SHA-256', true)); }
      if (fnM) { ud.fn = [H(fnM)]; F.push(field('user_data.fn', I.first, fnM, 'Lowercase, no punctuation, then SHA-256', true)); }
      if (lnM) { ud.ln = [H(lnM)]; F.push(field('user_data.ln', I.last, lnM, 'Lowercase, no punctuation, then SHA-256', true)); }
      if (zipM) { ud.zp = [H(zipM)]; F.push(field('user_data.zp', I.zip, zipM, country === 'us' ? 'US: the first 5 digits, then SHA-256' : 'Lowercase, no spaces or dashes, then SHA-256', true)); }
      if (country) { ud.country = [H(country)]; F.push(field('user_data.country', I.country, country, 'Two-letter code in lowercase, then SHA-256. Meta asks for it even if all your customers are in one country', true)); }
      if (ext) { ud.external_id = [H(ext)]; F.push(field('user_data.external_id', ext, ext, 'Your own customer ID. Hashing is recommended; send it the same way from the pixel', true)); }
      if (ip) { ud.client_ip_address = ip; F.push(field('user_data.client_ip_address', ip, ip, 'Sent as is, never hashed')); }
      if (ua) { ud.client_user_agent = ua; F.push(field('user_data.client_user_agent', ua, ua, 'Sent as is. Required for website events')); }
      if (fbc) { ud.fbc = fbc; F.push(field('user_data.fbc', fbcBuilt ? fbclid : fbc, fbc, fbcBuilt ? 'Built from fbclid as fb.1.{click time in ms}.{fbclid}. Never hashed' : 'The _fbc cookie, sent as is')); }
      if (fbp) { ud.fbp = fbp; F.push(field('user_data.fbp', fbp, fbp, 'The _fbp cookie, sent as is')); }
      const e = { event_name: ev.meta, event_time: isFinite(ms) ? Math.floor(ms / 1000) : null, action_source: where.meta };
      if (eventId) e.event_id = eventId;
      if (web && url) e.event_source_url = url;
      e.user_data = ud;
      const cd = {}; if (value != null) { cd.value = value; cd.currency = currency; } if (orderId) cd.order_id = orderId;
      if (Object.keys(cd).length) e.custom_data = cd;
      const body = { data: [e] };
      if (t(I.metaTest)) body.test_event_code = t(I.metaTest);
      if (!Object.keys(ud).length) notes.push({ s: 'bad', m: 'No customer information. Meta needs at least one user_data field; an email or fbc does most of the matching.' });
      if (web && !ua) notes.push({ s: 'bad', m: 'Website events need client_user_agent. Save the browser’s user agent when the order is placed and pass it to your server.' });
      if (web && !url) notes.push({ s: 'bad', m: 'Website events need event_source_url: the page where it happened, on your verified domain.' });
      if (!eventId) notes.push({ s: 'warn', m: 'No event_id. If the pixel also sends this event, Meta can’t tell they’re the same and may count it twice.' });
      if (!fbc && web) notes.push({ s: 'warn', m: 'No fbc. Save fbclid from the landing page URL (or the _fbc cookie) with the order. It’s the strongest link back to the ad click.' });
      if (web && ageDays > 7) notes.push({ s: 'bad', m: `This event is ${Math.floor(ageDays)} days old. Website events can be at most 7 days old, and one old event makes Meta reject the whole request.` });
      if (!web && ageDays > 62) notes.push({ s: 'bad', m: `This event is ${Math.floor(ageDays)} days old. Meta takes offline and store events up to 62 days after they happen.` });
      if (t(I.metaTest)) notes.push({ s: 'warn', m: 'test_event_code is set. Events show in the Test Events tool; remove it when you go live.' });
      out.platforms.meta = { name: 'Meta Conversions API', method: 'POST', url: `https://graph.facebook.com/{API_VERSION}/${encodeURIComponent(t(I.pixel)) || '{PIXEL_ID}'}/events?access_token={ACCESS_TOKEN}`, headers: { 'Content-Type': 'application/json' }, body, fields: F, notes, dedupe: web ? `fbq('track', '${ev.meta}', {${value != null ? `value: ${value}, currency: '${currency}'` : ''}}, {eventID: '${jsq(eventId) || 'ORDER_ID'}'});` : null };
    }

    /* ---- Google: Data Manager API (website conversions next to the tag, or imports), or the older Google Ads API ---- */
    if (I.google) {
      const gmode = I.gmode || (web ? 'web' : 'offline');
      const F = [], notes = [], uid = [];
      const ads = gmode === 'ads';
      if (emG) { uid.push(ads ? { hashedEmail: H(emG) } : { emailAddress: H(emG) }); F.push(field(ads ? 'userIdentifiers[].hashedEmail' : 'userIdentifiers[].emailAddress', I.email, emG, emG !== em ? 'Trimmed and lowercased; for Gmail, dots and the +tag removed. Then SHA-256' : 'Trimmed and lowercased, then SHA-256', true)); }
      if (phE) { uid.push(ads ? { hashedPhoneNumber: H(phE) } : { phoneNumber: H(phE) }); F.push(field(ads ? 'userIdentifiers[].hashedPhoneNumber' : 'userIdentifiers[].phoneNumber', I.phone, phE, 'E.164 with the + sign, then SHA-256', true)); }
      if (!ads && gGiven && gFamily && country && zipG) {
        uid.push({ address: { givenName: H(gGiven), familyName: H(gFamily), regionCode: country.toUpperCase(), postalCode: zipG } });
        F.push(field('address.givenName', I.first, gGiven, 'Lowercase, no prefix such as Mrs., then SHA-256', true));
        F.push(field('address.familyName', I.last, gFamily, 'Lowercase, no suffix such as Jr., then SHA-256', true));
        F.push(field('address.regionCode', I.country, country.toUpperCase(), 'Two-letter code, not hashed'));
        F.push(field('address.postalCode', I.zip, zipG, 'Not hashed'));
      } else if (!ads && (gGiven || gFamily)) notes.push({ s: 'warn', m: 'Google only uses a name as part of an address: first name, last name, country and postal code together. One is missing, so the name was left out.' });
      if (ads && uid.length > 5) uid.length = 5;
      const ids = {}; if (gclid) ids.gclid = gclid; if (gbraid) ids.gbraid = gbraid; if (wbraid) ids.wbraid = wbraid;
      for (const k of Object.keys(ids)) F.push(field(k, ids[k], ids[k], 'From the landing page URL, sent as is'));
      const acct = t(I.gAccount).replace(/-/g, ''), action = t(I.gAction), login = t(I.gLogin).replace(/-/g, '');
      let url2, body, dedupe = null;
      if (ads) {
        const c = { conversionAction: `customers/${acct || '{CUSTOMER_ID}'}/conversionActions/${action || '{CONVERSION_ACTION_ID}'}`, conversionDateTime: isFinite(ms) ? wall(ms, offMin, ' ') : null };
        Object.assign(c, ids);
        if (value != null) { c.conversionValue = value; c.currencyCode = currency; }
        if (orderId) c.orderId = orderId;
        if (uid.length) c.userIdentifiers = uid;
        c.consent = { adUserData: I.consent === false ? 'DENIED' : 'GRANTED' };
        url2 = `https://googleads.googleapis.com/{API_VERSION}/customers/${acct || '{CUSTOMER_ID}'}:uploadClickConversions`;
        body = { conversions: [c], partialFailure: true };
        notes.push({ s: 'warn', m: 'Since June 15, 2026, new offline and lead-import setups must use the Data Manager API. Keep this only if your developer token already uploads conversions this way.' });
        if (!gclid && !gbraid && !wbraid && !uid.length) notes.push({ s: 'bad', m: 'No gclid, gbraid, wbraid, email or phone, so Google has nothing to match the conversion to.' });
      } else {
        const dest = { operatingAccount: { accountType: 'GOOGLE_ADS', accountId: acct || '{CUSTOMER_ID}' } };
        if (login) dest.loginAccount = { accountType: 'GOOGLE_ADS', accountId: login };
        dest.productDestinationId = action || '{CONVERSION_ACTION_ID}';
        const e = {};
        if (Object.keys(ids).length) e.adIdentifiers = ids;
        if (value != null) { e.conversionValue = value; e.currency = currency; }
        e.eventTimestamp = isFinite(ms) ? wall(ms, offMin, 'T') : null;
        if (orderId) e.transactionId = orderId;
        if (web) e.eventSource = 'WEB';
        if (uid.length) e.userData = { userIdentifiers: uid };
        url2 = 'https://datamanager.googleapis.com/v1/events:ingest';
        const cs = I.consent === false ? 'CONSENT_DENIED' : 'CONSENT_GRANTED';
        body = { destinations: [dest], encoding: 'HEX', consent: { adUserData: cs, adPersonalization: cs }, events: [e], validateOnly: true };
        notes.push({ s: 'warn', m: 'validateOnly is true, so Google checks the request without recording it. Set it to false to send for real.' });
        if (gmode === 'web') {
          if (!orderId) notes.push({ s: 'bad', m: 'Website conversions need a transactionId. Google uses it to match this event to the one your Google tag sent, so the order isn’t counted twice.' });
          dedupe = `gtag('event', 'conversion', {send_to: 'AW-XXXXXXXXX/LABEL',${value != null ? ` value: ${value}, currency: '${currency}',` : ''} transaction_id: '${jsq(orderId) || 'ORDER_ID'}'});`;
        } else {
          if (!gclid && !gbraid && !wbraid && !uid.length && !ip) notes.push({ s: 'bad', m: 'No gclid, gbraid, wbraid or user data, so Google has nothing to match the conversion to.' });
          if (ageDays > 90) notes.push({ s: 'bad', m: `This conversion is ${Math.floor(ageDays)} days old. Google doesn’t import offline conversions uploaded more than 90 days after the last click.` });
          else if (!gclid && !gbraid && !wbraid && ageDays > 63) notes.push({ s: 'bad', m: `This lead is ${Math.floor(ageDays)} days old. Enhanced conversions for leads only import within 63 days of the last click.` });
          if (isFinite(clickMs) && isFinite(ms) && ms <= clickMs) notes.push({ s: 'bad', m: 'The conversion time is at or before the click time. Google rejects conversions that come before their click.' });
        }
      }
      if (!acct) notes.push({ s: 'warn', m: 'Fill in your Google Ads customer ID (10 digits, no dashes).' });
      else if (!/^\d{10}$/.test(acct)) notes.push({ s: 'bad', m: 'The customer ID should be 10 digits.' });
      if (!action) notes.push({ s: 'warn', m: gmode === 'web' ? 'Fill in the ID of the website conversion action your Google tag already reports to.' : 'Fill in the ID of a conversion action set up to import from clicks.' });
      if (I.consent === false) notes.push({ s: 'warn', m: 'Consent is set to denied, so Google won’t use the user data in this conversion.' });
      if (ads && gmode === 'ads' && isFinite(clickMs) && isFinite(ms) && ms <= clickMs) notes.push({ s: 'bad', m: 'The conversion time is at or before the click time. Google rejects conversions that come before their click.' });
      out.platforms.google = { name: ads ? 'Google Ads API' : 'Google Data Manager API', mode: gmode, method: 'POST', url: url2, headers: ads ? { Authorization: 'Bearer {OAUTH_TOKEN}', 'developer-token': '{DEVELOPER_TOKEN}', 'Content-Type': 'application/json' } : { Authorization: 'Bearer {OAUTH_TOKEN}', 'Content-Type': 'application/json' }, body, fields: F, notes, dedupe };
    }

    /* ---- TikTok ---- */
    if (I.tiktok) {
      const u = {}, F = [], notes = [];
      if (em) { u.email = H(em); F.push(field('user.email', I.email, em, 'Trimmed and lowercased, then SHA-256', true)); }
      if (phE) { u.phone = H(phE); F.push(field('user.phone', I.phone, phE, 'E.164 with the + sign, then SHA-256', true)); }
      if (ext) { u.external_id = H(ext); F.push(field('user.external_id', ext, ext, 'Your own customer ID, then SHA-256', true)); }
      if (ttclid) { u.ttclid = ttclid; F.push(field('user.ttclid', ttclid, ttclid, 'From the landing page URL, sent as is')); }
      if (ttp) { u.ttp = ttp; F.push(field('user.ttp', ttp, ttp, 'The _ttp cookie, sent as is')); }
      if (ip) { u.ip = ip; F.push(field('user.ip', ip, ip, 'Sent as is')); }
      if (ua) { u.user_agent = ua; F.push(field('user.user_agent', ua, ua, 'Sent as is')); }
      const d = { event: ev.tiktok, event_time: isFinite(ms) ? Math.floor(ms / 1000) : null };
      if (eventId) d.event_id = eventId;
      d.user = u;
      const p = {}; if (value != null) { p.value = value; p.currency = currency; } if (orderId) p.order_id = orderId;
      if (Object.keys(p).length) d.properties = p;
      if (web && url) d.page = { url };
      const body = { event_source: where.tiktok, event_source_id: t(I.ttPixel) || (web ? '{PIXEL_CODE}' : '{EVENT_SET_ID}'), data: [d] };
      if (t(I.ttTest)) body.test_event_code = t(I.ttTest);
      if (!eventId) notes.push({ s: 'warn', m: 'No event_id. Send the same event and event_id from the pixel and the server so TikTok keeps one.' });
      if (web && !ttclid) notes.push({ s: 'warn', m: 'No ttclid. Save it from the landing page URL with the order; it ties the sale to the ad click.' });
      if (!Object.keys(u).length) notes.push({ s: 'bad', m: 'No customer information. Add at least an email, phone, ttclid, or IP and user agent.' });
      if (!web) notes.push({ s: 'warn', m: 'For offline and CRM events, event_source_id is the ID of the event set you created for them in TikTok, not the pixel code.' });
      out.platforms.tiktok = { name: 'TikTok Events API', method: 'POST', url: 'https://business-api.tiktok.com/open_api/v1.3/event/track/', headers: { 'Access-Token': '{ACCESS_TOKEN}', 'Content-Type': 'application/json' }, body, fields: F, notes, dedupe: web ? `ttq.track('${ev.tiktok}', {${value != null ? `value: ${value}, currency: '${currency}'` : ''}}, {event_id: '${jsq(eventId) || 'ORDER_ID'}'});` : null };
    }

    /* ---- LinkedIn ---- */
    if (I.linkedin) {
      const ids = [], F = [], notes = [];
      if (em) { ids.push({ idType: 'SHA256_EMAIL', idValue: H(em) }); F.push(field('userIds: SHA256_EMAIL', I.email, em, 'Trimmed and lowercased, then SHA-256', true)); }
      if (lifat) { ids.push({ idType: 'LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID', idValue: lifat }); F.push(field('userIds: LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID', lifat, lifat, 'li_fat_id from the landing page URL, sent as is')); }
      if (phE && I.liPhone) { ids.push({ idType: 'SHA256_PHONE', idValue: H(phE.slice(1)) }); F.push(field('userIds: SHA256_PHONE', I.phone, phE.slice(1), 'Digits only with the country code, no +, then SHA-256. Needs API version 202611 or later', true)); }
      if (ip) { ids.push({ idType: 'PLAINTEXT_IP_ADDRESS', idValue: ip }); F.push(field('userIds: PLAINTEXT_IP_ADDRESS', ip, ip, 'Sent as is')); }
      const user = { userIds: ids };
      const fn = t(I.first), ln = t(I.last);
      if (fn && ln) { user.userInfo = { firstName: fn, lastName: ln }; if (country) user.userInfo.countryCode = country.toUpperCase(); F.push(field('userInfo', fn + ' ' + ln, fn + ' ' + ln, 'Plain text. First and last name only count together')); }
      const body = { conversion: `urn:lla:llaPartnerConversion:${t(I.liRule) || '{CONVERSION_RULE_ID}'}`, conversionHappenedAt: isFinite(ms) ? ms : null };
      if (value != null) body.conversionValue = { currencyCode: currency, amount: value.toFixed(2) };
      body.user = user;
      if (eventId) body.eventId = eventId;
      if (!ids.length && !(fn && ln)) notes.push({ s: 'bad', m: 'No identifier. LinkedIn needs at least one: hashed email, li_fat_id, IP address, or first and last name.' });
      if (!lifat && web) notes.push({ s: 'warn', m: 'No li_fat_id. Turn on the LinkedIn click ID and keep it with the lead; LinkedIn suggests sending it with the hashed email.' });
      if (ageDays > 90) notes.push({ s: 'bad', m: `This conversion is ${Math.floor(ageDays)} days old. LinkedIn only takes conversions from the past 90 days.` });
      if (!eventId) notes.push({ s: 'warn', m: 'No eventId. If the Insight Tag also fires, LinkedIn can only drop the duplicate when both carry the same ID.' });
      if (phE && !I.liPhone) notes.push({ s: 'warn', m: 'The phone number was left out. LinkedIn takes SHA256_PHONE only from API version 202611; tick the box if you send that version.' });
      out.platforms.linkedin = { name: 'LinkedIn Conversions API', method: 'POST', url: 'https://api.linkedin.com/rest/conversionEvents', headers: { Authorization: 'Bearer {ACCESS_TOKEN}', 'LinkedIn-Version': '{YYYYMM}', 'X-Restli-Protocol-Version': '2.0.0', 'Content-Type': 'application/json' }, body, fields: F, notes, dedupe: web ? `window.lintrk('track', {conversion_id: ${/^\d+$/.test(t(I.liRule)) ? t(I.liRule) : 'CONVERSION_ID'}, event_id: '${jsq(eventId) || 'ORDER_ID'}'});` : null };
    }
    return out;
  }
  const jsq = s => String(s || '').replace(/[\\'"\n\r<>]/g, '');

  // every string build() will hash, so the browser can hash them once with crypto.subtle
  function toHash(I) {
    const s = new Set(), add = x => { if (x) s.add(x); };
    const ph = N.phone(I.phone, I.cc), c = N.country(I.country);
    add(N.email(I.email, false)); add(N.email(I.email, true)); if (ph) { add(ph); add(ph.slice(1)); }
    add(N.metaName(I.first)); add(N.metaName(I.last)); add(N.googleGiven(I.first)); add(N.googleFamily(I.last)); add(N.metaZip(I.zip, c)); add(c); add(t(I.externalId));
    return [...s];
  }

  function curl(p) {
    const h = Object.entries(p.headers).map(([k, v]) => ` \\\n  -H '${k}: ${v}'`).join('');
    return `curl -X ${p.method} '${p.url}'${h} \\\n  -d '${JSON.stringify(p.body, null, 2).replace(/'/g, "'\\''")}'`;
  }

  /* ---------------- checker ---------------- */
  function tryJSON(text) {
    let s = t(text);
    if (!s) return { error: 'empty' };
    const i = s.search(/[{[]/);              // accept a curl command or a "POST url" line before the JSON
    if (i < 0) return { error: 'nojson' };
    s = s.slice(i).replace(/'\s*$/, '');
    try { return { v: JSON.parse(s) }; } catch (e) {
      try { return { v: JSON.parse(s.replace(/,\s*([}\]])/g, '$1')), loose: true }; } catch (e2) { return { error: 'parse', msg: String(e.message || e).slice(0, 140) }; }
    }
  }
  function detect(v) {
    if (Array.isArray(v)) v = { data: v };
    if (!v || typeof v !== 'object') return null;
    if (Array.isArray(v.data) && v.data.some(e => e && e.user_data)) return 'meta';
    if (v.user_data) return 'meta';
    if (v.event_source || v.event_source_id || v.pixel_code || (Array.isArray(v.data) && v.data.some(e => e && (e.user || e.event)))) return 'tiktok';
    if (Array.isArray(v.events) || v.destinations) return 'google';
    if (Array.isArray(v.conversions)) return 'ads';
    if (v.conversion || v.conversionHappenedAt || Array.isArray(v.elements)) return 'linkedin';
    return null;
  }

  function check(text, now) {
    now = now == null ? Date.now() : now;
    const P = tryJSON(text);
    if (P.error === 'empty') return { error: 'Paste a payload to check it.' };
    if (P.error === 'nojson') return { error: 'There’s no JSON here. Paste the request body: the part that starts with {.' };
    if (P.error) return { error: 'This isn’t valid JSON, so no platform would accept it. ' + (P.msg ? 'The parser says: ' + P.msg + '. ' : '') + 'Look for a missing comma, a missing quote or an extra bracket.' };
    let v = P.v; const kind = detect(v);
    if (!kind) return { error: 'This doesn’t look like a Meta, Google, TikTok or LinkedIn conversion payload. Paste the whole request body, including the outer braces.' };
    const F = [];
    const add = (s, where, m) => F.push({ s, where, m });
    if (P.loose) add('warn', 'JSON', 'There are trailing commas. Strict JSON parsers reject them; remove them.');
    const hashed = (val, where, label) => {
      for (const x of (Array.isArray(val) ? val : [val])) {
        const s = x == null ? '' : String(x);
        if (s === '') { add('bad', where, `${label} is empty. Leave the field out instead of sending an empty value.`); continue; }
        if (isHex64(s)) { if (s === 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855') add('bad', where, `${label} is the SHA-256 of an empty string. The value was blank before it was hashed.`); continue; }
        if (isHex64i(s)) { add('warn', where, `${label} is a hash in capitals. Send the lowercase hex digest.`); continue; }
        if (/@/.test(s)) add('bad', where, `${label} is a plain email address. Normalise it, then hash it with SHA-256.`);
        else if (/^\+?[\d\s().-]{7,}$/.test(s)) add('bad', where, `${label} is a plain phone number. Normalise it, then hash it with SHA-256.`);
        else if (/^[0-9a-f]{32}$/i.test(s)) add('bad', where, `${label} looks like an MD5 hash (32 characters). It has to be SHA-256 (64 characters).`);
        else if (/^[A-Za-z0-9+/]{43}=$/.test(s)) add('warn', where, `${label} looks like a Base64 hash. This platform expects hex unless you say otherwise.`);
        else add('bad', where, `${label} isn’t a SHA-256 hash (64 hex characters). Normalise the value, then hash it.`);
      }
    };
    const plain = (val, where, label) => { if (isHex64i(String(val == null ? '' : val))) add('bad', where, `${label} is hashed. Send it as is, or the platform can’t use it.`); };
    const secs = (x, where, maxDays) => {
      if (x == null || x === '') { add('bad', where, 'The event time is missing.'); return; }
      if (typeof x === 'string' && !/^\d+$/.test(x)) { add('bad', where, 'The event time must be a Unix timestamp in seconds, not a date string.'); return; }
      const n = +x;
      if (n > 1e11) { add('bad', where, `${n} is in milliseconds. This field is in seconds: drop the last three digits.`); return; }
      const age = (now / 1000 - n) / 86400;
      if (age < -0.01) add('bad', where, 'The event time is in the future.');
      else if (maxDays && age > maxDays) add('bad', where, `The event is ${Math.floor(age)} days old; the limit here is ${maxDays} days.`);
      if (typeof x === 'string') add('warn', where, 'The event time is a string. Send it as a number.');
    };
    const cur = (c, where) => { if (c == null) return; if (!/^[A-Z]{3}$/.test(String(c))) add(/^[a-z]{3}$/.test(String(c)) ? 'warn' : 'bad', where, `“${c}” isn’t a three-letter currency code in capitals, like USD.`); };
    const val = (x, c, where) => {
      if (x == null) return;
      if (typeof x === 'string') { if (/^-?\d+(\.\d+)?$/.test(x)) add('warn', where, 'The value is a string. Send it as a number, like 129.9.'); else add('bad', where, `The value “${x}” isn’t a number. Remove currency signs and commas.`); }
      if (c == null) add('bad', where, 'There’s a value but no currency.');
    };

    if (kind === 'meta') {
      if (Array.isArray(v)) v = { data: v };
      if (!Array.isArray(v.data)) { add('bad', 'data', 'Events go inside a "data" array.'); v = { data: [v] }; }
      if (v.data.length > 1000) add('bad', 'data', `There are ${v.data.length} events. Meta takes up to 1,000 per request.`);
      if (v.test_event_code) add('warn', 'test_event_code', 'test_event_code is set. Remove it for live traffic.');
      v.data.forEach((e, i) => {
        e = e || {};
        const w = k => `data[${i}].${k}`;
        if (!e.event_name) add('bad', w('event_name'), 'event_name is missing.');
        const src = e.action_source;
        if (!src) add('bad', w('action_source'), 'action_source is required.');
        else if (!META_ACTION.includes(src)) add('bad', w('action_source'), `“${src}” isn’t an allowed action_source. Use one of: ${META_ACTION.join(', ')}.`);
        secs(e.event_time, w('event_time'), src === 'website' || !src ? 7 : 62);
        if (!e.event_id) add('warn', w('event_id'), 'No event_id. If the pixel sends this event too, Meta can only drop the duplicate when both carry the same ID and event name.');
        const ud = e.user_data;
        if (!ud || typeof ud !== 'object' || !Object.keys(ud).length) add('bad', w('user_data'), 'user_data is empty. Meta needs at least one customer field.');
        else {
          for (const k of ['em', 'ph', 'fn', 'ln', 'db', 'ge', 'ct', 'st', 'zp', 'country']) if (ud[k] != null) hashed(ud[k], w('user_data.' + k), k);
          if (ud.external_id != null && (Array.isArray(ud.external_id) ? ud.external_id : [ud.external_id]).some(x => !isHex64i(String(x)))) add('warn', w('user_data.external_id'), 'external_id isn’t hashed. That works, but Meta recommends hashing it; send it the same way from the pixel.');
          for (const k of ['client_ip_address', 'client_user_agent', 'fbc', 'fbp']) if (ud[k] != null) plain(ud[k], w('user_data.' + k), k);
          if (ud.fbc && !isHex64i(String(ud.fbc))) {
            const m = /^fb\.(\d)\.(\d+)\.(.+)$/.exec(String(ud.fbc));
            if (!m) add('bad', w('user_data.fbc'), 'fbc should look like fb.1.{creation time}.{fbclid}. Don’t send the bare fbclid here.');
            else if (m[2].length <= 10) add('warn', w('user_data.fbc'), 'The time inside fbc looks like seconds. Meta’s format uses milliseconds (13 digits).');
          }
          if (ud.fbp && !isHex64i(String(ud.fbp)) && !/^fb\.\d\.\d+\.\d+/.test(String(ud.fbp))) add('bad', w('user_data.fbp'), 'fbp should look like fb.1.{creation time}.{random number}, copied from the _fbp cookie.');
          if (ud.client_ip_address && !isHex64i(String(ud.client_ip_address)) && !/^(\d{1,3}\.){3}\d{1,3}$|^[0-9a-f:]+$/i.test(String(ud.client_ip_address))) add('bad', w('user_data.client_ip_address'), 'client_ip_address isn’t a valid IPv4 or IPv6 address.');
          if (src === 'website' && !ud.client_user_agent) add('bad', w('user_data.client_user_agent'), 'Website events need client_user_agent.');
          if (src === 'website' && !ud.fbc && !ud.em && !ud.ph) add('warn', w('user_data'), 'No fbc, email or phone. Matching will rely on IP and user agent alone, which is weak.');
          if (ud.country == null && (ud.em || ud.ph)) add('warn', w('user_data.country'), 'No country. Meta asks for the hashed country even when all customers are in one country.');
        }
        if (src === 'website' && !e.event_source_url) add('bad', w('event_source_url'), 'Website events need event_source_url.');
        const cd = e.custom_data || {};
        val(cd.value, cd.currency, w('custom_data.value')); cur(cd.currency, w('custom_data.currency'));
        if (e.event_name === 'Purchase' && cd.value == null) add('bad', w('custom_data'), 'Purchase events need value and currency.');
      });
    }

    if (kind === 'tiktok') {
      if (v.pixel_code && !v.event_source_id) add('bad', 'pixel_code', 'pixel_code is the older Events API 1.0 format. Events API 2.0 uses event_source and event_source_id.');
      if (!v.event_source) add('bad', 'event_source', 'event_source is missing. Use web, offline or crm.');
      else if (!['web', 'app', 'offline', 'crm'].includes(String(v.event_source))) add('bad', 'event_source', `“${v.event_source}” isn’t a TikTok event source. Use web, offline or crm.`);
      if (!v.event_source_id) add('bad', 'event_source_id', 'event_source_id is missing. For web events it’s your pixel code.');
      if (v.test_event_code) add('warn', 'test_event_code', 'test_event_code is set. Remove it for live traffic.');
      if (!Array.isArray(v.data)) add('bad', 'data', 'Events go inside a "data" array.');
      (Array.isArray(v.data) ? v.data : []).forEach((e, i) => {
        e = e || {};
        const w = k => `data[${i}].${k}`;
        if (!e.event) add('bad', w('event'), 'event is missing.');
        else if (!TT_STANDARD.includes(e.event)) add('warn', w('event'), `“${e.event}” isn’t one of TikTok’s standard events, so it counts as a custom event.${e.event === 'CompletePayment' || e.event === 'PlaceAnOrder' ? ' TikTok’s standard event for a sale is now Purchase.' : ''}`);
        secs(e.event_time, w('event_time'));
        if (!e.event_id) add('warn', w('event_id'), 'No event_id. Send the same event_id from the pixel so TikTok keeps one copy.');
        const u = e.user || {};
        if (!Object.keys(u).length) add('bad', w('user'), 'user is empty. Add an email, phone, ttclid, or IP and user agent.');
        for (const k of ['email', 'phone', 'external_id']) if (u[k] != null) hashed(u[k], w('user.' + k), k);
        for (const k of ['ttclid', 'ttp', 'ip', 'user_agent']) if (u[k] != null) plain(u[k], w('user.' + k), k);
        const p = e.properties || {};
        val(p.value, p.currency, w('properties.value')); cur(p.currency, w('properties.currency'));
      });
    }

    if (kind === 'google') {
      const d = Array.isArray(v.destinations) ? v.destinations : [];
      if (!d.length) add('bad', 'destinations', 'destinations is missing. It names the Google Ads account and the conversion action.');
      d.forEach((x, i) => {
        x = x || {};
        const a = x.operatingAccount || {};
        if (!a.accountId) add('bad', `destinations[${i}].operatingAccount.accountId`, 'The Google Ads customer ID is missing.');
        else if (!/^\d{10}$/.test(String(a.accountId))) add('bad', `destinations[${i}].operatingAccount.accountId`, `“${a.accountId}” should be the 10-digit customer ID with no dashes.`);
        if (a.accountType && a.accountType !== 'GOOGLE_ADS') add('warn', `destinations[${i}].operatingAccount.accountType`, `accountType is ${a.accountType}. For Google Ads conversions it’s GOOGLE_ADS.`);
        if (!x.productDestinationId) add('bad', `destinations[${i}].productDestinationId`, 'productDestinationId (the conversion action ID) is missing.');
      });
      if (!v.encoding) add('warn', 'encoding', 'No encoding. Say HEX (or BASE64) so Google reads the hashes right.');
      if (!v.consent) add('warn', 'consent', 'No consent. Without adUserData consent, the user data may not be used.');
      if (v.validateOnly === true) add('warn', 'validateOnly', 'validateOnly is true, so nothing is recorded. Set it to false to send for real.');
      const ev = Array.isArray(v.events) ? v.events : [];
      if (!ev.length) add('bad', 'events', 'events is empty.');
      if (ev.length > 2000) add('bad', 'events', `There are ${ev.length} events. The Data Manager API takes up to 2,000 per request.`);
      ev.forEach((e, i) => {
        e = e || {};
        const w = k => `events[${i}].${k}`;
        if (!e.eventTimestamp) add('bad', w('eventTimestamp'), 'eventTimestamp is missing.');
        else if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/.test(String(e.eventTimestamp))) add('bad', w('eventTimestamp'), `“${e.eventTimestamp}” isn’t RFC 3339. Use 2026-12-14T15:07:00-05:00, or a UTC time ending in Z.`);
        if (!e.transactionId) add('warn', w('transactionId'), 'No transactionId. Website conversions need it to match the Google tag’s transaction_id; imports use it to stop duplicates.');
        const ids = e.adIdentifiers || {};
        const uids = (e.userData && Array.isArray(e.userData.userIdentifiers)) ? e.userData.userIdentifiers : [];
        if (!ids.gclid && !ids.gbraid && !ids.wbraid && !uids.length && !(e.eventDeviceInfo && e.eventDeviceInfo.ipAddress) && !ids.sessionAttributes) add('bad', w('adIdentifiers'), 'No click ID, user data or IP address, so there’s nothing to match.');
        for (const k of ['gclid', 'gbraid', 'wbraid']) if (ids[k]) plain(ids[k], w('adIdentifiers.' + k), k);
        uids.forEach((u, j) => {
          u = u || {};
          const q = k => w(`userData.userIdentifiers[${j}].${k}`);
          if (u.emailAddress != null) hashed(u.emailAddress, q('emailAddress'), 'emailAddress');
          if (u.phoneNumber != null) hashed(u.phoneNumber, q('phoneNumber'), 'phoneNumber');
          if (u.address) {
            const A = u.address;
            if (A.givenName != null) hashed(A.givenName, q('address.givenName'), 'givenName');
            if (A.familyName != null) hashed(A.familyName, q('address.familyName'), 'familyName');
            if (A.regionCode != null) { if (isHex64i(String(A.regionCode))) add('bad', q('address.regionCode'), 'regionCode is hashed. Google wants the plain two-letter code, like US.'); else if (!/^[A-Z]{2}$/.test(String(A.regionCode))) add('bad', q('address.regionCode'), 'regionCode should be a two-letter code in capitals, like US.'); }
            if (A.postalCode != null && isHex64i(String(A.postalCode))) add('bad', q('address.postalCode'), 'postalCode is hashed. Google wants it plain.');
            if (!A.givenName || !A.familyName || !A.regionCode || !A.postalCode) add('bad', q('address'), 'An address needs givenName, familyName, regionCode and postalCode together.');
          }
          if (Object.keys(u).length > 1) add('bad', w(`userData.userIdentifiers[${j}]`), 'Each identifier entry holds one kind of value. Put email, phone and address in separate entries.');
        });
        val(e.conversionValue, e.currency, w('conversionValue')); cur(e.currency, w('currency'));
      });
    }

    if (kind === 'ads') {
      if (v.partialFailure !== true && v.partial_failure !== true) add('bad', 'partialFailure', 'partialFailure must be true for click conversion uploads.');
      add('warn', 'endpoint', 'This is the Google Ads API upload. Since June 15, 2026, new setups must use the Data Manager API instead.');
      v.conversions.forEach((c, i) => {
        c = c || {};
        const w = k => `conversions[${i}].${k}`;
        const ca = c.conversionAction || c.conversion_action;
        if (!ca) add('bad', w('conversionAction'), 'conversionAction is missing.');
        else if (!/^customers\/\d+\/conversionActions\/\d+$/.test(ca)) add('bad', w('conversionAction'), 'conversionAction should be customers/{customer ID}/conversionActions/{action ID}, digits only.');
        const dt = c.conversionDateTime || c.conversion_date_time;
        if (!dt) add('bad', w('conversionDateTime'), 'conversionDateTime is missing.');
        else if (!/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/.test(dt)) add('bad', w('conversionDateTime'), `“${dt}” should be yyyy-mm-dd hh:mm:ss+hh:mm, with a space and a time zone offset, like 2026-12-14 15:07:00-05:00.`);
        const ui = c.userIdentifiers || c.user_identifiers || [];
        if (!c.gclid && !c.gbraid && !c.wbraid && !ui.length) add('bad', w('gclid'), 'No gclid, gbraid, wbraid or user identifiers.');
        if ((c.customVariables || c.custom_variables) && ui.length) add('bad', w('customVariables'), 'Conversions with both custom variables and user identifiers are rejected.');
        if (ui.length > 5) add('bad', w('userIdentifiers'), 'Up to five user identifiers per conversion.');
        ui.forEach((u, j) => {
          u = u || {};
          if (u.hashedEmail != null) hashed(u.hashedEmail, w(`userIdentifiers[${j}].hashedEmail`), 'hashedEmail');
          if (u.hashedPhoneNumber != null) hashed(u.hashedPhoneNumber, w(`userIdentifiers[${j}].hashedPhoneNumber`), 'hashedPhoneNumber');
          if (u.addressInfo) add('bad', w(`userIdentifiers[${j}].addressInfo`), 'addressInfo isn’t supported for click conversion uploads.');
        });
        if (!c.orderId && !c.order_id) add('warn', w('orderId'), 'No orderId. It stops duplicates, and you need it for later adjustments.');
        val(c.conversionValue, c.currencyCode, w('conversionValue')); cur(c.currencyCode, w('currencyCode'));
        if (!c.consent) add('warn', w('consent'), 'No consent.adUserData. Google strongly recommends setting it.');
      });
    }

    if (kind === 'linkedin') {
      const list = Array.isArray(v.elements) ? v.elements : [v];
      list.forEach((e, i) => {
        e = e || {};
        const w = k => (list.length > 1 || Array.isArray(v.elements) ? `elements[${i}].` : '') + k;
        if (!e.conversion) add('bad', w('conversion'), 'conversion (the conversion rule URN) is missing.');
        else if (!/^urn:lla:llaPartnerConversion:\d+$/.test(e.conversion)) add('bad', w('conversion'), 'conversion should be urn:lla:llaPartnerConversion:{rule ID}.');
        const at = e.conversionHappenedAt;
        if (at == null) add('bad', w('conversionHappenedAt'), 'conversionHappenedAt is missing.');
        else if (+at < 1e12) add('bad', w('conversionHappenedAt'), `${at} is in seconds. LinkedIn wants milliseconds: add three zeros.`);
        else if ((now - +at) / 864e5 > 90) add('bad', w('conversionHappenedAt'), 'The conversion is more than 90 days old. LinkedIn only takes the past 90 days.');
        else if (+at > now + 300000) add('bad', w('conversionHappenedAt'), 'The conversion time is in the future.');
        const cv = e.conversionValue;
        if (cv) { if (typeof cv.amount !== 'string') add('bad', w('conversionValue.amount'), 'amount must be a string, like "50.00".'); cur(cv.currencyCode, w('conversionValue.currencyCode')); }
        const ids = (e.user && Array.isArray(e.user.userIds)) ? e.user.userIds : [];
        const info = e.user && e.user.userInfo;
        if (!ids.length && !(info && info.firstName && info.lastName) && !(e.user && e.user.lead)) add('bad', w('user.userIds'), 'No identifier. Send a hashed email, li_fat_id, IP, or first and last name.');
        ids.forEach((u, j) => {
          u = u || {};
          if (/^SHA256_/.test(u.idType || '')) hashed(u.idValue, w(`user.userIds[${j}]`), u.idType);
          else if (u.idType === 'LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID' || u.idType === 'PLAINTEXT_IP_ADDRESS') plain(u.idValue, w(`user.userIds[${j}]`), u.idType);
          else if (/EMAIL/.test(u.idType || '')) add('bad', w(`user.userIds[${j}]`), 'Use idType SHA256_EMAIL with a hashed email.');
        });
        if (!e.eventId) add('warn', w('eventId'), 'No eventId. If the Insight Tag sends this too, LinkedIn can only drop the duplicate when both have the same ID.');
      });
    }
    const order = { bad: 0, warn: 1 };
    F.sort((a, b) => order[a.s] - order[b.s]);
    return { kind, findings: F, bad: F.filter(f => f.s === 'bad').length, warn: F.filter(f => f.s === 'warn').length };
  }

  const KIND_NAME = { meta: 'Meta Conversions API', tiktok: 'TikTok Events API', google: 'Google Data Manager API', ads: 'Google Ads API click upload', linkedin: 'LinkedIn Conversions API' };
  return { sha256, isHex64, N, EVENTS, WHERE, TT_STANDARD, META_ACTION, toMs, parseOffset, wall, build, toHash, curl, check, detect, tryJSON, KIND_NAME };
});
