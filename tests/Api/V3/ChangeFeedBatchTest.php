<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Exception\DatabaseException;
use Api\V3\RequestContext;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchDir;

/**
 * Changes recorded together (ServerStateStore::recordChanges()) are the same
 * feed as the same changes recorded one by one: their order, their sequence,
 * what the retention drops. And a batch is written whole or not at all, which
 * is what lets bulk-upsert record them one by one after a batch that threw.
 *
 * The feed is kept in two files, the newest records in the one a change
 * rewrites, and reads as the one list it was.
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

    public function testTheFeedReadsAsOneListWhicheverFileHoldsARecord(): void
    {
        mt_srand(202);
        $store = $this->store();
        $list = [];
        while (count($list) < self::RETENTION + 700) {
            $batch = self::changes(count($list) + 1, count($list) + mt_rand(1, 260));
            foreach ($batch as $i => [$operation, $record]) {
                $batch[$i][0] = $operation = mt_rand(1, 40) === 1 ? 'delete' : $operation;
                $list[] = [count($list) + 1, $operation, $record['aff_campaign_id']];
            }
            $store->recordChanges('campaigns', $batch, 9);

            $kept = array_slice($list, -self::RETENTION);
            $cursor = null;
            $from = 1;
            foreach ([mt_rand(1, 400), mt_rand(1, 6000), 50] as $limit) {
                $deletes = mt_rand(1, 3) === 1;
                $answer = $store->listChanges('campaigns', $cursor, $limit, 60, null, $deletes ? 0 : null);
                $expected = array_values(array_filter(
                    $kept,
                    static fn (array $c): bool => $c[0] >= $from && (!$deletes || $c[1] === 'delete')
                ));
                self::assertSame(array_slice($expected, 0, $limit), array_map(
                    static fn (array $c): array => [$c['seq'], $c['operation'], $c['record']['aff_campaign_id']],
                    $answer['data']
                ));
                self::assertSame(count($expected) > $limit, $answer['cursor'] !== null);
                if ($answer['cursor'] === null) {
                    break;
                }
                $cursor = $answer['cursor'];
                $from = $expected[$limit - 1][0] + 1;
            }
        }
    }

    public function testAChangeOfAFullFeedRewritesItsRecentRecordsOnly(): void
    {
        $store = $this->store();
        $store->recordChanges('campaigns', self::changes(1, self::RETENTION), 9);
        $older = end($this->dirs) . '/changes/campaigns.older.json';
        $held = [fileinode($older), sha1_file($older)];

        $store->recordChange('campaigns', 'update', ['aff_campaign_id' => 1], 9);

        clearstatcache();
        self::assertSame($held, [fileinode($older), sha1_file($older)], 'the file of the older records was written');
        $recent = json_decode((string) file_get_contents(end($this->dirs) . '/changes/campaigns.json'), true);
        self::assertLessThanOrEqual(200, count($recent['items']));
        self::assertSame(range(2, self::RETENTION + 1), array_column(self::feed($store), 'seq'));
    }

    public function testAFeedKeptInOneFileIsReadAndContinued(): void
    {
        $store = $this->store();
        $items = array_map(static fn (int $seq): array => [
            'seq' => $seq,
            'entity' => 'campaigns',
            'operation' => 'create',
            'changed_at' => gmdate('c'),
            'changed_at_epoch' => time(),
            'actor_user_id' => 9,
            'natural_key_digest' => '',
            'record' => ['aff_campaign_id' => $seq],
        ], range(11, self::RETENTION + 10));
        file_put_contents(
            end($this->dirs) . '/changes/campaigns.json',
            json_encode(['next_seq' => self::RETENTION + 11, 'items' => $items])
        );
        self::assertSame(range(11, self::RETENTION + 10), array_column(self::feed($store), 'seq'));

        $store->recordChange('campaigns', 'create', ['aff_campaign_id' => 1], 9);

        self::assertSame(range(12, self::RETENTION + 11), array_column(self::feed($store), 'seq'));
    }

    /** Key activity counts what the older file holds, and says so when that cannot be read. */
    public function testWhatAKeyChangedIsReadFromBothFiles(): void
    {
        $store = $this->store();
        try {
            RequestContext::setApiKeyRef('key-a');
            $store->recordChanges('campaigns', self::changes(1, 120), 9);
            RequestContext::setApiKeyRef('key-b');
            foreach (range(121, 221) as $id) {
                $store->recordChange('campaigns', 'create', ['aff_campaign_id' => $id], 9);
            }
        } finally {
            RequestContext::setApiKeyRef('');
        }
        $older = end($this->dirs) . '/changes/campaigns.older.json';
        self::assertFileExists($older);

        $by = $store->changesByKey('campaigns', 'aff_campaign_id', null, ['key-a', 'key-b', 'key-c'], 500);

        self::assertSame(array_map('strval', range(120, 1)), array_column($by['key-a']['changes'], 'id'));
        self::assertSame(array_map('strval', range(221, 121)), array_column($by['key-b']['changes'], 'id'));
        self::assertArrayNotHasKey('key-c', $by);
        self::assertCount(5, $store->changesByKey('campaigns', 'aff_campaign_id', null, ['key-a'], 5)['key-a']['changes']);

        file_put_contents($older, '{"items":');
        $this->expectException(DatabaseException::class);
        $store->changesByKey('campaigns', 'aff_campaign_id', null, ['key-a'], 500);
    }

    public function testAWriteThatStoppedBetweenTheFilesLeavesEachRecordOnce(): void
    {
        $store = $this->store();
        $store->recordChanges('campaigns', self::changes(1, 200), 9);
        $recent = end($this->dirs) . '/changes/campaigns.json';
        $before = (string) file_get_contents($recent);
        $store->recordChange('campaigns', 'create', ['aff_campaign_id' => 201], 9);
        self::assertFileExists(end($this->dirs) . '/changes/campaigns.older.json');

        file_put_contents($recent, $before); // the older file was written, this one was not

        self::assertSame(range(1, 200), array_column(self::feed($store), 'seq'));
        $store->recordChange('campaigns', 'create', ['aff_campaign_id' => 202], 9);
        self::assertSame(range(1, 201), array_column(self::feed($store), 'seq'));
        self::assertSame(202, self::feed($store)[200]['record']['aff_campaign_id']);
    }

    public function testAnInterruptedRotationPreservesTheFullFeedUntilTheNextCommit(): void
    {
        $store = $this->store();
        $store->recordChanges('campaigns', self::changes(1, self::RETENTION), 9);
        $recent = end($this->dirs) . '/changes/campaigns.json';
        $before = (string) file_get_contents($recent);

        // Model a stop after publishing the older file but before replacing the recent one.
        $store->recordChanges('campaigns', self::changes(5001, 5300), 9);
        file_put_contents($recent, $before);
        self::assertSame(range(1, 5000), array_column(self::feed($store), 'seq'));

        $store->recordChange('campaigns', 'create', ['aff_campaign_id' => 9001], 9);
        $feed = self::feed($store);
        self::assertSame(range(2, 5001), array_column($feed, 'seq'));
        self::assertSame(9001, end($feed)['record']['aff_campaign_id']);

        $store->recordChanges('campaigns', self::changes(9002, 9301), 9);
        $feed = self::feed($store);
        self::assertSame(range(302, 5301), array_column($feed, 'seq'));
        self::assertSame(range(9001, 9301), array_column(array_column(array_slice($feed, -301), 'record'), 'aff_campaign_id'));
    }

    public function testABatchThatCannotBeStoredDropsNothingFromAFullFeed(): void
    {
        $store = $this->store();
        $store->recordChanges('campaigns', self::changes(1, self::RETENTION), 9);
        $before = self::feed($store);
        try {
            $store->recordChanges('campaigns', [
                ...self::changes(5001, 5300),
                ['create', ['aff_campaign_name' => "caf\xE9"]],
            ], 9);
            self::fail('a record that is not UTF-8 was stored');
        } catch (DatabaseException) {
        }
        self::assertSame($before, self::feed($store));
    }

    public function testNoChangesWriteNothing(): void
    {
        $store = $this->store();
        $store->recordChanges('campaigns', [], 9);
        self::assertFileDoesNotExist(end($this->dirs) . '/changes/campaigns.json');
        self::assertSame([], self::feed($store));
    }
}
