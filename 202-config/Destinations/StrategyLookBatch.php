<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Destinations\OpenAiStrategy\Qualifier;

/**
 * What a batch of strategy looks read once: the conversions' rows, their
 * clicks' traffic source account and oppref (all a look's scope reads), the
 * account's privacy setting and one Qualifier with their ledger facts
 * prefetched. Lives for one read; a send reads everything fresh.
 */
final class StrategyLookBatch
{
    /**
     * @param array<int, array<string, mixed>> $rows conversion rows by conv_id, as prepare() selects them
     * @param array<int, array{ppc_account_id: int, tokens: array{oppref: string}}|null> $clicks by click_id; null for
     *        a click whose first visit is not the account's (as TrafficSourcePixels::clickTokens() answers)
     */
    public function __construct(
        public readonly array $rows,
        public readonly array $clicks,
        public readonly string $privacy,
        public readonly Qualifier $qualifier,
    ) {
    }
}
