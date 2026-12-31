<?php

declare(strict_types=1);

namespace Api\V3\Support;

/**
 * A row of 202_mysql_errors as it may leave the install. Redacted when it was
 * recorded, and again here: rows from before 1.9.79 hold the statement as it
 * was sent, and a number (a click id, a user's) is no quoted value.
 */
final class RedactedError
{
    /** The server's own sentences that name a table, column or key and hold no value. */
    private const array NAMES_ONLY = [
        "/\\ADuplicate entry \\? for key '[\\w.]+'\\z/",
        "/\\ATable '[\\w-]+' doesn't exist\\z/",
        "/\\ATable '[\\w-]+' already exists\\z/",
        "/\\A(?:Column '\\w+' cannot be null|Field '\\w+' doesn't have a default value)\\z/",
        "/\\AData (?:too long|truncated) for column '\\w+' at row \\d+\\z/",
        "/\\ADuplicate (?:column|key) name '\\w+'\\z/",
    ];

    public static function statement(string $sql): string
    {
        $shape = mb_scrub(p202RedactedStatement($sql, 2000), 'UTF-8');
        $numbers = preg_replace('/(?<![\w`.])(?:0x[0-9a-f]+|\d+(?:\.\d+)?(?:e[+-]?\d+)?)(?![\w`])/i', '?', $shape);

        return $numbers ?? '(not shown: ' . preg_last_error_msg() . ')';
    }

    public static function message(string $text): string
    {
        $tag = preg_match('/ \[errno \d+\]\z/', $text, $m) === 1 ? $m[0] : '';
        $said = mb_scrub(substr($text, 0, strlen($text) - strlen($tag)), 'UTF-8');
        // `Table 'database.table'`: the database's name is often the hosting account's.
        $said = preg_replace("/\\A(Table ')[^'.\\/]+\\.([\\w-]+')/", '$1$2', $said) ?? '';
        foreach (self::NAMES_ONLY as $sentence) {
            if (preg_match($sentence, $said) === 1) {
                return $said . $tag;
            }
        }

        return p202FailedQueryMessage(str_starts_with($said, "Duplicate entry '") ? 1062 : 0, $said) . $tag;
    }
}
