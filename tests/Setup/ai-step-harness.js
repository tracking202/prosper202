'use strict';

// Runs landing.php's consent blocks and its block for AI ad visitors under
// node with a small DOM: who is shown the step, the wording a theme gets, the
// questions, and the answers posted. Usage: node ai-step-harness.js <landing.php>
const assert = require('assert');
const fs = require('fs');
const vm = require('vm');

const source = fs.readFileSync(process.argv[2], 'utf8');
function slice(from, to) {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);
    assert.ok(start > 0 && end > start, 'landing.php has ' + from);
    return source.slice(start, end);
}
const block = slice('// --- First-party identity (plan §6.2) ---', '// --- Split test: one variant per visitor ---')
    + slice('// --- AI ad visitors ---', '\n})();\n\n})();') + '\n})();';

const POST_URL = 'https://track.example/tracking202/static/ai-step.php';
const ASKED = 'p202aistep_4215';
const STEP = {
    known: false,
    sources: ['chatgpt', 'chatgpt.com', 'perplexity'],
    paidMedium: '^(paid.*|cpc|cpm|cpa|ppc|ads?)$',
    themeParam: 'p202_theme',
    questions: [
        {ask: 'What for?', answers: ['A gift', '<b>me</b> & co'], variable: 'c1'},
        {ask: 'When?', answers: ['Now', 'Later'], variable: 'c3'},
    ],
    thanks: 'Thanks',
    themes: [
        {theme: 'gifts', part: '', text: 'Gifts <i>now</i>'},
        {theme: 'gifts', part: 'button', text: 'See gifts'},
    ],
};
const AD = 'utm_source=chatgpt&utm_medium=paid';

function storage(initial = {}) {
    const items = new Map(Object.entries(initial));
    return {items, getItem: (k) => (items.has(k) ? items.get(k) : null), setItem: (k, v) => { items.set(k, String(v)); },
        removeItem: (k) => { items.delete(k); }};
}
let focused = null;
function element(tag) {
    return {
        tag, className: '', textContent: '', id: '', type: '', lang: '', children: [], attrs: {}, listeners: {}, parentNode: null, shadow: null,
        setAttribute(name, value) { this.attrs[name] = value; },
        getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; },
        get firstChild() { return this.children[0] || null; },
        appendChild(child) { child.parentNode = this; this.children.push(child); return child; },
        removeChild(child) { this.children = this.children.filter((c) => c !== child); child.parentNode = null; return child; },
        addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); },
        fire(type, ev) { (this.listeners[type] || []).forEach((fn) => fn(ev || {preventDefault() {}})); },
        focus() { focused = this; },
        attachShadow(init) { assert.strictEqual(init.mode, 'closed'); this.shadow = element('#shadow'); return this.shadow; },
    };
}
function all(root, test, found = []) {
    if (test(root)) { found.push(root); }
    root.children.concat(root.shadow ? [root.shadow] : []).forEach((child) => all(child, test, found));
    return found;
}

// options: step, query, required (must say yes first), local, tab, c1..c4, banner, gpc, loading, beacon (false: not answered yet)
function page(options = {}) {
    focused = null;
    const params = new URLSearchParams(options.query === undefined ? AD : options.query);
    const get = (name) => params.getAll(name).join(', ');
    const timers = [];
    const posts = [];
    const onDocument = {};
    const body = element('body');
    const headline = element('h1');
    headline.textContent = 'Own headline';
    headline.attrs['data-p202-theme-text'] = '';
    const button = element('a');
    button.textContent = 'Own button';
    button.attrs['data-p202-theme-text'] = 'button';
    const tab = options.tab || storage();
    const window = {
        localStorage: options.local || storage(),
        crypto: {getRandomValues(a) { return a.fill(7); }},
        fetch(url, init) { posts.push({url, fields: Object.fromEntries(new URLSearchParams(init.body))}); return Promise.resolve({status: 204}); },
    };
    if (options.tabBlocked) {
        Object.defineProperty(window, 'sessionStorage', {get() { throw new Error('blocked'); }});
    } else {
        window.sessionStorage = tab;
    }
    const context = {
        window, URLSearchParams, Uint8Array, isFinite, Number, String, Object, Promise, Date, RegExp,
        navigator: {globalPrivacyControl: options.gpc === true},
        setTimeout: (fn, ms) => { timers.push({fn, ms: ms || 0}); return timers.length; },
        clearTimeout: (id) => { if (id) { timers[id - 1] = {fn() {}, ms: -1}; } },
        setInterval: () => 0,
        CustomEvent: function (type, init) { this.type = type; this.detail = init.detail; },
        document: {
            readyState: options.loading ? 'loading' : 'complete', body, createElement: element,
            createTextNode: (text) => Object.assign(element('#text'), {textContent: text}),
            querySelector: () => null,
            querySelectorAll: (sel) => (sel === '[data-p202-theme-text]' ? [headline, button] : []),
            addEventListener(type, fn) { (onDocument[type] = onDocument[type] || []).push(fn); },
            dispatchEvent(ev) { (onDocument[ev.type] || []).forEach((fn) => fn(ev)); return true; },
        },
        _params: params, t202GetVar: get, t202Enc: encodeURIComponent,
        utm_source: get('utm_source'), utm_medium: get('utm_medium'),
        c1: options.c1 || '', c2: '', c3: options.c3 || '', c4: '',
        p202PurLinkRevoked: false, P202_VARIANT_KEY: 'v', p202SubidOrigForget() {}, p202ClickContextForget() {}, p202ConfigurePurLinks() {},
        p202BeaconFinished: options.beacon !== false, p202EventQueue: [],
    };
    const values = {
        '$p202TrackerHostJs': '"track.example"', '$p202CampaignCaptureJs': 'true',
        '$p202ConsentRequiredJs': String(options.required === true), '$p202ConsentUrlJs': '"https://track.example/consent.php"',
        '$p202ConsentSettingsJs': JSON.stringify({banner: options.banner === true, tools: false, title: 'Privacy', text: 't', accept: 'Yes', reject: 'No'}),
        '$lpip_js': '"4215"', '$p202AiStepUrlJs': JSON.stringify(POST_URL),
        '$p202AiStepJs': JSON.stringify(options.step === undefined ? STEP : options.step),
    };
    const code = block.replace(/<\?php echo (\$[A-Za-z0-9_]+); \?>/g, (whole, name) => {
        assert.ok(name in values, 'a value for ' + name);
        return values[name];
    });
    assert.ok(!code.includes('<?php'), 'every PHP value is substituted');
    vm.createContext(context);
    vm.runInContext(code, context);
    const settle = (upTo = 0) => {
        for (let ran = true; ran;) {
            ran = false;
            for (let i = 0; i < timers.length; i++) {
                if (timers[i].ms >= 0 && timers[i].ms <= upTo) { const fn = timers[i].fn; timers[i] = {fn() {}, ms: -1}; ran = true; fn(); }
            }
        }
    };
    const host = () => body.children.find((c) => c.className === 'p202-ai-step') || null;
    const box = () => (host() ? all(host(), (e) => / raised$|^box$/.test(e.className))[0] : null);
    const p = {
        window, body, headline, button, posts, tab, context, settle, host, box,
        run: (js) => vm.runInContext(js, context),
        ready() { (onDocument.DOMContentLoaded || []).forEach((fn) => fn()); settle(); },
        text: () => (box() ? all(box(), (e) => e.className === 'title')[0].textContent : null),
        choices: () => all(box(), (e) => e.tag === 'button' && e.className === ''),
        close: () => all(box(), (e) => e.className === 'close')[0],
        answers: () => posts.filter((post) => post.url === POST_URL).map((post) => post.fields),
        wording: () => [headline.textContent, button.textContent],
    };
    settle();
    if (options.proof !== false) { window.p202ConsentProof('proof-1'); }
    return p;
}
const OWN = ['Own headline', 'Own button'];
const untouched = (p, why) => { assert.deepStrictEqual([p.wording(), p.body.children.length, p.answers()], [OWN, 0, []], why); };

// Not shown to be an AI ad visitor, or no step (off, or it could not be read): the page as it is.
{
    const theme = '&p202_theme=gifts';
    untouched(page({step: null, query: AD + theme}), 'no step');
    for (const query of ['', 'utm_source=chatgpt.com', 'utm_source=google&utm_medium=cpc', 'utm_medium=paid',
        'utm_source=chatgpt&utm_medium=referral', 'utm_source=chatgpt&utm_medium=unpaid', 'utm_source=notchatgpt&utm_medium=paid']) {
        untouched(page({query: query + theme}), query);
    }
}
// Shown: the source and medium in any case, OpenAI's click id, or what the server knows.
for (const options of [{}, {query: 'utm_source=ChatGPT.com&utm_medium=CPC'}, {query: 'oppref=abc'}, {query: '', step: {...STEP, known: true}}]) {
    assert.strictEqual(page(options).text(), 'What for?', JSON.stringify(options));
}

// The wording is the owner's for the theme, as text; an unknown theme, one of JavaScript's own names, or two at once leave the page's.
{
    assert.deepStrictEqual(page({query: AD + '&p202_theme=gifts'}).wording(), ['Gifts <i>now</i>', 'See gifts']);
    for (const theme of ['', '&p202_theme=other', '&p202_theme=constructor', '&p202_theme=__proto__', '&p202_theme=GIFTS',
        '&p202_theme=gifts&p202_theme=gifts', '&p202_theme=%3Cimg%20src%3Dx%3E']) {
        assert.deepStrictEqual(page({query: AD + theme}).wording(), OWN, theme);
    }
    // The wording needs no answer about consent: it is read from this page's URL and kept nowhere.
    assert.strictEqual(page({query: AD + '&p202_theme=gifts', gpc: true}).headline.textContent, 'Gifts <i>now</i>');
}

// The card: a closed region over the page, no focus taken; each question in turn, then the thanks, then gone.
{
    const p = page();
    assert.deepStrictEqual([p.box().attrs.role, focused], ['region', null]);
    assert.deepStrictEqual(p.choices().map((b) => [b.textContent, b.type]), [['A gift', 'button'], ['<b>me</b> & co', 'button']]);
    p.settle(200);
    assert.strictEqual(all(p.host(), (e) => e.attrs.role === 'status')[0].textContent, 'What for?', 'read out');
    p.choices()[1].fire('click');
    assert.strictEqual(p.text(), 'When?');
    assert.strictEqual(focused.textContent, 'When?', 'the next question takes the focus');
    p.choices()[0].fire('click');
    assert.deepStrictEqual([p.text(), focused.textContent, p.choices().length], ['Thanks', 'Thanks', 0]);
    assert.deepStrictEqual(p.answers(), [
        {proof: 'proof-1', variable: 'c1', answer: '<b>me</b> & co'}, {proof: 'proof-1', variable: 'c3', answer: 'Now'},
    ]);
    p.settle(6000);
    assert.strictEqual(p.host(), null);
    // Asked once in a tab.
    assert.strictEqual(page({tab: p.tab}).host(), null);
    assert.strictEqual(page({tabBlocked: true}).text(), 'What for?', 'storage that throws');
}
// Closed by its button or Escape: nothing is posted and it is not asked again.
for (const close of [(p) => p.close().fire('click'), (p) => p.box().fire('keydown', {key: 'Escape'})]) {
    const p = page();
    close(p);
    assert.deepStrictEqual([p.host(), p.answers(), p.tab.getItem(ASKED)], [null, [], '1']);
}
// No thanks line: gone with the last answer. A question whose variable the visit has is not asked.
{
    const p = page({step: {...STEP, thanks: ''}, c1: 'src'});
    assert.strictEqual(p.text(), 'When?');
    p.choices()[1].fire('click');
    assert.strictEqual(p.host(), null);
    assert.deepStrictEqual(p.answers().map((a) => a.variable), ['c3']);
    assert.strictEqual(page({c1: 'a', c3: 'b'}).host(), null);
}
// An answer before the click is recorded waits for it; without its proof none is sent.
{
    const p = page({beacon: false, proof: false});
    p.choices()[0].fire('click');
    assert.deepStrictEqual(p.answers(), []);
    p.window.p202ConsentProof('late');
    p.run('p202EventQueue.forEach(function (go) { go(); })');
    assert.deepStrictEqual(p.answers(), [{proof: 'late', variable: 'c1', answer: 'A gift'}]);
    const none = page({proof: false});
    none.choices()[0].fire('click');
    assert.deepStrictEqual(none.answers(), []);
}
// Consent: a visitor who must be asked first sees no question until their yes, which goes with the answer;
// a refusal, Global Privacy Control and a withdrawal show none, and forget that the tab was asked.
{
    const p = page({required: true});
    assert.strictEqual(p.host(), null);
    p.window.p202.consent(true);
    p.settle();
    p.choices()[0].fire('click');
    assert.strictEqual(p.answers()[0].p202_consent, '1');
    p.window.p202.consent(false);
    p.settle();
    assert.strictEqual(p.host(), null);

    const refused = page({local: storage({p202_consent: '0'}), tab: storage({[ASKED]: '1'})});
    assert.deepStrictEqual([refused.host(), refused.tab.getItem(ASKED)], [null, null]);
    assert.strictEqual(page({gpc: true}).host(), null);
    assert.strictEqual(page({query: AD + '&p202_consent=0'}).host(), null);
}
// Above the button that reopens the consent choice, which appears after the answer.
{
    const p = page({required: true, banner: true});
    p.run('p202BannerAnswer(true)');
    p.settle();
    assert.strictEqual(p.box().className, 'box raised');
}
// A page still loading: worded at once and again when it is ready, asked once.
{
    const p = page({loading: true, query: AD + '&p202_theme=gifts'});
    assert.deepStrictEqual([p.headline.textContent, p.host()], ['Gifts <i>now</i>', null]);
    p.button.textContent = 'Own button';
    p.ready();
    assert.deepStrictEqual([p.button.textContent, p.text()], ['See gifts', 'What for?']);
    assert.strictEqual(p.window.p202.aiStep, true);
}
console.log('AI step harness passed');
