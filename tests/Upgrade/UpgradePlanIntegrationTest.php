<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Migration\LiveSchema;
use Prosper202\Database\Migration\Plan;
use Prosper202\Database\Migration\Planner;
use Prosper202\Database\Migration\State;
use Prosper202\Database\Migration\Table;
use Prosper202\Database\Migration\Target;
use Prosper202\Database\Migration\UnreadableSchema;
use Prosper202\Database\PrereleaseRepair;

/**
 * A plan against the upgrade it is a plan of, on a real server: every change
 * it names is made and no other, a plan that no longer holds runs nothing,
 * and neither planning nor a second upgrade writes. From a real 1.9.55
 * database the same is asked by tests/live/upgrade-equals-install.sh.
 *
 * @group integration
 */
final class UpgradePlanIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private static string $database = '';
    private static string $own = '';

    /** Whether the database is as an install leaves it, for the next test to take as it is. */
    private static bool $installed = false;

    /** @var list<string> */
    private array $files = [];

    /** A database of its own: an upgrade changes most of the schema. */
    public static function setUpBeforeClass(): void
    {
        $name = getenv('P202_TEST_DB_NAME');
        if (self::connectScratch() && $name !== false) {
            self::$database = $name;
            self::$own = $name . '_plan';
        }
    }

    protected function setUp(): void
    {
        $db = self::requireScratch();
        if (self::$installed) {
            return;
        }
        self::q('DROP DATABASE IF EXISTS `' . self::$own . '`');
        self::q('CREATE DATABASE `' . self::$own . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
        self::assertTrue($db->select_db(self::$own));
        self::q("SET SESSION sql_mode=''");
        self::assertSame([], (new \Prosper202\Database\SchemaInstaller($db))->install()->errors);
        $seeder = new \Prosper202\Database\DataSeeder($db);
        $seeder->seed();
        $seeder->seedVersion(PrereleaseRepair::VERSION);
        self::$installed = true;
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::$db->select_db(self::$database);
            self::q('DROP DATABASE IF EXISTS `' . self::$own . '`');
            self::$db->close();
            self::$db = null;
        }
    }

    private static function live(): LiveSchema
    {
        return LiveSchema::read(self::requireScratch());
    }

    private static function plan(): Plan
    {
        return Planner::plan(self::live(), Target::onDisk());
    }

    /**
     * As an older version left it: its version, no record of this one's step, and without what an early build of this
     * one had not.
     */
    private static function older(string $version, bool $early = true): void
    {
        self::$installed = false;
        foreach (
            $early ? PrereleaseRepairIntegrationTest::INCOMPLETE_SCHEMA : ['DELETE FROM 202_schema_repairs'] as $sql
        ) {
            self::q($sql);
        }
        self::q("UPDATE 202_version SET version = '$version'");
    }

    /** @return array{returned: bool, refused: bool, writes: array<string, string>, log: string} */
    private function upgrade(Plan $plan): array
    {
        $file = tempnam(sys_get_temp_dir(), 'p202-plan-');
        self::assertNotFalse($file);
        $this->files[] = $file;
        file_put_contents($file, json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
        $proc = proc_open(
            [
                PHP_BINARY,
                '-d',
                'display_errors=stderr',
                '-d',
                'error_log=',
                __DIR__ . '/fixtures/ladder-runner.php',
                '--plan',
                $file,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['P202_TEST_DB_NAME' => self::$own] + getenv()
        );
        self::assertIsResource($proc);
        $out = trim((string) stream_get_contents($pipes[1]));
        $log = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($proc), $log);
        self::assertStringStartsWith('RETURNED {', $out, $log);

        return json_decode(substr($out, strlen('RETURNED ')), true, 8, JSON_THROW_ON_ERROR) + ['log' => $log];
    }

    /** @return array<string, array{string, bool}> */
    public function olderVersions(): array
    {
        return [
            'the version before' => ['1.9.79', true],
            'the version before, with all of this one\'s tables' => ['1.9.79', false],
            'an early build of this one' => ['1.9.80', true],
            'several versions before' => ['1.9.62', true],
            'the oldest described' => ['1.9.55', false],
        ];
    }

    /** @dataProvider olderVersions */
    public function testTheUpgradeMakesEveryChangeThePlanNamesAndNoOther(string $version, bool $early): void
    {
        self::older($version, $early);
        $before = self::live();
        $plan = Planner::plan($before, Target::onDisk());
        self::assertTrue($plan->mayRun(), $plan->why);
        self::assertTrue($plan->described);
        if ($early) {
            self::assertGreaterThan(
                100,
                count(array_merge(...array_map(static fn ($o): array => $o->changes, $plan->operations)))
            );
        }

        $ran = $this->upgrade($plan);
        self::assertSame([true, false], [$ran['returned'], $ran['refused']], $ran['log']);
        self::assertNotSame([], $ran['writes']);
        $after = self::live();
        self::assertSame([], PlanDiff::of(Planner::outcome($before, Target::onDisk()), $after->tables));
        self::assertSame([], $plan->unfinished($after));
        self::assertSame(State::Current, self::plan()->state);

        $again = $this->upgrade(self::plan());
        self::assertSame([true, []], [$again['returned'], $again['writes']], 'a second run writes nothing');
    }

    public function testAnInstallIsWhatItsDefinitionsAskFor(): void
    {
        $plan = self::plan();
        self::assertSame(State::Current, $plan->state, $plan->why);
        self::assertSame(
            [[], [], []],
            [array_map(static fn ($d): array => $d->toArray(), $plan->left), $plan->customizations, $plan->otherTables]
        );
        self::assertSame([], $plan->attached);
        self::assertCount(4, self::live()->attached, 'the foreign keys it has are its own');
    }

    public function testPlanningWritesNothing(): void
    {
        self::older('1.9.79');
        $counted = static fn (): array => array_column(self::requireScratch()->query('SHOW SESSION STATUS WHERE'
            . ' Variable_name REGEXP'
            . " '^(Com_(alter|create|drop|rename|truncate|insert|update|delete|replace|load|lock|analyze)"
            . "|Handler_(write|update|delete)$)'")
            ->fetch_all(MYSQLI_ASSOC), 'Value', 'Variable_name');
        $sums = static function (): array {
            $tables = array_column(self::requireScratch()->query('SHOW TABLES')->fetch_all(), 0);

            return self::requireScratch()->query('CHECKSUM TABLE `' . implode('`, `', $tables) . '`')->fetch_all();
        };
        $rows = $sums();
        $before = $counted();
        self::assertGreaterThan(20, count($before));
        self::q('START TRANSACTION READ ONLY');
        self::plan();
        self::q('COMMIT');
        $now = $counted();
        // Reading information_schema and the counters fills temporary tables of the server's own.
        foreach (array_diff_key($before, ['Handler_write' => 1]) as $name => $value) {
            self::assertSame($value, $now[$name], $name);
        }
        self::assertSame($rows, $sums());
    }

    public function testAPlanThatNoLongerHoldsRunsNothing(): void
    {
        self::older('1.9.79', false);
        $plan = self::plan();
        foreach (
            [
            'another column' => [
                'ALTER TABLE 202_trackers ADD COLUMN theirs int DEFAULT NULL',
                'tables have changed',
                'ALTER TABLE 202_trackers DROP COLUMN theirs',
            ],
            'another key' => [
                'ALTER TABLE 202_trackers ADD KEY theirs (click_cpc)',
                'tables have changed',
                'ALTER TABLE 202_trackers DROP KEY theirs',
            ],
            'another version' => [
                "UPDATE 202_version SET version = '1.9.78'",
                'was at version 1.9.79',
                "UPDATE 202_version SET version = '1.9.79'",
            ],
            'a step begun' => ["INSERT INTO 202_schema_repairs (`repair`, `revision`, `completed_at`) VALUES"
                . " ('part-x', 'begun', 1)",
                'tables have changed', 'DELETE FROM 202_schema_repairs'],
            ] as $since => [$sql, $why, $undo]
        ) {
            self::q($sql);
            $this->refused($plan, $why, $since);
            self::q($undo);
        }
        $this->refused(
            Planner::plan(self::live(), new Target($plan->target->version, $plan->target->revision, 'another build')),
            'files that run the upgrade have changed',
            'other files'
        );
        $free = self::requireScratch()->query("SELECT IS_FREE_LOCK(CONCAT('prosper202_upgrade:', SHA1(DATABASE())))");
        self::assertSame('1', (string) $free->fetch_row()[0], 'the lock is given back');
        self::assertTrue($this->upgrade($plan)['returned'], 'with everything put back it holds again');
    }

    private function refused(Plan $plan, string $why, string $since): void
    {
        $ran = $this->upgrade($plan);
        self::assertSame(
            [false, true, []],
            [$ran['returned'], $ran['refused'], $ran['writes']],
            $since . ': ' . $ran['log']
        );
        self::assertStringContainsString($why, $ran['log'], $since);
        self::assertStringContainsString('nothing was run', $ran['log'], $since);
    }

    public function testWhatIsInTheWayIsNotRunOver(): void
    {
        self::older('1.9.62', false);
        self::q("ALTER TABLE 202_conversion_logs MODIFY ip varchar(64) NOT NULL DEFAULT ''");
        $plan = self::plan();
        self::assertCount(1, $plan->blockers);
        $this->refused($plan, '202_conversion_logs.ip', 'a wider column');
    }

    /** A plan whose promise is not kept: the step is not recorded as finished, so the next run takes it again. */
    public function testAnUpgradeThatDidNotDoAsPlannedSaysSoAndIsNotRecorded(): void
    {
        self::older('1.9.79', false);
        self::row('202_users_pref', ['user_id' => 7, 'user_pref_ad_settings' => 'hide_login']);
        self::q('CREATE TRIGGER undoes BEFORE UPDATE ON 202_users_pref FOR EACH ROW'
            . " SET NEW.user_pref_ad_settings = 'hide_login'");
        $ran = $this->upgrade(self::plan());
        self::assertSame([false, false], [$ran['returned'], $ran['refused']], $ran['log']);
        self::assertStringContainsString(
            'not as planned: 1.9.80/data/_upgrade_retire_hide_login: 1 rows are left to do',
            $ran['log']
        );
        self::assertSame(State::Partial, self::plan()->state);
        self::q('DROP TRIGGER undoes');
        self::assertTrue($this->upgrade(self::plan())['returned']);
        self::assertSame(State::Current, self::plan()->state);
    }

    /** What a kept plan says is compared and never run: its counts are statements. */
    public function testAPlanChangedWhereItWasKeptIsNotRun(): void
    {
        self::older('1.9.79', false);
        $plan = self::plan();
        $fewer = new Plan(...['operations' => array_slice($plan->operations, 0, -1)] + get_object_vars($plan));
        $this->refused($fewer, 'not the one this database and this code give', 'an operation less');

        $kept = $plan->toArray();
        foreach (array_keys($kept['operations']) as $i) {
            $kept['operations'][$i]['remaining'] = 'DROP TABLE 202_trackers';
        }
        $ran = $this->upgrade(Plan::fromArray($kept));
        self::assertTrue($ran['returned'], $ran['log']);
        self::assertArrayHasKey('202_trackers', self::live()->tables);
    }

    public function testAnOperatorsOwnChangesAreWhatTheyWereAfterwards(): void
    {
        self::older('1.9.79');
        self::q("ALTER TABLE 202_ppc_network_variables MODIFY ppc_network_id bigint unsigned NOT NULL");
        self::q(
            "ALTER TABLE 202_aff_campaigns MODIFY aff_campaign_name varchar(120) NOT NULL, ADD COLUMN theirs"
                . " varchar(64) DEFAULT 'x', ADD KEY theirs (theirs)"
        );
        self::q('CREATE TABLE margins (id int NOT NULL PRIMARY KEY, share decimal(5,2)) ENGINE=InnoDB');
        $mine = static fn (): array => [
            self::live()->tables['202_ppc_network_variables']->columns['ppc_network_id']->type,
            self::live()->tables['202_aff_campaigns']->columns['aff_campaign_name']->type,
            self::live()->tables['202_aff_campaigns']->columns['theirs']->toArray(),
            self::live()->tables['202_aff_campaigns']->indexes['theirs']->shape(),
            self::live()->tables['margins']->columns['share']->type,
        ];
        $before = $mine();
        $plan = self::plan();
        self::assertTrue($plan->isCustomized());
        $ran = $this->upgrade($plan);
        self::assertTrue($ran['returned'], $ran['log']);
        self::assertSame($before, $mine());
    }

    /**
     * The server reports int(10) as int (MySQL 8) or as it was declared (MariaDB): a NOT NULL no longer asked for goes
     * on both.
     */
    public function testANotNullNoLongerAskedForIsTakenOffWhateverTheServerCallsTheType(): void
    {
        self::older('1.9.79', false);
        $column = null;
        foreach (PrereleaseRepair::definitions() as $definition) {
            foreach (
                $definition->tableName === '202_conversion_logs' ? Table::declared($definition)->columns : [] as $one
            ) {
                if ($one->nullable && $one->default === null && str_starts_with($one->type, 'int')) {
                    $column = $one->name;
                }
            }
        }
        self::assertNotNull($column);
        self::q("ALTER TABLE 202_conversion_logs MODIFY `$column` int(10) unsigned NOT NULL DEFAULT '0'");
        $ran = $this->upgrade(self::plan());
        self::assertTrue($ran['returned'], $ran['log']);
        self::assertTrue(self::live()->tables['202_conversion_logs']->columns[strtolower($column)]->nullable);
    }

    public function testAnOldReleaseIsUpgradedOnAPlanThatSaysItIsNotAllWrittenDown(): void
    {
        self::older('1.9.5', false);
        $plan = self::plan();
        self::assertFalse($plan->described);
        $ran = $this->upgrade($plan);
        self::assertTrue($ran['returned'], $ran['log']);
    }

    public function testADatabaseThatCannotBeReadIsNotCalledAnything(): void
    {
        self::$installed = false;
        self::q('DROP TABLE 202_version');
        self::assertSame(State::Unreadable, self::plan()->state);
        self::q('CREATE TABLE 202_version (version varchar(50))');
        self::assertSame(State::Unreadable, self::plan()->state);
        self::q("INSERT INTO 202_version VALUES ('1.9.79'), ('1.9.80')");
        try {
            self::plan();
            self::fail('two versions are not one');
        } catch (UnreadableSchema $e) {
            self::assertStringContainsString('2 versions', $e->getMessage());
        }
    }

    public function testWhatIsNoPartOfAnInstallIsNamed(): void
    {
        self::q('CREATE VIEW theirs AS SELECT click_id FROM 202_clicks');
        self::q('CREATE TRIGGER their_trigger BEFORE INSERT ON 202_trackers FOR EACH ROW SET NEW.click_cpc = 0');
        $plan = self::plan();
        self::q('DROP TRIGGER their_trigger');
        self::q('DROP VIEW theirs');
        self::assertSame(['view theirs', 'trigger their_trigger on 202_trackers'], $plan->attached);
        self::assertSame([], $plan->otherTables, 'a view is no table');
        self::assertTrue($plan->isCustomized());
    }

    public function testTheCommandReadsTheInstallsDatabase(): void
    {
        self::older('1.9.79');
        $root = sys_get_temp_dir() . '/p202-plan-' . bin2hex(random_bytes(6));
        $repo = dirname(__DIR__, 2);
        self::assertTrue(mkdir($root . '/bin', 0700, true));
        foreach (['202-config', 'vendor'] as $linked) {
            self::assertTrue(symlink($repo . '/' . $linked, $root . '/' . $linked));
        }
        self::assertTrue(copy($repo . '/bin/p202-upgrade-plan', $root . '/bin/p202-upgrade-plan'));
        $config = '<?php';
        foreach (
            ['dbname' => self::$own, 'dbuser' => getenv(
                'P202_TEST_DB_USER'
            ) ?: 'root', 'dbpass' => (string) getenv('P202_TEST_DB_PASS'),
            'dbhost' => getenv('P202_TEST_DB_HOST') . ':'
                . (getenv('P202_TEST_DB_PORT') ?: '3306')] as $name => $value
        ) {
            $config .= "\n\${$name} = '" . addcslashes($value, "\\'") . "';";
        }
        $call = static function (string ...$arguments) use ($root): array {
            $proc = proc_open(
                [PHP_BINARY, $root . '/bin/p202-upgrade-plan', ...$arguments],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);

            return [proc_close($proc), $out, $err];
        };
        try {
            [$status, , $err] = $call();
            self::assertSame(3, $status);
            self::assertStringContainsString('202-config.php is missing', $err);
            file_put_contents($root . '/202-config.php', $config . "\n");
            [$status, $json, $err] = $call('--json', '--save-schema=' . $root . '/schema.json');
            self::assertSame([0, ''], [$status, $err]);
            self::assertSame(self::plan()->id(), json_decode($json, true, 512, JSON_THROW_ON_ERROR)['id']);
            self::assertSame(
                $json,
                $call('--json', '--schema=' . $root . '/schema.json')[1],
                'from the saved schema it is the same plan'
            );
            file_put_contents($root . '/202-config.php', str_replace(self::$own, self::$own . '_none', $config) . "\n");
            [$status, $out, $err] = $call();
            self::assertSame([3, ''], [$status, $out]);
            self::assertStringContainsString('the database could not be read [errno ', $err);
        } finally {
            array_map(
                'unlink',
                array_filter(
                    [$root . '/202-config', $root . '/vendor', $root . '/bin/p202-upgrade-plan',
                    $root . '/202-config.php',
                    $root . '/schema.json'],
                    'file_exists'
                )
            );
            rmdir($root . '/bin');
            rmdir($root);
        }
    }
}
