<?php

declare(strict_types=1);

namespace Prosper202\Rotator;

/** One of a redirector rule's destinations, a 202_rotator_rules_redirects row. */
final class RuleDestination
{
    private function __construct()
    {
    }

    /**
     * Whether the row can take a click. One naming a campaign or landing page
     * that the joins, tied to the account, did not find (removed, or another
     * account's: CLAUDE.md #27) names nothing, and so does a row with no
     * destination at all.
     *
     * @param array<string, mixed> $row the row with its joins' aff_campaign_id and landing_page_id
     */
    public static function isUsable(array $row): bool
    {
        if (!empty($row['redirect_campaign'])) {
            return !empty($row['aff_campaign_id']);
        }
        if (!empty($row['redirect_lp'])) {
            return !empty($row['landing_page_id']);
        }

        return !empty($row['redirect_url'])
            || ($row['auto_monetizer'] ?? null) != null;
    }
}
