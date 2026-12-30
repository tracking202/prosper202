<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

/** A customer owns an original order. Its click's carry-forward is never another order. */
final class OfferSaleSql
{
    public static function original(string $alias = 'cl'): string
    {
        if (!in_array($alias, ['cl', 'sale'], true)) {
            throw new \InvalidArgumentException('Unknown sale alias');
        }
        // An upgraded purchase stays attached to its original conversion.
        // Before the first managed write, a retained lead or a purchase
        // whose click has expired is evidence of ownership. Retention
        // preserves a recorded non-lead before removing its visit.
        // After a managed write, the exact baseline must still be live.
        return "($alias.deleted = 0 AND $alias.payable = 1 AND $alias.reverses_conv_id IS NULL
            AND $alias.source <> 'legacy_baseline' AND (
                ($alias.superseded_by IS NULL AND COALESCE($alias.superseded_reason, '') = '')
                OR ($alias.superseded_reason = 'pre_ledger' AND (
                    ($alias.superseded_by IS NULL AND (
                        EXISTS (
                            SELECT 1 FROM 202_clicks old_visit WHERE old_visit.user_id = $alias.user_id
                              AND old_visit.click_id = $alias.click_id AND old_visit.click_lead = 1
                        ) OR (NOT EXISTS (
                            SELECT 1 FROM 202_clicks any_visit WHERE any_visit.user_id = $alias.user_id
                              AND any_visit.click_id = $alias.click_id
                        ) AND EXISTS (
                            SELECT 1 FROM 202_revenue_events retained_purchase WHERE retained_purchase.user_id = $alias.user_id
                              AND retained_purchase.conv_id = $alias.conv_id AND retained_purchase.amount > 0
                              AND retained_purchase.event_type IN ('purchase','one_time','renewal')
                        ))
                    ) AND NOT EXISTS (
                        SELECT 1 FROM 202_conversion_logs managed WHERE managed.user_id = $alias.user_id
                          AND managed.click_id = $alias.click_id AND COALESCE(managed.superseded_reason, '') <> 'pre_ledger'
                    ))
                    OR EXISTS (
                        SELECT 1 FROM 202_conversion_logs carry WHERE carry.user_id = $alias.user_id
                          AND carry.click_id = $alias.click_id AND carry.conv_id = $alias.superseded_by
                          AND carry.source = 'legacy_baseline' AND carry.deleted = 0 AND carry.payable = 1
                          AND carry.reverses_conv_id IS NULL AND carry.superseded_by IS NULL
                          AND COALESCE(carry.superseded_reason, '') = ''
                    )
                ))
            ))";
    }
}
