'use strict';

// Runs landing.php's whole script as served, on a page whose site holds a
// known customer's token, and prints what the visitor's browser then sends and
// keeps. Usage: node customer-events-harness.js <script file> <case as JSON>
// case: search, gpc, answer (p202.consent()'s, given after the load), stored
// (the answer an earlier visit left), putBack (an older copy of the script, in
// another tab, writes the token again: while the page still looks for one when
// the refusal came before the load, after the refusal otherwise). The customer's
// fields asked for are answered last ("shown": what the page then says).
const fs = require('fs');
const vm = require('vm');

const [file, given] = process.argv.slice(2);
const visit = JSON.parse(given);
const search = visit.search || '';
const jar = new Map([['tracking202p13n', 'T'.repeat(43)], ['tracking202p13nh', 'h:' + 'd'.repeat(64)], ['other', 'kept']]);
const items = new Map(visit.stored === undefined ? [] : [['p202_consent', visit.stored]]);
const sent = [];
const record = [];
const timers = [];
const asked = [];
const listeners = {};
const listen = (name, fn) => { (listeners[name] = listeners[name] || []).push(fn); };
const fire = (name) => { (listeners[name] || []).forEach((fn) => fn({})); };
const video = {duration: 100, currentTime: 30, addEventListener: (name, fn) => listen('video:' + name, fn)};
const field = {textContent: '', tagName: 'SPAN', getAttribute: (name) => (name === 'name' ? 't202p13n_first_name' : null)};
const element = (tag) => ({tagName: tag.toUpperCase(), setAttribute() {}, getAttribute: () => null, hasAttribute: () => false,
    appendChild() {}, addEventListener() {}});
const head = {appendChild(el) { if (el.src) { record.push(el.src); } }};
const document = {
    readyState: 'complete', referrer: '', head, hidden: false,
    documentElement: {setAttribute() {}, scrollHeight: 2000, clientHeight: 1000, scrollTop: 1000},
    createElement: element, createTextNode: () => ({}), body: element('body'),
    getElementById: () => null, getElementsByTagName: () => [{parentNode: head}],
    querySelector: () => null,
    querySelectorAll: (sel) => (sel === 'video' ? [video] : (sel.indexOf('t202p13n_') !== -1 ? [field] : [])),
    addEventListener: (name, fn) => listen('document:' + name, fn), removeEventListener() {},
    dispatchEvent(ev) { fire('document:' + ev.type); return true; },
};
Object.defineProperty(document, 'cookie', {
    get: () => [...jar].map(([k, v]) => k + '=' + v).join('; '),
    set(text) {
        const [pair, ...rest] = text.split('; ');
        const at = pair.indexOf('=');
        const expires = rest.find((p) => p.startsWith('expires='));
        if (expires && Date.parse(expires.slice(8)) < Date.now()) { jar.delete(pair.slice(0, at)); return; }
        jar.set(pair.slice(0, at), pair.slice(at + 1));
    },
});
let now = Date.now();
const window = {
    location: {search, href: 'https://lp.example/' + search, hostname: 'lp.example'},
    localStorage: {getItem: (k) => (items.has(k) ? items.get(k) : null), setItem: (k, v) => items.set(k, String(v)),
        removeItem: (k) => items.delete(k)},
    crypto: {getRandomValues(a) { a.fill(7); return a; }},
    console, pageYOffset: 1000, addEventListener: listen, removeEventListener() {},
};
window.window = window;
window.document = document;
const post = (url, body) => sent.push({path: new URL(url).pathname, body});
const context = vm.createContext(Object.assign(window, {
    URLSearchParams, URL, Uint8Array, Uint32Array, Promise, JSON, Math, Object, Array, String, Number, isFinite,
    Date: class extends Date { static now() { return now; } },
    Blob: function (parts) { this.text = parts.join(''); },
    navigator: {language: 'en-US', userAgent: 'node', globalPrivacyControl: visit.gpc === true,
        sendBeacon(url, blob) { post(url, blob.text); return true; }},
    screen: {width: 1280, height: 800},
    CustomEvent: function (type, init) { this.type = type; this.detail = init && init.detail; },
    XMLHttpRequest: function () {
        this.open = (method, url) => { this.url = url; };
        this.setRequestHeader = () => {};
        this.send = (body) => { post(this.url, body); if (this.url.endsWith('/p13n.php')) { asked.push(this); } };
    },
    setTimeout: (fn, ms) => { if (!ms || ms <= 400) { timers.push(fn); } return 0; },
    clearTimeout() {}, setInterval: () => 0, clearInterval() {},
}));
vm.runInContext(fs.readFileSync(file, 'utf8'), context, {filename: 'landing.php'});
if (visit.putBack && visit.answer === undefined) { jar.set('tracking202p13n', 'T'.repeat(43)); }
for (let i = 0; i < 50 && timers.length; i++) { timers.shift()(); }
if (visit.answer !== undefined) {
    sent.length = 0;
    window.p202.consent(visit.answer);
    // A recorder's answer that arrives after the refusal.
    vm.runInContext('createCookie("tracking202p13n","late",30);createCookie("tracking202p13nh","h:late",30);', context);
}
if (visit.putBack) { jar.set('tracking202p13n', 'T'.repeat(43)); }
asked.forEach((xhr) => { xhr.status = 200; xhr.responseText = '{"first_name":"Ada"}'; xhr.onload(); });
window.t202Track('pricing_viewed', 3);
fire('scroll');
fire('video:timeupdate');
now += 5000;
fire('pagehide');
console.log(JSON.stringify({
    events: sent.filter((r) => r.path.endsWith('/p13n_event.php')).map((r) => new URLSearchParams(r.body).get('event')),
    fields: sent.filter((r) => r.path.endsWith('/p13n.php')).length,
    shown: field.textContent,
    kept: [...jar.keys()].filter((name) => name === 'other' || name.indexOf('tracking202p13n') === 0),
    digest: record.filter((url) => url.indexOf('/record.php?') !== -1).map((url) => new URL(url).searchParams.get('p13n_have')),
}));
