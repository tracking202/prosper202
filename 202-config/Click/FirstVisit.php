<?php

declare(strict_types=1);

namespace Prosper202\Click;

use InvalidArgumentException;

/**
 * A redirector re-click keeps the traffic source and cost of the click's
 * first visit (the source the visitor came from), and takes its campaign,
 * offer and payout from the latest (LatestVisit). Visits written before that
 * rule carry the redirector link's own source and cost on the later rows, so
 * whatever reads a click's source reads the first visit's row.
 *
 * Two rows in the first visit's second (written before 1.9.79, when a
 * re-click in that second added a row rather than rewriting the visit's)
 * are read in whatever order the database gives: the table has no
 * per-visit key to tell them apart.
 */
final class FirstVisit
{
    /**
     * The original traffic source of a conversion row (alias cl).
     * Like of(), pick the earliest visit before deciding whether its
     * account can supply the source. A later re-click cannot replace it.
     */
    public static function sourceForConversion(): string
    {
        return '(SELECT pa.ppc_account_id FROM 202_clicks c
            LEFT JOIN 202_ppc_accounts pa ON pa.user_id = c.user_id AND pa.user_id = cl.user_id
                AND pa.ppc_account_id = c.ppc_account_id
            WHERE c.click_id = cl.click_id ORDER BY c.click_time ASC LIMIT 1)';
    }

    /**
     * A derived table holding one click's first 202_clicks row, to stand
     * where the statement read `202_clicks`: $clickId is `?` (bound) or the
     * click id as digits.
     */
    public static function of(string $clickId): string
    {
        if ($clickId !== '?' && preg_match('/\A[1-9][0-9]{0,19}\z/', $clickId) !== 1) {
            throw new InvalidArgumentException('A click id is ? or its digits');
        }

        return '(SELECT fv.* FROM 202_clicks AS fv'
            . " WHERE fv.click_id = {$clickId} ORDER BY fv.click_time ASC LIMIT 1)";
    }
    /**
     * of() for $count clicks of one account, as one derived table: each click's
     * first visit, its earliest row. Its placeholders are the account, the
     * $count click ids, then the account again. A click with two rows in its
     * first second has both, as of() would take either.
     */
    public static function ofMany(int $count): string
    {
        if ($count < 1 || $count > 1000) {
            throw new InvalidArgumentException('ofMany() reads 1 to 1000 clicks at a time');
        }
        $in = implode(',', array_fill(0, $count, '?'));

        // Grouped by account, so the join is tied to it; a click's visits are one account's (a re-click of another is refused).
        return '(SELECT fv.* FROM 202_clicks AS fv JOIN (SELECT click_id, user_id, MIN(click_time) AS first_time FROM 202_clicks'
            . " WHERE user_id = ? AND click_id IN ($in) GROUP BY click_id, user_id) AS fm"
            . ' ON fm.click_id = fv.click_id AND fm.user_id = fv.user_id AND fv.click_time = fm.first_time WHERE fv.user_id = ?)';
    }
}
