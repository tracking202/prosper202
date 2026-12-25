<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\RemoteApiClient;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncEngine;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchDir;

/**
 * A record a sync creates is one the rest of the sync can name: its lookups
 * hold it as they would had the target been read again after the create.
 */
final class SyncCreatedRecordLookupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/p202-sync-created-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->dir);
    }

    public function testARecordNamesTheRecordsCreatedBeforeIt(): void
    {
        $writes = $this->sync([
            'aff-networks' => [['aff_network_id' => 7, 'aff_network_name' => 'net']],
            'campaigns' => [
                ['aff_campaign_id' => 3, 'aff_network_id' => 7, 'aff_campaign_name' => 'one'],
                ['aff_campaign_id' => 4, 'aff_network_id' => 7, 'aff_campaign_name' => 'two'],
            ],
            'landing-pages' => [
                ['landing_page_id' => 8, 'aff_campaign_id' => 4, 'landing_page_url' => 'https://lp.example/'],
            ],
        ]);

        self::assertSame([
            ['POST', 'aff-networks', ['aff_network_name' => 'net']],
            ['POST', 'campaigns', ['aff_network_id' => '100', 'aff_campaign_name' => 'one']],
            ['POST', 'campaigns', ['aff_network_id' => '100', 'aff_campaign_name' => 'two']],
            ['POST', 'landing-pages', ['aff_campaign_id' => '102', 'landing_page_url' => 'https://lp.example/']],
        ], $writes);
    }

    public function testANameTheTargetAlreadyHoldsKeepsTheRecordThatHadIt(): void
    {
        // The target stores a name in lower case, so the network created from 'NET' takes the name of its 50.
        $writes = $this->sync([
            'aff-networks' => [
                ['aff_network_id' => 7, 'aff_network_name' => 'net'],
                ['aff_network_id' => 9, 'aff_network_name' => 'NET'],
            ],
            'campaigns' => [['aff_campaign_id' => 3, 'aff_network_id' => 7, 'aff_campaign_name' => 'one']],
        ], ['aff-networks' => [['aff_network_id' => 50, 'aff_network_name' => 'net']]]);

        self::assertSame([
            ['POST', 'aff-networks', ['aff_network_name' => 'NET']],
            ['POST', 'campaigns', ['aff_network_id' => '50', 'aff_campaign_name' => 'one']],
        ], $writes);
    }

    public function testARepeatedNameIsComparedWithTheRecordJustCreated(): void
    {
        $writes = $this->sync([
            'aff-networks' => [
                ['aff_network_id' => 7, 'aff_network_name' => 'net', 'dni_network_id' => 1],
                ['aff_network_id' => 9, 'aff_network_name' => 'NET', 'dni_network_id' => 1],
            ],
        ], ['aff-networks' => [['aff_network_id' => 50, 'aff_network_name' => 'net', 'dni_network_id' => 2]]]);

        self::assertSame([
            ['POST', 'aff-networks', ['aff_network_name' => 'NET', 'dni_network_id' => 1]],
        ], $writes, "'net' is what the first left there, so nothing is written for it");
    }

    /**
     * What a forced sync writes to the target, in order.
     *
     * @param array<string, list<array<string, mixed>>> $source
     * @param array<string, list<array<string, mixed>>> $target
     * @return list<array{string, string, array<string, mixed>}>
     */
    private function sync(array $source, array $target = []): array
    {
        $remote = static fn (array $data): RemoteApiClient => new class ($data) extends RemoteApiClient {
            private const array IDS = [
                'aff-networks' => 'aff_network_id',
                'campaigns' => 'aff_campaign_id',
                'landing-pages' => 'landing_page_id',
            ];

            /** @var list<array{string, string, array<string, mixed>}> */
            public array $writes = [];

            /** @param array<string, list<array<string, mixed>>> $data */
            public function __construct(private readonly array $data)
            {
                parent::__construct('https://remote.example', 'key');
            }

            public function fetchAllRows(string $endpoint, array $extraQuery = []): array
            {
                return $this->data[$endpoint] ?? [];
            }

            public function post(string $path, array $body = [], array $extraHeaders = []): array
            {
                $this->writes[] = ['POST', $path, $body];
                $stored = array_map(static fn (mixed $v): mixed => is_string($v) ? strtolower($v) : $v, $body);

                return ['data' => [self::IDS[$path] => 99 + count($this->writes)] + $stored];
            }

            public function put(string $path, array $body = [], array $extraHeaders = []): array
            {
                $this->writes[] = ['PUT', $path, $body];

                return ['data' => $body];
            }
        };
        [$from, $to] = [$remote($source), $remote($target)];
        $engine = new class (new ServerStateStore($this->dir), $from, $to) extends SyncEngine {
            public function __construct(
                ServerStateStore $store,
                private readonly RemoteApiClient $from,
                private readonly RemoteApiClient $to
            ) {
                parent::__construct($store);
            }

            protected function buildClients(array $sourceProfile, array $targetProfile): array
            {
                return [$this->from, $this->to];
            }
        };
        $result = $engine->execute([], [], 'all', ['force_update' => true]);
        self::assertSame(0, array_sum(array_column($result['results'], 'failed')));

        return $to->writes;
    }
}
