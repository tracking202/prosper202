/*
 * The bridge between Prosper202 and an extension's page, version 1.
 *
 * To the extension, once its page loaded: p202.hello. It answers p202.ready,
 * and is sent p202.init {slot, slot_version, context, theme, token,
 * expires_at}. Later it may send p202.token, answered with p202.token
 * {token, expires_at}, and p202.resize {height}; it is sent p202.theme
 * {theme} when the theme changes. Every message carries v: 1.
 *
 * A message counts only when it comes from the frame's own window and from
 * the origin its manifest names, and one is sent to that origin alone. The
 * session and its form token are never in one.
 */
(function () {
    'use strict';

    var VERSION = 1;
    var MIN_HEIGHT = 80;
    var MAX_HEIGHT = 2000;
    var frame = document.getElementById('p202-extension');
    var note = document.getElementById('p202-extension-note');
    if (!frame) { return; }
    var origin = frame.getAttribute('data-origin');
    var asking = false;
    var started = false;

    function say(text) {
        if (!note) { return; }
        note.textContent = text;
        note.hidden = text === '';
    }

    function send(message) {
        message.v = VERSION;
        frame.contentWindow.postMessage(message, origin);
    }

    function theme() {
        try {
            return window.parent.document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
        } catch (error) {
            return 'light';
        }
    }

    function context() {
        var id = frame.getAttribute('data-campaign-id');
        return id ? { campaign_id: Number(id) } : {};
    }

    function ask(type) {
        if (asking) { return; }
        asking = true;
        var body = new URLSearchParams({
            token: frame.getAttribute('data-token'),
            extension: frame.getAttribute('data-extension'),
            slot: frame.getAttribute('data-slot'),
            campaign_id: frame.getAttribute('data-campaign-id') || ''
        });
        fetch(window.location.pathname, {
            method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (answer) {
            return answer.json().then(function (data) {
                if (!answer.ok || typeof data.token !== 'string') {
                    throw new Error(typeof data.error === 'string' ? data.error : 'HTTP ' + answer.status);
                }
                return data;
            });
        }).then(function (data) {
            asking = false;
            say('');
            var message = { type: type, token: data.token, expires_at: data.expires_at };
            if (type === 'p202.init') {
                message.slot = frame.getAttribute('data-slot');
                message.slot_version = Number(frame.getAttribute('data-slot-version'));
                message.context = context();
                message.theme = theme();
            }
            started = true;
            send(message);
        }).catch(function (error) {
            asking = false;
            say('The extension could not be signed in. ' + error.message);
        });
    }

    function resize(height) {
        if (typeof height !== 'number' || !isFinite(height) || !window.frameElement) { return; }
        window.frameElement.height = String(Math.round(Math.min(MAX_HEIGHT, Math.max(MIN_HEIGHT, height))));
    }

    window.addEventListener('message', function (event) {
        if (event.origin !== origin || event.source !== frame.contentWindow) { return; }
        var message = event.data;
        if (message === null || typeof message !== 'object' || message.v !== VERSION) { return; }
        if (message.type === 'p202.ready') {
            ask('p202.init');
        } else if (message.type === 'p202.token' && started) {
            ask('p202.token');
        } else if (message.type === 'p202.resize') {
            resize(message.height);
        }
    });

    try {
        new MutationObserver(function () {
            if (started) { send({ type: 'p202.theme', theme: theme() }); }
        }).observe(window.parent.document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });
    } catch (error) {
        // Opened on its own: there is no page whose theme it follows.
    }

    // Opened only now, so no load and no message of its is missed.
    frame.addEventListener('load', function () {
        send({ type: 'p202.hello' });
    });
    frame.src = frame.getAttribute('data-src');
}());
