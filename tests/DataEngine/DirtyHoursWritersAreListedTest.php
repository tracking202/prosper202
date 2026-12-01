<?php

declare(strict_types=1);

namespace Tests\DataEngine;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * SEQC-D04 (documentation/invariants/seq-c-queues.md): a writer queues a
 * range for the dirty-hours pass no earlier than its change is visible, or
 * the pass can roll the range up, delete its row, and leave the change out
 * of the reports. Every site that queues does so on the mysqli handle that
 * made the change, after the change in program order, so the row commits
 * with the change or after it. A new site is a new answer to that
 * question: it is listed here with where its change is, or this fails.
 * TrafficSourceOwnersQueueAfterTheirChangeIntegrationTest executes the two
 * writers that queue inside a transaction of many statements.
 */
final class DirtyHoursWritersAreListedTest extends TestCase
{
    /** file => [sites, where the change is] */
    private const SITES = [
        '202-config/DataEngine/RollupRefresh.php' => [1, 'RollupRefresh::queue(): the caller\'s Connection, listed below'],
        '202-config/DataEngine/ClickRollupSql.php' => [1, 'queueRetry(): the caller\'s Connection, after the rollup of a click written on it failed'],
        '202-config/Update/CpcUpdate.php' => [1, 'queueRollup(): inside the transaction of the CPC writes, on its Connection'],
        '202-config/Update/SubidBatch.php' => [1, 'markDirtyHours(): $this->conn, whose conversion repository cleared the clicks and committed'],
        '202-config/class-dataengine.php' => [1, 'processDirtyHours(): the pass itself, not a writer'],
        '202-config/Setup/TrafficSourceOwners.php' => [2, 'repair() and split(): $this->conn, inside the transaction that moves the source or the accounts'],
        'api/v3/Controllers/CampaignsController.php' => [1, 'a Connection on $this->db, after the base update committed on it'],
        'api/v3/Controllers/PpcAccountsController.php' => [1, 'a Connection on $this->db, after parent::update() committed on it'],
        'tracking202/setup/ppc_accounts.php' => [1, 'a Connection on $db, after the account was saved on it'],
        'tracking202/setup/aff_campaigns.php' => [1, 'a Connection on $db, after the campaign was saved on it'],
    ];

    /** How many times $source builds a DirtyHours or calls RollupRefresh::account()/campaign(), read from its tokens. */
    public static function sites(string $source): int
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $name = static function ($t): ?string {
            if (!is_array($t) || !in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
                return null;
            }
            $parts = explode('\\', $t[1]);

            return strtolower(end($parts));
        };
        $count = 0;
        foreach ($tokens as $i => $t) {
            $here = $name($t);
            if ($here === 'dirtyhours' && is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_NEW) {
                $count++;
            }
            if ($here === 'rolluprefresh' && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_DOUBLE_COLON
                && in_array($name($tokens[$i + 2] ?? null), ['account', 'campaign'], true)) {
                $count++;
            }
        }

        return $count;
    }

    public function testEverySiteThatQueuesIsListedWithWhereItsChangeIs(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (str_starts_with($file, 'vendor/') || $file === '202-config/DataEngine/DirtyHours.php') {
                continue;
            }
            $n = self::sites($source);
            if ($n > 0) {
                $found[$file] = $n;
            }
        }
        ksort($found);
        $listed = array_map(static fn (array $site): int => $site[0], self::SITES);
        ksort($listed);

        self::assertSame($listed, $found, 'A site queues dirty hours that is not listed (or a listed one is gone). Queue on the '
            . 'connection that made the change, inside its transaction or after it committed, never before; then list it here.');
    }

    /** @return iterable<string, array{string, int}> */
    public static function spellings(): iterable
    {
        yield 'new' => ['<?php (new DirtyHours($c))->queue(1, 0, 1);', 1];
        yield 'fully qualified' => ['<?php $q = new \\Prosper202\\DataEngine\\DirtyHours($c);', 1];
        yield 'refresh, qualified' => ['<?php \\Prosper202\\DataEngine\\RollupRefresh::account($c, 1, 2, 3);', 1];
        yield 'refresh, imported' => ['<?php RollupRefresh::campaign($c, 1, 2, 3);', 1];
        yield 'case folded' => ['<?php new dirtyhours($c); rolluprefresh::ACCOUNT($c, 1, 2, 3);', 2];
        yield 'a comment names it' => ['<?php // new DirtyHours($c)' . "\n" . '/** RollupRefresh::account() */', 0];
        yield 'a string names it' => ['<?php $s = "new DirtyHours";', 0];
        yield 'another class' => ['<?php new DirtyHourState(); RollupRefresh::other();', 0];
    }

    /** @dataProvider spellings */
    public function testTheScanReadsEverySpelling(string $code, int $sites): void
    {
        self::assertSame($sites, self::sites($code));
    }
}
