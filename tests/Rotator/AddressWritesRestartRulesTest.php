<?php

declare(strict_types=1);

namespace Tests\Rotator;

use Api\V3\Controller;
use PHPUnit\Framework\TestCase;
use Prosper202\Rotator\RuleSplitTime;
use Tests\Support\AssembledStrings;
use Tests\Support\SourceScan;

/**
 * Every write of where a stored campaign or landing page sends visitors
 * (RuleSplitTime::ADDRESS) restarts the split tests that send to it
 * (RuleSplitTime::withAddressWrite()), or is listed with why it need not.
 *
 * A write is an UPDATE, a REPLACE or an ON DUPLICATE KEY UPDATE of either
 * table that names an address column, or whose columns the scan cannot read.
 * An INSERT makes a record no rule names yet. Not seen: a statement whose
 * table is built at runtime. The v3 API's are (tableName()), so its
 * controllers are asked instead, and the other builder (TableConfig) is held
 * to having no caller. That each listed write runs inside the call is
 * SplitWinnerServedIntegrationTest's to show, which edits a URL every way
 * there is.
 */
final class AddressWritesRestartRulesTest extends TestCase
{
    /** file => [its address writes, its calls of withAddressWrite(), why] */
    private const WRITERS = [
        'tracking202/setup/aff_campaigns.php' => [1, 1, 'Setup › Campaigns, an edit'],
        'tracking202/setup/landing_pages.php' => [1, 1, 'Setup › Landing Pages, an edit'],
        'api/v1/functions.php' => [2, 1, "the WordPress plugin's page, advanced and simple, both through one closure"],
        'api/v3/Controllers/CampaignsController.php' => [1, 1, 'the links alone (linksIn(): app_registration_id, attribution_model_id);'
            . ' the call is in writeRow(), which the base runs its own UPDATE in'],
        '202-config/functions-upgrade.php' => [2, 0, 'the steps from 1.3.2 and 1.9.54, run before 1.9.82 adds the time'],
        '202-config/Setup/LandingPageUrlRepair.php' => [1, 0, 'the 1.9.80 step, run before 1.9.82 adds the time'],
    ];

    private const COLUMNS = [
        '202_aff_campaigns' => 'aff_campaign_url(?:_[2-5])?|aff_campaign_rotate',
        '202_landing_pages' => 'landing_page_url',
    ];

    public function testEveryAddressWriteRestartsTheRulesOrIsListed(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            $writes = count(self::writes($source));
            if ($writes > 0) {
                $found[$path] = [$writes, self::calls($source)];
            }
        }
        $listed = array_map(static fn (array $w): array => [$w[0], $w[1]], self::WRITERS);
        ksort($found);
        ksort($listed);

        self::assertSame($listed, $found, 'Run a write of where a campaign or landing page sends visitors inside'
            . ' RuleSplitTime::withAddressWrite(), add it to SplitWinnerServedIntegrationTest::addressWriters(), and list it here.');
    }

    public function testTheColumnsAreTheOnesTheRulesRestartFor(): void
    {
        foreach (RuleSplitTime::ADDRESS as $table => $columns) {
            foreach ($columns as $column) {
                self::assertMatchesRegularExpression('/\A(?:' . self::COLUMNS[$table] . ')\z/', $column);
            }
        }
        self::assertSame(array_keys(RuleSplitTime::ADDRESS), array_keys(self::COLUMNS));
    }

    /** create(), update(), bulk-upsert and an applied proposal all write through writeRow(). */
    public function testTheApiControllersRestartTheRulesInTheirRowWrite(): void
    {
        $holders = [];
        foreach (glob(SourceScan::repoRoot() . '/api/v3/Controllers/*.php') ?: [] as $file) {
            $class = 'Api\\V3\\Controllers\\' . basename($file, '.php');
            if (!is_subclass_of($class, Controller::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $table = (new \ReflectionMethod($class, 'tableName'))->invoke((new \ReflectionClass($class))->newInstanceWithoutConstructor());
            if (!isset(RuleSplitTime::ADDRESS[$table])) {
                continue;
            }
            $holders[] = $table;
            $method = new \ReflectionMethod($class, 'writeRow');
            self::assertSame($class, $method->getDeclaringClass()->getName(), "$class writes $table without restarting the rules that send there");
            $body = implode('', array_slice((array) file($file), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
            self::assertSame(1, self::calls('<?php ' . $body), $class);
        }
        sort($holders);
        self::assertSame(array_keys(RuleSplitTime::ADDRESS), $holders);
    }

    public function testTheGenericRepositoryWritesNoTableInTheApp(): void
    {
        $callers = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (preg_match('/\bnew\s+\\\\?(?:[\w\\\\]*\\\\)?(?:TableConfig|MysqlCrudRepository)\s*\(/i', self::code($source)) === 1) {
                $callers[] = $path;
            }
        }
        self::assertSame([], $callers, 'it builds its UPDATE from a table name this scan does not see');
    }

    public function testTheScanSeesEachShapeOfAWrite(): void
    {
        foreach ([
            '$db->query("UPDATE 202_aff_campaigns SET aff_campaign_url = \'x\' WHERE aff_campaign_id = 1");',
            '$db->query("UPDATE `202_aff_campaigns` AS c JOIN 202_users u USING (user_id) SET c.`aff_campaign_payout` = 1, c.`aff_campaign_url_3` = \'x\'");',
            '$db->query("update low_priority 202_users u, 202_aff_campaigns c set c.aff_campaign_rotate = 1");',
            '$sql = "UPDATE `202_landing_pages` SET"; $sql .= "landing_page_url = \'x\'";',
            '$sql = "UPDATE 202_landing_pages SET $set WHERE landing_page_id = 1";',
            '$sql = "UPDATE 202_landing_pages SET landing_page_time = 1, " . $more;',
            '$sql = "REPLACE INTO 202_landing_pages (landing_page_id, landing_page_url) VALUES (1, \'x\')";',
            '$sql = "INSERT INTO 202_aff_campaigns (aff_campaign_id) VALUES (1) ON DUPLICATE KEY UPDATE aff_campaign_url = \'x\'";',
        ] as $shape) {
            self::assertCount(1, self::writes('<?php ' . $shape), $shape);
        }
        foreach ([
            '$sql = "SELECT aff_campaign_url FROM 202_aff_campaigns FOR UPDATE";',
            '$sql = "UPDATE 202_aff_campaigns SET aff_campaign_payout = $payout WHERE aff_campaign_url = \'x\'";',
            '$sql = "UPDATE 202_landing_page_split_tests SET landing_page_url = 1";',
            '$sql = "INSERT INTO 202_landing_pages SET landing_page_url = \'x\'";',
        ] as $shape) {
            self::assertSame([], self::writes('<?php ' . $shape), $shape);
        }
        self::assertSame(2, self::calls('<?php RuleSplitTime::withAddressWrite($a); \Prosper202\Rotator\RuleSplitTime::withAddressWrite(1); // RuleSplitTime::withAddressWrite()'));
    }

    /** @return list<int> the lines of $source's address writes */
    private static function writes(string $source): array
    {
        $lines = [];
        foreach (AssembledStrings::of($source) as ['line' => $line, 'text' => $text]) {
            foreach (self::COLUMNS as $table => $columns) {
                $name = "`?$table`?(?![\\w])";
                $set = match (true) {
                    preg_match("/\\A\\s*UPDATE\\b[^;]*?$name.*?\\bSET\\b(.*?)(?:\\bWHERE\\b|\\z)/is", $text, $m) === 1 => $m[1] === '' ? AssembledStrings::UNREAD : $m[1],
                    preg_match("/\\A\\s*INSERT\\b.*?$name.*?\\bON\\s+DUPLICATE\\s+KEY\\s+UPDATE\\b(.*)/is", $text, $m) === 1 => $m[1],
                    preg_match("/\\A\\s*REPLACE\\b[^(]*?$name/is", $text) === 1 => AssembledStrings::UNREAD,
                    default => null,
                };
                // A column it names, or one it leaves to be read elsewhere.
                if ($set !== null && preg_match('/(?:\A|,)\s*(?:`?\w+`?\.)?`?(?:(?:' . $columns . ')`?\s*=|' . AssembledStrings::UNREAD . '|\z)/i', $set) === 1) {
                    $lines[] = $line;
                }
            }
        }

        return $lines;
    }

    private static function calls(string $source): int
    {
        return SourceScan::countMatches('/\bRuleSplitTime::withAddressWrite\(/', self::code($source), 'a source');
    }

    private static function code(string $source): string
    {
        return implode('', array_map(
            static fn (\PhpToken $t): string => $t->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $t->text,
            \PhpToken::tokenize($source)
        ));
    }
}
