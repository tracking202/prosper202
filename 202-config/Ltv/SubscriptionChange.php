<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

/**
 * What a subscription.changed webhook says, whoever made the change: the
 * API's writes and the hourly sweep both build it here. The statuses are the
 * ones the write read under its lock and wrote, not a read made afterwards,
 * which would answer with a later change's.
 */
final class SubscriptionChange
{
    /**
     * @param string $action upsert, renewal, cancel or refund
     * @param string|null $previousStatus null for a subscription the change created
     * @return array{subscription_id: int, customer_id: int, action: string, status: string, previous_status: ?string}
     */
    public static function body(
        int $subscriptionId,
        int $customerId,
        string $action,
        string $status,
        ?string $previousStatus
    ): array {
        return [
            'subscription_id' => $subscriptionId, 'customer_id' => $customerId, 'action' => $action,
            'status' => $status, 'previous_status' => $previousStatus,
        ];
    }
}
