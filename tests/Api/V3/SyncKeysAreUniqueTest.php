<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\ErrorCode;
use Api\V3\Exception\SyncException;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncEngine;
use Tests\Support\ScriptedRemoteApiClient;
use Tests\Support\ScriptedTargetSyncEngine;
use Tests\TestCase;

/**
 * ROTATOR-21 (documentation/invariants/rotator.md): a sync matches each
 * record with one on the other side by a natural key, so a key two records
 * of one side hold is refused, for every entity, before anything is written,
 * naming the key and the records. Two source campaigns named alike were
 * written into one target campaign, whose payout then alternated run by run.
 */
final class SyncKeysAreUniqueTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/p202-sync-keys-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->tmpDir);
        parent::tearDown();
    }

    /**
     * Two records of each entity that share the key it is matched by, and
     * the text of that key as the refusal names it.
     *
     * @return array<string, array{string, list<array<string, mixed>>, string}>
     */
    public static function twoRecordsOfOneKey(): array
    {
        $tracker = static fn (int $id): array => [
            'tracker_id' => $id, 'tracker_id_public' => '555', 'aff_campaign_id' => null, 'ppc_account_id' => null,
            'landing_page_id' => null, 'text_ad_id' => null, 'rotator_id' => null, 'click_cpc' => '0.10',
            'click_cpa' => null, 'click_cloaking' => '0',
        ];

        return [
            'aff-networks' => ['aff-networks', [['aff_network_id' => 3, 'aff_network_name' => 'Net'], ['aff_network_id' => 4, 'aff_network_name' => 'Net']], 'Net'],
            'ppc-networks' => ['ppc-networks', [['ppc_network_id' => 3, 'ppc_network_name' => 'Src'], ['ppc_network_id' => 4, 'ppc_network_name' => 'Src']], 'Src'],
            'ppc-accounts' => ['ppc-accounts', [['ppc_account_id' => 3, 'ppc_account_name' => 'Acc'], ['ppc_account_id' => 4, 'ppc_account_name' => 'Acc']], 'Acc'],
            'campaigns' => ['campaigns', [
                ['aff_campaign_id' => 3, 'aff_campaign_name' => 'Offer', 'aff_campaign_payout' => '1.00'],
                ['aff_campaign_id' => 4, 'aff_campaign_name' => 'Offer', 'aff_campaign_payout' => '9.00'],
            ], 'Offer'],
            // One page with and without its scheme is one key (HttpUrlPrefix).
            'landing-pages' => ['landing-pages', [
                ['landing_page_id' => 3, 'landing_page_url' => 'lp.example.com/a'],
                ['landing_page_id' => 4, 'landing_page_url' => 'https://lp.example.com/a'],
            ], 'https://lp.example.com/a'],
            'text-ads' => ['text-ads', [['text_ad_id' => 3, 'text_ad_name' => 'Ad'], ['text_ad_id' => 4, 'text_ad_name' => 'Ad']], 'Ad'],
            'rotators' => ['rotators', [['id' => 3, 'public_id' => '777', 'name' => 'a'], ['id' => 4, 'public_id' => '777', 'name' => 'b']], 'pub=777'],
            'trackers' => ['trackers', [$tracker(3), $tracker(4)], '"pub=555"'],
        ];
    }

    public function testEveryEntityASyncCarriesIsInTheCases(): void
    {
        $this->assertEqualsCanonicalizing(SyncEngine::supportedEntities(), array_keys(self::twoRecordsOfOneKey()));
    }

    /**
     * @dataProvider twoRecordsOfOneKey
     * @param list<array<string, mixed>> $rows
     */
    public function testTwoSourceRecordsOfOneKeyStopTheSyncBeforeAnyWrite(string $entity, array $rows, string $key): void
    {
        [$engine, $target] = $this->engine([$entity => $rows], []);

        $error = $this->refusal(fn () => $engine->execute($this->profile(), $this->profile(), $entity, ['force_update' => true]));

        $this->assertSame(ErrorCode::SYNC_KEY_NOT_UNIQUE, $error->errorCode);
        $this->assertSame(422, $error->getHttpStatus());
        $this->assertStringContainsString('the source holds 2 ' . $entity, $error->getMessage());
        $this->assertStringContainsString($key, $error->getMessage());
        $this->assertStringContainsString('(ids 3, 4)', $error->getMessage());
        $this->assertStringEndsWith('Nothing was written.', $error->getMessage());
        $this->assertSame([], $this->writes($target));
    }

    /**
     * @dataProvider twoRecordsOfOneKey
     * @param list<array<string, mixed>> $rows
     */
    public function testTwoTargetRecordsOfOneKeyStopTheSyncBeforeAnyWrite(string $entity, array $rows, string $key): void
    {
        [$engine, $target] = $this->engine([$entity => [$rows[0]]], [$entity => $rows]);

        $error = $this->refusal(fn () => $engine->execute($this->profile(), $this->profile(), $entity, ['force_update' => true]));

        $this->assertSame(ErrorCode::SYNC_KEY_NOT_UNIQUE, $error->errorCode);
        $this->assertStringContainsString('the target holds 2 ' . $entity, $error->getMessage());
        $this->assertStringContainsString($key, $error->getMessage());
        $this->assertSame([], $this->writes($target));
    }

    /** A reference is carried by its record's key, so a sync of trackers alone refuses two campaigns of one name. */
    public function testAReferencedEntityWhoseKeyIsNotUniqueStopsASyncOfItsReferrers(): void
    {
        $campaigns = [
            ['aff_campaign_id' => 3, 'aff_campaign_name' => 'Offer'],
            ['aff_campaign_id' => 4, 'aff_campaign_name' => 'Offer'],
        ];
        $tracker = ['tracker_id' => 1, 'tracker_id_public' => '9', 'aff_campaign_id' => 4];
        [$engine, $target] = $this->engine(['campaigns' => $campaigns, 'trackers' => [$tracker]], ['campaigns' => [$campaigns[0]]]);

        $error = $this->refusal(fn () => $engine->execute($this->profile(), $this->profile(), 'trackers'));

        $this->assertStringContainsString('the source holds 2 campaigns with aff_campaign_name "Offer" (ids 3, 4)', $error->getMessage());
        $this->assertSame([], $this->writes($target));
    }

    /** A plan writes nothing: it lists each such key, naming its records; collision_mode manual refuses as a run does. */
    public function testThePlanNamesEachSuchKeyAndItsRecordsAndManualModeRefuses(): void
    {
        $rows = self::twoRecordsOfOneKey()['campaigns'][1];
        $rows[] = ['aff_campaign_id' => 5, 'aff_campaign_name' => 'Offer', 'aff_campaign_payout' => '5.00'];
        [$engine] = $this->engine(['campaigns' => $rows], []);

        $plan = $engine->buildPlan($this->profile(), $this->profile(), 'campaigns');
        $this->assertSame([[
            'type' => 'natural_key_collision',
            'side' => 'source',
            'entity' => 'campaigns',
            'key' => 'Offer',
            'records' => ['3', '4', '5'],
            'message' => 'A sync refuses to run while this key names more than one record.',
        ]], $plan['data']['campaigns']['warnings']);

        [$engine] = $this->engine(['campaigns' => $rows], []); // one engine reads its two sides once
        $error = $this->refusal(fn () => $engine->buildPlan($this->profile(), $this->profile(), 'campaigns', ['fail_on_collision' => true]));
        $this->assertStringContainsString('the source holds 3 campaigns with aff_campaign_name "Offer" (ids 3, 4, 5)', $error->getMessage());
    }

    /** Trackers with no public id are keyed by what they hold: two that hold the same are refused too. */
    public function testTwoTrackersWithNoPublicIdThatHoldTheSameStopTheSync(): void
    {
        $tracker = static fn (int $id): array => ['tracker_id' => $id, 'tracker_id_public' => null, 'click_cpc' => '0.10'];
        [$engine, $target] = $this->engine(['trackers' => [$tracker(3), $tracker(4)]], []);

        $error = $this->refusal(fn () => $engine->execute($this->profile(), $this->profile(), 'trackers'));

        $this->assertStringContainsString('the source holds 2 trackers with tracker_id_public (or, for a tracker with none,', $error->getMessage());
        $this->assertStringContainsString('"pub=|campaign=|', $error->getMessage());
        $this->assertSame([], $this->writes($target));
    }

    /**
     * ROTATOR-19: a tracker is its public id, so one whose cost changed on
     * the source is updated in place on the target. Keyed by its cost too,
     * it read as a new tracker, whose create the target refused while the
     * old one held the public id.
     */
    public function testATrackerWhoseCostChangedIsUpdatedInPlace(): void
    {
        $tracker = static fn (int $id, string $cpc): array => ['tracker_id' => $id, 'tracker_id_public' => '555',
            'aff_campaign_id' => null, 'click_cpc' => $cpc, 'click_cpa' => null, 'click_cloaking' => '-1'];
        [$engine, $target] = $this->engine(['trackers' => [$tracker(1, '0.25')]], ['trackers' => [$tracker(71, '0.10')]]);

        $result = $engine->execute($this->profile(), $this->profile(), 'trackers', ['force_update' => true])['results']['trackers'];

        $this->assertSame([0, 1, 0], [$result['created'], $result['updated'], $result['failed']], json_encode($result) ?: '');
        $this->assertSame([['PUT', 'http://target.example/api/v3/trackers/71']], $this->writes($target));
    }

    /** Records whose keys differ are carried as before. */
    public function testRecordsOfDistinctKeysAreSynced(): void
    {
        [$engine, $target] = $this->engine(['campaigns' => [
            ['aff_campaign_id' => 3, 'aff_campaign_name' => 'Offer'],
            ['aff_campaign_id' => 4, 'aff_campaign_name' => 'offer '],
        ]], []);

        $result = $engine->execute($this->profile(), $this->profile(), 'campaigns');

        $this->assertSame(2, $result['results']['campaigns']['created']);
        $this->assertCount(2, $this->writes($target));
    }

    /**
     * @param array<string, list<array<string, mixed>>> $source
     * @param array<string, list<array<string, mixed>>> $target
     * @return array{ScriptedTargetSyncEngine, ScriptedRemoteApiClient}
     */
    private function engine(array $source, array $target): array
    {
        $engine = new ScriptedTargetSyncEngine(new ServerStateStore($this->tmpDir));
        $engine->sourceData = $source;
        $engine->targetData = $target;
        $client = new ScriptedRemoteApiClient([]);
        $engine->target = $client;

        return [$engine, $client];
    }

    /** @return array<string, string> */
    private function profile(): array
    {
        return ['name' => 'p', 'url' => 'https://p.example.com', 'api_key' => 'k'];
    }

    private function refusal(callable $run): SyncException
    {
        try {
            $run();
        } catch (SyncException $e) {
            return $e;
        }
        $this->fail('The sync ran; it should have refused the key');
    }

    /** @return list<array{string, string}> */
    private function writes(ScriptedRemoteApiClient $target): array
    {
        return array_values(array_filter($target->requests, static fn (array $r): bool => $r[0] !== 'GET'));
    }
}
