<?php

declare(strict_types=1);

namespace Prosper202\Update;

/**
 * The release feed's answer for the update banner, kept in the session so a
 * page does not ask the feed on every view. A kept answer makes the banner at
 * most KEEP_SECONDS late: the release it names is compared with this
 * install's version on every page, so an upgrade ends the notice at once.
 */
final class ReleaseFeed
{
    public const int KEEP_SECONDS = 900;

    /** A feed that gave no answer is asked again after this. */
    public const int KEEP_NO_ANSWER_SECONDS = 60;

    /**
     * The feed's body as it is kept; 'release' is null for no answer, or for
     * one that names no version: a kept list there would fail every check
     * until it was asked for again.
     *
     * @return array{at: int, release: array<string, mixed>|null}
     */
    public static function answer(string|false|null $body, int $now): array
    {
        $release = json_decode((string) $body, true);
        $named = is_array($release) && is_scalar($release['version'] ?? null);

        return ['at' => $now, 'release' => $named ? $release : null];
    }

    /**
     * $kept, a value from the session, while it still stands in for asking.
     *
     * @return array{at: int, release: array<string, mixed>|null}|null null: ask the feed
     */
    public static function fresh(mixed $kept, int $now): ?array
    {
        if (!is_array($kept) || !is_int($kept['at'] ?? null) || !array_key_exists('release', $kept)) {
            return null;
        }
        $release = $kept['release'];
        if ($release !== null && !is_array($release)) {
            return null;
        }
        $age = $now - $kept['at'];
        $keepFor = $release === null ? self::KEEP_NO_ANSWER_SECONDS : self::KEEP_SECONDS;

        return $age >= 0 && $age < $keepFor ? ['at' => $kept['at'], 'release' => $release] : null;
    }
}
