<?php

declare(strict_types=1);

namespace Tests\Audit;

use PHPUnit\Framework\TestCase;
use Prosper202\Audit\AuditContext;
use Prosper202\Audit\AuditTables;
use Tests\Support\CallArgs;
use Tests\Support\SourceScan;

/**
 * Every write of the pages and the API is in the audit log or is listed with
 * the reason it is not: the tables, the connections and the entry points.
 * Each list here only shrinks.
 */
final class AuditCoversEveryTableTest extends TestCase
{
    /** How many tables AuditTables leaves out, the log's own three included. Lower it when one is added to the log. */
    private const NOT_AUDITED = 186;

    /** Files that open a connection of their own, and why the log need not see it. */
    private const OPENS_A_CONNECTION = [
        '202-config-sample.php' => 'the read replica; the primary is of the class the bootstrap names',
        '202-config/Audit/AuditTrail.php' => 'the audited connections',
        '202-config/Backup/BackupCli.php' => 'the empty database a backup is put into',
        '202-config/Backup/BackupRunner.php' => 'reads the database, and writes the record of the backup',
        '202-config/Database/Migration/PlanCli.php' => 'reads the schema; the server refuses a write on it',
        '202-config/Install/DatabaseLogin.php' => 'the installer, before there is an account, and the server\'s administrator',
        '202-config/Setup/PreflightProbe.php' => 'asks the server its version and whether it partitions; writes nothing',
        '202-config/connect2.php' => 'the click path and the public endpoints',
        '202-config/functions-setup-config.php' => 'tries the credentials an install is given',
        '202-config/setup-config.php' => 'before there is a database',
        'build/staging-config.sample.php' => 'a config of the build',
        'build/test-install-config.php' => 'a config of the build',
    ];

    /** Served files on connect2.php, which is not audited: nobody signed in asks these to write. */
    private const PUBLIC_ENTRY_POINTS = [
        'api/v1/reports/index.php' => 'reads; its two writes go through legacy_audited_write()',
        'api/v1/setup-endpoint.php' => 'reads',
        'api/v2/categories/index.php' => 'reads',
        'api/v2/reports/index.php' => 'reads',
        'tracking202/redirect/cl.php' => 'the click path',
        'tracking202/redirect/cl2.php' => 'the click path',
        'tracking202/redirect/dl.php' => 'the click path',
        'tracking202/redirect/go.php' => 'the click path',
        'tracking202/redirect/lp.php' => 'the click path',
        'tracking202/redirect/lpc.php' => 'the click path',
        'tracking202/redirect/off.php' => 'the click path',
        'tracking202/redirect/offrtr.php' => 'the click path',
        'tracking202/redirect/pci.php' => 'the click path',
        'tracking202/redirect/pt.php' => 'the click path',
        'tracking202/redirect/rtr.php' => 'the click path',
        'tracking202/static/get_custom_vars.php' => 'the click path',
        'tracking202/static/gpb.php' => 'a postback; the inbound log keeps it',
        'tracking202/static/gpx.php' => 'a pixel; the inbound log keeps it',
        'tracking202/static/landing.php' => 'the click path',
        'tracking202/static/p13n.php' => 'a visitor\'s page',
        'tracking202/static/p13n_event.php' => 'a visitor\'s page',
        'tracking202/static/pb.php' => 'a postback; the inbound log keeps it',
        'tracking202/static/px.php' => 'a pixel; the inbound log keeps it',
        'tracking202/static/record.php' => 'the click path',
        'tracking202/static/record_adv.php' => 'the click path',
        'tracking202/static/record_simple.php' => 'the click path',
        'tracking202/static/upx.php' => 'a pixel; the inbound log keeps it',
        // On connect.php, and left out there by their directory.
        'tracking202/static/cb202.php' => 'a payment notification; the inbound log keeps it',
        'tracking202/static/digistore24.php' => 'a payment notification; the inbound log keeps it',
        'tracking202/static/jvzoo.php' => 'a payment notification; the inbound log keeps it',
        'tracking202/static/paykickstart.php' => 'a payment notification; the inbound log keeps it',
        'tracking202/static/shopify.php' => 'a payment notification; the inbound log keeps it',
        'tracking202/static/stripe.php' => 'a payment notification; the inbound log keeps it',
        'tracking202/static/zpn.php' => 'a payment notification; the inbound log keeps it',
    ];

    /** What ServerStateStore writes to a file, and which of it somebody asked for. */
    private const STORE_WRITES = [
        'createJob' => 'SyncController',
        'stageWriteChange' => 'StagedChangesController',
        'updateStagedChange' => 'StagedChangesController',
        'saveJob' => 'state of a job whose start, run and cancel are logged',
        'appendJobEvent' => 'the job\'s own log',
        'settleJob' => 'housekeeping', 'pruneSettledJobs' => 'housekeeping', 'pruneSetAside' => 'housekeeping',
        'dismissRestoreNotices' => 'hides a notice', 'recordChanges' => 'the change feed', 'appendAudit' => 'the sync audit',
        'reserveIdempotent' => 'a replay guard', 'releaseIdempotent' => 'a replay guard',
        'markIdempotentIndeterminate' => 'a replay guard', 'putIdempotent' => 'a replay guard',
        'issuePruneToken' => 'a short-lived token', 'validatePruneToken' => 'a short-lived token',
        'issueConnectCode' => 'a short-lived code; the key it becomes is logged', 'consumeConnectCode' => 'a short-lived code',
        'saveSyncManifest' => 'state of a sync', 'incrementMetric' => 'a counter', 'startSpan' => 'a trace', 'endSpan' => 'a trace',
        'pruneStaleRateLimits' => 'housekeeping', 'reserveQuotaWindow' => 'a rate limit', 'refundQuota' => 'a rate limit',
        'consumeRateLimit' => 'a rate limit',
    ];

    /** @return array<string, list<string>> table => columns */
    private static function schema(): array
    {
        $tables = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (!str_starts_with($path, '202-config/Database/Tables/')) {
                continue;
            }
            $class = 'Prosper202\\Database\\Tables\\' . basename($path, '.php');
            foreach ($class::getDefinitions() as $definition) {
                preg_match_all('/^\s*`(\w+)`\s/m', $definition->createStatement, $m);
                $tables[$definition->tableName] = array_map(strtolower(...), $m[1]);
            }
        }

        return $tables;
    }

    public function testEveryTableIsLoggedOrListedWithTheReasonItIsNot(): void
    {
        $schema = self::schema();
        self::assertGreaterThan(230, count($schema));
        $known = array_merge(array_keys(AuditTables::ENTITIES), array_keys(AuditTables::NOT_AUDITED));
        self::assertSame(
            [],
            array_values(array_diff(array_keys($schema), $known)),
            'Add the table to AuditTables::ENTITIES. NOT_AUDITED is for one nobody signed in writes, or that is itself the record.'
        );
        self::assertSame([], array_values(array_diff($known, array_keys($schema))), 'AuditTables names a table the schema has not');
        self::assertSame([], array_values(array_intersect(array_keys(AuditTables::ENTITIES), array_keys(AuditTables::NOT_AUDITED))));
        self::assertSame(self::NOT_AUDITED, count(AuditTables::NOT_AUDITED), 'an audited table does not move here; the count goes up only with a new table, and its reason');
    }

    public function testEveryColumnNamedIsOne(): void
    {
        $schema = self::schema();
        foreach (AuditTables::ENTITIES as $table => [$entity, $id]) {
            self::assertMatchesRegularExpression('/\A[a-z0-9-]{1,64}\z/', $entity);
            if ($id !== null) {
                self::assertContains($id, $schema[$table], "$table.$id");
            }
        }
        foreach ([AuditTables::QUIET_COLUMNS, AuditTables::MACHINE_COLUMNS] as $list) {
            foreach ($list as $table => $columns) {
                self::assertSame([], array_values(array_diff($columns, $schema[$table])), $table);
            }
        }
    }

    public function testATableNobodyListedIsLoggedUnderItsOwnName(): void
    {
        self::assertSame(['entity' => 'new-thing', 'id' => null], AuditTables::entityOf('202_new_thing', ['a'], 'update', AuditContext::SYSTEM));
        self::assertTrue(AuditTables::watches(['202_new_thing']));
        self::assertFalse(AuditTables::watches(['202_sessions']));
    }

    public function testNoOtherFileOpensAConnection(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (str_starts_with($path, '202-config/PHPStan/')) {
                continue;
            }
            $tokens = array_values(array_filter(token_get_all($source), static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
            foreach ($tokens as $i => $token) {
                $name = is_array($token) ? strtolower(ltrim($token[1], '\\')) : '';
                $before = $tokens[$i - 1] ?? null;
                if (
                    (is_array($before) && $before[0] === T_NEW && in_array($name, ['mysqli', 'pdo'], true))
                    || (in_array($name, ['mysqli_connect', 'mysqli_real_connect', 'mysqli_init', 'real_connect'], true) && ($tokens[$i + 1] ?? null) === '(')
                    || ($name === 'auditedmysqli' && is_array($before) && $before[0] === T_NEW)
                ) {
                    $found[$path] = true;
                }
            }
        }
        ksort($found);
        $listed = array_keys(self::OPENS_A_CONNECTION);
        sort($listed);
        self::assertSame($listed, array_keys($found), 'what is written on a connection of its own is not in the audit log');
    }

    /** A commit follows an audited write, and resets both on the handle: AuditedMysqli::insertIdOf() and affectedRowsOf() keep them. */
    public function testNoPageReadsTheInsertIdOffTheConnection(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (str_starts_with($path, '202-config/migrations/') || $path === '202-config/Audit/AuditedMysqli.php') {
                continue;
            }
            if (preg_match_all('/(?:\$(?:this->)?(?:db|dbGlobal|mysqli|link|write|connection|conn)|\bwriteConnection\(\)|getConnection\(\))\s*\??->\s*(?:insert_id|affected_rows)\b/', self::code($source), $m) > 0) {
                $found[$path] = count($m[0]);
            }
        }
        ksort($found);
        self::assertSame([
            '202-config/Database/Connection.php' => 1,
            '202-config/Ltv/MysqlCustomerRepository.php' => 1,
            // On 202_dataengine_job, which is not in the log.
            '202-cronjobs/process_dataengine_job.php' => 1,
        ], $found);
    }

    public function testEveryServedFileIsOnTheAuditedBootstrapOrListed(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (preg_match('~\A(?:202-config|api/v3|build|cli|scripts|bin)/~', $path) === 1 || $path === 'phpstan-legacy-stubs.php') {
                continue;
            }
            $code = self::code($source);
            $static = preg_match('~\Atracking202/(?:static|redirect)/~', $path) === 1;
            if (
                preg_match('~(?:include|require)[^;]*connect2\.php~', $code) === 1
                || ($static && preg_match('~(?:include|require)[^;]*connect\.php~', $code) === 1)
            ) {
                $found[] = $path;
            }
        }
        $listed = array_keys(self::PUBLIC_ENTRY_POINTS);
        sort($found);
        sort($listed);
        self::assertSame($listed, $found, 'use 202-config/connect.php, whose connection keeps the audit log');

        $connect = self::code((string) file_get_contents(SourceScan::repoRoot() . '/202-config/connect.php'));
        self::assertStringContainsString("AuditTrail::watchPage(", $connect);
        self::assertStringNotContainsString('REQUEST_URI', substr($connect, (int) strpos($connect, '$p202Script ='), 700), 'the visitor spells the URL');
        $api = self::code((string) file_get_contents(SourceScan::repoRoot() . '/api/v3/index.php'));
        self::assertLessThan(strpos($api, '$db = Bootstrap::db()'), strpos($api, 'AuditTrail::watch('));
    }

    public function testWhatTheApiKeepsInFilesIsLoggedOrListed(): void
    {
        $source = self::code(SourceScan::phpFiles()['api/v3/Support/ServerStateStore.php']);
        $writes = [];
        foreach (preg_split('/(?=\bfunction\s+\w+\s*\()/', $source) ?: [] as $i => $body) {
            if ($i === 0 || preg_match('/\Afunction\s+(\w+)/', $body, $m) !== 1 || !(new \ReflectionMethod(\Api\V3\Support\ServerStateStore::class, $m[1]))->isPublic()) {
                continue;
            }
            if (preg_match('/->(?:mutateJsonFile|writeJsonFileAtomic|unlink\w*)\(|\b(?:file_put_contents|unlink|rename|removeTree)\(/', $body) === 1) {
                $writes[] = $m[1];
            }
        }
        sort($writes);
        $listed = array_keys(self::STORE_WRITES);
        sort($listed);
        self::assertSame($listed, $writes);

        foreach (['createJob' => 'SyncController', 'stageWriteChange' => 'StagedChangesController'] as $method => $class) {
            $code = self::code(SourceScan::phpFiles()["api/v3/Controllers/$class.php"]);
            $audited = array_filter(CallArgs::calls($code, ['audited']), static fn (array $call): bool => array_filter(
                $call['args'],
                static fn (array $argument): bool => str_contains(CallArgs::text($argument), '->store->' . $method . '(')
            ) !== []);
            self::assertCount(1, $audited, $method);
            self::assertSame(1, substr_count($code, '->store->' . $method . '('), "$method() is called through audited() alone");
        }
        $index = self::code(SourceScan::phpFiles()['api/v3/index.php']);
        self::assertSame(2, substr_count($index, '->auditedBy($auditLine)'));
    }

    /** Append-only: nothing changes a line or an entry, and only the retention setting removes lines. */
    public function testOnlyRetentionRemovesALine(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            $code = self::code($source);
            if (preg_match_all('/\b(UPDATE|DELETE\s+(?:\w+\s+)?FROM|REPLACE(?:\s+INTO)?|TRUNCATE(?:\s+TABLE)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|ON\s+DUPLICATE\s+KEY)[^;]{0,200}?\b202_audit_(log|chain)\b/i', $code, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $hit) {
                    $found[] = "$path: " . strtoupper(strtok($hit[1], ' ')) . ' ' . $hit[2];
                }
            }
            if (
                preg_match('/AUDIT_(?:LOG|CHAIN)\b/', $code) === 1
                && !in_array($path, ['202-config/Database/Schema/TableRegistry.php', '202-config/Database/Tables/AuditLogTables.php'], true)
            ) {
                $found[] = "$path names the tables by constant";
            }
        }
        self::assertSame(['202-config/Audit/AuditRetention.php: DELETE log'], $found);
    }

    /** $source without its comments. */
    private static function code(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
        }

        return $code;
    }
}
