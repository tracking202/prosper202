<?php

declare(strict_types=1);

namespace Tests\Database\Migration;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Migration\Change;
use Prosper202\Database\Migration\Index;
use Prosper202\Database\Migration\Ladder;
use Prosper202\Database\Migration\LiveSchema;
use Prosper202\Database\Migration\Operation;
use Prosper202\Database\Migration\Plan;
use Prosper202\Database\Migration\Planner;
use Prosper202\Database\Migration\State;
use Prosper202\Database\Migration\Table;
use Prosper202\Database\Migration\Target;
use Prosper202\Database\Migration\UnreadablePlan;
use Prosper202\Database\Migration\UnreadableSchema;
use Prosper202\Database\PrereleaseRepair;
use Tests\Support\ScratchDir;

/** Plans made on paper: where a database stands, what will be done to it, and when a plan no longer holds. */
final class PlannerTest extends TestCase
{
    use SchemaOnPaper;

    private static function plan(LiveSchema $live): Plan
    {
        return Planner::plan($live, self::target());
    }

    /** @return array<string, array{LiveSchema, State, string}> and a word its reason has */
    public function databases(): array
    {
        $without = static fn (string ...$tables): array => array_fill_keys($tables, null);

        return [
            'this build\'s own' => [self::database(), State::Current, 'this build finished'],
            'another build\'s' => [
                self::database(repairs: [PrereleaseRepair::trigger() => 'another']),
                State::Partial,
                'another build',
            ],
            'no build\'s' => [self::database(repairs: []), State::Partial, 'another build'],
            'an older one' => [
                self::database('1.9.78', [], $without('202_click_latest_visits')),
                State::Behind,
                '1.9.78',
            ],
            'an upgrade that stopped' => [self::database('1.9.78', []), State::Partial, '202_click_latest_visits'],
            'a step that stopped' => [self::database(
                '1.9.79',
                ['part-_upgrade_publisher_grants' => 'begun'],
                $without('202_currency_changes') + [
                    '202_aff_campaigns' => self::table('202_aff_campaigns', ['aff_campaign_currency_notice' => null]),
                ]
            ),
                State::Partial, '_upgrade_publisher_grants (begun)'],
            'a newer one' => [self::database('1.9.81'), State::Newer, '1.9.81'],
            'a newer one by more than text' => [self::database('1.10.2'), State::Newer, '1.10.2'],
            'a newer one set back' => [self::database(repairs: ['upgrade-1.9.90' => 'x']), State::Newer, '1.9.90'],
            'an empty one' => [new LiveSchema('8.0.46', null, [], []), State::Unreadable, 'empty'],
            'no version table' => [self::database(null), State::Unreadable, '202_version'],
            'no version in it' => [self::database(''), State::Unreadable, '202_version'],
            'a version no step takes' => [self::database('1.9.55-custom'), State::Unreadable, '1.9.55-custom'],
            'several builds of one' => [self::database('1.9.30a', []), State::Behind, '1.9.30a'],
        ];
    }

    /** @dataProvider databases */
    public function testADatabaseIsToldByWhatItHolds(LiveSchema $live, State $state, string $why): void
    {
        $plan = self::plan($live);
        self::assertSame($state, $plan->state, $plan->why);
        self::assertStringContainsString($why, $plan->why);
        self::assertSame($state === State::Behind || $state === State::Partial, $plan->mayRun());
        self::assertSame($plan->mayRun(), $plan->operations !== []);
        self::assertSame([], $plan->blockers);
    }

    /**
     * A mark that the step does not make, or that a whole database has, would call every database of that version half
     * done.
     */
    public function testEachMarkOfAStepBegunIsWhatThatStepMakes(): void
    {
        $marks = 0;
        foreach (array_merge(...array_values(Ladder::STEPS)) as $version) {
            foreach (Ladder::firstMarks($version) as $mark) {
                if ($mark === '202_user_role._dedup_id') {
                    continue;
                }
                $marks++;
                self::assertSame(1, preg_match('/\A(\w+?)(?:([.#])(\w+))?\z/', $mark, $m));
                $without = [];
                foreach (Ladder::firstMarks($version) as $other) {
                    [$table, $part] = preg_split('/[.#]/', $other) + [1 => null];
                    $without[$table] = $part === null ? null
                        : self::table(
                            $table,
                            str_contains($other, '.') ? [$part => null] : [],
                            str_contains($other, '#') ? [$part => null] : []
                        );
                }
                $plan = self::plan(self::database($version, [], $without));
                self::assertSame(State::Behind, $plan->state, $mark . ': ' . $plan->why);
                $made = array_map(
                    static fn (Change $c): string => $c->table . ($c->name === $c->table ? '' : '.' . $c->name),
                    $plan->operations[0]->changes
                );
                foreach (array_slice($plan->operations, 1) as $operation) {
                    if (explode('/', $operation->id)[0] === explode('/', $plan->operations[0]->id)[0]) {
                        array_push(
                            $made,
                            ...array_map(
                                static fn (Change $c): string => $c->table
                                    . ($c->name === $c->table ? '' : '.' . $c->name),
                                $operation->changes
                            )
                        );
                    }
                }
                self::assertContains(str_replace('#', '.', $mark), $made, $version);
            }
        }
        self::assertSame(20, $marks);
    }

    public function testAnInstallOfThisVersionHasNothingLeftAndNothingOfAnyoneElse(): void
    {
        $plan = self::plan(self::database());
        self::assertSame([[], [], []], [$plan->left, $plan->customizations, $plan->otherTables]);
        self::assertFalse($plan->isCustomized());
    }

    public function testWhatIsMissingIsAddedInItsPlaceAndWhatTheStepDoesNotReachIsLeft(): void
    {
        $plan = self::plan(self::database('1.9.79', [], [
            '202_outbox' => null,
            '202_trackers' => self::table('202_trackers', [], ['user_campaign' => null], 5000),
            '202_keywords' => self::table('202_keywords', [], ['keyword' => null]),
        ]));
        $changes = [];
        foreach ($plan->operations as $operation) {
            foreach ($operation->changes as $change) {
                $changes[$change->table . '.' . $change->name] = [
                    $operation->id,
                    $change->what,
                    $change->work,
                    $change->rows,
                ];
            }
        }
        self::assertSame([
            '202_outbox.202_outbox' => ['1.9.80/data/OutboxSchema::repair', Change::MAKE_TABLE, Change::METADATA, 0],
            '202_trackers.user_campaign' => ['1.9.80/table/202_trackers', Change::ADD_INDEX, Change::READS_TABLE, 5000],
        ], $changes);
        self::assertCount(1, $plan->left);
        self::assertSame(['202_keywords', 'keyword'], [$plan->left[0]->table, $plan->left[0]->name]);
        self::assertTrue($plan->mayRun(), 'what was missing before is no reason not to upgrade');
    }

    public function testAnOperatorsChangesAreKept(): void
    {
        $theirs = self::table(
            '202_clicks',
            [
            'theirs' => ['type' => 'varchar(64)', 'collation' => 'utf8mb4_general_ci'],
            ],
            ['theirs' => new Index('theirs', false, ['aff_campaign_id', 'click_time'])]
        );
        $plan = self::plan(
            $live = self::database(
                '1.9.79',
                [],
                ['202_clicks' => $theirs, 'margins' => new Table('margins', 'innodb', 'utf8mb4_general_ci', [], [])]
            )
        );
        self::assertTrue($plan->isCustomized());
        self::assertSame(['column', 'index'], array_map(static fn ($d): string => $d->part, $plan->customizations));
        self::assertSame(['margins'], $plan->otherTables);
        $after = Planner::outcome($live, self::target());
        self::assertArrayHasKey('margins', $after);
        self::assertEquals($theirs, $after['202_clicks']);
    }

    /**
     * A source's id an operator made wider stays wide; the signed column older versions made becomes the one asked for.
     */
    public function testASourcesIdIsWidenedAndNeverNarrowed(): void
    {
        $with = static fn (string $type): LiveSchema => self::database('1.9.79', [], [
            '202_ppc_network_variables' => self::table(
                '202_ppc_network_variables',
                ['ppc_network_id' => ['type' => $type]]
            ),
        ]);
        foreach (
            [
                'mediumint' => 'mediumint unsigned',
                'int' => 'int',
                'bigint unsigned' => 'bigint unsigned',
            ] as $is => $becomes
        ) {
            $plan = self::plan($with($is));
            self::assertSame([], $plan->blockers);
            self::assertSame(
                $becomes,
                Planner::outcome(
                    $with($is),
                    self::target()
                )['202_ppc_network_variables']->columns['ppc_network_id']->type
            );
        }
    }

    public function testAShippedStepThatWouldCutAnOperatorsColumnIsInTheWay(): void
    {
        $plan = self::plan(self::database('1.9.62', [], [
            '202_conversion_logs' => self::table('202_conversion_logs', ['ip' => ['type' => 'varchar(64)']]),
        ]));
        self::assertCount(1, $plan->blockers);
        self::assertStringContainsString('202_conversion_logs.ip', $plan->blockers[0]);
        self::assertFalse($plan->mayRun());
    }

    public function testAViewWhereATableIsToBeMadeIsInTheWay(): void
    {
        $plan = self::plan(self::database('1.9.79', [], ['202_outbox' => null], ['view 202_outbox']));
        self::assertCount(1, $plan->blockers);
        self::assertStringContainsString('view named 202_outbox', $plan->blockers[0]);
    }

    public function testAStepThatIsNotWrittenDownIsSaidAndNothingIsGuessedFromIt(): void
    {
        $plan = self::plan(
            self::database('1.9.5', [], ['202_clicks' => self::table('202_clicks', ['click_id' => null])])
        );
        self::assertFalse($plan->described);
        self::assertSame('1.9.6', $plan->operations[0]->id);
        self::assertSame([false, []], [$plan->operations[0]->described, $plan->operations[0]->changes]);
        self::assertSame([[], [], []], [$plan->left, $plan->customizations, $plan->otherTables]);
    }

    public function testAnOperationSaysWhatTheContractAsks(): void
    {
        $plan = self::plan(self::database('1.9.77', [], ['202_users_pref' => self::table('202_users_pref', [
            'revcontent_user_id' => ['type' => 'varchar(250)', 'collation' => 'utf8mb4_general_ci'],
        ])]));
        $by = [];
        $before = null;
        foreach ($plan->operations as $operation) {
            self::assertSame(
                $before === null ? [] : [$before],
                $operation->needs,
                'each comes after the one before it'
            );
            $before = $operation->id;
            $by[$operation->id] = $operation;
        }
        self::assertSame([true, Operation::BY_VERSION], [$by['1.9.78']->frozen, $by['1.9.78']->checkpoint]);
        $keys = $by['1.9.80/with-tables/hash-api-keys'];
        self::assertSame([true, Operation::BY_REPEAT], [$keys->needsBackup, $keys->checkpoint]);
        self::assertStringContainsString('no longer stored', (string) $keys->stopsOldVersion);
        self::assertStringContainsString('202_api_keys', (string) $keys->remaining);
        self::assertSame(Operation::BY_RECORD, $by['1.9.80/data/_upgrade_publisher_grants']->checkpoint);
        $table = $by['1.9.80/table/202_trackers'];
        self::assertSame(
            [false, null, Operation::BY_SCHEMA],
            [$table->needsBackup, $table->stopsOldVersion, $table->checkpoint]
        );
        $revcontent = $by['1.9.80/data/_upgrade_drop_revcontent_credentials'];
        self::assertTrue($revcontent->needsBackup);
        self::assertStringContainsString('revcontent_user_id', (string) $revcontent->stopsOldVersion);
    }

    public function testATableTheUpgradeMakesAndDropsItselfNeedsNoBackup(): void
    {
        $live = self::database('1.9.55', []);
        $drops = array_values(
            array_filter(self::plan($live)->operations, static fn (Operation $o): bool => $o->id === '1.9.62')
        );
        self::assertContains(
            'drop table 202_dashboard_content',
            array_map(static fn (Change $c): string => $c->say(), $drops[0]->changes)
        );
        self::assertFalse($drops[0]->needsBackup);
    }

    public function testAPlanAndASchemaComeBackFromJsonAsTheyWere(): void
    {
        $live = self::database('1.9.55', [], ['202_customers' => null]);
        $through = static fn (array $data): array => json_decode(
            json_encode($data, JSON_THROW_ON_ERROR),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertEquals($live, $again = LiveSchema::fromArray($through($live->toArray())));
        self::assertSame($live->fingerprint(), $again->fingerprint());
        $plan = self::plan($live);
        self::assertEquals($plan, $read = Plan::fromArray($through($plan->toArray())));
        self::assertSame($plan->id(), $read->id());
        self::assertSame($plan->id(), self::plan($again)->id(), 'made from a saved schema, it is the same plan');
    }

    /** @return array<string, array{\Closure(array<string, mixed>): array<string, mixed>}> */
    public function tampered(): array
    {
        return [
            'another format' => [static fn (array $p): array => ['format' => 99] + $p],
            'no format' => [static fn (array $p): array => array_diff_key($p, ['format' => 1])],
            'a part taken out' => [static fn (array $p): array => array_diff_key($p, ['blockers' => 1])],
            'a blocker taken out' => [static fn (array $p): array => ['blockers' => []] + $p],
            'an operation taken out' => [
                static fn (array $p): array => ['operations' => array_slice($p['operations'], 1)] + $p,
            ],
            'another target' => [static fn (array $p): array => ['target' => ['version' => '9']] + $p],
        ];
    }

    /**
     * @dataProvider tampered
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    public function testAPlanThatIsNotAsItWasMadeIsRefused(\Closure $change): void
    {
        $plan = self::plan(self::database('1.9.79', [], ['202_outbox' => null], ['view 202_outbox']))->toArray();
        self::assertNotSame([], $plan['blockers']);
        Plan::fromArray($plan);
        $this->expectException(UnreadablePlan::class);
        Plan::fromArray($change($plan));
    }

    /** A part left out, or of another kind, is refused and not read as '' or 0. */
    public function testASavedSchemaThatIsNotOneIsRefused(): void
    {
        $schema = self::database()->toArray();
        LiveSchema::fromArray($schema);
        $columns = $schema['tables']['202_clicks']['columns'];
        foreach (
            [
            'it has no server' => array_diff_key($schema, ['server' => 1]),
            'its version is not' => ['version' => 1.9] + $schema,
            'its tables is not' => ['tables' => 'none'] + $schema,
            'it has no engine' => ['tables' => ['202_clicks' => ['name' => '202_clicks']]] + $schema,
            'its rows is not' => [
                'tables' => ['202_clicks' => ['rows' => '12'] + $schema['tables']['202_clicks']],
            ] + $schema,
            'it has no nullable' => ['tables' => ['202_clicks' => [
                'columns' => ['click_id' => array_diff_key($columns['click_id'], ['nullable' => 1])],
            ] + $schema['tables']['202_clicks']]] + $schema,
            ] as $why => $data
        ) {
            try {
                LiveSchema::fromArray($data);
                self::fail($why);
            } catch (UnreadableSchema $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
    }

    public function testAPlanHoldsUntilTheDatabaseOrTheCodeChanges(): void
    {
        $live = self::database('1.9.79', [], ['202_clicks' => self::table('202_clicks', rows: 10)]);
        $plan = self::plan($live);
        $code = self::target();
        self::assertNull($plan->staleness($live, $code));
        self::assertNull(
            $plan->staleness(
                self::database('1.9.79', [], ['202_clicks' => self::table('202_clicks', rows: 99)]),
                $code
            ),
            'new clicks change no plan'
        );

        foreach (
            [
            'the files are version' => [$live, new Target('1.9.81', $code->revision, $code->package)],
            'files that run the upgrade' => [$live, new Target($code->version, $code->revision, 'others')],
            'the files that run' => [$live, new Target($code->version, 'another', $code->package)],
            'was at version' => [self::database('1.9.78', [], ['202_clicks' => self::table('202_clicks')]), $code],
            'tables have changed' => [
                self::database('1.9.79', [], ['202_clicks' => self::table('202_clicks', ['theirs' => []])]),
                $code,
            ],
            ] as $why => [$now, $files]
        ) {
            self::assertStringContainsString($why, (string) $plan->staleness($now, $files));
        }
        $noted = self::database('1.9.79', ['part-x' => 'begun'], ['202_clicks' => self::table('202_clicks')]);
        self::assertStringContainsString(
            'tables have changed',
            (string) $plan->staleness($noted, $code),
            'a step begun since is a change too'
        );
    }

    public function testWhatAPlanSaidAndTheDatabaseDoesNotShowIsNamed(): void
    {
        $plan = self::plan(
            self::database(
                '1.9.79',
                [],
                ['202_outbox' => null, '202_trackers' => self::table('202_trackers', [], ['user_campaign' => null])]
            )
        );
        self::assertSame([], $plan->unfinished(self::database()));
        self::assertSame(
            [],
            self::plan(self::database('1.9.55', []))->unfinished(self::database()),
            'what one step makes and a later one takes back is not missed'
        );
        self::assertSame(
            ['the stored version is 1.9.79, not 1.9.80', 'make table 202_outbox'],
            $plan->unfinished(self::database('1.9.79', [], ['202_outbox' => null]))
        );
        self::assertSame(
            ['add index 202_trackers.user_campaign (user_id,aff_campaign_id)'],
            $plan->unfinished(
                self::database(
                    changed: [
                        '202_trackers' => self::table(
                            '202_trackers',
                            [],
                            ['user_campaign' => new Index('user_campaign', false, ['user_id'])]
                        ),
                    ]
                )
            )
        );
    }

    public function testTheFilesOnDiskAreTheirContents(): void
    {
        $root = sys_get_temp_dir() . '/p202-target-' . bin2hex(random_bytes(6));
        $files = (new \ReflectionClassConstant(Target::class, 'FILES'))->getValue();
        $repo = dirname(__DIR__, 3);
        foreach ($files as $path) {
            self::assertFileExists($repo . '/' . $path);
            $file = is_dir($repo . '/' . $path) ? $path . '/a/b.php' : $path;
            self::assertTrue(is_dir(dirname($root . '/' . $file)) || mkdir(dirname($root . '/' . $file), 0700, true));
            file_put_contents($root . '/' . $file, 'one');
        }
        try {
            $before = Target::onDisk($root);
            self::assertEquals($before, Target::onDisk($root));
            self::assertSame(
                [PrereleaseRepair::VERSION, PrereleaseRepair::revision()],
                [$before->version, $before->revision]
            );
            file_put_contents($root . '/202-config/Database/a/b.php', 'two');
            self::assertNotSame($before->package, Target::onDisk($root)->package);
            file_put_contents($root . '/202-config/Database/a/b.php', 'one');
            self::assertSame($before->package, Target::onDisk($root)->package);
            unlink($root . '/202-config/version.php');
            $this->expectExceptionMessage('202-config/version.php');
            Target::onDisk($root);
        } finally {
            ScratchDir::remove($root);
        }
    }
}
