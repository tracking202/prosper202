<?php

declare(strict_types=1);

use Prosper202\Attention\AttentionSignals;
use Prosper202\Attention\Dismissals;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthNotice;
use Prosper202\Conversion\PostbackAuth\PostbackAuthReadiness;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Home's warning that the account accepts postbacks and pixels without its
 * token (mode off, which the 1.9.80 upgrade gives every existing account),
 * with the date the token starts being required when the 1.9.81 upgrade set
 * one; once that date has passed, what the switch refused in the last week.
 * For a role that may change Account › API integrations; '' otherwise, and
 * while the account has it dismissed (Prosper202\Attention\Dismissals).
 *
 * A mode that cannot be read shows nothing (logged): the gate does not read
 * an unreadable mode as off either, and API integrations says it is
 * unreadable. A mode read as off whose readiness cannot be read still shows
 * the warning, without the counts, rather than nothing: the counts are what
 * failed, not the fact that the token is not required.
 *
 * This is the account's own URLs; p202_saved_postbacks_home_notice() tells
 * of the saved postbacks.
 */
function p202_postback_auth_home_notice(mixed $db, int $userId, bool $mayChange, string $base, ?int $now = null): string
{
    if (!$mayChange || !$db instanceof \mysqli || $userId <= 0) {
        return '';
    }
    $conn = new Connection($db);
    $now ??= time();
    try {
        $notice = PostbackAuthNotice::read($conn, $userId, $now, new \DateTimeZone(date_default_timezone_get()), 'Home');
    } catch (\Throwable $e) {
        error_log('Home: ' . $e->getMessage());

        return '';
    }
    if ($notice === null || (new Dismissals($conn))->hidesOnPage(AttentionSignals::postbackTokenItem($notice), $userId, $now, 'Home')) {
        return '';
    }

    return p202_postback_auth_notice($notice, $base);
}

/**
 * The saved postbacks whose dated switch (SavedPostbackStore) Home should
 * tell of: due on a date, on hold because one of their requests came without
 * the token, or made while senders still post without it. '' for a role that
 * may not change them, or when there are none.
 */
function p202_saved_postbacks_home_notice(mixed $db, int $userId, bool $mayChange, string $base, ?int $now = null): string
{
    if (!$mayChange || !$db instanceof \mysqli || $userId <= 0) {
        return '';
    }
    $now ??= time();
    $conn = new Connection($db);
    $said = [];
    try {
        $due = $held = $switched = [];
        foreach ((new SavedPostbackStore($conn))->all($userId, $now) as $postback) {
            $requirement = $postback->requirement();
            if ($requirement->switchHeld($now)) {
                $held[] = $postback->name;
            } elseif ($requirement->switchAhead() !== null) {
                $due[date('M j, Y', $requirement->switchAhead())][] = $postback->name;
            } elseif ($requirement->switchedAt() !== null) {
                $switched[$postback->id] = [$postback->name, max($requirement->switchedAt(), $now - PostbackAuthReadiness::WINDOW_DAYS * 86400)];
            }
        }
        foreach ($due as $day => $names) {
            $said[] = 'From ' . $day . ' requests that name ' . implode(', ', $names) . ' will need its own token.';
        }
        if ($held !== []) {
            $said[] = 'Requiring the token of ' . implode(', ', $held) . ' was due and is on hold until a full week of the requests'
                . ' that name it all carry it.';
        }
        if ($switched !== []) {
            $stmt = $conn->prepareRead('SELECT postback_id, received_at FROM ' . TableRegistry::INBOUND_LOG
                . " WHERE user_id = ? AND outcome = 'unauthenticated' AND received_at >= ? AND postback_id IN ("
                . implode(', ', array_fill(0, count($switched), '?')) . ')');
            $conn->bind($stmt, str_repeat('i', count($switched) + 2), [$userId, min(array_column($switched, 1)), ...array_keys($switched)]);
            $refused = [];
            foreach ($conn->fetchAll($stmt) as $row) {
                $id = (int) $row['postback_id'];
                if ((int) $row['received_at'] >= $switched[$id][1]) {
                    $refused[$id] = ($refused[$id] ?? 0) + 1;
                }
            }
            foreach ($refused as $id => $count) {
                $said[] = $switched[$id][0] . ' now needs its own token: ' . number_format($count) . ($count === 1 ? ' request' : ' requests')
                    . ' of the last week came without it and ' . ($count === 1 ? 'was' : 'were') . ' refused.';
            }
        }
    } catch (\Throwable $e) {
        error_log('Home: the saved postbacks could not be read: ' . get_class($e) . ': ' . $e->getMessage());

        return '';
    }
    if ($said === []) {
        return '';
    }
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

    return '<div class="alert alert-warning p202-flash" role="status" id="saved-postbacks-switch"><i class="bi bi-exclamation-triangle"></i>'
        . '<div class="p202-flash__body"><strong>Your saved postbacks</strong> ' . $e(implode(' ', $said))
        . ' <a href="' . $e($base . 'tracking202/setup/get_postback.php#saved-postbacks') . '">Give each sender its URLs, or choose what each must carry,'
        . ' in Setup › Postback / Pixel</a></div></div>';
}

/** PostbackAuthNotice::switched() as Home's flash; '' when it has nothing to tell. */
function p202_postback_auth_switched_notice(int $switchedAt, int $refused, int $since, string $base): string
{
    return p202_postback_auth_notice(
        PostbackAuthNotice::switched($switchedAt, $refused, $since, new \DateTimeZone(date_default_timezone_get())),
        $base
    );
}

/**
 * PostbackAuthNotice::off() as Home's flash; '' unless $mode is off.
 *
 * @param array{requests: int, unread: int, without_credentials: int, since: int, covers_since: int, safe_to_require_token: bool|null}|null $ready
 */
function p202_postback_auth_off_notice(PostbackAuthMode $mode, ?array $ready, string $base, ?int $switchAt = null, bool $held = false): string
{
    return p202_postback_auth_notice(
        PostbackAuthNotice::off($mode, $ready, new \DateTimeZone(date_default_timezone_get()), $switchAt, $held),
        $base
    );
}

function p202_postback_auth_notice(?PostbackAuthNotice $notice, string $base): string
{
    if ($notice === null) {
        return '';
    }
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $attributes = $notice->kind === PostbackAuthNotice::SWITCHED
        ? ' id="postback-auth-switched"'
        : ' id="postback-auth-off" data-postback-ready="' . $e($notice->ready) . '"'
            . ($notice->switchAt !== null ? ' data-postback-switch="' . $notice->switchAt . '"' : '')
            . ($notice->held ? ' data-postback-switch-held="1"' : '');

    return '<div class="alert alert-warning p202-flash" role="status"' . $attributes . '>'
        . '<i class="bi bi-exclamation-triangle"></i><div class="p202-flash__body">'
        . '<strong>' . $e($notice->title) . '</strong> ' . $e($notice->text)
        . ' <a href="' . $e($base . PostbackAuthNotice::PAGE) . '">' . $e($notice->linkLabel) . '</a>'
        . '</div></div>';
}
