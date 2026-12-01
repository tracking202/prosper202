<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Exception\SyncException;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncEngine;
use PHPUnit\Framework\TestCase;
use Random\Randomizer;
use Tests\Support\Property;
use Tests\Support\SourceScan;

/**
 * What counts as a difference between two installs' records, held to one
 * answer in both implementations: SyncEngine's plan here and go-cli's
 * diffEntity() (go-cli/cmd/diff_agreement_test.go), over
 * tests/fixtures/sync-diff-cases.json.
 *
 * The plan sorted a redirector's rules by name before comparing, so two
 * redirectors that try the same rules in another order read as identical;
 * it left destinations that share a name and weight in the order listed,
 * so the same destinations listed in another order read as changed after
 * every sync; it compared a criterion's value as typed where go-cli read
 * it as the redirects do; and a record changed only in NULL against ''
 * was listed as changed with no field named.
 * documentation/invariants/rotator.md, ROTATOR-13 to ROTATOR-18.
 */
final class SyncDiffAgreesTest extends TestCase
{
    private const CASES = 'tests/fixtures/sync-diff-cases.json';

    private string $stateDir = '';

    protected function setUp(): void
    {
        $this->stateDir = sys_get_temp_dir() . '/p202-sync-diff-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->stateDir)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->stateDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->stateDir);
    }

    /**
     * The plan of two installs that answer these lists, for one entity.
     *
     * @param array<string, list<array<string, mixed>>> $source
     * @param array<string, list<array<string, mixed>>> $target
     * @return array<string, mixed>
     */
    private function plan(string $entity, array $source, array $target): array
    {
        $engine = new class (new ServerStateStore($this->stateDir), $source, $target) extends SyncEngine {
            /**
             * @param array<string, list<array<string, mixed>>> $source
             * @param array<string, list<array<string, mixed>>> $target
             */
            public function __construct(ServerStateStore $store, private readonly array $source, private readonly array $target)
            {
                parent::__construct($store);
            }

            protected function loadDataSets(array $sourceProfile, array $targetProfile, array $query = []): array
            {
                $none = array_fill_keys(SyncEngine::supportedEntities(), []);

                return [$this->source + $none, $this->target + $none];
            }
        };
        $profile = ['url' => 'http://unused.example', 'api_key' => 'key'];

        return $engine->buildPlan($profile, $profile, $entity)['data'][$entity];
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function cases(): iterable
    {
        $json = file_get_contents(SourceScan::repoRoot() . '/' . self::CASES);
        self::assertIsString($json, self::CASES . ' was not read');
        $cases = json_decode($json, true, 32, JSON_THROW_ON_ERROR)['cases'];
        self::assertGreaterThanOrEqual(24, count($cases));
        foreach ($cases as $case) {
            yield $case['name'] => [$case];
        }
    }

    /**
     * @dataProvider cases
     * @param array<string, mixed> $case
     */
    public function testThePlanCountsTheDifferencesTheCaseNames(array $case): void
    {
        $plan = $this->plan($case['entity'], $case['source'], $case['target']);

        self::assertSame($case['expect'], [
            'only_in_source' => $plan['only_in_source_count'],
            'only_in_target' => $plan['only_in_target_count'],
            'changed' => $plan['changed_count'],
            'identical' => $plan['identical_count'],
        ], json_encode($plan['changed']) ?: '');
        if (isset($case['changed_fields'])) {
            self::assertSame($case['changed_fields'], $plan['changed'][0]['changed_fields']);
        }
        if (isset($case['keys'])) {
            $keys = array_column([...$plan['only_in_source'], ...$plan['only_in_target'], ...$plan['changed']], 'key');
            sort($keys, SORT_STRING);
            self::assertSame($case['keys'], $keys);
        }
    }

    public function testTwoRecordsThatCannotBeReadAreNotIdentical(): void
    {
        // Both encode to false. No list a remote answers holds such text (it is JSON), so this
        // is the comparison's own floor: false is not "the same".
        $campaign = static fn (string $id, string $url): array
            => ['campaigns' => [['aff_campaign_id' => $id, 'aff_campaign_name' => 'offer', 'aff_campaign_url' => $url]]];

        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('could not be read for comparison');
        $this->plan('campaigns', $campaign('1', "https://a.example/\xff"), $campaign('2', "https://b.example/\xfe"));
    }

    /** A redirector's lists, generated: rules in an order, each with criteria and destinations. */
    private static function redirector(Randomizer $r): array
    {
        $pick = static fn (array $from): mixed => $from[$r->getInt(0, count($from) - 1)];
        $rules = [];
        for ($n = $r->getInt(0, 4), $i = 0; $i < $n; $i++) {
            $criteria = [];
            for ($m = $r->getInt(0, 3), $j = 0; $j < $m; $j++) {
                $criteria[] = [
                    'id' => $r->getInt(1, 999),
                    'type' => $pick(['country', 'device', 'ip', 'c1']),
                    'statement' => $pick(['is', 'is_not']),
                    'value' => $pick(['ALL', 'all', 'US', 'us,de', 'Mobile', 'mobile', '203.0.113.5', 'a|b', '']),
                ];
            }
            $redirects = [];
            for ($m = $r->getInt(0, 3), $j = 0; $j < $m; $j++) {
                $redirects[] = [
                    'id' => $r->getInt(1, 999),
                    'redirect_url' => $pick([null, '', 'https://a.example/', 'https://b.example/']),
                    'redirect_campaign' => $pick([null, 0, '0', '1', '2', 3]),
                    'redirect_lp' => $pick([null, '0', '1']),
                    'weight' => $pick(['0', '50', 50, '100', null]),
                    'name' => $pick(['', 'a', 'a|50']),
                ];
            }
            $rules[] = [
                'id' => $r->getInt(1, 999),
                'rule_name' => $pick(['a', 'b', '']),
                'splittest' => $pick(['0', '1', 0]),
                'status' => $pick(['1', '0', null, 1]),
                'criteria' => $criteria,
                'redirects' => $redirects,
            ];
        }

        return [
            'rotators' => [[
                'id' => (string) $r->getInt(1, 999), 'public_id' => '777', 'name' => $pick(['r', '']),
                'default_url' => $pick([null, '', 'https://d.example/']),
                'default_campaign' => $pick([null, '0', '1']), 'default_lp' => $pick([null, 0, '1']),
                'rules' => $rules,
            ]],
            'campaigns' => [
                ['aff_campaign_id' => '1', 'aff_campaign_name' => 'one'],
                ['aff_campaign_id' => '2', 'aff_campaign_name' => 'two'],
            ],
            'landing-pages' => [['landing_page_id' => '1', 'landing_page_url' => 'https://lp.example/']],
        ];
    }

    public function testARecordComparedWithItselfIsIdenticalHoweverItsListsAreOrdered(): void
    {
        Property::forAll(
            'the plan of an install against itself, its criteria and destinations listed in another order, is empty',
            static fn (Randomizer $r): array => [self::redirector($r), $r->getInt(0, 0x7FFFFFFF)],
            function (array $input): void {
                [$source, $shuffleSeed] = $input;
                $shuffle = new Randomizer(new \Random\Engine\Mt19937($shuffleSeed));
                $target = $source;
                foreach ($target['rotators'][0]['rules'] as &$rule) {
                    $rule['criteria'] = $shuffle->shuffleArray($rule['criteria']);
                    $rule['redirects'] = $shuffle->shuffleArray($rule['redirects']);
                }
                unset($rule);
                $plan = $this->plan('rotators', $source, $target);
                self::assertSame(
                    [0, 0, 0, 1],
                    [$plan['only_in_source_count'], $plan['only_in_target_count'], $plan['changed_count'], $plan['identical_count']],
                    json_encode($plan['changed']) ?: ''
                );
            },
            300
        );
    }

    public function testAChangedRecordNamesAFieldAndAnIdenticalOneIsTheSameEitherWayRound(): void
    {
        Property::forAll(
            'changed exactly when a field is named, and the same verdict with source and target swapped',
            static fn (Randomizer $r): array => [self::redirector($r), self::redirector($r)],
            function (array $pair): void {
                $forward = $this->plan('rotators', $pair[0], $pair[1]);
                $back = $this->plan('rotators', $pair[1], $pair[0]);
                self::assertSame($forward['changed_count'], $back['changed_count']);
                self::assertSame($forward['identical_count'], $back['identical_count']);
                self::assertSame(1, $forward['changed_count'] + $forward['identical_count']);
                foreach ($forward['changed'] as $changed) {
                    self::assertNotSame([], $changed['changed_fields'], json_encode($changed) ?: '');
                    self::assertNotSame($changed['source_checksum'], $changed['target_checksum']);
                }
            },
            300
        );
    }
}
