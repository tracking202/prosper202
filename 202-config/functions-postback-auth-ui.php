<?php

declare(strict_types=1);

use Prosper202\Attention\AttentionSignals;
use Prosper202\Attention\Dismissals;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthNotice;
use Prosper202\Database\Connection;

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
