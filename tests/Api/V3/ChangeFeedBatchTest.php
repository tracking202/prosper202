<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Exception\DatabaseException;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchDir;

/**
 * Changes recorded together (ServerStateStore::recordChanges()) are the same
 * feed as the same changes recorded one by one: their order, their sequence,
 * what the retention drops. And a batch is written whole or not at all, which
 * is what lets bulk-upsert record them one by one after a batch that threw.
 */
final class ChangeFeedBatchTest extends TestCase
{
    private const RETENTION = 5000;

    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        array_map(ScratchDir::remove(...), $this->dirs);
    }

    private function store(): ServerStateStore
    {
        $this->dirs[] = $dir = sys_get_temp_dir() . '/p202-feed-batch-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);

        return new ServerStateStore($dir);
    }

    /** @return list<array<string, mixed>> the feed without the times its records were written at */
    private static function feed(ServerStateStore $store): array
    {
        return array_map(
            static fn (array $item): array => array_diff_key($item, ['changed_at' => 1, 'changed_at_epoch' => 1]),
            $store->listChanges('campaigns', null, 2 * self::RETENTION, 60)['data']
        );
    }

    /** @return list<array{string, array<string, mixed>}> */
    private static function changes(int $from, int $to): array
    {
        return array_map(
            static fn (int $id): array => [
                $id % 3 === 0 ? 'update' : 'create',
                ['aff_campaign_id' => $id, 'aff_campaign_payout' => $id / 4],
            ],
            range($from, $to)
        );
    }

    public function testABatchIsTheSameFeedAsOneByOne(): void
    {
        [$together, $oneByOne] = [$this->store(), $this->store()];
        foreach ([$together, $oneByOne] as $store) {
            $store->recordChanges('campaigns', self::changes(1, self::RETENTION - 2), 9);
        }

        $batch = [...self::changes(5001, 5004), ['delete', ['aff_campaign_id' => 5001]]];
        $together->recordChanges('campaigns', $batch, 7);
        foreach ($batch as [$operation, $record]) {
            $oneByOne->recordChange('campaigns', $operation, $record, 7);
        }

        $feed = self::feed($together);
        self::assertSame(self::feed($oneByOne), $feed);
        self::assertCount(self::RETENTION, $feed);
        self::assertSame(range(4, self::RETENTION + 3), array_column($feed, 'seq'), 'the oldest three are gone');
        $last = $feed[self::RETENTION - 1];
        self::assertSame(['delete', 7], [$last['operation'], $last['actor_user_id']]);
        self::assertSame(['aff_campaign_id' => 5001], $last['record']);
    }

    public function testABatchHoldingARecordThatCannotBeStoredWritesNoneOfIt(): void
    {
        $store = $this->store();
        $store->recordChange('campaigns', 'create', ['aff_campaign_id' => 1], 9);
        $before = self::feed($store);
        try {
            $store->recordChanges('campaigns', [
                ['create', ['aff_campaign_id' => 2]],
                ['create', ['aff_campaign_name' => "caf\xE9"]],
            ], 9);
            self::fail('a record that is not UTF-8 was stored');
        } catch (DatabaseException) {
        }
        self::assertSame($before, self::feed($store));

        $store->recordChange('campaigns', 'create', ['aff_campaign_id' => 2], 9);
        self::assertSame([1, 2], array_column(self::feed($store), 'seq'), 'and no number was taken by it');
    }

    public function testNoChangesWriteNothing(): void
    {
        $store = $this->store();
        $store->recordChanges('campaigns', [], 9);
        self::assertFileDoesNotExist(end($this->dirs) . '/changes/campaigns.json');
        self::assertSame([], self::feed($store));
    }
}
