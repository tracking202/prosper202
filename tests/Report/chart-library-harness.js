'use strict';

// Runs chart.theme.js and p202-overview.js whole, over a page whose report is
// one fragment holding a chart, and answers for the chart library's host.
const fs = require('fs');
const vm = require('vm');
const [themeFile, overviewFile, argsJson] = process.argv.slice(2);
const args = JSON.parse(argsJson);
const said = [];
const scripts = [];
const listeners = {};

function element(attributes = {}) {
    return {
        attributes,
        innerHTML: '',
        style: {},
        isConnected: true,
        setAttribute(name, value) { attributes[name] = String(value); },
        getAttribute(name) { return attributes[name] ?? null; },
        hasAttribute(name) { return Object.hasOwn(attributes, name); },
        matches(selector) { return selector === '[data-p202-chart-range]' && Object.hasOwn(attributes, 'data-p202-chart-range'); },
        querySelector() { return null; },
        querySelectorAll() { return []; },
    };
}

const chart = element({ 'data-p202-chart': JSON.stringify({ series: ['first'] }) });
const panel = element({ 'data-p202-report': '/report' });
panel.querySelectorAll = selector => selector === '[data-p202-chart]' && args.chart ? [chart] : [];
const radio = element({ 'data-p202-chart-range': 'overview-chart', 'data-p202-chart-url': '/charts' });
radio.value = 'days';
const tag = element(args.tag);
const document = {
    currentScript: tag,
    documentElement: element({ 'data-bs-theme': 'light' }),
    head: { appendChild(script) { said.push('asked'); scripts.push(script); } },
    readyState: 'complete',
    createElement() { return {}; },
    addEventListener(type, callback) { (listeners[type] ??= []).push(callback); },
    querySelectorAll(selector) { return selector === '[data-p202-report]' ? [panel] : []; },
    querySelector() { return null; },
    getElementById(id) { return id === 'overview-chart' ? chart : null; },
};
const answers = { '/report': '<div></div>', '/charts': { title: 't', categories: [], json: { series: ['second'] } } };
function post(url) {
    return {
        done(callback) { callback(answers[url]); return this; },
        fail() { return this; },
        always(callback) { callback(); return this; },
    };
}
function jQuery(target) { return { html(value) { target.innerHTML = value; } }; }
jQuery.post = post;
const window = {
    jQuery,
    getComputedStyle() { return { getPropertyValue() { return ''; } }; },
};
const context = vm.createContext({ document, window, MutationObserver: class { observe() { said.push('watches the theme'); } } });
const run = file => vm.runInContext(fs.readFileSync(file, 'utf8'), context, { filename: file });

function library() {
    const it = {
        merge: Object.assign,
        charts: [],
        setOptions(options) { if (options.colors) { said.push('themed'); } },
        chart(target, config) { said.push('drew ' + config.series.join()); },
    };
    context.Highcharts = window.Highcharts = it;
}

const settled = () => new Promise(resolve => setImmediate(resolve));
const steps = {
    arrives() { library(); scripts.at(-1).onload(); },
    arrivesEmpty() { scripts.at(-1).onload(); },
    fails() { scripts.at(-1).onerror(); },
    replaced() { chart.isConnected = false; },
    range() { listeners.change.forEach(callback => callback({ target: radio })); },
};

(async () => {
    run(themeFile);
    run(overviewFile);
    await settled();
    said.push('page ready');
    for (const step of args.steps) {
        steps[step]();
        await settled();
    }
    process.stdout.write(JSON.stringify({
        said,
        html: chart.innerHTML,
        asked: scripts.map(script => ({ src: script.src, referrerPolicy: script.referrerPolicy })),
    }));
})();
