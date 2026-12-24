<?php

declare(strict_types=1);

use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthReadiness;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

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
    if ($switchedAt !== null) {
        // Only what the switch refused: none of the window before it was.
        $since = max($switchedAt, $now - PostbackAuthReadiness::WINDOW_DAYS * 86400);
        try {
            $stmt = $conn->prepareRead('SELECT COUNT(*) AS refused FROM ' . TableRegistry::INBOUND_LOG
                . " WHERE user_id = ? AND outcome = 'unauthenticated' AND postback_id IS NULL AND received_at >= ?");
            $conn->bind($stmt, 'ii', [$userId, $since]);
            $refused = (int) ($conn->fetchOne($stmt)['refused'] ?? 0);
        } catch (\Throwable $e) {
            error_log('Home: refused postbacks could not be counted: ' . get_class($e) . ': ' . $e->getMessage());

            return '';
        }

        return p202_postback_auth_switched_notice($switchedAt, $refused, $since, $base);
    }
    $ready = null;
    try {
        $ready = (new PostbackAuthReadiness($conn))->forAccount($userId, $now);
    } catch (\Throwable $e) {
        error_log('Home: postback readiness could not be read: ' . get_class($e) . ': ' . $e->getMessage());
    }

    return p202_postback_auth_off_notice($requirement->mode, $ready, $base, $requirement->switchAhead(), $requirement->switchHeld($now));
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

/**
 * After the switch the 1.9.81 upgrade dated: '' unless the Inbound Log has
 * postbacks or pixels refused as unauthenticated since $since (the switch,
 * or a week ago if later). Says what to do: give senders their URL, record
 * a refused one from the Inbound Log, or choose Not required again.
 */
function p202_postback_auth_switched_notice(int $switchedAt, int $refused, int $since, string $base): string
{
    if ($refused <= 0) {
        return '';
    }
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

    return '<div class="alert alert-warning p202-flash" role="status" id="postback-auth-switched">'
        . '<i class="bi bi-exclamation-triangle"></i><div class="p202-flash__body">'
        . '<strong>' . $e('Since ' . date('M j, Y', $switchedAt) . ' your postbacks and pixels need your postback token.')
        . '</strong> '
        . $e(number_format($refused) . ($refused === 1 ? ' postback or pixel' : ' postbacks and pixels') . ' since '
            . date('M j, g:i a', $since) . ' came without it and ' . ($refused === 1 ? 'was' : 'were')
            . ' refused, so no conversion was recorded for ' . ($refused === 1 ? 'it' : 'them') . '. Give each sender its'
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
 * $switchAt is when the token is due, if a date is set; $held says the date
 * has passed and the switch waits for senders to carry the token.
 *
 * @param array{requests: int, unread: int, without_credentials: int, since: int, covers_since: int, safe_to_require_token: bool|null}|null $ready
 */
function p202_postback_auth_off_notice(PostbackAuthMode $mode, ?array $ready, string $base, ?int $switchAt = null, bool $held = false): string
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
                . ($switchAt !== null ? '; give each sender its URL from Setup › Postback / Pixel' . ($held ? '.' : ' before then.') : '.');
        } elseif ($ready['unread'] > 0) {
            $state = 'unknown';
            $count = 'None that arrived ' . $window . ' is known to have come without it, but for '
                . number_format($ready['unread']) . ' of ' . number_format($requests)
                . ' what they carried was not read.';
        } elseif ($ready['safe_to_require_token'] !== true) {
            $state = 'unknown';
            $count = 'The Inbound Log cannot confirm what every sender carried in the last ' . $days . ' days.';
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
    if ($held && $switchAt !== null) {
        $switch = ' Requiring it was due on ' . date('M j, Y', $switchAt) . ' and is on hold, because some of your'
            . ' senders may still post without it: requiring it now could refuse their conversions. It will be required'
            . ' once the Inbound Log covers ' . PostbackAuthStore::HOLD_WINDOW_DAYS . ' full days and confirms every'
            . ' postback and pixel carried a valid token or signature. To keep accepting them without the token,'
            . ' choose Not required in Account › API integrations.';
        if ($ready !== null && $ready['without_credentials'] === 0 && $ready['covers_since'] > $ready['since']) {
            $switch = ' Requiring it was due on ' . date('M j, Y', $switchAt) . ' and is on hold, because your'
                . ' Inbound Log keeps only your newest requests, which reach back to ' . date('M j', $ready['covers_since'])
                . ': too short to show that no sender still posts without it, so it will not be required by itself.'
                . ' Require it yourself once every sender carries it, or choose Not required in Account › API integrations.';
        }
    }

    return '<div class="alert alert-warning p202-flash" role="status" id="postback-auth-off"'
        . ' data-postback-ready="' . $state . '"' . ($switchAt !== null ? ' data-postback-switch="' . (int) $switchAt . '"' : '')
        . ($held ? ' data-postback-switch-held="1"' : '') . '>'
        . '<i class="bi bi-exclamation-triangle"></i><div class="p202-flash__body">'
        . '<strong>Your postbacks and pixels are accepted without your postback token.</strong>'
        . $e($switch)
        . ' Anyone who guesses a click id can add conversions, which are then sent to your ad platforms. '
        . $e($count)
        . ' <a href="' . $e($base . '202-account/api-integrations.php#postback-auth') . '">'
        . $link . ' in Account › API integrations</a>'
        . '</div></div>';
}
