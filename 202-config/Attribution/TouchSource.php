<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

/**
 * One traffic source (a 202_ppc_networks row) or traffic source account (a
 * 202_ppc_accounts row) an attribution read is narrowed to.
 */
final class TouchSource
{
    public function __construct(public readonly ?int $networkId = null, public readonly ?int $accountId = null)
    {
        if ($networkId === null && $accountId === null) {
            throw new \InvalidArgumentException('a touch source names a traffic source or one of its accounts');
        }
        if (($networkId ?? 1) < 1 || ($accountId ?? 1) < 1) {
            throw new \InvalidArgumentException('a touch source id is a positive number');
        }
    }

    /**
     * The condition that the 202_clicks row $clicks came through the source.
     * The source's accounts are $userId's own: a click names its account by
     * id, and an id of another user's account is not in the source.
     */
    public function sql(string $clicks, int $userId): string
    {
        $own = "SELECT ts.ppc_account_id FROM 202_ppc_accounts ts WHERE ts.user_id = $userId"
            . ($this->accountId !== null ? " AND ts.ppc_account_id = {$this->accountId}" : '')
            . ($this->networkId !== null ? " AND ts.ppc_network_id = {$this->networkId}" : '');

        return "$clicks.ppc_account_id IN ($own)";
    }
}
