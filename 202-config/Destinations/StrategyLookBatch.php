<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Destinations\OpenAiStrategy\Qualifier;

/**
 * What a batch of strategy looks read once: the conversions' rows, their
 * clicks' traffic source account and oppref (all a look's scope reads), the
 * account's privacy setting, one Qualifier with their ledger facts
 * prefetched, and what the event id checks read of the clicks' earlier
 * conversions. Lives for one read; a send reads everything fresh.
 */
final class StrategyLookBatch
{
    /**
     * @param array<int, array<string, mixed>> $rows conversion rows by conv_id, as prepare() selects them
     * @param array<int, array{ppc_account_id: int, tokens: array{oppref: string}}|null> $clicks by click_id; null for
     *        a click whose first visit is not the account's (as TrafficSourcePixels::clickTokens() answers)
     * @param array<int, array<int, array{conv_id: int, transaction_id: ?string, source: string}>> $replaced by click_id, then
     *        the replacing conv_id: the first conversion it replaced
     * @param array<int, list<array<string, mixed>>> $sent by click_id: its conversions sent to the destination, by conv_id
     */
    public function __construct(
        public readonly array $rows,
        public readonly array $clicks,
        public readonly string $privacy,
        public readonly Qualifier $qualifier,
        public readonly array $replaced,
        public readonly array $sent,
    ) {
    }
}
