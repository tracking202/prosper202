<?php

declare(strict_types=1);

namespace Prosper202\Setup;

use Prosper202\Click\PublicId;
use Prosper202\Database\Connection;

/**
 * A redirector's public id: the id offrtr.php and rtr.php find it by, in any
 * account. As with trackers (TrackerPublicId) nothing in the schema keeps
 * them apart and rows already sharing one are left as they are, so a write
 * checks and stores an id under PublicIdLock::ROTATOR. The column is a
 * signed int.
 */
final class RotatorPublicId
{
    public const int MAX = PublicId::SIGNED_INT_MAX;
    /** The API's range for an id it draws. */
    public const int MIN_GENERATED = 100_000;
    public const int MAX_GENERATED = 9_999_999;

    private const int ATTEMPTS = 20;

    /**
     * Whether a redirector other than $exceptRotatorId holds $publicId. A
     * locking read on the primary (TrackerPublicId::isTaken() says why); a
     * failed query throws.
     */
    public static function isTaken(\mysqli $db, int $publicId, ?int $exceptRotatorId = null): bool
    {
        $conn = new Connection($db);
        $stmt = $conn->prepareWrite('SELECT 1 FROM 202_rotators WHERE public_id = ? AND id <> ? LIMIT 1 LOCK IN SHARE MODE');
        $conn->bind($stmt, 'ii', [$publicId, $exceptRotatorId ?? 0]);

        return $conn->fetchOne($stmt) !== null;
    }

    /**
     * A free id in the API's range.
     *
     * @param ?callable(int, int): int $random random_int's shape, for tests
     */
    public static function generate(\mysqli $db, ?callable $random = null): int
    {
        $random ??= random_int(...);
        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            $id = $random(self::MIN_GENERATED, self::MAX_GENERATED);
            if (!self::isTaken($db, $id)) {
                return $id;
            }
        }

        throw new \RuntimeException('No free redirector public id after ' . self::ATTEMPTS . ' draws');
    }

    /**
     * A free id in the Redirectors page's shape (PublicId::forRow(): a
     * digit, the redirector's id, a digit, inside the column). When no draw
     * is free, or no leading digit fits, it falls back to generate().
     *
     * @param ?callable(int, int): int $random random_int's shape for generate(), for tests
     */
    public static function forPage(\mysqli $db, int $rotatorId, ?callable $random = null): int
    {
        try {
            for ($i = 0; $i < self::ATTEMPTS; $i++) {
                $id = PublicId::forRow($rotatorId, PublicId::SIGNED_INT_MAX);
                if (!self::isTaken($db, $id, $rotatorId)) {
                    return $id;
                }
            }
        } catch (\RangeException) {
            // No leading digit fits: an id from the API's range.
        }

        return self::generate($db, $random);
    }
}
