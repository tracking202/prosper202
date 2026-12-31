# The Prosper202 UI standard

Prosper202's pages render on Bootstrap 5.3 with a Prosper202 theme. They moved
there one page family at a time from Bootstrap 3 with the Flat UI Pro theme, and
the old stack was deleted when the last family had moved (U8 of the
measurement rewrite plan). This document is the standard the pages follow and
the mechanics that hold them to it.

## What the standard is

**Tokens.** The whole look is Bootstrap's own CSS variables, redefined once in
`202-css/p202-theme.css`: the brand blue (`#2f6fdd`) and its subtle set,
blue-biased neutrals (ink `#1f2328`, muted `#6b7280`, hairline `#e7e8ea`,
surface `#fafbfc`), semantic success, warning and danger, Lato with a real
fallback stack, radii of 6, 8, 10 and 12 pixels, one shadow. Dark mode is the
same variables under `[data-bs-theme="dark"]`. There is no Sass build: theming
is runtime CSS variables, including the per-component variables Bootstrap
compiles from Sass (buttons, form focus, tabs, pagination, list groups,
dropdowns).

**Bootstrap's components** for everything Bootstrap has: grid, cards, badges,
nav-tabs, list groups, forms, input groups, buttons, dropdowns, modals,
tooltips, popovers, toasts, collapse, pagination. A page uses them; it does not
restyle them with its own CSS.

**The component layer**, `202-css/p202-components.css`, for the recurring
pieces Bootstrap does not have. Each is a thin class on Bootstrap primitives:

| Class | Purpose |
|---|---|
| `.p202-page-header` | Title, one-line description, optional icon and action. Every page has one. One style everywhere; the blue `--accent` variant Setup used was removed. |
| `.p202-tabs` | The in-page tab strip, a `.nav.nav-tabs` with the accent underline. `--compact` for dense strips. |
| `.p202-panel` | A titled card with a count pill, an aside slot and a body. |
| `.p202-tile` | A KPI tile: uppercase label, tabular number, sub-line; `is-good`, `is-bad`, `is-muted`. |
| `.p202-pill` | A status pill: neutral, `--accent`, `--good`, `--warn`, `--bad`. Status, or — as an `<a>` — a switch between readings of one table, which is how the report's groupings work without JavaScript. |
| `.p202-table` | The report table inside `.p202-table-wrap`: uppercase headers, `.num` columns, `.p202-table__totals` row. A sortable column's header is a `.p202-sort` button; its arrow follows `aria-sort`. |
| `.p202-list` | The side-panel list: `__item`, `__name`, `__actions`, `__children`, `is-active`. Rows divided by a hairline, not boxed; children hang off a tree line; actions stay grey until pointed at, and `--danger` turns red only then. |
| `.p202-empty` | An empty state: icon, title, one sentence, one action. |
| `.p202-code` / `.p202-copy` | A read-only code box with a Copy button that says "Copied". |
| `.p202-strip` | Stacked status rows: pill, label, value, aside. |
| `.p202-flash` | An alert with an icon. |
| `.p202-skeleton` | A loading placeholder. |
| `.p202-disclosure` | The "Advanced" section of a form: a `<details>` closed by default; `data-p202-remember="<key>"` keeps the open state, per browser (it is `localStorage`, so it does not follow the user to another browser or machine). `__body--scroll` holds a long list in a box of its own. |
| `.p202-decided` | A one-line note where the app made a decision, with a `change` link. |

`202-account/ui-kit.php` (admin only) renders every component in every state.
Check it before inventing a class, and add the new state there when you add one.

Reach for a component's parts, not just its container, and read the kit's
markup for the shape — a `<h2>` dropped inside `.p202-empty` instead of
`.p202-empty__title` renders at the browser's default heading size, and prose
put inside `.p202-help` (an inline-flex icon component) loses the spaces around
its inline children, so "Choose <em>Custom Date</em> to set these" renders as
one word. Both shipped. `tests/Api/V3/ComponentClassIsConsumedTest.php` catches
a class no stylesheet names; the two browser checks
`flexContainersKeepTheirSpaces` and `currentSubMenuItemIsVisible` in
`tests/browser/lib/checks.js` catch what only a rendering engine can see.

**The principle: the app decides what it can, and says so.** A page should
need as little thought as possible from the person using it, while an advanced
user can still reach every setting. Concretely:

1. **The common case is the whole form.** A form shows only the fields the
   common case needs. Everything else sits under one `.p202-disclosure`
   labelled "Advanced", closed by default, which remembers whether the user
   opened it (`data-p202-remember`).
2. **Every default is pre-selected and explained in one line.** Fifty rows,
   the last seven days, verified only, grouped by day, newest first. A default
   never reads as an empty field the user must fill.
3. **Never ask what can be answered.** The platform comes from the store link,
   the app name from the store, HTTPS from the install URL, the tracking domain
   from the settings already made. A value the app can find, it finds.
4. **A decision the app makes is shown where its result appears**, with a
   one-click way to change it: `.p202-decided` ("Treated as an App Store id ·
   change"). Nothing is silently assumed.
5. **One primary action per page.** Destructive and rare actions sit away from
   it and confirm in a modal that says what is kept.
6. **Empty states do the first step**, or offer it as one click. Never a
   paragraph of instructions where a button would do.
7. **Nudges over settings.** When the data shows a situation with a clear next
   step (development postbacks arriving for an app that rejects them, an
   unregistered app id in a report, a receiver that stopped answering), the
   page offers the action in place.
8. **Remember choices, but let the URL win.** A report's filters belong in
   the query string, so what someone is looking at is a link they can send,
   and nothing may silently override what that link says. A per-user default
   is for the *first* visit only: the classic reports keep one in
   `202_users_pref` (`user_pref_time_predefined`, and a column per
   dimension), and a page that reads it must still yield to the URL wherever
   the URL speaks. Analyze › Mobile Apps is URL-only so far — it defaults to
   Last 30 Days rather than to anything stored. The other Analyze reports
   (U3) take their filters from the URL and write them to that row before
   they run, because their downloads and the classic pages read them there:
   a URL that names any filter speaks for all of them, and one that names
   none shows the stored default. An open "Advanced" disclosure
   persists per browser, in `localStorage`, because it is a convenience
   rather than a setting. Never put anything in browser storage that another
   account sharing the browser must not see.

And the mechanics that keep pages consistent: every page opens with a page
header and a one-line purpose. Forms put labels above controls, hints below,
and errors under the hint in the API's own sentence (`.is-invalid` +
`.invalid-feedback`). Tables right-align numbers and carry a totals row where
one exists. Loading states are skeletons in place. Focus is visible on
everything, contrast holds in both themes, and dropdowns, tabs and modals work
from the keyboard. Copy is written from the user's side: "Register app", then
"Registered".

## The shell

There is one page shell. `template_top()` renders it:

```php
template_top('Mobile Apps - Setup');
template_top('Analyze Your Keywords', ['meta_description' => '…', 'body_class' => '…']);
```

It loads Bootstrap 5.3, Bootstrap Icons, the theme and component files, jQuery
3.7 (for first-party glue that has not been rewritten) and, under
`tracking202/`, `chart.theme.js`, which loads the pinned Highcharts when a page
draws a chart. The standalone pages (`info_top()`) load the same list without
the chrome.

Until U8 a second, classic shell existed (Bootstrap 3, Flat UI Pro, jQuery 1.11
and their plugins), and a page chose with a `ui` option: `['ui' => 'v2']`. That
option is gone with the classic shell. `template_top()` takes six options
(`meta_description`, `meta_keywords`, `extra_head`, `body_class`, `body_id`,
`body_style`) and throws `InvalidArgumentException` for any other key, so a
leftover `'ui' => 'v2'` fails where it is written, with a sentence saying to
delete it, instead of reading as though it still chose something. The overview
family's `'shell'` key is refused the same way by `p202_overview_run()`.

The list lives in `p202_shell_assets()` in `202-config/functions-ui.php`, and
`tests/Api/V3/ShellIsolationTest.php` asserts, for every context a page can put
the shell in, that it loads no legacy file; that the manifest carries no
`legacy.*` entry and nothing unloaded; that no legacy file is left in the tree
for a page to name by path; that no PHP file passes a `ui` option; and, by
rendering a page in a process of its own, that `template_top()` refuses one.

`tests/Api/V3/NoLegacyBootstrapClassesTest.php` fails the build if any file the
install serves — page, fragment, script, standalone page — or any first-party
stylesheet carries a Bootstrap 3, Flat UI Pro or Font Awesome 4 class. Its
banned set is not a hand-written list: it is every class Bootstrap 3.3.4
defines that Bootstrap 5.3 does not (about six hundred names — every grid
offset, glyphicon, panel, well and navbar variant), recorded from the 3.3.4
stylesheet before U8 deleted it (`tests/fixtures/ui/bootstrap3-only-classes.txt`)
and re-checked against the live Bootstrap 5 files, plus Flat UI Pro's `fui-*`
icons and component classes, Font Awesome's `fa`/`fa-*`, and the Bootstrap 3
data-API attributes (`data-toggle=` and friends; Bootstrap 5 uses
`data-bs-*`). A class both versions define (`row`, `btn-primary`, `active`) is
allowed. It reads class attributes wherever they are written — plain markup,
inside a PHP string, with escaped quotes — and the ways a script names a class:
`classList.add`, `className =`, jQuery's `addClass`, and selector strings.

## Page scripts on v2: deferred, and DOM work waits for the document

The shell prints its page scripts (`js_page` in `p202_shell_assets()`:
`chart.theme.js`, `tablesort.js`, `p202-ui.js`, `p202-chrome.js`)
in `<head>` with `defer`, so they run after the body is parsed, in the order
listed, before `DOMContentLoaded`. jQuery and Bootstrap (`js_head`) still
block, because inline scripts in a page call them as they are parsed.
`tests/Api/V3/UiPartialsTest` pins the tags, and ShellIsolationTest's
rendering probe that `template_top()` emits them that way.

**The porting rule.** A script moved to a v2 page does its DOM work under
`DOMContentLoaded` (or later), never as it is parsed. An inline script in the
page that needs a `js_page` library — `Tablesort`, `window.p202ui`,
`window.p202charts` — calls it from a `DOMContentLoaded` handler, because at
parse time the deferred library has not run yet.

Highcharts is on its vendor's host, and a script deferred after it waits for
that host, so no page loads it by a tag. `window.p202charts()` loads it the
first time it is called and answers a promise of the themed library, which a
page must also be ready to lose:

```js
document.addEventListener('DOMContentLoaded', function () {
    window.p202charts().then(function (Highcharts) {
        Highcharts.chart('chart', { /* ... */ });
    }, function () { /* say that the chart could not be drawn */ });
});
```

A script that forgets throws at load, and the browser pass's
"no JavaScript errors on this page" check (`checks.baseline`) is what catches it.

## One replacement per legacy job

The classic shell carried a plugin for each of these; the shell carries one
answer each, decided in U1 of the migration and not re-decided per page.

| Job | On v2 | Why |
|---|---|---|
| Date pickers (jQuery UI datepicker) | Native `<input type="date">`, through `p202_date_range()` | Every supported browser has one, it is keyboard- and screen-reader-accessible, and it follows the theme. It submits ISO `YYYY-MM-DD` whatever the reader's locale displays; the classic calendar posted `mm/dd/yyyy`, so a page moving to it reads the new shape. |
| Tag inputs and typeahead (tokenfield, typeahead.js, Bloodhound) | `<datalist>` on a plain text input (the filter bar's `suggest` type). No library. | Every tag input in the inventory stores a comma-separated string or one value: the rotator's rule values (`getTokensList(',')`), the device list, the subid tokens, the network-name lookup. Nothing needs chips to work, only suggestions. The rotator's suggestions come from `tracking202/ajax/rotator.php?autocomplete=…`, and since U4 they fill a datalist through a small first-party hook in `p202-ui.js`, not a plugin: `input[data-p202-suggest-url="…%QUERY…"]` looks up the part after the last comma and offers each answer with the values already typed kept in front. A page that turns out to need real chips makes the case then, against this table. |
| Sortable tables (tablesorter and its widgets) | `tablesort.js` (already pinned in `assets.php`, loaded by the v2 shell), through `p202_data_table(..., ['sortable' => true])` | 3 KB, no jQuery, already the classic report fragments' sorter. Client-side sorting is honest only when every row is on the page, so it is opt-in; a paginated or truncated table sorts on the server, by link. |
| Validation (jquery-validate) | Native constraint validation (`required`, `type`, `min`/`max`, `pattern`) plus the server's own sentence under the field (`.is-invalid` + `.invalid-feedback`) | The server validates anyway and its sentence is the one that must be shown (principle: errors in the API's own words). Forms do not set `novalidate` and do not use `.was-validated`, which paints every valid field green. |
| Select boxes (select2) | Native `<select>`, with `<optgroup>`s for a two-level list. No searchable-select library. | The long lists are campaigns (grouped by category, which one `<optgroup>`ed select replaces two dependent ones with), countries (a native select finds by typing) and ISP/region/city, which are unbounded and install-wide — too long for any select, searchable or not. Those become a `suggest` field over the values the account's data has. One pinned library would bring its own dark theme and focus handling to keep in step; nothing in the inventory needs it. |

Any library added later is an entry in `202-config/assets.php` with the SHA-384
of its bytes, vendored under `202-js/vendor/`, never loaded from a CDN.

## Shared partials for report pages

`202-config/functions-ui-partials.php` (loaded with `functions-ui.php`) renders
the pieces every report family repeats. They are pure functions — no globals,
no session, no database — that return markup; a page gathers values and
option lists and calls them. The kit renders each in every state.

- `p202_date_range(array $spec): string` — the preset `<select>` and two date
  inputs, with the behaviour Analyze › Mobile Apps shipped: the dates are
  submitted only for a custom window, and typing one chooses Custom Date.
  Presets default to `p202_report_ranges()`, the classic calendar's keys
  (`today` … `alltime`), so both kinds of report mean the same window by the
  same name; `P202_RANGE_CUSTOM` is `'custom'`.
- `p202_report_filters(array $values, array $lists = [], ?array $include = null): array`
  — the classic reports' filter vocabulary as specs, under the names
  `display_calendar()` posts and `set_user_prefs.php` reads (`ppc_network_id`,
  `aff_campaign_id`, `user_pref_show`, …), so the query string and the stored
  per-user defaults map one to one. Traffic source, campaign and which clicks
  to count are the common case; the rest are Advanced.
- `p202_report_filter_bar(array $bar): string` — one GET form: range, common
  filters, one Apply, optional Reset, and an Advanced disclosure. A filter
  value the list no longer has is kept as its own option rather than shown as
  "All"; an Advanced filter that is set opens the disclosure, is counted in
  its summary, and is not folded away by a remembered "closed".
- `p202_data_table(array $columns, array $rows, array $options = []): string`
  — the `.p202-table` with right-aligned numbers, a totals row that stays
  last, the empty state in place of an empty table, `aria-sort` for the order
  the server delivered, and opt-in client-side sorting whose header buttons
  are keyboard-reachable. A table that is not sortable in place may give a
  column an `href`: its heading becomes a link that reloads the report sorted
  by that column on the server, the way a paginated report sorts (U3).

## The chrome is framework-neutral

The header, the Prosper202 CS section tabs, the sub-menu (the Setup button grid
and the Overview/Analyze/Update strip), the content frame and the footer were
written to be shared by both shells while pages migrated, and still depend on
no framework. Their markup, in `202-config/template.php`,
`tracking202/_config/top.php` and `tracking202/_config/sub-menu.php`, uses only
`.p202c-*` classes and inline SVG icons from `p202_chrome_icon()`, and is styled
by `202-css/p202-chrome.css`, which carries its own tokens (`--p202c-*`). The header's logo is the Prosper202 banner placement, an iframe, as
it has always been; there is no second static logo beside it.

The account menu is a `<details>` element, so it works with no framework
script. `202-js/p202-chrome.js` closes it on outside clicks and Escape, scrolls
the current tab and sub-menu item into view whenever the strip does not fit
(which is a question about the strip, not the window — the Analyze strip
overflows a 1280px desktop), wires the theme switch, and draws the update
banner. It is loaded in `<head>` with `defer`, so everything it does runs from
`DOMContentLoaded`.

**The update banner.** When a newer release is out, a dismissible flash sits
under the header (`202-config/functions-update-banner.php`, the kit's
`.p202-flash`): `p202-chrome.js` asks `202-account/ajax/check-for-update.php`
to refresh the session's update state once the page is idle, then draws what
`202-account/ajax/update-needed.php` answers into `#update_needed`. Closing it
posts to `ajax/delay-alert.php`, which hides it for an hour in the session.
The classic shell drew this banner in Bootstrap 3 panels from `custom.php`;
it moved to the component layer in U8, and the release feed's text reaches the
page as text, never as markup. Publishers (sub-accounts) do not get it.

The chrome states its own font size and line height rather than inheriting
them from `<body>`, a habit from when two shells disagreed about `<body>`.

A page family can be styled without touching the chrome: `template_top()` puts
the shell, the section and the sub-section on `<body>` as
`p202-shell-v2 p202-section-<nav1> p202-sub-<nav2>`. The shell's class kept
its `v2` name when the classic shell went, because the live and browser passes
read it.

## Assets are pinned and served from the install

Every third-party file is listed in `202-config/assets.php` with its version
and, for files in this repository, the SHA-384 of the exact bytes — Bootstrap 5
and its icons, jQuery, tablesort and the pinned Highcharts URL. The classic
stack's entries (`legacy.*`: Bootstrap 3, Flat UI Pro, Font Awesome, Select2,
tokenfield, typeahead, the tablesorter plugins, jQuery 1.11 and jQuery UI) and
List.js went with their files in U8; an asset nobody loads is deleted, and
ShellIsolationTest fails on one. A file whose bytes are not an upstream release
build says so in a `patched` note.

The app's own scripts and stylesheets are named by their bytes:
`p202_own_asset_url('202-js/<name>.js', $base)`, which the shell uses for its
list, adds `?v=` and a hash of the file. A changed file is a new URL, so an
upgraded page never runs the script a browser kept, and the Docker image and
the README's server examples let the browser keep these URLs for 30 days
(`tests/Api/V3/OwnAssetUrlsTest.php` holds the pages and the two configurations
to one form).

`tests/Api/V3/AssetManifestTest.php` checks each file against the list, so a
re-minified or swapped file, or a version that drifted from its filename, fails
the build. `tests/Api/V3/ShellIsolationTest.php` closes the other half: the shell
may name a bare path only for a first-party file it lists, so a new third-party
file cannot be added without a manifest entry, and it sweeps every PHP, JS and
HTML file in the tree for a `<script src>`, a stylesheet `<link>` or a quoted
`.js`/`.css` URL on an external host. The hosted-service loaders (the pixels
Prosper202 places on an advertiser's landing page) are listed there
with their reason; everything else must be served from the install. Highcharts is the
one library on a CDN, because its licence does not allow redistribution here;
its URL pins the version instead of following the CDN's rolling build.

To add or upgrade an asset:

```sh
curl -sSL -o 202-js/vendor/<name>-<version>.min.js <release url>
openssl dgst -sha384 -binary 202-js/vendor/<name>-<version>.min.js | openssl base64 -A
```

then add or update the entry (path, version, sha384, and the version banner
the file carries) and reference it by id from `p202_shell_assets()` — or, on a
page that builds its own head, with `p202_asset_tag('<id>', $base)`.

## Migration order

0. Tokens, component layer, chrome, v2 shell, asset manifest, UI kit (this).
1. New pages are built on v2 from day one — Setup › Mobile Apps and
   Analyze › Mobile Apps are the first two, and the second is the pattern a
   migrated report follows: a filter row in the query string, tiles, a
   grouped table with a totals row, and a CSV of exactly what is shown.
2. The Attribution dashboard moves under Analyze on v2.
3. Setup pages.
4. Reports: `display_calendar()`, `DisplayData` and the AJAX partials.
5. Account pages and login.
6. The classic shell, Bootstrap 3, Flat UI Pro, jQuery 1.11 and the old CSS
   layers are deleted, and the structural tests apply to the whole tree.
   **Done in U8.**

<!-- U2: Overview, Visitors, Spy -->
## Classic reports on v2: the URL applied to the stored filters

The classic reports' fragments, downloads and data engine read their filters
from `202_users_pref`, not from the request. A report page moved to v2 keeps
them there rather than rewriting every reader: its filter bar is one GET form,
and the page applies the query string to that row as it loads
(`p202_overview_page_state()` in `202-config/functions-ui-overview.php`, over
`202-config/functions-report-prefs.php`), then draws its fragment into the
report panel (`202-js/p202-overview.js`). So the URL wins (rule 8), the stored
row is the first-visit default, and a download agrees with the page. Two rules
hold it together: a request writes only the columns it names, and a value that
does not parse is refused under its field with nothing written — the report is
not drawn under filters it does not match. Dates are read by one function,
`p202_report_parse_date()`, which `set_user_prefs.php` uses too, so the classic
calendar's `mm/dd/yyyy` and the picker's `YYYY-MM-DD` mean the same day.
Overview, Visitors and Spy are built this way; the fragments they load are
listed in `NoLegacyBootstrapClassesTest::V2_SHARED`.

The stored row is one per user, and a second tab writes it. So the row is only
the default: every request a page makes after it renders — the fragment, a
page link, a Spy poll, a download — carries the page's view in a `view`
parameter (`p202_report_view_query()` / `p202_report_view_url()`), and that
request installs it with `p202_report_view_begin()`. Every reader of the row
passes it through `Prosper202\DataEngine\ReportView::apply()`, which lays
the view over it in memory for that request; nothing is written. A request
with no view reads the stored row, as before; one whose view does not read
answers 400 with the reason. `tests/Report/ReportViewReadersTest` holds every
reader and every handed-off URL to this.

<!-- U5: Update -->
## A wide write is checked before it is made

Some writes change many rows at once and cannot be undone: Update CPC sets
the cost of every click a selection names. Such a page is two steps on one
page, never an AJAX fragment. The selection is a GET form (so what is about
to change is a link that can be sent, rule 8) whose answer is a panel saying
what will change and how many rows that is, counted with the same clause the
write runs; the write is a POST from that panel that carries the session
token and repeats the selection in hidden fields, which the server reads and
checks again, ownership included, rather than trusting. Once the panel offers
the write, it is the page's one primary button and the check becomes a
secondary one. A value the server cannot read is refused under its field; it
never falls back to "every campaign" (error pattern #11).

The number on the button is a promise: "Update 4 clicks" never changes a
fifth. A selection whose window includes today keeps gaining rows between
the check and the confirm, so the confirm form also carries the count the
check showed and the highest row id it counted. The write is bounded by that
id (rows recorded since are left alone, and the result says so), and it runs
only if the bounded selection still counts the same, counted again under a
lock in the write's own transaction. When it does not (a row edited into the
selection, or recorded late below the boundary), nothing is written and the
page shows the check again with both numbers and the new count to confirm. A
confirm that does not carry the count is refused the same way, never read as
"no limit".

The Update pages answer a write in place with what it did (what was marked,
what was skipped and why) rather than redirecting, because the answer is a
report and each write is safe to send twice. Their destructive forms confirm
through `form[data-p202-confirm]`, saying what is kept.

<!-- U7: Standalone and pre-login -->
## Pages before a login: the standalone shell

Sign in, the password reset, the license-key page, the 404, the install path
(setup wizard, server check, license key, installer, upgrader) and every
`_die()` message render through `info_top()` and `info_bottom()`, which since
U7 are the v2 shell without chrome: the assets `p202_shell_assets()` gives a
signed-out v2 page, one centred column (`.p202-standalone__column`, `--wide`
for the installer's forms and tables) over the partner wallpaper, and
Bootstrap cards in it opened with `p202_standalone_card($title, $line)`.
Another host names that wallpaper, so the page asks for it
(`202-account/ajax/wallpaper.php`) once it shows, and is whole without it.
There is no navigation because there is nothing to navigate to yet, and the
theme follows the saved or system choice with no switch. The sign-in page
shows an ad under its form, marked Ad: an image and a link, never a script,
from the same answer as the wallpaper (`getWallpaper()`, one request).
`Prosper202\User\SignInAds` checks the scheme and host of both, and an answer
with no banner shows nothing. An admin of a paid install can hide it on
Account › Settings. These pages send no referrer to another site, except
that a link to the customer sign-in for a key carries `referrerpolicy="origin"`:
my.prosper202.com reads the install to send the key back to from it. A `_die()` message is its caller's markup —
a heading and a sentence — shown in a card; write it without classes.

The pre-login forms carry the session token exactly as
`PreLoginPostRequiresTokenTest` reads it (a hidden input whose value is one
echo of the escaped `$_SESSION['token']`, inside the form, at the form's PHP
depth); the setup wizard, which runs before `connect.php` can, mints the same
token itself (`p202_standalone_wizard_token()`), in a session whose cookie
takes its Secure flag from the same answer every other page's does,
`p202_request_is_https()` (`202-config/request-https.php`, which reads a
TLS-terminating proxy's headers); `SessionCookieSecureTest` holds every
session start to it.

On an installed instance the wizard is locked: it will not show or rewrite
the database settings. The one thing that passes the lock is the update of a
`202-config.php` from a release before the `DB` class
(`setup-config.php?step=1.1`, offered on the lock page when the file is in
that format), and it is built so that passing it wins nothing: it opens only
while the file is in the legacy format, read narrowly
(`p202_setup_config_is_legacy()`: plain settings, no code), it takes no
setting from the request and shows none — every value is carried over
unchanged, so it cannot point the install at another database, replica or
cache — its POST carries the session token, the carried settings must
connect before anything is written, and the file is replaced in one rename.
Changing a setting stays an edit on the server.

## A feed is read into rows, never printed

TV202, Hot Deals and the App Store show feeds from my.prosper202.com. A
page reads its feed into plain rows (`202-config/functions-feeds-ui.php`) and
renders the rows with the component layer: a link survives only as a web
address, a video only as a YouTube embed (in a `.ratio.ratio-16x9` frame, so
it fits a phone), and every text is escaped by the page. A feed that does not
answer gives an empty state that says so, with one Try again.

