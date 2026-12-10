<?php

declare(strict_types=1);

use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthReadiness;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Database\Connection;

/**
 * Home's warning that the account accepts postbacks and pixels without its
 * token (mode off, which the 1.9.80 upgrade gives every existing account),
 * with the date the token starts being required when the 1.9.81 upgrade set
 * one; once that date has passed, what the switch refused in the last week.
 * For a role that may change Account › API integrations; '' otherwise.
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
        $requirement = (new PostbackAuthStore($conn))->requirement($userId, $now);
    } catch (\Throwable $e) {
        error_log('Home: the postback authentication mode could not be read: ' . get_class($e) . ': '
            . $e->getMessage());

        return '';
    }
    $switchedAt = $requirement->switchedAt();
    if ($requirement->mode !== PostbackAuthMode::OFF && $switchedAt === null) {
        return '';
    }
    $ready = null;
    try {
        $ready = (new PostbackAuthReadiness($conn))->forAccount($userId, $now);
    } catch (\Throwable $e) {
        error_log('Home: postback readiness could not be read: ' . get_class($e) . ': ' . $e->getMessage());
    }

    return $switchedAt !== null
        ? p202_postback_auth_switched_notice($switchedAt, $ready, $base)
        : p202_postback_auth_off_notice($requirement->mode, $ready, $base, $requirement->switchAhead());
}

/**
 * After the switch the 1.9.81 upgrade dated: '' unless some of the last
 * week's postbacks and pixels came without the token, which were refused.
 * Says what to do: give senders their URL, record a refused one from the
 * Inbound Log, or choose Not required again.
 *
 * @param array{requests: int, without_credentials: int, since: int, covers_since: int}|null $ready
 */
function p202_postback_auth_switched_notice(int $switchedAt, ?array $ready, string $base): string
{
    if ($ready === null || $ready['without_credentials'] === 0) {
        return '';
    }
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $window = $ready['covers_since'] > $ready['since']
        ? 'since ' . date('M j, g:i a', $ready['covers_since'])
        : 'in the last ' . PostbackAuthReadiness::WINDOW_DAYS . ' days';

    return '<div class="alert alert-warning p202-flash" role="status" id="postback-auth-switched">'
        . '<i class="bi bi-exclamation-triangle"></i><div class="p202-flash__body">'
        . '<strong>' . $e('Since ' . date('M j, Y', $switchedAt) . ' your postbacks and pixels need your postback token.')
        . '</strong> '
        . $e(number_format($ready['without_credentials']) . ' of the ' . number_format($ready['requests']) . ' that arrived '
            . $window . ' came without it and were refused, so no conversion was recorded for them. Give each sender its'
            . ' URL from Setup › Postback / Pixel; a refused one can still be recorded from the Inbound Log. Choosing'
            . ' Not required accepts them without the token again.')
        . ' <a href="' . $e($base . '202-account/api-integrations.php#postback-auth') . '">'
        . 'See who sent them in Account › API integrations</a>'
        . '</div></div>';
}

/**
 * The warning itself: '' unless $mode is off. $ready is
 * PostbackAuthReadiness::forAccount()'s answer, null when it could not be
 * read. "Safe to require" is said only as API integrations says it: every
 * request of the window was seen, and none came without the token.
 * $switchAt is when the token starts being required, if a date is set.
 *
 * @param array{requests: int, unread: int, without_credentials: int, since: int, covers_since: int}|null $ready
 */
function p202_postback_auth_off_notice(PostbackAuthMode $mode, ?array $ready, string $base, ?int $switchAt = null): string
{
    if ($mode !== PostbackAuthMode::OFF) {
        return '';
    }
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $days = PostbackAuthReadiness::WINDOW_DAYS;

    if ($ready === null) {
        $state = 'unknown';
        $count = 'How many postbacks and pixels of the last ' . $days . ' days arrived without it'
            . ' could not be counted just now.';
    } else {
        $window = $ready['covers_since'] > $ready['since']
            ? 'since ' . date('M j, g:i a', $ready['covers_since'])
            : 'in the last ' . $days . ' days';
        $requests = $ready['requests'];
        $without = $ready['without_credentials'];
        if ($requests === 0) {
            $state = 'unknown';
            $count = 'No postback or pixel has arrived ' . $window
                . ', so there is nothing yet to check requiring it against.';
        } elseif ($without > 0) {
            $state = 'no';
            $count = number_format($without) . ' of the ' . number_format($requests) . ' that arrived ' . $window
                . ' came without it and would be refused once it is required'
                . ($switchAt !== null ? '; give each sender its URL from Setup › Postback / Pixel before then.' : '.');
        } elseif ($ready['unread'] > 0) {
            $state = 'unknown';
            $count = 'None that arrived ' . $window . ' is known to have come without it, but for '
                . number_format($ready['unread']) . ' of ' . number_format($requests)
                . ' what they carried was not read.';
        } else {
            $state = 'yes';
            $count = ($requests === 1 ? 'The one that arrived ' : 'All ' . number_format($requests) . ' that arrived ')
                . $window . ' carried it or a signature, so it is safe to require.';
        }
    }

    $link = $state === 'no' ? 'See who sent them' : ($switchAt !== null ? 'Require it now' : 'Require the token');
    $switch = $switchAt === null ? '' : ' From ' . date('M j, Y', $switchAt) . ' they will need it: postbacks and'
        . ' pixels without it will be refused, and the Inbound Log will say why. To keep accepting them without it,'
        . ' choose Not required in Account › API integrations.';

    return '<div class="alert alert-warning p202-flash" role="status" id="postback-auth-off"'
        . ' data-postback-ready="' . $state . '"' . ($switchAt !== null ? ' data-postback-switch="' . (int) $switchAt . '"' : '') . '>'
        . '<i class="bi bi-exclamation-triangle"></i><div class="p202-flash__body">'
        . '<strong>Your postbacks and pixels are accepted without your postback token.</strong>'
        . $e($switch)
        . ' Anyone who guesses a click id can add conversions, which are then sent to your ad platforms. '
        . $e($count)
        . ' <a href="' . $e($base . '202-account/api-integrations.php#postback-auth') . '">'
        . $link . ' in Account › API integrations</a>'
        . '</div></div>';
}
