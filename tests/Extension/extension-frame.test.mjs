import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../202-js/p202-extension-frame.js', import.meta.url), 'utf8');
const ORIGIN = 'https://analytics.example.com';

function mount(answer = { ok: true, status: 200, json: async () => ({ token: 'slot-token', expires_at: 99 }) }) {
    const sent = [];
    const requests = [];
    const listeners = {};
    const attributes = {
        'data-origin': ORIGIN, 'data-src': ORIGIN + '/ui', 'data-extension': 'com.example.analytics',
        'data-slot': 'campaign.sidebar', 'data-slot-version': '1', 'data-campaign-id': '7', 'data-token': 'form-token',
    };
    const contentWindow = { postMessage: (message, target) => sent.push({ message, target }) };
    const frame = {
        contentWindow, getAttribute: (key) => attributes[key] ?? null,
        addEventListener: (name, listener) => { listeners[name] = listener; },
    };
    const note = { hidden: true, textContent: '' };
    const window = {
        location: { pathname: '/202-account/extension-frame.php' },
        parent: { document: { documentElement: { getAttribute: () => 'dark' } } },
        frameElement: { height: '320' },
        addEventListener: (name, listener) => { listeners[name] = listener; },
    };
    const fetch = (url, options) => { requests.push({ url, options }); return Promise.resolve(answer); };
    class MutationObserver { observe() {} }
    runInNewContext(script, {
        window, fetch, URLSearchParams, MutationObserver,
        document: { getElementById: (id) => (id === 'p202-extension' ? frame : note) },
    });
    const say = (data, from = {}) => listeners.message({ origin: ORIGIN, source: contentWindow, data, ...from });
    return { sent, requests, listeners, frame, note, window, say };
}

const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

test('the extension is opened and greeted, and given a token when it is ready', async () => {
    const ui = mount();
    assert.equal(ui.frame.src, ORIGIN + '/ui');
    ui.listeners.load();
    ui.say({ v: 1, type: 'p202.ready' });
    await settle();
    assert.deepEqual(ui.sent.map((s) => s.message.type), ['p202.hello', 'p202.init']);
    assert.ok(ui.sent.every((s) => s.target === ORIGIN), 'only its origin is written to');
    const init = JSON.parse(JSON.stringify(ui.sent[1].message));
    assert.deepEqual(init, {
        v: 1, type: 'p202.init', token: 'slot-token', expires_at: 99, slot: 'campaign.sidebar', slot_version: 1,
        context: { campaign_id: 7 }, theme: 'dark',
    });
    assert.ok(!JSON.stringify(ui.sent).includes('form-token'), 'the form token stays here');
});

test('a message from another origin, another window or another version does nothing', async () => {
    for (const [data, from] of [
        [{ v: 1, type: 'p202.ready' }, { origin: 'https://evil.example' }],
        [{ v: 1, type: 'p202.ready' }, { origin: 'null' }],
        [{ v: 1, type: 'p202.ready' }, { source: {} }],
        [{ v: 2, type: 'p202.ready' }, {}],
        [{ type: 'p202.ready' }, {}],
        ['p202.ready', {}],
        [null, {}],
        [{ v: 1, type: 'p202.token' }, {}],
    ]) {
        const ui = mount();
        ui.say(data, from);
        await settle();
        assert.equal(ui.requests.length, 0, JSON.stringify([data, Object.keys(from)]));
        assert.equal(ui.sent.length, 0);
    }
});

test('a height is kept between 80 and 2000 and anything else is ignored', () => {
    const ui = mount();
    for (const [height, want] of [[500.4, '500'], [5, '80'], [1e9, '2000'], ['900', '2000'], [NaN, '2000']]) {
        ui.say({ v: 1, type: 'p202.resize', height });
        assert.equal(ui.window.frameElement.height, want);
    }
});

test('a refused token is said, and nothing is sent', async () => {
    const ui = mount({ ok: false, status: 403, json: async () => ({ error: 'This page expired. Reload it.' }) });
    ui.say({ v: 1, type: 'p202.ready' });
    await settle();
    assert.equal(ui.sent.length, 0);
    assert.equal(ui.note.hidden, false);
    assert.match(ui.note.textContent, /Reload it/);
});
