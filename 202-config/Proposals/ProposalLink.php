<?php

declare(strict_types=1);

namespace Prosper202\Proposals;

use Prosper202\Database\Connection;
use Prosper202\Security\SealedSecret;

/**
 * The link a notice carries to one proposed change. It names the change, the
 * user it was sent to and when it ends, signed with a key of this install's
 * own, and does one thing: the page of that signed-in user opens at that
 * change. It signs nobody in and approves nothing.
 *
 * read() says only yes or no: a link altered, ended or sent to someone else
 * all read as null, so the page cannot tell its reader which.
 */
final class ProposalLink
{
    public const PARAM = 'link';
    public const KEY_NAME = 'proposal_links';

    private const DOMAIN = 'p202-proposal-link-v1';
    private const SHAPE = '/^([0-9a-f]{24})\.([1-9][0-9]{0,9})\.([1-9][0-9]{0,10})\.([0-9a-f]{64})$/D';

    /** @throws \InvalidArgumentException for what is not a change of a user */
    public static function issue(string $changeId, int $userId, int $expiresAt, #[\SensitiveParameter] string $key): string
    {
        if (preg_match('/^chg_([0-9a-f]{24})$/D', $changeId, $m) !== 1 || $userId < 1 || $expiresAt < 1) {
            throw new \InvalidArgumentException('A proposal link names a change, a user and an end');
        }
        $claims = $m[1] . '.' . $userId . '.' . $expiresAt;

        return $claims . '.' . self::sign($claims, $key);
    }

    /** The change this link opens for this user now, or null. */
    public static function read(mixed $link, int $userId, int $now, #[\SensitiveParameter] string $key): ?string
    {
        if (!is_string($link) || preg_match(self::SHAPE, $link, $m) !== 1) {
            return null;
        }
        $signed = hash_equals(self::sign($m[1] . '.' . $m[2] . '.' . $m[3], $key), $m[4]);

        return $signed && (int) $m[2] === $userId && (int) $m[3] >= $now ? 'chg_' . $m[1] : null;
    }

    /** The key links are signed with, minted when there is none. */
    public static function key(Connection $conn): string
    {
        $key = SealedSecret::readKey($conn, self::KEY_NAME);
        if ($key === null) {
            SealedSecret::mintKey($conn, self::KEY_NAME);
            $key = SealedSecret::readKey($conn, self::KEY_NAME)
                ?? throw new \RuntimeException('The proposal link key was minted but cannot be read back');
        }

        return $key;
    }

    private static function sign(string $claims, #[\SensitiveParameter] string $key): string
    {
        if (strlen($key) !== 32) {
            throw new \InvalidArgumentException('The proposal link key is 32 bytes');
        }

        return hash_hmac('sha256', self::DOMAIN . '|' . $claims, $key);
    }
}
