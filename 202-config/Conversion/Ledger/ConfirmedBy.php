<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

use Prosper202\Conversion\PostbackAuth\PostbackAuthGate;
use Prosper202\Database\Connection;

/**
 * What proved a conversion's report, kept on its row when it is accepted
 * (202_conversion_logs.confirmed_by; a goal event's is
 * 202_goal_events.confirmed_by, which the rows its outcomes write carry).
 * Only what the request proved counts: a browser pixel's token is in the
 * page it is loaded from, so a pixel proves nothing whatever it carries.
 *
 * A later authenticated report of the same conversion raises it from ''
 * or `none`, as the operator does by calling the sale real; nothing lowers
 * it. BotHold is the reader: a conversion nothing confirms, on a click
 * with a bot or fraud verdict, is not sent to an ad platform.
 */
enum ConfirmedBy: string
{
    /** Recorded before 1.9.82, or its credentials could not be read then. */
    case NOT_RECORDED = '';
    /** A pixel, a page's script, an app on a visitor's device, or a postback with no valid credential. */
    case NOTHING = 'none';
    /** A server postback carrying the account's postback token. */
    case TOKEN = 'token';
    /** A server postback signed with the account's secret. */
    case SIGNATURE = 'signature';
    /** A payment platform's notification its own signature or key verified. */
    case PROVIDER = 'provider';
    /** The account itself: an API key, or a list or file uploaded. */
    case ACCOUNT = 'account';
    /** The operator said this sale is real, or recorded it from the inbound log. */
    case OPERATOR = 'operator';

    public const COLUMN = 'confirmed_by';

    public function authenticated(): bool
    {
        return match ($this) {
            self::NOT_RECORDED, self::NOTHING => false,
            self::TOKEN, self::SIGNATURE, self::PROVIDER, self::ACCOUNT, self::OPERATOR => true,
        };
    }

    /** @return list<self> the ones that confirm a conversion */
    public static function confirming(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $by): bool => $by->authenticated()));
    }

    /**
     * What a writer was handed: absent is "not recorded", which confirms
     * nothing; anything but a case is refused (CLAUDE.md #4).
     *
     * @param array<string, mixed> $data
     */
    public static function fromData(array $data): self
    {
        $value = $data[self::COLUMN] ?? self::NOT_RECORDED;
        if (!$value instanceof self) {
            throw new \InvalidArgumentException(self::COLUMN . ' must be a ConfirmedBy');
        }

        return $value;
    }

    /** A stored value; one nothing writes confirms nothing (CLAUDE.md #11). */
    public static function fromStored(mixed $stored): self
    {
        return is_string($stored) ? self::tryFrom($stored) ?? self::NOT_RECORDED : self::NOT_RECORDED;
    }

    /** What a server postback presented, in PostbackAuthGate::presented()'s words. */
    public static function ofPostback(string $presented): self
    {
        return match ($presented) {
            'token' => self::TOKEN,
            'signed' => self::SIGNATURE,
            'none', 'invalid' => self::NOTHING,
            default => self::NOT_RECORDED,
        };
    }

    /**
     * What the gpb.php or pb.php request with this query proves for the
     * account, whatever its postback authentication mode. Credentials that
     * cannot be read confirm nothing: the postback is recorded all the same.
     */
    public static function ofPostbackRequest(Connection $conn, int $userId, string $endpoint, string $query, int $now): self
    {
        if ($userId <= 0) {
            return self::NOTHING;
        }
        try {
            return self::ofPostback(PostbackAuthGate::forConnection($conn)->presented($userId, $endpoint, $query, $now));
        } catch (\Throwable $e) {
            error_log($endpoint . ': what the postback for account ' . $userId . ' presented could not be read, so its conversion'
                . ' is recorded as not confirmed: ' . $e->getMessage());

            return self::NOT_RECORDED;
        }
    }

    /** Whether the 1.9.82 upgrade has added the column to the ledger. */
    public static function columnPresent(Connection $conn): bool
    {
        return self::probe($conn, 'SELECT confirmed_by FROM 202_conversion_logs LIMIT 0');
    }

    /** Whether it has added it to the goal events. */
    public static function goalEventsColumnPresent(Connection $conn): bool
    {
        return self::probe($conn, 'SELECT confirmed_by FROM 202_goal_events LIMIT 0');
    }

    private static function probe(Connection $conn, string $sql): bool
    {
        /** @var \WeakMap<\mysqli, array<string, true>>|null $present handles seen to have the column, by statement */
        static $present = null;
        $present ??= new \WeakMap();
        $handle = $conn->writeConnection();
        if (isset($present[$handle][$sql])) {
            return true;
        }
        try {
            $stmt = $conn->prepareWrite($sql);
        } catch (\RuntimeException $e) {
            for ($current = $e; $current !== null; $current = $current->getPrevious()) {
                if (Connection::isMysqlError($current, 1054, '') && str_contains($current->getMessage(), "'" . self::COLUMN . "'")) {
                    return false;
                }
            }
            throw $e;
        }
        $stmt->close();
        $present[$handle] = [$sql => true] + ($present[$handle] ?? []);

        return true;
    }
}
