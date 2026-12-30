'use strict';

const assert = require('assert');
const fs = require('fs');
const vm = require('vm');

const source = fs.readFileSync(process.argv[2], 'utf8');
function between(start, end) {
    const from = source.indexOf(start);
    const to = source.indexOf(end, from);
    assert.ok(from >= 0 && to > from, start);
    return source.slice(from, to);
}
const bridge = between("var p202ClickContextRequest = '';", '// The redirect that stands in for a PurLink');
const cookies = between('function createCookie(', 'function readCookie(');
const cookieFunctions = between('function createCookie(', '// Expose cookie/param functions globally');
const forget = between('function p202SubidOrigForget()', 'function p202ConfigurePurLinks(pageview)');
const done = between('function p202BeaconDone()', '// A beacon that never answers');
const random = between('function p202NewEventId()', 'function p202SendEvent(');

function page(options = {}) {
    let now = 100000;
    let consent = options.consent || 'implied';
    let recjs = options.existingRecorder === true;
    let generation = 0;
    const timers = [];
    const events = [];
    const listeners = new Map();
    const jar = new Map(Object.entries(options.cookies || {}));
    const context = {
        Date, Math, Uint8Array, String, Number, isFinite,
        window: {p202: {}, crypto: {getRandomValues(bytes) {
            generation++;
            bytes.fill(generation);
            return bytes;
        }}},
        document: {
            getElementById: (id) => id === 'recjs' && recjs ? {} : null,
            addEventListener(name, callback) {
                if (!listeners.has(name)) { listeners.set(name, []); }
                listeners.get(name).push(callback);
            },
            dispatchEvent(event) {
                events.push(JSON.parse(JSON.stringify(event)));
                for (const callback of listeners.get(event.type) || []) { callback(event); }
                return true;
            },
        },
        CustomEvent: function(type, options) { this.type = type; this.detail = options.detail; },
        setTimeout(callback, delay) { timers.push({callback, at: now + delay}); },
        p202PurLinkRevoked: false,
        p202ConsentGiven: () => consent === 'implied' || consent === 'granted',
        p202ConsentState: () => consent,
    };
    Object.defineProperty(context.document, 'cookie', {
        get: () => [...jar].map(([key, value]) => `${key}=${value}`).join('; '),
        set(value) {
            const [pair] = value.split(';');
            const split = pair.indexOf('=');
            if (pair.slice(split + 1) === '' && value.includes('expires=')) {
                jar.delete(pair.slice(0, split));
                return;
            }
            jar.set(pair.slice(0, split), pair.slice(split + 1));
        },
    });
    context.Date = class extends Date {
        static now() { return now; }
    };
    vm.createContext(context);
    function install(eventOnly = options.noRecorder) {
        const code = bridge.replace(/<\?php echo \$p202BeaconFinishedJs; \?>/g, eventOnly ? 'true' : 'false');
        assert.ok(!code.includes('<?php'));
        vm.runInContext('(function(){' + cookieFunctions + forget + random + code
            + 'var p202BeaconFinished = false; var p202EventQueue = [];'
            + done + 'window.finishRecorder = p202BeaconDone;})();', context);
    }
    install();
    return {
        context, jar, events, install,
        request: () => context.window.p202.clickContext.requestId,
        state: () => JSON.parse(JSON.stringify(context.window.p202.clickContext())),
        respond(subid = '1042', token = 'signed-token', request = context.window.p202.clickContext.requestId) {
            context.window.p202ClickContextReady({subid, t202ctx: token}, request);
            const value = JSON.stringify(token);
            vm.runInContext('(function(){' + cookies + 'createCookie("tracking202ctx",' + value + ',0);})();', context);
        },
        writeCookie(name, value) {
            vm.runInContext('(function(){' + cookies + 'createCookie(' + JSON.stringify(name)
                + ',' + JSON.stringify(value) + ',0);})();', context);
        },
        finish: () => context.window.finishRecorder(),
        recorder(value) { recjs = value; },
        choose(state) {
            consent = state;
            context.document.dispatchEvent({type: 'p202:consent', detail: {state}});
        },
        advance(ms, runTimers = true) {
            now += ms;
            if (runTimers) {
                for (const timer of timers.splice(0)) {
                    if (timer.at <= now) { timer.callback(); }
                    else { timers.push(timer); }
                }
            }
        },
    };
}

const empty = (status) => ({status, subid: '', t202ctx: ''});

{
    const p = page({cookies: {tracking202subid: 'older-click', tracking202ctx: 'older-token'}});
    assert.deepStrictEqual(p.state(), empty('pending'));
    assert.match(p.request(), /^[0-9a-f]{32}$/);
    p.respond();
    p.writeCookie('tracking202subid', '1042');
    assert.deepStrictEqual(p.state(), {status: 'ready', subid: '1042', t202ctx: 'signed-token'});
    assert.strictEqual(p.jar.get('tracking202ctx'), 'signed-token');
    assert.strictEqual(p.jar.get('tracking202subid'), '1042');
    p.writeCookie('tracking202subid', '2042');
    assert.strictEqual(p.jar.get('tracking202subid'), '1042');
    assert.deepStrictEqual(p.events, [{type: 'p202:clickcontext', detail: p.state()}]);
    const snapshot = p.context.window.p202.clickContext();
    snapshot.subid = 'forged';
    assert.strictEqual(p.state().subid, '1042');
    p.finish();
    p.advance(10001);
    assert.strictEqual(p.state().status, 'ready');
}

{
    const p = page();
    p.respond('2042', 'wrong-page-token', 'f'.repeat(32));
    assert.deepStrictEqual(p.state(), empty('pending'));
    assert.ok(!p.jar.has('tracking202ctx'));
    p.respond('1042', 'current-page-token');
    assert.strictEqual(p.state().t202ctx, 'current-page-token');
}

{
    const p = page();
    const request = p.request();
    const getter = p.context.window.p202.clickContext;
    const callback = p.context.window.p202ClickContextReady;
    p.install();
    assert.strictEqual(p.request(), request);
    assert.strictEqual(p.context.window.p202.clickContext, getter);
    assert.strictEqual(p.context.window.p202ClickContextReady, callback);
    p.recorder(true);
    p.install();
    p.respond();
    assert.strictEqual(p.state().status, 'ready');
}

for (const consent of ['pending', 'refused']) {
    const p = page({consent, cookies: {
        tracking202ctx: 'stale', tracking202subid: '11', _t202SubidOrig: '11', _t202SubidOrig_p1: '11-offer-mac', other: 'kept',
    }});
    assert.deepStrictEqual(p.state(), empty('denied'));
    assert.ok(!p.jar.has('tracking202ctx'));
    assert.deepStrictEqual([...p.jar.keys()], ['other']);
    p.choose('granted');
    p.respond();
    p.writeCookie('tracking202subid', '1042');
    p.writeCookie('_t202SubidOrig', '1042');
    assert.deepStrictEqual(p.state(), empty('denied'));
    assert.ok(!p.jar.has('tracking202ctx'));
    assert.deepStrictEqual([...p.jar.keys()], ['other']);
}

for (const beforeResponse of [true, false]) {
    const p = page();
    if (!beforeResponse) { p.respond(); }
    p.choose('refused');
    p.respond();
    p.writeCookie('tracking202subid', '1042');
    p.writeCookie('_t202SubidOrig', '1042');
    assert.deepStrictEqual(p.state(), empty('denied'));
    assert.ok(!p.jar.has('tracking202ctx'));
    assert.ok(!p.jar.has('tracking202subid'));
    assert.ok(!p.jar.has('_t202SubidOrig'));
}

for (const runTimers of [true, false]) {
    const p = page({cookies: {tracking202ctx: 'old'}});
    p.advance(10000, runTimers);
    p.respond();
    p.writeCookie('tracking202subid', '1042');
    p.writeCookie('_t202SubidOrig', '1042');
    assert.deepStrictEqual(p.state(), empty('unavailable'));
    assert.strictEqual(p.jar.get('tracking202ctx'), 'old');
    assert.ok(!p.jar.has('tracking202subid'));
    assert.ok(!p.jar.has('_t202SubidOrig'));
    assert.ok(p.events.every((event) => event.detail.status !== 'ready'));
}

{
    const p = page();
    p.finish();
    p.respond();
    assert.deepStrictEqual(p.state(), empty('unavailable'));
    assert.ok(!p.jar.has('tracking202ctx'));
}

{
    const p = page();
    const oldRequest = p.request();
    p.advance(10000);
    p.install();
    assert.notStrictEqual(p.request(), oldRequest);
    p.respond('2042', 'old-response', oldRequest);
    assert.deepStrictEqual(p.state(), empty('pending'));
    p.respond('3042', 'new-response');
    assert.deepStrictEqual(p.state(), {status: 'ready', subid: '3042', t202ctx: 'new-response'});
}

{
    const p = page();
    p.respond('1042', '');
    assert.deepStrictEqual(p.state(), {status: 'ready', subid: '1042', t202ctx: ''});
}

{
    const p = page();
    p.respond('', '');
    assert.deepStrictEqual(p.state(), empty('denied'));
}

{
    const p = page({noRecorder: true});
    assert.deepStrictEqual(p.state(), empty('event-only'));
    assert.strictEqual(p.request(), '');
    p.respond();
    assert.deepStrictEqual(p.state(), empty('event-only'));
    p.choose('refused');
    assert.deepStrictEqual(p.state(), empty('denied'));
    p.choose('granted');
    assert.deepStrictEqual(p.state(), empty('denied'));
}

{
    const p = page({noRecorder: true, consent: 'pending'});
    assert.deepStrictEqual(p.state(), empty('pending'));
    p.choose('granted');
    assert.deepStrictEqual(p.state(), empty('event-only'));
    assert.deepStrictEqual(p.events, [
        {type: 'p202:consent', detail: {state: 'granted'}},
        {type: 'p202:clickcontext', detail: p.state()},
    ]);
    p.advance(10001);
    assert.deepStrictEqual(p.state(), empty('event-only'));
}

{
    const p = page({noRecorder: true, consent: 'pending'});
    p.choose('refused');
    p.choose('granted');
    assert.deepStrictEqual(p.state(), empty('denied'));
}

{
    const p = page({noRecorder: true, consent: 'pending'});
    p.install(false);
    assert.match(p.request(), /^[0-9a-f]{32}$/);
    assert.deepStrictEqual(p.state(), empty('denied'));
    p.choose('granted');
    p.respond();
    assert.deepStrictEqual(p.state(), empty('denied'));
}

{
    const p = page({existingRecorder: true});
    assert.deepStrictEqual(p.state(), empty('unavailable'));
}

process.stdout.write('Click context harness passed\n');
