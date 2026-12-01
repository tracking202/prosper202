<?php

declare(strict_types=1);

namespace Prosper202\Click;

/**
 * The CPA a CPA click's conversion costs: the one its tracker had when the
 * click was recorded, which dl.php stores in the click's 202_cpa_trackers
 * row. A row written before 1.9.81 has none and falls back to the tracker's
 * current CPA, so a conversion after its tracker was deleted still carried
 * no cost there (documentation/invariants/schema.md, SCHEMA-27). Every
 * reader of a click's CPA selects this expression.
 */
final class ClickCpa
{
    private function __construct()
    {
    }

    /** $cpa is the 202_cpa_trackers alias, $tracker the 202_trackers one joined on it. */
    public static function sql(string $cpa, string $tracker): string
    {
        foreach ([$cpa, $tracker] as $alias) {
            if (preg_match('/^[0-9a-z_]+$/Di', $alias) !== 1) {
                throw new \InvalidArgumentException("Not a table alias: $alias");
            }
        }

        return "COALESCE($cpa.click_cpa, $tracker.click_cpa)";
    }
}
