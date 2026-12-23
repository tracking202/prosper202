<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Database\Connection;

/**
 * Whether a token is one of this install's, asked by every reader of a
 * returned subid (Prosper202\Click\ClickRef). The database is read only for a
 * value shaped as a token, once a process.
 */
final class ReferralIdentity
{
    /** @var (callable(): ?string)|null */
    private static $reader = null;
    private static ?string $id = null;

    /** Read the install's id through $reader instead (tests, or a caller without the DB singleton); null puts it back. */
    public static function readFrom(?callable $reader): void
    {
        self::$reader = $reader;
        self::$id = null;
    }

    /**
     * The click a token of this install names; null for a value that is not
     * a token, or is another install's, whose click ids are not ours.
     *
     * The commitment is not compared: the bare id is accepted wherever this
     * is, so a refusal would protect nothing and could lose a sale.
     *
     * @throws \RuntimeException when a token arrives and the install's id cannot be read
     */
    public static function clickIdOf(mixed $value): ?int
    {
        $token = ReferralToken::parse($value);

        return $token !== null && $token->referrerId === self::id() ? $token->clickId : null;
    }

    private static function id(): ?string
    {
        // None yet is not kept: a long-lived process sees the key once it is made.
        return self::$id ??= (self::$reader ?? self::fromDatabase(...))();
    }

    private static function fromDatabase(): ?string
    {
        $db = class_exists('DB', false) ? \DB::getInstance()->getConnection() : null;
        if (!$db instanceof \mysqli) {
            throw new \RuntimeException('No database to read this install\'s referrer id from');
        }

        return (new ReferralKeys(new Connection($db)))->referrerId();
    }
}
