/*
 * The Overview, Visitors and Spy pages on the v2 shell.
 *
 * Each page renders its filters and an empty report panel; this draws the
 * report into it from the page's AJAX fragment, and wires what the fragment
 * brings with it. Markup opts in with data attributes, and every handler is
 * delegated, so a fragment swapped in later is covered without re-binding:
 *
 *   [data-p202-report="<url>"]   a report panel: POSTs to the fragment with the
 *                                page offset and draws the answer in place
 *   [data-p202-offset="n"]       on a page link: reload the report at page n,
 *                                and put it in the address bar
 *   [data-p202-spy]              on a report panel: the live view. The first
 *                                load draws the table; every five seconds
 *                                after, only clicks newer than the newest one
 *                                shown are fetched and put on top
 *   [data-p202-breakdown="<url>"] on a click history row: open the click's
 *                                conversions (#p202-click-conversions) and
 *                                draw their breakdown into it
 *   [data-p202-filter-reason]    the select above the click history: a
 *                                reason reloads the page at ?filter_reason=
 *   [data-p202-not-fraud="<click id>"] on a row filtered for its fraud
 *                                score: post it to data-p202-not-fraud-url
 *                                and say the answer in the row
 *   [data-p202-snippet="<url>"]  an optional panel (the LTV strip): loaded
 *                                once, removed when the fragment has nothing
 *   [data-p202-chart]            a Highcharts config as JSON, drawn in place
 *   [data-p202-chart-range]      radios choosing hours or days for that chart
 *   #p202-build-chart            the chart builder's form, in its modal
 *
 * jQuery is used for the requests, as the classic reports did: the v2 shell
 * attaches the session token to every same-origin jQuery POST (template.php),
 * and jQuery runs the inline scripts of a fragment it inserts. Everything
 * runs from DOMContentLoaded, after the deferred scripts (Tablesort,
 * p202-ui.js) have loaded — the porting rule in ui-standard.md. Highcharts is
 * loaded by the first chart (window.p202charts(), chart.theme.js).
 */
(function () {
    'use strict';

    var SPY_INTERVAL = 5000;
    var SPY_MAX_ROWS = 200;
    var choicesLoading = new WeakSet();

    function escapeHtml(text) {
        return String(text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* A failed request says what failed in place of the report, in the kit's
       flash, rather than leaving a skeleton that never resolves. */
    function failure(panel, xhr, subject) {
        subject = subject || 'report';
        var status = xhr && xhr.status ? 'HTTP ' + xhr.status : 'no answer from the server';
        var guidance = 'Reload the page and try again. If this continues, ask your administrator to check the server logs.';
        if (xhr && xhr.status === 504) {
            guidance = 'The server did not respond in time. '
                + (subject === 'report' ? 'Try a shorter date range.' : 'Wait a moment and try again.');
        } else if (xhr && (xhr.status === 502 || xhr.status === 503)) {
            guidance = 'The server is temporarily unavailable. Try again shortly.';
        } else if (xhr && xhr.status === 401) {
            guidance = 'Your session may have expired. Sign in again and retry.';
        } else if (xhr && xhr.status === 403) {
            guidance = 'The request was not authorized. Reload the page and check your access.';
        } else if (!xhr || !xhr.status) {
            guidance = 'Check your connection and try again.';
        }
        panel.setAttribute('aria-busy', 'false');
        panel.innerHTML = '<div class="alert alert-danger p202-flash" role="alert"><i class="bi bi-x-circle"></i>'
            + '<div class="p202-flash__body">The ' + escapeHtml(subject) + ' could not be loaded (' + escapeHtml(status) + '). '
            + guidance + '</div></div>';
    }

    /* What charts.php said when it refused or failed: its {"error": ...}
       sentence, or the status when there is none to read. */
    function said(xhr) {
        var body = xhr && xhr.responseJSON;
        if (!body && xhr && xhr.responseText) {
            try {
                body = JSON.parse(xhr.responseText);
            } catch (error) {
                body = null;
            }
        }
        if (body && typeof body.error === 'string' && body.error !== '') {
            return body.error;
        }
        return (xhr && xhr.status ? 'HTTP ' + xhr.status : 'no answer from the server') + '. Try again.';
    }

    /* Everything a freshly drawn fragment needs: tooltips, sortable tables,
       remembered disclosures (p202-ui.js), and any chart it carries. */
    function prepare(root) {
        if (window.p202ui) {
            window.p202ui.init(root);
        }
        Array.prototype.forEach.call(root.querySelectorAll('[data-p202-chart]'), drawChart);
    }

    function load(panel, offset) {
        var url = panel.getAttribute('data-p202-report');
        panel.setAttribute('aria-busy', 'true');
        panel.style.opacity = '0.6';
        return window.jQuery.post(url, { offset: offset || 0 })
            .done(function (html) {
                window.jQuery(panel).html(html);
                panel.style.opacity = '';
                panel.setAttribute('aria-busy', 'false');
                panel.setAttribute('data-p202-offset', String(offset || 0));
                prepare(panel);
            })
            .fail(function (xhr) {
                panel.style.opacity = '';
                failure(panel, xhr);
            })
            .always(function () {
                Array.prototype.forEach.call(document.querySelectorAll('details[open]'), loadAdvancedChoices);
            });
    }

    /* Read optional choices only in an expanded Advanced section, after the
       report settles. Serial requests avoid four simultaneous click scans. */
    function loadChoices(button) {
        button.setAttribute('data-p202-choices-attempted', 'true');
        var select = document.getElementById(button.getAttribute('aria-controls'));
        var status = select && document.getElementById(select.id + '-choices-status');
        if (!select || !status) {
            return window.jQuery.Deferred().resolve().promise();
        }
        button.disabled = true;
        button.textContent = 'Loading choices…';
        select.setAttribute('aria-busy', 'true');
        status.textContent = 'Loading choices for this date range…';
        return window.jQuery.getJSON(button.getAttribute('data-p202-filter-choices'))
            .done(function (data) {
                if (!data || !Array.isArray(data.options) || data.options.some(function (option) {
                    return !option || typeof option.value !== 'string' || typeof option.label !== 'string';
                })) {
                    retry('The choices could not be read. Try again.');
                    return;
                }
                if (select.tagName === 'DATALIST') {
                    // Updating suggestions must never overwrite text typed while waiting.
                    select.textContent = '';
                    data.options.forEach(function (option) {
                        select.appendChild(new Option(option.label, option.value));
                    });
                } else {
                    // The user may have cleared this filter while the request was running.
                    var current = select.value;
                    var selected = select.options[select.selectedIndex];
                    var label = selected ? selected.text : current;
                    Array.prototype.slice.call(select.options).forEach(function (option) {
                        if (option.value !== '') {
                            option.remove();
                        }
                    });
                    data.options.forEach(function (option) {
                        select.add(new Option(option.label, option.value));
                    });
                    if (current !== '' && !Array.prototype.some.call(select.options, function (option) {
                        return option.value === current;
                    })) {
                        select.add(new Option(label, current));
                    }
                    select.value = current;
                }
                select.setAttribute('aria-busy', 'false');
                button.hidden = true;
                button.setAttribute('data-p202-choices-loaded', 'true');
                status.textContent = data.options.length ? 'Choices loaded.' : 'No choices in this date range.';
            })
            .fail(function (xhr) {
                retry(said(xhr));
            });

        function retry(message) {
            button.disabled = false;
            button.hidden = false;
            button.textContent = 'Retry loading choices';
            select.setAttribute('aria-busy', 'false');
            status.textContent = message;
        }
    }

    function loadAdvancedChoices(details) {
        if (!details.open || choicesLoading.has(details)) {
            return;
        }
        var button = details.querySelector('[data-p202-filter-choices]:not([data-p202-choices-attempted])');
        if (!button) {
            return;
        }
        var panel = document.querySelector('[data-p202-report]');
        if (panel && panel.getAttribute('aria-busy') === 'true') {
            var waiting = document.getElementById(button.getAttribute('aria-controls') + '-choices-status');
            if (waiting) {
                waiting.textContent = 'Choices will load when the report finishes.';
            }
            return;
        }
        choicesLoading.add(details);
        loadChoices(button).always(function () {
            choicesLoading.delete(details);
            loadAdvancedChoices(details);
        });
    }

    document.addEventListener('toggle', function (event) {
        if (event.target.matches('details')) {
            loadAdvancedChoices(event.target);
        }
    }, true);

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-p202-filter-choices]') : null;
        var details = button && button.closest('details');
        if (details && !button.disabled) {
            button.removeAttribute('data-p202-choices-attempted');
            button.hidden = true;
            loadAdvancedChoices(details);
        }
    });

    /* ── Charts ─────────────────────────────────────────────────────── */

    function drawChart(element) {
        var config;
        try {
            config = JSON.parse(element.getAttribute('data-p202-chart') || '{}');
        } catch (error) {
            element.textContent = 'The chart could not be read.';
            return;
        }
        window.p202charts().then(function (Highcharts) {
            /* The report may have been drawn again while the library came. */
            if (element.isConnected) {
                Highcharts.chart(element, config);
            }
        }, function () {
            element.innerHTML = '<div class="alert alert-danger p202-flash" role="alert"><i class="bi bi-x-circle"></i>'
                + '<div class="p202-flash__body">The chart could not be drawn: its library, Highcharts, did not load from its own site. '
                + 'The rest of this report is complete. Reload the page to try again.</div></div>';
        });
    }

    document.addEventListener('change', function (event) {
        var radio = event.target;
        if (!radio || !radio.matches || !radio.matches('[data-p202-chart-range]')) {
            return;
        }
        var chart = document.getElementById(radio.getAttribute('data-p202-chart-range'));
        if (!chart) {
            return;
        }
        chart.style.opacity = '0.5';
        window.jQuery.post(radio.getAttribute('data-p202-chart-url'), { chart_time_range: radio.value }, null, 'json')
            .done(function (data) {
                var config = JSON.parse(chart.getAttribute('data-p202-chart') || '{}');
                config.title = { text: data.title };
                config.subtitle = { text: data.subtitle || '' };
                config.xAxis = { categories: data.categories };
                config.series = data.json.series;
                chart.setAttribute('data-p202-chart', JSON.stringify(config));
                drawChart(chart);
                chart.style.opacity = '';
            })
            .fail(function (xhr) {
                chart.style.opacity = '';
                chart.innerHTML = '<div class="alert alert-danger p202-flash" role="alert"><i class="bi bi-x-circle"></i>'
                    + '<div class="p202-flash__body">The chart could not be redrawn: ' + escapeHtml(said(xhr)) + '</div></div>';
            });
    });

    /* The chart builder: one row per line on the chart, a campaign and a
       figure each. "Add a line" copies the first row; a row's remove button
       takes it out, but the last row stays. */
    document.addEventListener('click', function (event) {
        var target = event.target.closest ? event.target.closest('[data-p202-chart-add], [data-p202-chart-remove]') : null;
        if (!target) {
            return;
        }
        event.preventDefault();
        var form = document.getElementById('p202-build-chart');
        if (!form) {
            return;
        }
        var rows = form.querySelectorAll('[data-p202-chart-line]');
        if (target.hasAttribute('data-p202-chart-add')) {
            var copy = rows[0].cloneNode(true);
            Array.prototype.forEach.call(copy.querySelectorAll('select'), function (select) {
                select.selectedIndex = 0;
            });
            rows[rows.length - 1].after(copy);
        } else if (rows.length > 1) {
            target.closest('[data-p202-chart-line]').remove();
        }
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || form.id !== 'p202-build-chart') {
            return;
        }
        event.preventDefault();
        var levels = [];
        var types = [];
        Array.prototype.forEach.call(form.querySelectorAll('[data-p202-chart-line]'), function (row) {
            levels.push({ id: row.querySelector('select[name="data_level[]"]').value });
            types.push({ type: row.querySelector('select[name="data_type[]"]').value });
        });
        var submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        window.jQuery.post(form.getAttribute('action'), { levels: levels, types: types })
            .done(function () {
                var modal = form.closest('.modal');
                if (modal && window.bootstrap) {
                    window.bootstrap.Modal.getOrCreateInstance(modal).hide();
                }
                var panel = document.querySelector('[data-p202-report]');
                if (panel) {
                    /* The modal lives inside the report; redraw once it has
                       finished closing so Bootstrap is not left holding a
                       backdrop for an element that is gone. */
                    var redraw = function () { load(panel, 0); };
                    if (modal) {
                        modal.addEventListener('hidden.bs.modal', redraw, { once: true });
                    } else {
                        redraw();
                    }
                }
            })
            .fail(function (xhr) {
                submit.disabled = false;
                var body = form.querySelector('[data-p202-chart-error]');
                if (body) {
                    body.hidden = false;
                    body.textContent = 'The chart was not saved: ' + said(xhr);
                }
            });
    });

    /* ── Pages of a report ──────────────────────────────────────────── */

    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('[data-p202-offset]') : null;
        if (!link || link.hasAttribute('data-p202-report')) {
            return;
        }
        var panel = link.closest('[data-p202-report]');
        if (!panel) {
            return;
        }
        event.preventDefault();
        var offset = parseInt(link.getAttribute('data-p202-offset'), 10) || 0;
        load(panel, offset).done(function () {
            if (window.history && window.history.replaceState && window.URL) {
                var url = new URL(window.location.href);
                if (offset > 0) {
                    url.searchParams.set('offset', String(offset));
                } else {
                    url.searchParams.delete('offset');
                }
                window.history.replaceState(window.history.state, '', url.toString());
            }
            panel.closest('.p202-panel').scrollIntoView({ block: 'start' });
        });
    });

    /* ── Spy ────────────────────────────────────────────────────────── */

    function spy(panel) {
        var url = panel.getAttribute('data-p202-report');
        var latestTime = 0;
        var latestId = 0;
        var inFlight = null;
        var status = document.querySelector('[data-p202-spy-status]');

        function cursor(root) {
            var marker = root.querySelector('[data-p202-spy-latest]');
            if (marker) {
                var time = parseInt(marker.getAttribute('data-time'), 10);
                var id = parseInt(marker.getAttribute('data-id'), 10);
                if (time > latestTime || (time === latestTime && id > latestId)) {
                    latestTime = time;
                    latestId = id;
                }
            }
        }

        function setStatus(ok) {
            if (!status) {
                return;
            }
            status.className = 'p202-pill ' + (ok ? 'p202-pill--good' : 'p202-pill--warn');
            status.textContent = ok ? 'live · last 24 hours' : 'reconnecting…';
        }

        function poll() {
            /* The first, full load is never abandoned; a newer poll only
               replaces an older incremental one still waiting. */
            if (inFlight && inFlight.readyState !== 4) {
                if (latestTime === 0) {
                    return;
                }
                inFlight.abort();
            }
            var params = {};
            if (latestTime > 0) {
                params.since = latestTime;
                params.since_id = latestId;
            }
            inFlight = window.jQuery.get(url, params)
                .done(function (html) {
                    setStatus(true);
                    var body = panel.querySelector('tbody');
                    if (latestTime === 0 || !body) {
                        /* The first load, or an empty state still waiting
                           for its first click: the whole table, as the
                           fragment draws it. */
                        window.jQuery(panel).html(html);
                        panel.setAttribute('aria-busy', 'false');
                        prepare(panel);
                        cursor(panel);
                        return;
                    }
                    /* New rows arrive as bare <tr>s, and the newest-click
                       marker as a hidden row, so a table body parses them. */
                    var holder = document.createElement('tbody');
                    holder.innerHTML = html;
                    cursor(holder);
                    var rows = Array.prototype.filter.call(holder.querySelectorAll('tr[data-click-id]'), function (row) {
                        return !body.querySelector('tr[data-click-id="' + row.getAttribute('data-click-id') + '"]');
                    });
                    rows.reverse().forEach(function (row) {
                        row.classList.add('table-active');
                        body.insertBefore(row, body.firstChild);
                        window.setTimeout(function () { row.classList.remove('table-active'); }, 4000);
                        prepare(row);
                    });
                    var all = body.querySelectorAll('tr[data-click-id]');
                    for (var i = SPY_MAX_ROWS; i < all.length; i++) {
                        all[i].remove();
                    }
                })
                .fail(function (xhr, textStatus) {
                    if (textStatus !== 'abort') {
                        setStatus(false);
                        if (latestTime === 0 && !panel.querySelector('tbody')) {
                            failure(panel, xhr);
                        }
                    }
                })
                .always(function () {
                    Array.prototype.forEach.call(document.querySelectorAll('details[open]'), loadAdvancedChoices);
                });
        }

        poll();
        window.setInterval(poll, SPY_INTERVAL);
    }

    /* ── A click's conversions ──────────────────────────────────────── */

    /* A row's "n conversions" button opens the click history's modal and
       draws that click's breakdown into it (tracking202/ajax/
       click_conversions.php). A later click on another row replaces the
       body; an answer that arrives for a row no longer asked about is
       dropped, so a slow first request never overwrites the second. */
    /* "Not fraud" on a row filtered for its fraud score: the server counts
       the click, and the others from its address, again (click_not_fraud.php)
       and the row says what it answered. The pill becomes Real; the report
       sums change with the next load. */
    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-p202-not-fraud]') : null;
        if (!button || !window.jQuery) {
            return;
        }
        event.preventDefault();
        var cell = button.parentNode;
        button.disabled = true;
        var say = function (text, ok) {
            var note = document.createElement('div');
            note.className = 'small ' + (ok ? 'text-success' : 'text-danger');
            note.setAttribute('role', 'status');
            note.textContent = text;
            cell.appendChild(note);
        };
        window.jQuery.post(button.getAttribute('data-p202-not-fraud-url'), { click_id: button.getAttribute('data-p202-not-fraud') }, null, 'json')
            .done(function (answer) {
                var pill = cell.querySelector('.p202-pill');
                if (pill) {
                    pill.className = 'p202-pill p202-pill--accent';
                    pill.textContent = 'Real';
                    pill.title = 'A real (unfiltered) click';
                }
                button.parentNode.removeChild(button);
                say(answer && answer.message ? answer.message : 'The click counts again.', true);
            })
            .fail(function (xhr) {
                button.disabled = false;
                var sent = xhr && xhr.responseJSON && xhr.responseJSON.message;
                say(sent || 'The click was not changed (' + (xhr && xhr.status ? 'HTTP ' + xhr.status : 'no answer from the server') + '). Reload the page and try again.', false);
            });
    });

    /* "Show" above the click history: a filter reason reloads the page at
       ?filter_reason=, keeping its other filters; "Any click" drops it. */
    document.addEventListener('change', function (event) {
        var select = event.target;
        if (!select || !select.hasAttribute || !select.hasAttribute('data-p202-filter-reason')) {
            return;
        }
        var address = new URL(window.location.href);
        if (select.value === '') {
            address.searchParams.delete('filter_reason');
        } else {
            address.searchParams.set('filter_reason', select.value);
        }
        window.location.assign(address.toString());
    });

    var breakdownAsked = null;
    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-p202-breakdown]') : null;
        if (!button) {
            return;
        }
        event.preventDefault();
        var modal = document.getElementById('p202-click-conversions');
        if (!modal || !window.bootstrap) {
            return;
        }
        var body = modal.querySelector('[data-p202-breakdown-body]');
        var title = modal.querySelector('.modal-title');
        var url = button.getAttribute('data-p202-breakdown');
        breakdownAsked = url;
        if (title) {
            title.textContent = button.getAttribute('data-p202-breakdown-title') || 'Conversions on this click';
        }
        body.setAttribute('aria-busy', 'true');
        body.innerHTML = '<p class="text-secondary mb-0">Loading…</p>';
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
        window.jQuery.get(url)
            .done(function (html) {
                if (breakdownAsked !== url) {
                    return;
                }
                window.jQuery(body).html(html);
                body.setAttribute('aria-busy', 'false');
                prepare(body);
            })
            .fail(function (xhr) {
                if (breakdownAsked !== url) {
                    return;
                }
                body.setAttribute('aria-busy', 'false');
                /* The fragment answers a refusal with its own sentence
                   (a click that is not yours, a row it cannot read);
                   show that, and say what failed only when it sent none. */
                if (xhr && xhr.responseText && /p202-flash/.test(xhr.responseText)) {
                    window.jQuery(body).html(xhr.responseText);
                    return;
                }
                failure(body, xhr, 'conversions');
            });
    });

    /* ── Start ──────────────────────────────────────────────────────── */

    function start() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-p202-report]'), function (panel) {
            if (panel.hasAttribute('data-p202-spy')) {
                spy(panel);
            } else {
                load(panel, parseInt(panel.getAttribute('data-p202-offset'), 10) || 0);
            }
        });
        Array.prototype.forEach.call(document.querySelectorAll('[data-p202-snippet]'), function (holder) {
            /* An (empty) object, not nothing: the shell's token prefilter
               runs after jQuery has serialised the data, and a request with
               no data at all gets an object where jQuery expects a string. */
            window.jQuery.post(holder.getAttribute('data-p202-snippet'), {})
                .done(function (html) {
                    if (String(html).trim() === '') {
                        holder.remove();
                        return;
                    }
                    window.jQuery(holder).html(html);
                    prepare(holder);
                })
                .fail(function () {
                    holder.remove();
                });
        });
        Array.prototype.forEach.call(document.querySelectorAll('details[open]'), loadAdvancedChoices);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
