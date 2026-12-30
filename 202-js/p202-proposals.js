/*
 * Account › Proposed changes. Draws the account's staged changes from
 * /api/v3/staged-changes and approves or discards one through the same API,
 * signed in by the page's session.
 *
 * An approval carries `shown`, the API's digest of what this page drew, and
 * the API refuses it when the change or its record has moved on; the page
 * then draws it again. Every name and value was written by somebody else:
 * they reach the page as text nodes only, with the characters that hide or
 * reorder text written out.
 */
(function () {
    'use strict';

    var PAGE = 10;
    /* control, zero-width, bidirectional, tag and other characters that draw as nothing: every
       Default_Ignorable_Code_Point, the blank Braille pattern and the interlinear marks */
    var HIDDEN = /[\u0000-\u0008\u000B-\u001F\u007F-\u009F\u00AD\u034F\u061C\u115F\u1160\u17B4\u17B5\u180B-\u180F\u200B-\u200F\u2028-\u202E\u2060-\u206F\u2800\u3164\uFE00-\uFE0F\uFEFF\uFFA0\uFFF0-\uFFFB]|\uD82F[\uDCA0-\uDCA3]|\uD834[\uDD73-\uDD7A]|[\uDB40-\uDB43][\uDC00-\uDFFF]/g;

    var STATUS = {
        staged: ['Waiting for you', 'p202-pill--accent'],
        applying: ['Being applied', 'p202-pill--warn'],
        applied: ['Approved', 'p202-pill--good'],
        discarded: ['Discarded', ''],
        apply_interrupted: ['Check it', 'p202-pill--bad'],
        expired: ['Expired', '']
    };
    var EFFECTS = {
        removed: 'also removed',
        left_pointing: 'left pointing at it',
        reversal_stops_netting: 'stay, and stop counting',
        postback_cancelled: 'postbacks not sent yet, cancelled',
        postback_retracted: 'postbacks that may have gone out, retracted'
    };

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }

    function visible(text) {
        return String(text).replace(/\r\n/g, '\n').replace(HIDDEN, function (found) {
            var code = found.codePointAt(0).toString(16).toUpperCase();
            return '[U+' + ('0000' + code).slice(-Math.max(4, code.length)) + ']';
        });
    }

    /* Somebody else's words, in a <bdi> so they cannot reorder ours. */
    function words(text, className) {
        return el('bdi', className || '', visible(text));
    }

    function flash(kind, text) {
        var looks = { ok: ['alert-success', 'bi-check-circle'], bad: ['alert-danger', 'bi-x-circle'], warn: ['alert-warning', 'bi-exclamation-triangle'] }[kind];
        var box = el('div', 'alert p202-flash ' + looks[0]);
        box.setAttribute('role', kind === 'ok' ? 'status' : 'alert');
        box.appendChild(el('i', 'bi ' + looks[1]));
        box.appendChild(el('div', 'p202-flash__body', visible(text)));
        return box;
    }

    function start() {
        var root = document.getElementById('p202-proposals');
        if (!root) { return; }
        var data = root.dataset;
        var opened = data.open || '';

        /* Resolves {status, body}: status 0 is no answer, body null is one that was not JSON. */
        function call(method, path, body) {
            var options = { method: method, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } };
            if (method !== 'GET') {
                options.headers['X-P202-CSRF'] = data.token;
                options.headers['Content-Type'] = 'application/json';
                options.body = JSON.stringify(body || {});
            }
            return window.fetch(data.api + path, options).then(function (response) {
                return response.json().then(function (json) {
                    return { status: response.status, body: json };
                }, function () {
                    return { status: response.status, body: null };
                });
            }, function () {
                return { status: 0, body: null };
            });
        }

        function when(epoch) {
            var options = { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' };
            try {
                options.timeZone = data.zone;
                return new Intl.DateTimeFormat(undefined, options).format(new Date(epoch * 1000));
            } catch (error) {
                options.timeZone = 'UTC';
                return new Intl.DateTimeFormat(undefined, options).format(new Date(epoch * 1000)) + ' UTC';
            }
        }

        function why(answer) {
            if (answer.status === 0) { return 'Prosper202 did not answer.'; }
            if (answer.status === 401) { return 'You are signed out. Reload the page to sign in again.'; }
            var body = answer.body || {};
            var parts = [body.message ? String(body.message) : 'Prosper202 answered with an error (' + answer.status + ').'];
            Object.keys(body.field_errors || {}).forEach(function (field) {
                parts.push(field + ': ' + body.field_errors[field]);
            });
            return parts.join(' ');
        }

        function statusOf(change) {
            return change.expired ? 'expired' : change.status;
        }

        function who(by) {
            var line = el('span');
            var key = by.key === null ? '' : by.key.replace(/\*+$/, '…');
            var named = by.key_label !== null ? by.key_label : key;
            line.appendChild(document.createTextNode({
                ai_connection: 'By the AI connection ',
                api_key: 'By the API key ',
                removed_key: 'By an API key that has since been removed',
                session: 'By '
            }[by.by]));
            if (by.by === 'ai_connection' || by.by === 'api_key') {
                line.appendChild(words(named, 'fw-semibold'));
                if (by.key_label !== null) {
                    line.appendChild(document.createTextNode(' (' + key + ')'));
                }
            }
            var name = by.user_name === null ? 'user ' + by.user_id : by.user_name;
            if (by.by === 'session') {
                line.appendChild(words(name, 'fw-semibold'));
            } else if (String(by.user_id) !== data.user) {
                line.appendChild(document.createTextNode(' of '));
                line.appendChild(words(name, 'fw-semibold'));
            }
            return line;
        }

        function value(text, none) {
            return text === null || text === '' ? el('span', 'text-secondary', none) : el('div', 'p202-value', visible(text));
        }

        function changesTable(review) {
            var wrap = el('div', 'p202-table-wrap mb-3');
            var table = el('table', 'table p202-table');
            var head = el('tr');
            var closed = review.record_state === 'closed';
            var creates = closed || review.record_state === 'new';
            (creates ? ['Field', closed ? 'Asked for' : 'Value'] : ['Field', 'Now', 'After']).forEach(function (title) {
                head.appendChild(el('th', '', title));
            });
            table.appendChild(el('thead')).appendChild(head);
            var body = table.appendChild(el('tbody'));
            review.changes.forEach(function (row) {
                var tr = el('tr');
                tr.setAttribute('data-field', row.field);
                var name = el('td');
                name.appendChild(words(row.label));
                if (!row.sent) {
                    name.appendChild(el('div', 'form-text mt-0', 'not in the request'));
                }
                if (row.same) {
                    name.appendChild(el('div', 'form-text mt-0', 'no change'));
                }
                tr.appendChild(name);
                if (!creates) {
                    var now = el('td');
                    now.appendChild(value(row.old, row.old_known ? 'not set' : 'not shown by Prosper202'));
                    tr.appendChild(now);
                }
                var after = el('td');
                after.appendChild(value(row['new'], 'not set'));
                if (row.requested !== null) {
                    after.appendChild(el('div', 'form-text mt-1', 'The request says:'));
                    after.appendChild(value(row.requested, 'nothing'));
                }
                tr.appendChild(after);
                body.appendChild(tr);
            });
            wrap.appendChild(table);
            return wrap;
        }

        function removedList(review) {
            var details = el('details', 'p202-disclosure mb-3');
            details.appendChild(el('summary', '', 'What the record holds now'));
            var body = el('div', 'p202-disclosure__body p202-table-wrap');
            var table = el('table', 'table p202-table');
            var rows = table.appendChild(el('tbody'));
            review.removed.forEach(function (row) {
                var tr = el('tr');
                tr.appendChild(el('td')).appendChild(words(row.label));
                tr.appendChild(el('td')).appendChild(value(row.value, 'not set'));
                rows.appendChild(tr);
            });
            body.appendChild(table);
            details.appendChild(body);
            return details;
        }

        function alsoList(review) {
            var list = el('ul', 'mb-3');
            review.also.forEach(function (also) {
                var item = el('li', '', (also.count === null ? also.what + ': ' : also.count + ' ' + also.what + ' ')
                    + (EFFECTS[also.effect] || (also.count === null ? also.effect : also.effect.replace(/_/g, ' '))));
                if (also.names.length) {
                    item.appendChild(document.createTextNode(': '));
                    also.names.forEach(function (name, index) {
                        if (index) { item.appendChild(document.createTextNode(', ')); }
                        item.appendChild(words(name));
                    });
                }
                list.appendChild(item);
            });
            return list;
        }

        function outcome(detail) {
            var change = detail.change;
            var by = detail.decided_by;
            var line = el('p', 'mb-0');
            var state = statusOf(change);
            var at = change.applied_at || change.discarded_at;
            if (state === 'applied' || state === 'discarded') {
                line.appendChild(document.createTextNode((state === 'applied' ? 'Approved' : 'Discarded') + ' ' + when(Date.parse(at) / 1000)));
                if (by) {
                    line.appendChild(document.createTextNode(' by '));
                    line.appendChild(words(by.user_name === null ? 'user ' + by.user_id : by.user_name));
                }
                line.appendChild(document.createTextNode('.'));
            } else if (state === 'expired') {
                line.textContent = 'Expired ' + when(change.expires_at_epoch) + ' with no decision. Nothing was changed.';
            } else if (state === 'applying') {
                line.textContent = 'An approval of it is running. Reload the page in a moment to see how it ended.';
            } else {
                line.textContent = 'An approval of it began and did not finish cleanly, so it may or may not have been made. Look at the record before anything else; it cannot be approved again.';
            }
            return line;
        }

        /* One change, drawn into `card`. `note` is a flash kept above it. */
        function draw(card, detail, note) {
            var change = detail.change;
            var review = detail.review;
            var state = statusOf(change);
            var open = state === 'staged';
            card.textContent = '';
            card.setAttribute('data-status', state);

            var head = el('div', 'p202-panel__head');
            var title = el('h3', 'p202-panel__title');
            title.appendChild(document.createTextNode(review.action + ' ' + review.noun));
            if (review.record_name !== null) {
                title.appendChild(document.createTextNode(' “'));
                title.appendChild(words(review.record_name));
                title.appendChild(document.createTextNode('”'));
            }
            head.appendChild(title);
            head.appendChild(el('span', 'p202-pill ' + STATUS[state][1], STATUS[state][0]));
            card.appendChild(head);

            var body = card.appendChild(el('div', 'p202-panel__body'));
            if (note) { body.appendChild(note); }
            var line = el('p', 'text-secondary');
            line.appendChild(who(detail.proposed_by));
            line.appendChild(document.createTextNode(', ' + when(change.created_at_epoch) + (open ? '. Expires ' + when(change.expires_at_epoch) + '.' : '.')));
            body.appendChild(line);

            review.about.forEach(function (row) {
                var about = el('p');
                about.setAttribute('data-about', row.field);
                about.appendChild(document.createTextNode(row.label + ': '));
                about.appendChild(words(row.value, 'fw-semibold'));
                body.appendChild(about);
            });

            if (review.record_state === 'gone') {
                body.appendChild(flash('warn', 'The record is no longer there, so this can only be discarded.'));
            } else if (review.record_state === 'unavailable') {
                body.appendChild(flash('warn', 'The record could not be read, so its values now are not shown. ' + (review.note || '')));
            }
            if (review.refused !== null) {
                body.appendChild(flash('warn', 'As things stand, Prosper202 would refuse this: ' + review.refused));
            }
            if ((review.record_state === 'read' || review.record_state === 'new') && review.note !== null) {
                body.appendChild(el('p', '', visible(review.note)));
            }
            if (review.changes.length) {
                body.appendChild(changesTable(review));
                if (review.record_state === 'new') {
                    body.appendChild(el('p', '', 'Anything not listed takes its default.'));
                }
            } else if (change.method !== 'DELETE') {
                body.appendChild(el('p', '', 'It sends no values.'));
            }
            if (review.removed.length) { body.appendChild(removedList(review)); }
            if (review.also.length) { body.appendChild(alsoList(review)); }
            var sent = el('details', 'p202-disclosure mb-3');
            sent.appendChild(el('summary', '', 'The request'));
            sent.appendChild(el('div', 'p202-disclosure__body')).appendChild(value(change.method + ' ' + change.path + '\n' + change.change_id, ''));
            body.appendChild(sent);
            if (!open) {
                body.appendChild(outcome(detail));
                return;
            }
            if (change.last_error) {
                body.appendChild(flash('warn', 'The last try did not go through: ' + change.last_error));
            }

            var actions = el('div', 'p202-form-actions');
            var approve = el('button', 'btn ' + (change.method === 'DELETE' ? 'btn-danger' : 'btn-primary'), change.method === 'DELETE' ? 'Approve the delete' : 'Approve');
            var discard = el('button', 'btn btn-secondary', 'Discard');
            approve.type = discard.type = 'button';
            approve.disabled = review.record_state === 'gone';
            approve.addEventListener('click', function () {
                if (change.method === 'DELETE' && !window.confirm('Approve this delete? It is made now.')) { return; }
                decide('apply', { shown: detail.shown });
            });
            discard.addEventListener('click', function () {
                if (!window.confirm('Discard this proposal? Whoever proposed it would have to propose it again.')) { return; }
                decide('discard', {});
            });
            actions.appendChild(approve);
            actions.appendChild(discard);
            body.appendChild(actions);

            function decide(verb, payload) {
                approve.disabled = discard.disabled = true;
                call('POST', '/staged-changes/' + change.change_id + '/' + verb, payload).then(function (answer) {
                    load(card, change.change_id, decided(verb, answer));
                });
            }
        }

        /* What a decision's answer means, given the change as it reads afterwards. */
        function decided(verb, answer) {
            return function (detail) {
                var state = detail === null ? null : statusOf(detail.change);
                if (answer.status === 200) {
                    return flash('ok', verb === 'apply' ? 'Approved: the change was made.' : 'Discarded: nothing was changed.');
                }
                var details = (answer.body && answer.body.details) || {};
                if (details.reason === 'changed_since_shown') {
                    return flash('warn', 'The record changed after this page showed it, so nothing was applied. This is how it is now: look again, then decide.');
                }
                var refused = answer.status >= 400 && answer.status < 500;
                if (state === 'expired') {
                    return flash('warn', 'It expired before this was answered, so nothing was changed.');
                }
                if (state === null && (answer.status === 401 || answer.status === 403)) {
                    return flash('bad', (verb === 'apply' ? 'Not applied. ' : 'Not discarded. ') + why(answer));
                }
                if (state === 'staged' && refused) {
                    return flash('bad', (verb === 'apply' ? 'Not applied. ' : 'Not discarded. ') + why(answer));
                }
                if (state === 'staged') {
                    return flash('bad', 'Not ' + (verb === 'apply' ? 'applied' : 'discarded') + ' yet: it still waits for you. ' + why(answer));
                }
                if (state === null || state === 'applying' || state === 'apply_interrupted') {
                    return flash('bad', (verb === 'apply' ? 'It is not known whether the change was made. ' : 'It is not known whether it was discarded. ') + why(answer));
                }
                if (!refused && state === (verb === 'apply' ? 'applied' : 'discarded')) {
                    return flash('warn', (verb === 'apply' ? 'The change was made' : 'It was discarded') + ', but not everything after it went through. ' + why(answer));
                }
                return flash('warn', 'It was already decided. ' + why(answer));
            };
        }

        /* Reads a change and draws it; `note`, when given, is asked for the flash once it is read. */
        function load(card, id, note) {
            return call('GET', '/staged-changes/' + id + '/review').then(function (answer) {
                if (answer.status === 200 && answer.body && answer.body.data) {
                    draw(card, answer.body.data, note ? note(answer.body.data) : null);
                    return;
                }
                card.textContent = '';
                var body = card.appendChild(el('div', 'p202-panel__body'));
                if (note) { body.appendChild(note(null)); }
                /* one answer for a change that is another's, removed or never was */
                var missing = answer.status === 403 || answer.status === 404 || answer.status === 422;
                body.appendChild(missing ? flash('warn', data.unavailable) : flash('bad', 'This change could not be read. ' + why(answer)));
                if (!missing) {
                    var again = body.appendChild(el('button', 'btn btn-secondary', 'Try again'));
                    again.type = 'button';
                    again.addEventListener('click', function () { load(card, id); });
                }
            });
        }

        function card() {
            var article = el('article', 'p202-panel mb-3');
            article.appendChild(el('div', 'p202-panel__body')).appendChild(el('div', 'p202-skeleton'));
            return article;
        }

        function empty(list, icon, title, text) {
            var box = el('div', 'p202-empty');
            box.appendChild(el('i', 'bi ' + icon + ' p202-empty__icon'));
            box.appendChild(el('strong', 'p202-empty__title', title));
            box.appendChild(el('div', '', text));
            list.appendChild(box);
        }

        /* Draws `changes` ten at a time, one read after another. */
        function fill(list, changes) {
            var next = 0;
            function more() {
                var batch = changes.slice(next, next + PAGE);
                next += batch.length;
                var chain = Promise.resolve();
                batch.forEach(function (change) {
                    var article = card();
                    article.setAttribute('data-change', change.change_id);
                    list.appendChild(article);
                    chain = chain.then(function () { return load(article, change.change_id); });
                });
                if (next < changes.length) {
                    var button = el('button', 'btn btn-secondary', 'Show more (' + (changes.length - next) + ')');
                    button.type = 'button';
                    button.addEventListener('click', function () { button.remove(); more(); });
                    list.appendChild(button);
                }
            }
            more();
        }

        function listed(answer, list, draw) {
            list.textContent = '';
            if (answer.status !== 200 || !answer.body || !Array.isArray(answer.body.data)) {
                list.appendChild(flash('bad', 'The proposed changes could not be read. ' + why(answer)));
                return;
            }
            draw(answer.body.data.slice().sort(function (a, b) { return b.created_at_epoch - a.created_at_epoch; }));
        }

        var all = data.all === '1' ? 'all=1' : '';

        var sent = root.querySelector('[data-opened] [data-list]');
        if (sent) {
            var article = card();
            article.setAttribute('data-change', opened);
            sent.textContent = '';
            sent.appendChild(article);
            load(article, opened);
        }

        var waiting = root.querySelector('[data-waiting] [data-list]');
        call('GET', '/staged-changes?status=staged' + (all ? '&' + all : '')).then(function (answer) {
            listed(answer, waiting, function (changes) {
                var open = changes.filter(function (change) { return !change.expired && change.change_id !== opened; });
                if (!open.length) {
                    empty(waiting, 'bi-check2-square', opened ? 'Nothing else is waiting' : 'Nothing is waiting for you',
                        'A change proposed by an AI assistant or a propose-only key is listed here until you decide.');
                    return;
                }
                fill(waiting, open);
            });
        });

        var earlier = root.querySelector('[data-earlier]');
        var read = false;
        earlier.addEventListener('toggle', function () {
            if (!earlier.open || read) { return; }
            read = true;
            var list = earlier.querySelector('[data-list]');
            call('GET', '/staged-changes' + (all ? '?' + all : '')).then(function (answer) {
                listed(answer, list, function (changes) {
                    var done = changes.filter(function (change) { return statusOf(change) !== 'staged'; });
                    if (!done.length) {
                        empty(list, 'bi-clock-history', 'Nothing yet', 'Approved, discarded and expired proposals are kept here for a while.');
                        return;
                    }
                    fill(list, done);
                });
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
}());
