<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackAuth;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * What an account is told about its postback token: that its postbacks and
 * pixels are accepted without it (mode off, which the 1.9.80 upgrade gives
 * every existing account), with the date it starts being required when one
 * is set; or, once that date has passed, what the switch refused in the last
 * week. Home shows it (functions-postback-auth-ui.php) and GET
 * /dashboard/attention lists it. Plain text; the page escapes it.
 */
final class PostbackAuthNotice
{
    public const OFF = 'postback_token_off';
    public const SWITCHED = 'postback_token_switched';
    public const PAGE = '202-account/api-integrations.php#postback-auth';

    /**
     * @param self::OFF|self::SWITCHED $kind
     * @param int $incident the switch's date the notice is about, 0 for none
     * @param string $ready off only: yes, no or unknown, whether requiring the token is safe
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $title,
        public readonly string $text,
        public readonly string $linkLabel,
        public readonly int $incident,
        public readonly string $ready = '',
        public readonly ?int $switchAt = null,
        public readonly bool $held = false,
    ) {
    }

    /**
     * The account's notice, or null when there is nothing to tell. A mode or
     * a count of refusals that cannot be read throws, naming which: an
     * unreadable mode is not off. A mode read as off whose readiness cannot
     * be read still answers, without the counts, and is logged under $logAs.
     */
    public static function read(Connection $conn, int $userId, int $now, \DateTimeZone $zone, string $logAs): ?self
    {
        try {
            $requirement = (new PostbackAuthStore($conn))->requirement($userId, $now);
        } catch (\Throwable $e) {
            throw self::unread('the postback authentication mode could not be read', $e);
        }
        $switchedAt = $requirement->switchedAt();
        if ($switchedAt !== null) {
            // Only what the switch refused: none of the window before it was.
            $since = max($switchedAt, $now - PostbackAuthReadiness::WINDOW_DAYS * 86400);
            try {
                $stmt = $conn->prepareRead('SELECT COUNT(*) AS refused FROM ' . TableRegistry::INBOUND_LOG
                    . " WHERE user_id = ? AND outcome = 'unauthenticated' AND postback_id IS NULL AND received_at >= ?");
                $conn->bind($stmt, 'ii', [$userId, $since]);
                $refused = (int) ($conn->fetchOne($stmt)['refused'] ?? 0);
            } catch (\Throwable $e) {
                throw self::unread('refused postbacks could not be counted', $e);
            }

            return self::switched($switchedAt, $refused, $since, $zone);
        }
        if ($requirement->mode !== PostbackAuthMode::OFF) {
            return null;
        }
        $ready = null;
        try {
            $ready = (new PostbackAuthReadiness($conn))->forAccount($userId, $now);
        } catch (\Throwable $e) {
            error_log($logAs . ': postback readiness could not be read: ' . get_class($e) . ': ' . $e->getMessage());
        }

        return self::off($requirement->mode, $ready, $zone, $requirement->switchAhead(), $requirement->switchHeld($now));
    }

    /**
     * After the switch the 1.9.81 upgrade dated: null unless the Inbound Log
     * has postbacks or pixels refused as unauthenticated since $since (the
     * switch, or a week ago if later). Says what to do: give senders their
     * URL, record a refused one from the Inbound Log, or choose Not required
     * again.
     */
    public static function switched(int $switchedAt, int $refused, int $since, \DateTimeZone $zone): ?self
    {
        if ($refused <= 0) {
            return null;
        }

        return new self(
            self::SWITCHED,
            'Since ' . self::at('M j, Y', $switchedAt, $zone) . ' your postbacks and pixels need your postback token.',
            number_format($refused) . ($refused === 1 ? ' postback or pixel' : ' postbacks and pixels') . ' since '
                . self::at('M j, g:i a', $since, $zone) . ' came without it and ' . ($refused === 1 ? 'was' : 'were')
                . ' refused, so no conversion was recorded for ' . ($refused === 1 ? 'it' : 'them') . '. Give each sender its'
                . ' URL from Setup › Postback / Pixel; a refused one can still be recorded from the Inbound Log. Choosing'
                . ' Not required accepts them without the token again.',
            'See who sent them in Account › API integrations',
            $switchedAt
        );
    }

    /**
     * Null unless $mode is off. $ready is PostbackAuthReadiness::forAccount()'s
     * answer, null when it could not be read. "Safe to require" is said only
     * as API integrations says it: every request of the window was seen, and
     * none came without the token. $switchAt is when the token is due, if a
     * date is set; $held says the date has passed and the switch waits for
     * senders to carry the token.
     *
     * @param array{requests: int, unread: int, without_credentials: int, since: int, covers_since: int, safe_to_require_token: bool|null}|null $ready
     */
    public static function off(PostbackAuthMode $mode, ?array $ready, \DateTimeZone $zone, ?int $switchAt = null, bool $held = false): ?self
    {
        if ($mode !== PostbackAuthMode::OFF) {
            return null;
        }
        $days = PostbackAuthReadiness::WINDOW_DAYS;

        if ($ready === null) {
            $state = 'unknown';
            $count = 'How many postbacks and pixels of the last ' . $days . ' days arrived without it'
                . ' could not be counted just now.';
        } else {
            $window = $ready['covers_since'] > $ready['since']
                ? 'since ' . self::at('M j, g:i a', $ready['covers_since'], $zone)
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

        $switch = $switchAt === null ? '' : 'From ' . self::at('M j, Y', $switchAt, $zone) . ' they will need it: postbacks and'
            . ' pixels without it will be refused, and the Inbound Log will say why. To keep accepting them without it,'
            . ' choose Not required in Account › API integrations. ';
        if ($held && $switchAt !== null) {
            $switch = 'Requiring it was due on ' . self::at('M j, Y', $switchAt, $zone) . ' and is on hold, because some of your'
                . ' senders may still post without it: requiring it now could refuse their conversions. It will be required'
                . ' once the Inbound Log covers ' . PostbackAuthStore::HOLD_WINDOW_DAYS . ' full days and confirms every'
                . ' postback and pixel carried a valid token or signature. To keep accepting them without the token,'
                . ' choose Not required in Account › API integrations. ';
            if ($ready !== null && $ready['without_credentials'] === 0 && $ready['covers_since'] > $ready['since']) {
                $switch = 'Requiring it was due on ' . self::at('M j, Y', $switchAt, $zone) . ' and is on hold, because your'
                    . ' Inbound Log keeps only your newest requests, which reach back to ' . self::at('M j', $ready['covers_since'], $zone)
                    . ': too short to show that no sender still posts without it, so it will not be required by itself.'
                    . ' Require it yourself once every sender carries it, or choose Not required in Account › API integrations. ';
            }
        }

        return new self(
            self::OFF,
            'Your postbacks and pixels are accepted without your postback token.',
            $switch . 'Anyone who guesses a click id can add conversions, which are then sent to your ad platforms. ' . $count,
            ($state === 'no' ? 'See who sent them' : ($switchAt !== null ? 'Require it now' : 'Require the token'))
                . ' in Account › API integrations',
            $switchAt ?? 0,
            $state,
            $switchAt,
            $held
        );
    }

    private static function at(string $format, int $time, \DateTimeZone $zone): string
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone($zone)->format($format);
    }

    private static function unread(string $what, \Throwable $e): \RuntimeException
    {
        return new \RuntimeException($what . ': ' . get_class($e) . ': ' . $e->getMessage(), 0, $e);
    }
}
