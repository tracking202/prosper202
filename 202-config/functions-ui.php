<?php

declare(strict_types=1);

/**
 * Page-shell helpers: the pinned asset manifest and the asset list of the page
 * shell.
 *
 * There is one shell: Bootstrap 5.3 with the Prosper202 theme and component
 * layer. The classic shell (Bootstrap 3, Flat UI Pro, jQuery 1.11 and the
 * plugins written against them) was deleted in U8 with every file it loaded;
 * template_top() no longer takes a 'ui' option and refuses one (see
 * template.php). The chrome (navbar, section tabs, sub-menu, footer) is
 * styled by 202-css/p202-chrome.css.
 *
 * Everything here is a pure function of its arguments — no globals, no output —
 * so tests/Api/V3/ShellIsolationTest.php and AssetManifestTest.php can pin the
 * behaviour: the shell loads no legacy file, and every manifest entry matches
 * the bytes on disk.
 */

/**
 * The class the shell stamps on <body>. The value is the name the migration
 * gave the Bootstrap 5 shell; it outlived the classic one so the live and
 * browser passes that read it keep reading it.
 */
const P202_SHELL_BODY_CLASS = 'p202-shell-v2';

/**
 * @return array<string, array<string, string>>
 */
function p202_asset_manifest(): array
{
    static $manifest = null;
    if ($manifest === null) {
        $loaded = require __DIR__ . '/assets.php';
        if (!is_array($loaded)) {
            throw new RuntimeException('202-config/assets.php must return an array');
        }
        $manifest = $loaded;
    }
    return $manifest;
}

/**
 * @return array<string, string>
 */
function p202_asset(string $id): array
{
    $manifest = p202_asset_manifest();
    if (!isset($manifest[$id])) {
        throw new InvalidArgumentException("Unknown asset '$id'; add it to 202-config/assets.php");
    }
    return $manifest[$id];
}

/**
 * The URL a page loads an asset from. Local files carry their version as a
 * query string so a version bump invalidates browser caches; external files
 * carry the version in their pinned URL already.
 */
function p202_asset_url(string $id, string $base): string
{
    $asset = p202_asset($id);
    if (isset($asset['url'])) {
        return $asset['url'];
    }
    return rtrim($base, '/') . '/' . ltrim($asset['path'], '/') . '?v=' . rawurlencode($asset['version']);
}

/**
 * The URL of one of this app's own scripts or stylesheets, named by its
 * bytes: a changed file is a new URL, so a browser never runs an old one and
 * may keep each for good. The Dockerfile and the README's server examples
 * match this `v` for the Cache-Control they send (OwnAssetUrlsTest).
 */
function p202_own_asset_url(string $path, string $base): string
{
    $path = ltrim($path, '/');
    $url = rtrim($base, '/') . '/' . $path;
    $hash = hash_file('xxh128', dirname(__DIR__) . '/' . $path);
    return $hash === false ? $url : $url . '?v=' . substr($hash, 0, 12);
}

/**
 * The <link> or <script> tag for an asset, decided by its extension.
 *
 * $defer marks a script `defer`; it is refused for a stylesheet, where it
 * means nothing and would read as though it did something.
 */
function p202_asset_tag(string $id, string $base, bool $defer = false): string
{
    $asset = p202_asset($id);
    $location = $asset['url'] ?? $asset['path'];
    $extension = strtolower(pathinfo(parse_url($location, PHP_URL_PATH) ?: $location, PATHINFO_EXTENSION));
    $url = htmlspecialchars(p202_asset_url($id, $base), ENT_QUOTES, 'UTF-8');
    // An external file's own referrer policy (202-config/assets.php), whatever the page's is.
    $referrer = isset($asset['referrerpolicy'])
        ? ' referrerpolicy="' . htmlspecialchars($asset['referrerpolicy'], ENT_QUOTES, 'UTF-8') . '"'
        : '';
    return match ($extension) {
        'css' => $defer
            ? throw new InvalidArgumentException("Asset '$id' is a stylesheet; only a script can be deferred")
            : '<link rel="stylesheet" href="' . $url . '"' . $referrer . '>',
        'js' => '<script src="' . $url . '"' . $referrer . ($defer ? ' defer' : '') . '></script>',
        default => throw new InvalidArgumentException("Asset '$id' is not a stylesheet or script"),
    };
}

/**
 * The ordered assets of the shell.
 *
 * Returns three ordered lists — 'css', 'js_head' (scripts every page needs,
 * loaded before the page's own extra head markup) and 'js_page' (scripts that
 * depend on the section, loaded after it). The shell emits the 'js_page'
 * scripts with `defer`, so they run in order after the document is parsed
 * and before DOMContentLoaded: DOM work in them runs under DOMContentLoaded,
 * and an inline script in the page that calls a js_page library (Tablesort,
 * window.p202ui, window.p202charts) does so from a DOMContentLoaded handler,
 * because at parse time the deferred library has not run yet. 'js_head' stays
 * blocking because inline scripts in the page call jQuery as they are
 * parsed. Each item is either ['asset' => <manifest id>] or
 * ['path' => <repo-relative first-party file>], with 'library' => <manifest
 * id> for a file that script loads itself, when it needs it. A third-party
 * file is always a manifest id — tests/Api/V3/ShellIsolationTest.php refuses a
 * bare path that is not one of the first-party files it names.
 *
 * $context keys: section ($navigation[1]) and logged_in (bool). Other keys
 * are ignored.
 *
 * @param array<string, mixed> $context
 * @return array{css: list<array<string, string>>, js_head: list<array<string, string>>, js_page: list<array<string, string>>}
 */
function p202_shell_assets(array $context = []): array
{
    $section = (string) ($context['section'] ?? '');
    $loggedIn = (bool) ($context['logged_in'] ?? false);

    $css = [
        ['path' => '202-css/p202-chrome.css'],
        ['asset' => 'bootstrap.css'],
        ['asset' => 'bootstrap-icons.css'],
        ['path' => '202-css/p202-theme.css'],
        ['path' => '202-css/p202-components.css'],
    ];
    // The chat box and the analytics command queue: signed-in pages only, so
    // a signed-out page loads and runs nothing of it.
    if ($loggedIn) {
        $css[] = ['path' => '202-css/p202-chat.css'];
    }
    $jsHead = [
        ['asset' => 'jquery.js'],
        ['asset' => 'bootstrap.js'],
    ];
    $jsPage = [];
    if ($section === 'tracking202') {
        // Loads the library for the first chart a page draws, and never
        // before: scripts deferred after it waited for its vendor's host.
        $jsPage[] = ['path' => '202-js/chart.theme.js', 'library' => 'highcharts.js'];
    }
    // Sortable tables (p202_data_table(..., ['sortable' => true])); loaded
    // before p202-ui.js, which wires every table[data-p202-sort] to it.
    $jsPage[] = ['asset' => 'tablesort.js'];
    $jsPage[] = ['path' => '202-js/p202-ui.js'];
    $jsPage[] = ['path' => '202-js/p202-chrome.js'];
    if ($loggedIn) {
        $jsPage[] = ['path' => '202-js/p202-chat.js'];
    }
    return ['css' => $css, 'js_head' => $jsHead, 'js_page' => $jsPage];
}

/**
 * Render one shell asset item as its tag.
 *
 * @param array<string, string> $item
 */
function p202_shell_asset_tag(array $item, string $base, bool $defer = false): string
{
    if (isset($item['asset'])) {
        return p202_asset_tag($item['asset'], $base, $defer);
    }
    $path = ltrim($item['path'], '/');
    $url = htmlspecialchars(p202_own_asset_url($path, $base), ENT_QUOTES, 'UTF-8');
    $extension = strtolower(pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION));
    // First-party .php files under 202-js/ emit JavaScript.
    if ($extension === 'css') {
        if ($defer) {
            throw new InvalidArgumentException("$path is a stylesheet; only a script can be deferred");
        }
        return '<link rel="stylesheet" href="' . $url . '">';
    }
    $library = '';
    if (isset($item['library'])) {
        $asset = p202_asset($item['library']);
        $library = ' data-library="' . htmlspecialchars(p202_asset_url($item['library'], $base), ENT_QUOTES, 'UTF-8')
            . '" data-library-referrerpolicy="'
            . htmlspecialchars($asset['referrerpolicy'] ?? '', ENT_QUOTES, 'UTF-8') . '"';
    }
    return '<script src="' . $url . '"' . $library . ($defer ? ' defer' : '') . '></script>';
}

/**
 * What a page that edits something the edge redirects from says of the
 * delay, or '' on an install with no edge, as nearly every install is.
 */
function p202_edge_delay(\mysqli $db): string
{
    try {
        if (!(new \Prosper202\Edge\EdgeKeys(new \Prosper202\Database\Connection($db)))->anyWorking(time())) {
            return '';
        }
    } catch (\Throwable $e) {
        error_log('Whether this install has an edge could not be read, so the page does not say how long a change takes to reach it: ' . $e->getMessage());

        return '';
    }

    return 'A change here can take about ' . \Prosper202\Edge\EdgeConfig::REACHES_IN . ' seconds to reach your edge.';
}

/**
 * One flash message, in the shape 202-account/ui-kit.php renders: the alert
 * carries the component class, an icon sits beside the text, and the text
 * itself lives in .p202-flash__body. The container alone styles nothing —
 * .p202-flash is a grid whose second cell is the body — so a page that puts
 * its own markup inside the alert loses the layout (error pattern #19).
 *
 * $kind is the page's own vocabulary, not Bootstrap's; an unknown one reads
 * as neutral information rather than throwing, because a flash exists to tell
 * the user something and swallowing the message would be the worse failure.
 *
 * $text is escaped here, so callers pass a plain string. $link follows it.
 *
 * @param array{href: string, text: string}|null $link
 */
function p202_flash(string $kind, string $text, ?array $link = null): string
{
    [$variant, $icon] = [
        'ok' => ['alert-success', 'bi-check-circle'],
        'bad' => ['alert-danger', 'bi-x-circle'],
        'warn' => ['alert-warning', 'bi-exclamation-triangle'],
    ][$kind] ?? ['alert-info', 'bi-info-circle'];

    return '<div class="alert ' . $variant . ' p202-flash" role="status"><i class="bi ' . $icon . '"></i>'
        . '<div class="p202-flash__body">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
        . ($link === null ? '' : ' <a class="alert-link" href="' . htmlspecialchars($link['href'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($link['text'], ENT_QUOTES, 'UTF-8') . '</a>')
        . '</div></div>';
}

/**
 * The one way a page offers to sign out: a form that POSTs the session's
 * token to 202-account/signout.php, which signs out on nothing else. A GET
 * signed out, so a link or an image on any other site could sign a person
 * out (SignOutIsPostedTest holds every reference to the page to this).
 *
 * $base is get_absolute_url() and $token the session's ($_SESSION['token']);
 * a token that is not a string posts as none, which the page refuses with
 * the button again. $icon is a p202_chrome_icon() name drawn beside the
 * label.
 */
function p202_signout_form(
    string $base,
    mixed $token,
    string $label,
    string $buttonClass,
    string $formClass = '',
    string $buttonId = '',
    string $icon = ''
): string {
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $inner = $icon !== ''
        ? p202_chrome_icon($icon) . '<span>' . $e($label) . '</span>'
        : $e($label);

    return '<form method="post" action="' . $e($base . '202-account/signout.php') . '"'
        . ($formClass !== '' ? ' class="' . $e($formClass) . '"' : '') . ' data-p202-signout>'
        . '<input type="hidden" name="token" value="' . $e(is_string($token) ? $token : '') . '">'
        . '<button type="submit" class="' . $e($buttonClass) . '"'
        . ($buttonId !== '' ? ' id="' . $e($buttonId) . '"' : '') . '>'
        . $inner . '</button></form>';
}

/**
 * What a report page says beside figures costed from the spend ledger
 * (DataEngine::spendLedger(), ReportSummaryForm::getSpendLedger(), a REST
 * report's spend_ledger): how far the spend data reaches, and the spend in
 * the window that no click carries, which is in no row or total. The amount
 * is left out where campaign figures are masked. '' for no ledger.
 *
 * @param array<string, mixed>|null $meta
 */
function p202_spend_ledger_text(?array $meta, bool $masked = false): string
{
    if ($meta === null || !isset($meta['note']) || !is_string($meta['note'])) {
        return '';
    }
    $text = $meta['note'];
    $unallocated = (float) ($meta['unallocated']['total_cost'] ?? 0);
    if ($unallocated > 0) {
        $text .= $masked
            ? ' Some spend in this window is on no click here, and is in no row or total.'
            : ' ' . dollar_format($unallocated, (string) ($meta['currency'] ?? 'USD'))
                . ' of spend in this window is on no click here, and is in no row or total.';
    }
    if (($meta['other_currency_rows'] ?? 0) > 0) {
        $text .= ' Spend recorded in another currency than the account\'s is not counted.';
    }
    if (isset($meta['tie_note']) && is_string($meta['tie_note'])) {
        $text .= ' ' . $meta['tie_note'];
    }

    return $text;
}

/** p202_spend_ledger_text() as the page's information flash; '' for no ledger. @param array<string, mixed>|null $meta */
function p202_spend_ledger_note(?array $meta, bool $masked = false): string
{
    $text = p202_spend_ledger_text($meta, $masked);

    return $text === '' ? '' : p202_flash('info', $text);
}

/**
 * The warning that the account's queued traffic-source postbacks are not
 * being sent (Prosper202\Notifications\OutboxBacklog), with the page that
 * fixes it; '' when they are, or while the account has it dismissed
 * (Prosper202\Attention\Dismissals). A check that fails is logged and shows
 * nothing: the banner is advice on pages with their own reads to fail on.
 */
function p202_postback_queue_notice(\mysqli $db, int $userId, string $base): string
{
    if ($userId <= 0) {
        return '';
    }
    try {
        $conn = new \Prosper202\Database\Connection($db);
        $now = time();
        $item = (new \Prosper202\Attention\AttentionSignals($conn, $userId))->postbacksUnsent($now);
    } catch (\Throwable $e) {
        error_log('The traffic-source postback queue could not be checked: ' . $e->getMessage());

        return '';
    }
    if ($item === null || (new \Prosper202\Attention\Dismissals($conn))->hidesOnPage($item, $userId, $now, 'The traffic-source postback queue')) {
        return '';
    }
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

    return '<div class="alert alert-warning p202-flash" role="status" data-p202-postback-queue><i class="bi bi-exclamation-triangle"></i>'
        . '<div class="p202-flash__body">' . $e($item->message)
        . ' <a class="alert-link" href="' . $e(rtrim($base, '/') . '/' . $item->page) . '">' . $e($item->pageLabel) . '</a></div></div>';
}

/**
 * Settings' warning that the re-click backfill is stopped at a click that
 * fails (Prosper202\Click\ReClickBackfill::stopNotice()): since when, in
 * the page's zone, and why it waits. '' while it is not stopped. A read that
 * fails says so, rather than reading as a walk under way.
 */
function p202_reclick_backfill_notice(\mysqli $db, ?\DateTimeZone $zone = null): string
{
    try {
        $progress = (new \Prosper202\Click\ReClickBackfill(new \Prosper202\Database\Connection($db)))->progress();
    } catch (\Throwable $e) {
        error_log('Settings: the re-click backfill could not be read: ' . $e->getMessage());

        return p202_flash('bad', 'Whether the re-click backfill is stopped could not be checked just now; the'
            . ' server\'s error log says why ("Settings: the re-click backfill could not be read").');
    }
    $notice = \Prosper202\Click\ReClickBackfill::stopNotice(
        $progress,
        $zone ?? new \DateTimeZone(date_default_timezone_get())
    );

    return $notice === null ? '' : p202_flash('warn', $notice);
}

/** The upgrade page's and Settings' notice that a secret of this install is one anyone can guess; '' when none is. */
function p202_placeholder_secret_notice(\mysqli $db): string
{
    global $dbpass;
    try {
        $warnings = \Prosper202\Security\PlaceholderSecret::warnings(new \Prosper202\Database\Connection($db), (string) ($dbpass ?? ''));
    } catch (\Throwable $e) {
        error_log('Settings: the install\'s secrets could not be checked: ' . $e->getMessage());

        return p202_flash('bad', 'Whether this install uses a sample password or key could not be checked just now; the'
            . ' server\'s error log says why ("Settings: the install\'s secrets could not be checked").');
    }

    return implode('', array_map(static fn (string $warning): string => p202_flash('warn', $warning), $warnings));
}

/**
 * Home's and Account Overview's notice that Google Ads is still fetching
 * paid 1.9.56's retired feed (Prosper202\OfflineConversion\
 * LegacyGoogleFeedFetches), linking to where each schedule is moved over.
 * '' when there is none to move, for a role that could not move one, or
 * while the account has it dismissed (Prosper202\Attention\Dismissals).
 * A notice is not worth a failed page: a read that fails is logged and
 * nothing is shown.
 */
function p202_old_google_feed_notice(mixed $db, int $userId, bool $mayMove, string $base, ?int $now = null): string
{
    if (!$mayMove || !$db instanceof \mysqli || $userId <= 0) {
        return '';
    }
    $now ??= time();
    try {
        $conn = new \Prosper202\Database\Connection($db);
        $item = (new \Prosper202\Attention\AttentionSignals($conn, $userId))->googleFeed($now);
    } catch (\Throwable $e) {
        error_log('Prosper202: the old Google Ads feed notice could not be read: ' . $e->getMessage());

        return '';
    }
    if ($item === null || (new \Prosper202\Attention\Dismissals($conn))->hidesOnPage($item, $userId, $now, 'Prosper202: the old Google Ads feed notice')) {
        return '';
    }
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

    return '<div class="alert alert-warning p202-flash" role="status"><i class="bi bi-exclamation-triangle"></i>'
        . '<div class="p202-flash__body"><strong>' . $e($item->title) . '</strong> ' . $e($item->message)
        . ' <a href="' . $e($base . $item->page) . '">' . $e($item->pageLabel) . '</a></div></div>';
}

/**
 * The warning every page that starts a database upgrade shows inside its
 * form, directly above its button: the upgrade page (202-config/upgrade.php)
 * and both 1-click pages (202-account/auto-upgrade.php,
 * auto-upgrade-premium.php). An upgrade is one-way (measurement-rewrite plan
 * §7.5a, RELEASING.md), so each says the same thing in the same words; the
 * 1-click pages used to say only "back up your database before upgrading",
 * which reads as a precaution rather than the only way back.
 *
 * $fromVersion is the database's version (PROSPER202::prosper202_version()).
 * Below 1.9.76 the warning also says why putting the old files back is no
 * rollback: that upgrade makes 202_conversion_logs.dedupe_key NOT NULL.
 *
 * The kit's warning flash, parts included (CLAUDE.md #19). Nothing in it
 * comes from the request, so nothing needs escaping.
 */
function p202_upgrade_backup_warning(string $fromVersion): string
{
    $why = version_compare($fromVersion, '1.9.76', '<')
        ? ' It makes <code>202_conversion_logs.dedupe_key</code> required (NOT NULL), so the Prosper202'
            . ' you are upgrading from can no longer record conversions against this database, even if'
            . ' you put its files back.'
        : '';

    return '<div class="alert alert-warning p202-flash" role="status" id="upgrade-backup-warning">'
        . '<i class="bi bi-exclamation-triangle"></i>'
        . '<div class="p202-flash__body">'
        . '<strong>Back up your database before you press the button.</strong>'
        . ' This upgrade is one-way: it changes the database in place, and restoring that backup is the only way back.'
        . $why
        . '</div></div>';
}

/**
 * What the 1-click pages say of the backup they make first
 * (Prosper202\Backup\UpgradeBackup); after one failed, the way to go on without it.
 */
function p202_upgrade_backup_step(bool $failed): string
{
    if (!$failed) {
        return '<p class="form-text" id="upgrade-backup-step">This page also makes its own encrypted backup before it'
            . ' changes anything, and stops if that fails. On a big database this takes a while: leave the page'
            . ' open.</p>';
    }

    return p202_flash('bad', 'The backup failed, so nothing was changed. The reason is above. Put it right and try'
        . ' again, or go on without a backup if you have one of your own.')
        . '<div class="form-check mb-3"><input class="form-check-input" type="checkbox" value="1"'
        . ' id="upgrade_without_backup" name="' . \Prosper202\Backup\UpgradeBackup::WITHOUT . '">'
        . '<label class="form-check-label" for="upgrade_without_backup">Upgrade without a backup. If the upgrade fails'
        . ' I cannot go back.</label></div>';
}

/**
 * Whether a signed-in page links the paid 1.9.56 upgrade notes: the install
 * looks to have come from that release (PaidOrigin). A read that fails is
 * logged and links nothing.
 */
function p202_came_from_paid_1956(\mysqli $db): bool
{
    try {
        return \Prosper202\Update\PaidOrigin::isPaid1956($db, (string) PROSPER202::prosper202_version());
    } catch (\Throwable $e) {
        error_log('Prosper202: ' . $e->getMessage() . '; the paid 1.9.56 notes are not linked.');

        return false;
    }
}

/** The link to the paid 1.9.56 upgrade notes, for the pages an install that came from it meets. */
function p202_paid_1956_notes_link(): string
{
    $url = get_absolute_url() . \Prosper202\Update\PaidOrigin::NOTES_PAGE;

    return '<p id="paid-1956-notes">Coming from the paid 1.9.56 release? <a href="'
        . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">Read what this upgrade'
        . ' keeps working, what it changes and what is not back yet</a>.</p>';
}

/**
 * Shown in place of a 1-click upgrade's button when it cannot run here
 * (OneClickReadiness::blockers()): each reason with what changes it, and
 * the upgrade by hand.
 *
 * @param list<array{what: string, fix: string}> $blockers
 */
function p202_one_click_blocked(array $blockers): string
{
    $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $reasons = '';
    foreach ($blockers as $blocker) {
        $reasons .= '<li>' . $h($blocker['what']) . ' ' . $h($blocker['fix']) . '</li>';
    }

    return '<div class="alert alert-warning p202-flash" role="status" id="one-click-blocked">'
        . '<i class="bi bi-exclamation-triangle"></i><div class="p202-flash__body">'
        . '<strong>The 1-click upgrade cannot run on this server.</strong> Nothing was changed.'
        . '<ul class="mb-0">' . $reasons . '</ul></div></div>'
        . '<p class="mb-1"><strong>Upgrade by hand</strong></p>'
        . '<ol><li>Back up your database and your <code>202-config.php</code> file.</li>'
        . '<li><a href="' . $h(\Prosper202\Update\OneClickReadiness::MANUAL_DOWNLOAD_URL)
        . '" target="_blank" rel="noopener">Download the latest version</a>.</li>'
        . '<li>Replace this install\'s files with the download\'s, keeping your <code>202-config.php</code>.</li>'
        . '<li>Open Prosper202 again. It asks to upgrade the database: press the button.</li></ol>';
}

/**
 * What to do about a database upgrade that stopped, read from the errno of
 * each failed statement in $failures (UPGRADE::failures()); one sentence per
 * cause, and the general one when none is recognised.
 *
 * @param list<string> $failures
 * @return list<string>
 */
function p202_upgrade_failure_advice(array $failures): array
{
    $errnos = [];
    foreach ($failures as $line) {
        if (preg_match('/\[errno (\d+)\]/', $line, $m) === 1) {
            $errnos[] = (int) $m[1];
        }
    }
    $causes = [
        'The database user Prosper202 connects as may not change tables. Ask your host to grant it ALTER, CREATE,'
            . ' DROP, INDEX, SELECT, INSERT, UPDATE and DELETE on this database, then run the upgrade again.'
            => [1044, 1142, 1143, 1227, 1370],
        'The database server is out of disk space or the table is full. Free space on the server (or ask your host'
            . ' to), then run the upgrade again.' => [1021, 1114],
        'The database was busy and a lock did not clear. Run the upgrade again in a few minutes.' => [1205, 1213],
        'The connection to the database server was lost while the upgrade ran. Run it again; if it stops at the'
            . ' same place, ask your host to raise the database server\'s timeouts (wait_timeout,'
            . ' net_read_timeout).' => [2006, 2013],
    ];
    $advice = [];
    foreach ($causes as $sentence => $codes) {
        if (array_intersect($codes, $errnos) !== []) {
            $advice[] = $sentence;
        }
    }

    return $advice !== [] ? $advice : [
        'Run the upgrade again. If it stops at the same place, send the report below to support.',
    ];
}

/**
 * The report of a database upgrade that stopped, as text to copy to
 * support: where the database stands and each thing the upgrade could not
 * do (UPGRADE::failures(), whose words a signed-out visitor may read).
 *
 * @param list<string> $failures
 */
function p202_upgrade_failure_text(array $failures, ?string $storedVersion, string $codeVersion): string
{
    $lines = ['Prosper202 database upgrade stopped at '
        . ($storedVersion === null ? 'a version the database could not be read for' : 'version ' . $storedVersion)
        . ' (the files are version ' . $codeVersion . ').'];
    foreach ($failures as $line) {
        $lines[] = '- ' . $line;
    }
    if ($failures === []) {
        $lines[] = "- The upgrade named no failed step. The server's PHP error log may say more.";
    }

    return implode("\n", $lines);
}

/**
 * The same with what to do, for a 1-click page's "What happened" log.
 *
 * @param list<string> $failures
 */
function p202_upgrade_failure_log(array $failures, ?string $storedVersion, string $codeVersion): string
{
    return "The files were replaced, and the database upgrade did not finish.\n"
        . p202_upgrade_failure_text($failures, $storedVersion, $codeVersion) . "\n"
        . 'Running the upgrade again is safe: reload any page and press the upgrade button. It carries on from '
        . ($storedVersion === null ? 'the version the database is at' : 'version ' . $storedVersion)
        . ".\n" . implode("\n", p202_upgrade_failure_advice($failures)) . "\n";
}

/**
 * What a 1-click page shows when its database step failed and the database
 * no longer answers: the log, and the way on. The page draws it on the
 * standalone shell and ends there, since the signed-in shell and the retry
 * form read the database.
 */
function p202_one_click_database_lost(string $log): string
{
    $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

    return '<div class="alert alert-danger p202-flash" role="alert" id="one-click-database-lost">'
        . '<i class="bi bi-x-circle"></i><div class="p202-flash__body"><strong>The files were replaced, and the'
        . ' database upgrade did not finish.</strong> The database stopped answering, so this page cannot show'
        . ' more than what happened. Running the database upgrade again is safe.</div></div>'
        . '<label class="form-label" for="upgrade-log">What happened</label>'
        . '<textarea id="upgrade-log" rows="10" class="form-control font-monospace mb-3" readonly>' . $h($log)
        . '</textarea>'
        . '<a class="btn btn-primary w-100" href="' . $h(get_absolute_url() . '202-config/upgrade.php')
        . '">Run the database upgrade again</a>';
}

/**
 * A 1-click page after its database step failed. When the database no
 * longer answers, the log is drawn on the standalone shell and the request
 * ends here: the signed-in shell and the retry form read the database.
 * Otherwise answers the version the database now stands at.
 */
function p202_one_click_after_failed_database_step(string $log): string
{
    $stored = _upgrade_stored_version_or_null();
    if ($stored !== null) {
        return $stored;
    }
    info_top(['title' => '1-Click Upgrade - Prosper202 ClickServer', 'wide' => true]);
    echo p202_standalone_card('1-click upgrade', 'The database upgrade did not finish.');
    echo p202_one_click_database_lost($log);
    echo p202_standalone_card_end();
    info_bottom();
    exit;
}

/**
 * The same, for a page: that running it again is safe, what to do, and the
 * report in a box with a Copy button.
 *
 * @param list<string> $failures
 */
function p202_upgrade_failure_report(array $failures, ?string $storedVersion, string $codeVersion): string
{
    $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $text = p202_upgrade_failure_text($failures, $storedVersion, $codeVersion);
    $advice = '';
    foreach (p202_upgrade_failure_advice($failures) as $sentence) {
        $advice .= '<li>' . $h($sentence) . '</li>';
    }

    return '<div class="alert alert-danger p202-flash" role="alert" id="upgrade-failure"><i class="bi bi-x-circle"></i>'
        . '<div class="p202-flash__body"><strong>'
        . ($storedVersion === null
            ? 'The database did not reach ' . $h($codeVersion) . ', and could not be read to say which version it'
                . ' is at.'
            : 'The database is at version ' . $h($storedVersion) . ' and did not reach ' . $h($codeVersion) . '.')
        . '</strong> Running the upgrade again is safe: it carries on from '
        . ($storedVersion === null ? 'the version the database is at' : 'version ' . $h($storedVersion))
        . ' and skips what is already done.</div></div>'
        . '<p class="mb-1"><strong>What to do</strong></p><ul>' . $advice . '</ul>'
        . '<label class="form-label" for="upgrade-failure-report">What the upgrade reported</label>'
        . '<textarea id="upgrade-failure-report" rows="' . min(12, max(3, count($failures) + 2))
        . '" class="form-control font-monospace mb-2" readonly>' . $h($text) . '</textarea>'
        . '<p><button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="' . $h($text) . '">'
        . '<i class="bi bi-clipboard"></i> Copy</button>'
        . ' <a class="ms-2" href="https://support.prosper202.com/" target="_blank" rel="noopener">Support docs</a>'
        . '</p>';
}

/**
 * The inline Bootstrap Icons used by the shared chrome (header, account menu,
 * setup sub-menu). Inline SVG, so the chrome's icons need no icon font. Paths are from Bootstrap Icons (MIT), 16x16
 * viewBox: house, heart, graph (bar-chart-line), play (tv), star, gear,
 * question (question-circle), exit (box-arrow-right), chevron (chevron-down),
 * person (person-circle), moon (moon-stars), sun; and for the setup sub-menu
 * globe, grid, link (link-45deg), file (file-earmark), fonts, repeat
 * (arrow-repeat), chart (bar-chart), terminal, transfer (arrow-left-right),
 * phone.
 */
function p202_chrome_icon(string $name): string
{
    static $paths = [
        'house' => 'M8.707 1.5a1 1 0 0 0-1.414 0L.646 8.146a.5.5 0 0 0 .708.708L2 8.207V13.5A1.5 1.5 0 0 0 3.5 15h9a1.5 1.5 0 0 0 1.5-1.5V8.207l.646.647a.5.5 0 0 0 .708-.708L13 5.793V2.5a.5.5 0 0 0-.5-.5h-1a.5.5 0 0 0-.5.5v1.293zM13 7.207V13.5a.5.5 0 0 1-.5.5h-9a.5.5 0 0 1-.5-.5V7.207l5-5z',
        'heart' => 'm8 2.748-.717-.737C5.6.281 2.514.878 1.4 3.053c-.523 1.023-.641 2.5.314 4.385.92 1.815 2.834 3.989 6.286 6.357 3.452-2.368 5.365-4.542 6.286-6.357.955-1.886.838-3.362.314-4.385C13.486.878 10.4.28 8.717 2.01zM8 15C-7.333 4.868 3.279-3.04 7.824 1.143q.09.083.176.171a3 3 0 0 1 .176-.17C12.72-3.042 23.333 4.867 8 15',
        'graph' => 'M0 0h1v15h15v1H0zm14.817 3.113a.5.5 0 0 1 .07.704l-4.5 5.5a.5.5 0 0 1-.74.037L7.06 6.767l-3.656 5.027a.5.5 0 0 1-.808-.588l4-5.5a.5.5 0 0 1 .758-.06l2.609 2.61 4.15-5.073a.5.5 0 0 1 .704-.07',
        'play' => 'M0 5a2 2 0 0 1 2-2h7.5a2 2 0 0 1 1.983 1.738l3.11-1.382A1 1 0 0 1 16 4.269v7.462a1 1 0 0 1-1.406.913l-3.111-1.382A2 2 0 0 1 9.5 13H2a2 2 0 0 1-2-2zm11.5 5.175 3.5 1.556V4.269l-3.5 1.556zM2 4a1 1 0 0 0-1 1v6a1 1 0 0 0 1 1h7.5a1 1 0 0 0 1-1V5a1 1 0 0 0-1-1z',
        'star' => 'M3.612 15.443c-.386.198-.824-.149-.746-.592l.83-4.73L.173 6.765c-.329-.314-.158-.888.283-.95l4.898-.696L7.538.792c.197-.39.73-.39.927 0l2.184 4.327 4.898.696c.441.062.612.636.282.95l-3.522 3.356.83 4.73c.078.443-.36.79-.746.592L8 13.187l-4.389 2.256z',
        'gear' => 'M8 4.754a3.246 3.246 0 1 0 0 6.492 3.246 3.246 0 0 0 0-6.492M5.754 8a2.246 2.246 0 1 1 4.492 0 2.246 2.246 0 0 1-4.492 0M9.796 1.343c-.527-1.79-3.065-1.79-3.592 0l-.094.319a.873.873 0 0 1-1.255.52l-.292-.16c-1.64-.892-3.433.902-2.54 2.541l.159.292a.873.873 0 0 1-.52 1.255l-.319.094c-1.79.527-1.79 3.065 0 3.592l.319.094a.873.873 0 0 1 .52 1.255l-.16.292c-.892 1.64.901 3.434 2.541 2.54l.292-.159a.873.873 0 0 1 1.255.52l.094.319c.527 1.79 3.065 1.79 3.592 0l.094-.319a.873.873 0 0 1 1.255-.52l.292.16c1.64.893 3.434-.902 2.54-2.541l-.159-.292a.873.873 0 0 1 .52-1.255l.319-.094c1.79-.527 1.79-3.065 0-3.592l-.319-.094a.873.873 0 0 1-.52-1.255l.16-.292c.893-1.64-.902-3.433-2.541-2.54l-.292.159a.873.873 0 0 1-1.255-.52zm-2.633.283c.246-.835 1.428-.835 1.674 0l.094.319a1.873 1.873 0 0 0 2.693 1.115l.291-.16c.764-.415 1.6.42 1.184 1.185l-.159.292a1.873 1.873 0 0 0 1.116 2.692l.318.094c.835.246.835 1.428 0 1.674l-.319.094a1.873 1.873 0 0 0-1.115 2.693l.16.291c.415.764-.42 1.6-1.185 1.184l-.291-.159a1.873 1.873 0 0 0-2.693 1.116l-.094.318c-.246.835-1.428.835-1.674 0l-.094-.319a1.873 1.873 0 0 0-2.692-1.115l-.292.16c-.764.415-1.6-.42-1.184-1.185l.159-.291A1.873 1.873 0 0 0 1.945 8.93l-.319-.094c-.835-.246-.835-1.428 0-1.674l.319-.094A1.873 1.873 0 0 0 3.06 4.377l-.16-.292c-.415-.764.42-1.6 1.185-1.184l.292.159a1.873 1.873 0 0 0 2.692-1.115z',
        'question' => 'M8 15A7 7 0 1 1 8 1a7 7 0 0 1 0 14m0 1A8 8 0 1 0 8 0a8 8 0 0 0 0 16 M5.255 5.786a.237.237 0 0 0 .241.247h.825c.138 0 .248-.113.266-.25.09-.656.54-1.134 1.342-1.134.686 0 1.314.343 1.314 1.168 0 .635-.374.927-.965 1.371-.673.489-1.206 1.06-1.168 1.987l.003.217a.25.25 0 0 0 .25.246h.811a.25.25 0 0 0 .25-.25v-.105c0-.718.273-.927 1.01-1.486.609-.463 1.244-.977 1.244-2.056 0-1.511-1.276-2.241-2.673-2.241-1.267 0-2.655.59-2.75 2.286m1.557 5.763c0 .533.425.927 1.01.927.609 0 1.028-.394 1.028-.927 0-.552-.42-.94-1.029-.94-.584 0-1.009.388-1.009.94',
        'exit' => 'M10 12.5a.5.5 0 0 1-.5.5h-8a.5.5 0 0 1-.5-.5v-9a.5.5 0 0 1 .5-.5h8a.5.5 0 0 1 .5.5v2a.5.5 0 0 0 1 0v-2A1.5 1.5 0 0 0 9.5 2h-8A1.5 1.5 0 0 0 0 3.5v9A1.5 1.5 0 0 0 1.5 14h8a1.5 1.5 0 0 0 1.5-1.5v-2a.5.5 0 0 0-1 0z M15.854 8.354a.5.5 0 0 0 0-.708l-3-3a.5.5 0 0 0-.708.708L14.293 7.5H5.5a.5.5 0 0 0 0 1h8.793l-2.147 2.146a.5.5 0 0 0 .708.708z',
        'chevron' => 'M1.646 4.646a.5.5 0 0 1 .708 0L8 10.293l5.646-5.647a.5.5 0 0 1 .708.708l-6 6a.5.5 0 0 1-.708 0l-6-6a.5.5 0 0 1 0-.708',
        'person' => 'M11 6a3 3 0 1 1-6 0 3 3 0 0 1 6 0 M0 8a8 8 0 1 1 16 0A8 8 0 0 1 0 8m8-7a7 7 0 0 0-5.468 11.37C3.242 11.226 4.805 10 8 10s4.757 1.225 5.468 2.37A7 7 0 0 0 8 1',
        'moon' => 'M6 .278a.77.77 0 0 1 .08.858 7.2 7.2 0 0 0-.878 3.46c0 4.021 3.278 7.277 7.318 7.277q.792-.001 1.533-.16a.79.79 0 0 1 .81.316.73.73 0 0 1-.031.893A8.35 8.35 0 0 1 8.344 16C3.734 16 0 12.286 0 7.71 0 4.266 2.114 1.312 5.124.06A.75.75 0 0 1 6 .278',
        'sun' => 'M8 11a3 3 0 1 1 0-6 3 3 0 0 1 0 6m0 1a4 4 0 1 0 0-8 4 4 0 0 0 0 8M8 0a.5.5 0 0 1 .5.5v2a.5.5 0 0 1-1 0v-2A.5.5 0 0 1 8 0m0 13a.5.5 0 0 1 .5.5v2a.5.5 0 0 1-1 0v-2A.5.5 0 0 1 8 13m8-5a.5.5 0 0 1-.5.5h-2a.5.5 0 0 1 0-1h2a.5.5 0 0 1 .5.5M3 8a.5.5 0 0 1-.5.5h-2a.5.5 0 0 1 0-1h2A.5.5 0 0 1 3 8m10.657-5.657a.5.5 0 0 1 0 .707l-1.414 1.415a.5.5 0 1 1-.707-.708l1.414-1.414a.5.5 0 0 1 .707 0m-9.193 9.193a.5.5 0 0 1 0 .707L3.05 13.657a.5.5 0 0 1-.707-.707l1.414-1.414a.5.5 0 0 1 .707 0m9.193 2.121a.5.5 0 0 1-.707 0l-1.414-1.414a.5.5 0 0 1 .707-.707l1.414 1.414a.5.5 0 0 1 0 .707M4.464 4.465a.5.5 0 0 1-.707 0L2.343 3.05a.5.5 0 1 1 .707-.707l1.414 1.414a.5.5 0 0 1 0 .708',
    ];
    if (!isset($paths[$name])) {
        throw new InvalidArgumentException("Unknown chrome icon '$name'");
    }
    return '<svg class="p202c-icon" aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" fill="currentColor"><path d="' . $paths[$name] . '"/></svg>';
}

require_once __DIR__ . '/functions-ui-partials.php';
