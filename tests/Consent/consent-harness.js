'use strict';

// Runs landing.php's first-party identity and consent blocks under node with
// a small DOM: who is asked, the built-in banner, the page's IAB TCF and
// Google Consent Mode tools, Global Privacy Control, and the choices posted
// to consent.php. Usage: node consent-harness.js <landing.php>
const assert = require('assert');
const fs = require('fs');
const vm = require('vm');

const source = fs.readFileSync(process.argv[2], 'utf8');
const start = source.indexOf('// --- First-party identity (plan §6.2) ---');
const end = source.indexOf('// --- Split test: one variant per visitor ---', start);
assert.ok(start > 0 && end > start, 'landing.php has the identity and consent blocks before the split test');
const block = source.slice(start, end);
const cookieWriter = source.slice(source.indexOf('function createCookie('), source.indexOf('function readCookie('));

const URL_ = 'https://track.example/tracking202/static/consent.php';
const NOTICE = 'a'.repeat(64);
const DAY = 86400000;

function storage(initial = {}) {
    const items = new Map(Object.entries(initial));
    return {
        items,
        getItem: (k) => (items.has(k) ? items.get(k) : null),
        setItem: (k, v) => { items.set(k, String(v)); },
        removeItem: (k) => { items.delete(k); },
    };
}

function element(tag) {
    const el = {
        tag, className: '', textContent: '', id: '', href: '', target: '', rel: '', type: '',
        children: [], attrs: {}, listeners: {}, parentNode: null, shadow: null,
        setAttribute(name, value) { this.attrs[name] = value; },
        appendChild(child) { child.parentNode = this; this.children.push(child); return child; },
        removeChild(child) { this.children = this.children.filter((c) => c !== child); child.parentNode = null; return child; },
        addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); },
        click() { (this.listeners.click || []).forEach((fn) => fn({preventDefault() {}})); },
        attachShadow(init) { assert.strictEqual(init.mode, 'closed'); this.shadow = element('#shadow'); return this.shadow; },
    };
    return el;
}

function find(root, test) {
    if (test(root)) { return root; }
    for (const child of root.children.concat(root.shadow ? [root.shadow] : [])) {
        const found = find(child, test);
        if (found) { return found; }
    }
    return null;
}

// options: required, settings, store, query, gpc, p202 (preset), tcf, dataLayer, marked, now
function page(options = {}) {
    const store = options.store || storage();
    const timers = [];
    const posts = [];
    const events = [];
    const forgotContext = [];
    const body = element('body');
    const marked = (options.marked || 0) > 0 ? [element('a')] : [];
    const window = {
        localStorage: store,
        crypto: {getRandomValues(a) { for (let i = 0; i < a.length; i++) { a[i] = (i * 17 + 5) & 255; } return a; }},
        fetch(url, init) {
            posts.push({url, init, fields: Object.fromEntries(new URLSearchParams(init.body))});
            return Promise.resolve({status: 204});
        },
    };
    if (options.p202) { window.p202 = options.p202; }
    if (options.tcf) { window.__tcfapi = options.tcf; }
    if (options.dataLayer) { window.dataLayer = options.dataLayer; }
    const params = new URLSearchParams(options.query || '');
    const now = options.now || 1_800_000_000_000;
    const context = {
        window, URLSearchParams, Uint8Array, isFinite, Number, String, Object, Promise,
        Date: {now: () => now},
        navigator: {globalPrivacyControl: options.gpc === true},
        setTimeout: (fn) => { timers.push(fn); return timers.length; },
        setInterval: () => 0,
        CustomEvent: function (type, init) { this.type = type; this.detail = init.detail; },
        document: {
            readyState: 'complete',
            body,
            createElement: element,
            createTextNode: (text) => ({tag: '#text', textContent: text, children: [], parentNode: null}),
            querySelector: (sel) => (sel === '[data-p202-consent-settings]' ? (marked[0] || null) : null),
            querySelectorAll: (sel) => (sel === '[data-p202-consent-settings]' ? marked : []),
            dispatchEvent(ev) { events.push(JSON.parse(JSON.stringify({type: ev.type, detail: ev.detail}))); return true; },
        },
        _params: params,
        t202Enc: encodeURIComponent,
        t202GetVar: (name) => params.getAll(name).join(', '),
        p202SubidOrigForget: () => {},
        p202ClickContextForget: () => { forgotContext.push(true); },
        p202ConfigurePurLinks: () => {},
        P202_VARIANT_KEY: 'p202variant_1',
        p202PurLinkPending: null,
    };
    const values = {
        '$p202TrackerHostJs': JSON.stringify('track.example'),
        '$p202CampaignCaptureJs': 'true',
        '$p202ConsentRequiredJs': options.required === false ? 'false' : 'true',
        '$p202ConsentUrlJs': JSON.stringify(URL_),
        '$p202ConsentSettingsJs': JSON.stringify(Object.assign({
            banner: true, tools: true, title: 'Your privacy', text: '<b>We ask</b>', accept: 'Accept', reject: 'Reject',
            link: 'Privacy policy', policyUrl: 'https://example.com/privacy', notice: NOTICE,
        }, options.settings || {})),
    };
    const code = block.replace(/<\?php echo (\$[A-Za-z0-9_]+); \?>/g, (all, name) => {
        assert.ok(name in values, 'a value for ' + name);
        return values[name];
    });
    assert.ok(!code.includes('<?php'), 'every PHP value is substituted');
    vm.createContext(context);
    vm.runInContext(code, context);
    const p = {
        window, store, posts, events, body, marked, forgotContext,
        run: (js) => vm.runInContext(js, context),
        tick() { while (timers.length > 0) { timers.shift()(); } },
        state: () => window.p202.consentState(),
        banner: () => body.children.find((c) => c.className === 'p202-consent') || null,
        reopen: () => body.children.find((c) => c.className === 'p202-consent-reopen') || null,
        button(label) {
            const host = p.banner();
            assert.ok(host, 'the banner is shown');
            const b = find(host, (el) => el.tag === 'button' && el.textContent === label);
            assert.ok(b, 'the banner has ' + label);
            return b;
        },
        async settle() { for (let i = 0; i < 10; i++) { await Promise.resolve(); } },
    };
    p.tick();
    return p;
}

const tcfApi = (tc) => (command, version, callback) => {
    assert.strictEqual(command, 'addEventListener');
    assert.strictEqual(version, 2);
    callback(tc, true);
};
const tcfYes = {eventStatus: 'tcloaded', gdprApplies: true, purpose: {consents: {1: true, 7: true}}, publisher: {consents: {}}};

(async () => {
    // Asked first: the banner, nothing kept or sent until the yes, then the
    // yes linked and recorded with the proof the record request gave.
    {
        const p = page();
        assert.strictEqual(p.state(), 'pending');
        assert.strictEqual(p.window.p202.lpid(), '', 'no id before the yes');
        assert.ok(!p.store.items.has('p202lpid'));
        const host = p.banner();
        assert.ok(host, 'the banner is shown to a visitor who must be asked');
        const text = find(host, (el) => el.className === 'text');
        assert.strictEqual(text.textContent, '<b>We ask</b>', 'the wording is text, never HTML');
        const link = find(host, (el) => el.tag === 'a');
        assert.strictEqual(link.href, 'https://example.com/privacy');
        assert.strictEqual(link.rel, 'noopener noreferrer');
        const buttons = [];
        find(host, (el) => { if (el.tag === 'button') { buttons.push(el.textContent); } return false; });
        assert.deepStrictEqual(buttons, ['Reject', 'Accept'], 'equal buttons, nothing else to press');

        p.button('Accept').click();
        assert.strictEqual(p.state(), 'granted');
        assert.strictEqual(p.banner(), null, 'the banner is gone once answered');
        assert.ok(p.reopen(), 'a button to change the choice');
        assert.strictEqual(p.store.getItem('p202_consent'), '1');
        assert.strictEqual(p.store.getItem('p202_consent_at'), String(1_800_000_000_000));
        const id = p.window.p202.lpid();
        assert.match(id, /^[0-9a-f]{32}$/, 'the id is kept after the yes');
        assert.deepStrictEqual(p.events, [{type: 'p202:consent', detail: {state: 'granted', source: 'banner'}}]);
        assert.strictEqual(p.posts.length, 0, 'nothing posted before the record request gave its proof');

        p.window.p202ConsentProof('PROOF-1');
        await p.settle();
        assert.strictEqual(p.posts.length, 1);
        assert.strictEqual(p.posts[0].url, URL_);
        assert.strictEqual(p.posts[0].init.credentials, 'omit');
        assert.deepStrictEqual(p.posts[0].fields, {proof: 'PROOF-1', choice: 'granted', source: 'banner', notice: NOTICE, p202lpid: id});
        p.window.p202ConsentProof('PROOF-2');
        p.window.p202.consent(true);
        await p.settle();
        assert.strictEqual(p.posts.length, 1, 'a second proof is ignored, and a yes given again is no new choice');

        // Changing the choice: the reopen button, then Reject is a withdrawal.
        find(p.reopen(), (el) => el.tag === 'button').click();
        assert.ok(p.banner(), 'the banner opens again');
        p.button('Reject').click();
        await p.settle();
        assert.strictEqual(p.state(), 'refused');
        assert.ok(!p.store.items.has('p202lpid'), 'the id is removed');
        assert.ok(!p.store.items.has('p202_consent_at'));
        assert.deepStrictEqual(p.posts[1].fields, {proof: 'PROOF-1', choice: 'withdrawn', source: 'banner', notice: NOTICE});
        assert.strictEqual(p.window.p202.lpid(), '');
        assert.strictEqual(p.forgotContext.length, 1, 'the withdrawal expires the click context cookie');
        p.run(cookieWriter);
        p.run('document.cookie = "other=1"');
        p.run('createCookie("tracking202ctx", "delayed-context", 0)');
        assert.strictEqual(p.run('document.cookie'), 'other=1', 'a completed response cannot restore withdrawn context');
        p.run('createCookie("tracking202subid", "1042", 0)');
        p.run('createCookie("_t202SubidOrig", "1042", 0)');
        assert.strictEqual(p.run('document.cookie'), 'other=1', 'a completed response cannot restore withdrawn click identity');
    }

    // A refusal on the banner, then a yes from the page and its withdrawal,
    // posted in order once the proof arrives.
    {
        const p = page();
        p.button('Reject').click();
        p.window.p202.consent(true);
        p.window.p202.consent(false);
        assert.strictEqual(p.posts.length, 0);
        p.window.p202ConsentProof('P');
        await p.settle();
        assert.deepStrictEqual(p.posts.map((x) => [x.fields.choice, x.fields.source]),
            [['refused', 'banner'], ['granted', 'page'], ['withdrawn', 'page']]);
        assert.ok(!('notice' in p.posts[1].fields), 'only a banner choice names the wording');
        assert.ok(!('p202lpid' in p.posts[1].fields), 'a yes withdrawn before it was sent links no id');
    }

    // Global Privacy Control: a refusal nothing overrides, and no banner.
    {
        const p = page({gpc: true, tcf: tcfApi(tcfYes)});
        assert.strictEqual(p.state(), 'refused');
        assert.strictEqual(p.banner(), null);
        assert.strictEqual(p.window.p202.consent(true), false);
        assert.strictEqual(p.state(), 'refused');
        assert.notStrictEqual(p.store.getItem('p202_consent'), '1', 'no yes is kept for when the signal is off');
        assert.strictEqual(p.window.p202.consentSettings(), false);
        assert.strictEqual(p.window.p202.lpid(), '');
    }

    // The page's IAB TCF tool: purposes 1 and 7 are a yes, from the tool and
    // with no banner; anything less a refusal; gdprApplies false decides nothing.
    {
        const p = page({tcf: tcfApi(tcfYes)});
        assert.strictEqual(p.state(), 'granted');
        assert.strictEqual(p.banner(), null, 'no second banner over the tool');
        assert.deepStrictEqual(p.events.map((e) => e.detail), [{state: 'granted', source: 'tcf'}]);
        const publisher = page({tcf: tcfApi({eventStatus: 'useractioncomplete', purpose: {consents: {7: true}}, publisher: {consents: {1: true}}})});
        assert.strictEqual(publisher.state(), 'granted', 'consent given to the publisher counts');
        const less = page({tcf: tcfApi({eventStatus: 'useractioncomplete', purpose: {consents: {1: true}}})});
        assert.strictEqual(less.state(), 'refused', 'storage without measurement is a refusal');
        const outside = page({tcf: tcfApi(Object.assign({}, tcfYes, {gdprApplies: false}))});
        assert.strictEqual(outside.state(), 'pending', 'a TC string outside the GDPR decides nothing');
        assert.strictEqual(outside.banner(), null);
        const early = page({tcf: tcfApi(Object.assign({}, tcfYes, {eventStatus: 'cmpuishown'}))});
        assert.strictEqual(early.state(), 'pending', 'no decision until the tool has one');
        const off = page({tcf: tcfApi(tcfYes), settings: {tools: false}});
        assert.strictEqual(off.state(), 'pending', 'not read when the account turned the tools off');
        assert.ok(off.banner());
    }

    // Google Consent Mode: a default only marks the tool; an update decides.
    {
        const dataLayer = [['consent', 'default', {ad_storage: 'denied'}]];
        const p = page({dataLayer});
        assert.strictEqual(p.state(), 'pending');
        assert.strictEqual(p.banner(), null, 'a default keeps the banner away');
        dataLayer.push(['consent', 'update', {ad_storage: 'granted', analytics_storage: 'denied'}]);
        p.run('p202ReadTools()');
        assert.strictEqual(p.state(), 'granted');
        dataLayer.push(['consent', 'update', {ad_storage: 'denied'}]);
        p.run('p202ReadTools()');
        assert.strictEqual(p.state(), 'refused');
        assert.deepStrictEqual(p.events.map((e) => e.detail), [
            {state: 'granted', source: 'consent_mode'}, {state: 'refused', source: 'consent_mode'},
        ]);
        p.window.p202ConsentProof('P');
        await p.settle();
        assert.deepStrictEqual(p.posts.map((x) => x.fields.choice), ['granted', 'withdrawn']);
        const replaced = page({dataLayer: [['consent', 'default', {}], ['consent', 'update', {ad_storage: 'denied'}]]});
        assert.strictEqual(replaced.state(), 'refused');
        replaced.window.dataLayer = [['consent', 'update', {ad_storage: 'granted'}]];
        replaced.run('p202ReadTools()');
        assert.strictEqual(replaced.state(), 'granted', 'a replaced dataLayer is read from its start');
    }

    // Consent Mode's ad_user_data: a yes covers it only when an update grants
    // it, and a change of it beside a yes is recorded without ending the yes.
    {
        const update = (signals) => ['consent', 'update', signals];
        const sent = async (first, later = [], options = {}) => {
            const dataLayer = first.slice();
            const p = page(Object.assign({required: false, dataLayer}, options));
            for (const entries of later) { dataLayer.push(...entries); p.run('p202ReadTools()'); }
            p.run('p202ReadTools()');
            p.window.p202ConsentProof('P');
            await p.settle();
            return {p, sources: p.posts.map((x) => [x.fields.choice, x.fields.source])};
        };
        const [yes, no] = [{ad_storage: 'granted', ad_user_data: 'granted'}, {ad_storage: 'granted', ad_user_data: 'denied'}];
        const [full, plain] = [['granted', 'consent_mode_ads'], ['granted', 'consent_mode']];
        const both = await sent([update(yes)]);
        assert.deepStrictEqual(both.sources, [full]);
        assert.ok('p202lpid' in both.p.posts[0].fields);
        assert.deepStrictEqual(both.p.events.map((e) => e.detail), [{state: 'granted', source: 'consent_mode'}], 'the page is told the source it knows');
        assert.deepStrictEqual((await sent([update(no)])).sources, [plain], 'ad_user_data denied');
        assert.deepStrictEqual((await sent([update({ad_storage: 'granted'})])).sources, [plain], 'ad_user_data absent');
        assert.deepStrictEqual((await sent([update({ad_storage: 'granted', ad_user_data: true})])).sources, [plain], 'not a value Google lists');
        assert.deepStrictEqual((await sent([['consent', 'default', yes], update({ad_storage: 'granted'})])).sources, [plain], 'a default is not the visitor\'s answer');
        assert.deepStrictEqual((await sent([update({ad_storage: 'granted'}), update({ad_user_data: 'granted'})])).sources, [full], 'two updates read together');
        assert.deepStrictEqual((await sent([update({ad_user_data: 'granted'})])).sources, [], 'no yes without ad_storage');

        const taken = await sent([update(yes)], [[update({ad_user_data: 'denied'})]]);
        assert.deepStrictEqual(taken.sources, [full, plain], 'ad_user_data taken back later');
        assert.strictEqual(taken.p.state(), 'granted', 'and nothing withdrawn');
        assert.ok(!('p202lpid' in taken.p.posts[1].fields), 'nor linked again');
        assert.strictEqual(taken.p.events.length, 1);
        assert.deepStrictEqual((await sent([update(no)], [], {store: taken.p.store})).sources, [], 'said again on the next page is no change');
        assert.deepStrictEqual((await sent([update(yes)], [], {store: taken.p.store})).sources, [full], 'granted on a later page');
        assert.deepStrictEqual((await sent([update(yes)], [], {store: taken.p.store})).sources, []);

        assert.deepStrictEqual((await sent([update(no)], [], {tcf: tcfApi(tcfYes)})).sources, [['granted', 'tcf'], plain], 'denied beside another tool\'s yes');
        assert.deepStrictEqual((await sent([update(yes)], [], {tcf: tcfApi(tcfYes)})).sources, [['granted', 'tcf']]);
        const paged = await sent([update({ad_user_data: 'denied'})]);
        paged.p.window.p202.consent(true);
        await paged.p.settle();
        assert.deepStrictEqual(paged.p.posts.map((x) => x.fields.source), ['page', 'consent_mode'], 'a yes given after the denial');
        paged.p.window.p202.consent(false);
        assert.ok(!paged.p.store.items.has('p202_consent_ads'), 'gone with the yes');
    }

    // A tool of the page's own: no banner, and its call is the answer.
    {
        const p = page({p202: {consentTool: true}});
        assert.strictEqual(p.banner(), null);
        assert.strictEqual(p.state(), 'pending');
        p.window.p202.consent(true);
        assert.strictEqual(p.state(), 'granted');
        const yes = page({p202: {consent: true}});
        assert.strictEqual(yes.state(), 'granted', 'a yes set before the snippet');
        assert.deepStrictEqual(yes.events.map((e) => e.detail), [{state: 'granted', source: 'page'}]);
        const no = page({p202: {consent: false}});
        assert.strictEqual(no.state(), 'refused');
        assert.strictEqual(no.forgotContext.length, 1, 'a refusal set before the snippet expires the click context cookie');
        assert.strictEqual(no.banner(), null, 'nothing to ask a visitor who refused');
    }

    // The URL: a refusal is taken, a 1 is not a yes; an old yes is asked again.
    {
        assert.strictEqual(page({query: 'p202_consent=1'}).state(), 'pending');
        const refusedOnUrl = page({query: 'p202_consent=0'});
        assert.strictEqual(refusedOnUrl.state(), 'refused');
        assert.strictEqual(refusedOnUrl.forgotContext.length, 1, 'a refusal on the URL expires the click context cookie');
        assert.strictEqual(page({query: 'p202_consent=1'}).forgotContext.length, 0, 'the positive control: no refusal, nothing expired');
        const old = page({store: storage({p202_consent: '1', p202_consent_at: String(1_800_000_000_000 - 396 * DAY)})});
        assert.strictEqual(old.state(), 'pending', 'a yes older than 13 months is asked again');
        assert.ok(old.banner());
        const kept = page({store: storage({p202_consent: '1', p202_consent_at: String(1_800_000_000_000 - 30 * DAY)})});
        assert.strictEqual(kept.state(), 'granted');
        assert.strictEqual(kept.banner(), null);
        assert.ok(kept.reopen());
        const undated = page({store: storage({p202_consent: '1'})});
        assert.strictEqual(undated.state(), 'pending', 'a yes with no date is not one this script kept');
    }

    // Not asked: tracked unless they refuse, and no banner.
    {
        const p = page({required: false});
        assert.strictEqual(p.state(), 'implied');
        assert.strictEqual(p.banner(), null);
        assert.match(p.window.p202.lpid(), /^[0-9a-f]{32}$/);
        assert.strictEqual(p.reopen(), null, 'nothing to change before an answer');
    }

    // A page's own link reopens the banner, and then no corner button is added.
    {
        const p = page({marked: 1});
        p.button('Accept').click();
        assert.strictEqual(p.reopen(), null);
        p.marked[0].click();
        assert.ok(p.banner());
        const off = page({settings: {banner: false}});
        assert.strictEqual(off.banner(), null, 'the banner switched off');
        assert.strictEqual(off.state(), 'pending', 'and the visitor is still asked first');
        assert.strictEqual(off.window.p202.consentSettings(), false);
    }

    console.log('Consent harness passed');
})().catch((e) => { console.error(e); process.exit(1); });
