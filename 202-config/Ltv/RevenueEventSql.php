<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

/** Shared ledger predicates for 202_revenue_events aliased as re. */
final class RevenueEventSql
{
    // A revival posts the remaining balance. Zero can mean fully refunded or
    // free. Only the former has a positive purchase in the original ledger.
    public const string PAYMENT = "(re.event_type IN ('purchase', 'renewal', 'one_time') AND (
        re.amount > 0 OR (re.amount = 0 AND re.source = 'conversion' AND re.event_type = 'purchase'
        AND re.idempotency_key LIKE 'reinstate:conv:%' AND EXISTS (
            SELECT 1 FROM 202_revenue_events original
            WHERE original.user_id = re.user_id AND original.customer_id = re.customer_id
              AND original.currency = re.currency
              AND original.event_type = 'purchase' AND original.amount > 0
              AND original.conv_id = SUBSTRING_INDEX(SUBSTRING(re.idempotency_key, 16), ':', 1)
        ))
    ))";

    // Match each original or restored posting to its own compensating entry.
    public const string NOT_VOIDED = "NOT EXISTS (
        SELECT 1 FROM 202_revenue_events v
        WHERE v.user_id = re.user_id AND v.idempotency_key = CASE
            WHEN re.conv_id IS NOT NULL THEN CONCAT('void:conv:', re.conv_id)
            WHEN re.idempotency_key LIKE 'reinstate:conv:%' THEN CONCAT('void:', SUBSTRING(re.idempotency_key, 11))
        END
    )";
}
