<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AdClickIdColumns;
use Prosper202\Click\ClickRecord;
use Prosper202\Database\Connection;
use Tests\Support\SourceScan;

/**
 * Every statement of the served tree that names the gclid names every other
 * ad click id a click keeps (ClickRecord::AD_CLICK_IDS), or its file lists
 * it in APART with why.
 *
 * The msclkid and fbclid had tables (202_bing, 202_facebook), tokens and a
 * token read, and no version in this repository's history wrote them: their
 * writers were connect2.php functions nothing called, so [[msclkid]] and
 * [[fbclid]] filled with nothing, with no failure anywhere, until 1.9.79
 * put them in this list. A click id is carried by many
 * lists (the request's defaults, the writer, the tokens, the token reads,
 * the landing page script, the API's columns, the Visitors download), and
 * an id missing from one is silent in every direction. The gclid is in all
 * of them, so a list that names it is one the others belong in: adding a
 * name to AD_CLICK_IDS makes this report every list it is not in.
 *
 * A statement is the tokens between two `;`, `{` or `}`; a page's inline
 * markup (the landing page's script) is read chunk by chunk between its PHP
 * tags. Only string literals and markup are read, so a comment that names
 * the ids satisfies nothing, and a statement that builds the name another
 * way is not seen. AdClickIdColumns::of(), which builds its SELECT from a
 * list, is run instead.
 */
final class AdClickIdsTravelTogetherTest extends TestCase
{
    /**
     * file => [how many of its statements name the gclid alone, why]. The
     * count is held exactly.
     *
     * @var array<string, array{int, string}>
     */
    private const APART = [
        'api/v3/Apps/Android/InstallClassifier.php' => [2, "the Play install referrer's gclid, not a click's"],
        'api/v3/Apps/Android/InstallIntake.php' => [3, "the Play install referrer's gclid, on 202_app_installs"],
        'api/v3/Apps/Android/ReferrerParser.php' => [1, "the Play install referrer's fields"],
        'api/v3/Controllers/AppInstallsController.php' => [2, "GET /apps/{id}/installs: the install referrer's gclid"],
        '202-config/Privacy/PersonData.php' => [1, "202_app_installs.gclid, blanked with the rest of the install referrer; the click's ids go in MysqlClickRepository::forgetVisitorDetails()"],
        '202-config/Database/Tables/AppTables.php' => [1, "202_app_installs.gclid, the install referrer's"],
        '202-config/functions-upgrade.php' => [2, 'the rungs that created 202_google and widened its gclid: frozen,'
            . ' and the 1.9.79 rung reconciles the table to its definition'],
        '202-config/connect2.php' => [2, 'replaceTrackerPlaceholders() reads the ids 1.9.79 added apart'
            . ' (AdClickIdColumns::of()); getPrePopVars() stops the gclid from being passed on, and the'
            . ' others are passed on as they were before 1.9.79'],
        '202-config/static-endpoint-helpers.php' => [1, 'p202PostbackClickSql(): gpb.php and upx.php read the ids'
            . ' 1.9.79 added apart (AdClickIdColumns::of())'],
        '202-config/Conversion/TrafficSourcePixels.php' => [1, 'clickTokens() reads the ids 1.9.79 added apart'
            . ' (AdClickIdColumns::of())'],
        '202-config/Click/AdClickIdColumns.php' => [1, 'rowJoin() picks the click\'s one 202_google row by the'
            . ' gclid, the second column of the table\'s key; the ids beside it are read with sql()'],
        '202-config/Click/MysqlClickRepository.php' => [3, "writeGoogleRow(): the rows a database the 1.9.79"
            . " or 1.9.80 upgrade has not reached takes; forgetVisitorDetails(): leaves one row a click, whose ids it then blanks"],
        '202-config/OfflineConversion/Format.php' => [3, 'the offline conversion import files: Google takes the'
            . ' gclid, gbraid and wbraid, Microsoft the msclkid, and neither imports a ttclid or an fbclid'],
        '202-config/OfflineConversion/OfflineExport.php' => [1, 'reads the ids the import files carry'
            . ' (Format::idColumns())'],
        'tracking202/setup/offline_conversions.php' => [1, 'says which ids each import file carries'],
        '202-config/Destinations/GoogleAdsDestination.php' => [5, 'the Google Ads upload: Google matches a click'
            . ' by gclid, wbraid or gbraid only, and never takes a ttclid, msclkid or fbclid'],
        '202-config/Destinations/GoogleDataManager.php' => [1, 'answer(): the click id a test fire makes up is a gclid,'
            . ' the one thing Google may refuse of it'],
        'tracking202/setup/destinations.php' => [1, 'says which ids a Google Ads upload carries'],
        '202-config/Destinations/Capi/PayloadCheck.php' => [4, 'checks a Google Ads or Data Manager body someone pasted:'
            . ' Google matches only its own ids'],
        '202-config/Click/ParallelTrackingClick.php' => [1, 'finds the click Google Ads parallel tracking'
            . ' recorded: Google appends the gclid to both the template and the final URL'],
        'tracking202/static/record_simple.php' => [2, 'ParallelTrackingClick::hold() and find() by the visit\'s gclid'],
        'tracking202/static/record_adv.php' => [2, 'as record_simple.php'],
        '202-config/Links/TrackingLinkLint.php' => [5, 'Check Links: Google Ads\' own row (its click id) and its'
            . ' macros, beside each other platform\'s; CLICK_IDS names every id; AUTO_TAG_IDS and the two'
            . ' auto-tagging warnings name only the ids that give Google Analytics a source by themselves'],
    ];

    public function testEveryStatementThatNamesTheGclidNamesEveryAdClickId(): void
    {
        $others = array_values(array_diff(array_keys(ClickRecord::AD_CLICK_IDS), ['gclid']));
        self::assertNotSame([], $others, 'AD_CLICK_IDS names the ids beside the gclid');

        $unlisted = [];
        $counts = [];
        $seen = 0;
        foreach (SourceScan::phpFiles() as $file => $source) {
            foreach (self::sites($source) as [$line, $text]) {
                if (!self::names($text, 'gclid')) {
                    continue;
                }
                $seen++;
                $missing = array_values(
                    array_filter($others, static fn (string $id): bool => !self::names($text, $id))
                );
                if ($missing === []) {
                    continue;
                }
                $counts[$file] = ($counts[$file] ?? 0) + 1;
                if (!isset(self::APART[$file])) {
                    $unlisted[] = "$file:$line names the gclid and not " . implode(', ', $missing);
                }
            }
        }

        self::assertGreaterThanOrEqual(20, $seen, 'the scan finds the statements that name the gclid');
        self::assertSame(
            [],
            $unlisted,
            'A statement names the gclid and not every other ad click id a click keeps'
            . ' (ClickRecord::AD_CLICK_IDS). Carry them all, or list the file in APART with why.'
        );
        $listed = array_map(static fn (array $entry): int => $entry[0], self::APART);
        ksort($listed);
        ksort($counts);
        self::assertSame($listed, $counts, 'APART holds each file\'s count exactly: lower it when one goes');
    }

    /**
     * 202_bing and 202_facebook, which no version in this repository's
     * history wrote, are named only where they are kept: a statement that
     * read them would read nothing, as the token read did until 1.9.79, and
     * one that wrote them would be a second home for an id 202_google keeps.
     * file => [how many times it names them, why], held exactly.
     */
    private const LEGACY_TABLES = [
        '202-config/Audit/AuditTables.php' => [2, 'the list of the tables the audit log keeps or leaves out, by name'],
        '202-config/Database/Schema/TableRegistry.php' => [2, 'their names'],
        '202-config/Database/Tables/TrackingTables.php' => [4, 'their definitions, which the installer creates'],
        '202-config/functions-upgrade.php' => [2, 'the frozen rungs that created them'],
        '202-config/Click/ClickRetention.php' => [2, 'deletes any rows an earlier version left, with their clicks'],
    ];

    public function testTheTablesNoVersionWroteAreNamedOnlyWhereTheyAreKept(): void
    {
        $counts = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            $tokens = token_get_all($source);
            foreach ($tokens as $i => $token) {
                if (!is_array($token)) {
                    continue;
                }
                $named = 0;
                if (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    $named = preg_match_all('/(?<![A-Za-z0-9_])202_(?:bing|facebook)(?![A-Za-z0-9_])/i', $token[1]);
                } elseif (
                    $token[0] === T_STRING && in_array($token[1], ['BING', 'FACEBOOK'], true)
                    && ($tokens[$i - 1][0] ?? null) === T_DOUBLE_COLON
                    && str_ends_with((string) ($tokens[$i - 2][1] ?? ''), 'TableRegistry')
                ) {
                    $named = 1;
                }
                if ($named > 0) {
                    $counts[$file] = ($counts[$file] ?? 0) + $named;
                }
            }
        }

        $listed = array_map(static fn (array $entry): int => $entry[0], self::LEGACY_TABLES);
        ksort($listed);
        ksort($counts);
        self::assertSame(
            $listed,
            $counts,
            'A file names 202_bing or 202_facebook: a click\'s msclkid and fbclid are 202_google\'s'
            . ' (ClickRecord::AD_CLICK_IDS), and nothing writes those tables. List it with why, or read 202_google.'
        );
    }

    /** Each id the click keeps is a 202_google column, and a token the URLs fill. */
    public function testEachIdIsAColumnAndAToken(): void
    {
        $google = \Prosper202\Database\Tables\TrackingTables::google()->createStatement;
        $pixels = (new \ReflectionClass(\Prosper202\Conversion\TrafficSourcePixels::class))->getConstant('TOKENS');
        self::assertIsArray($pixels);
        foreach (array_keys(ClickRecord::AD_CLICK_IDS) as $id) {
            self::assertMatchesRegularExpression('/^\s*`' . $id . '`\s/m', $google, "202_google has no $id column");
            self::assertArrayHasKey($id, $pixels, "[[$id]] is not a token TrafficSourcePixels fills");
        }
    }

    /**
     * AdClickIdColumns::of() builds its SELECT from ADDED and names no gclid, so the scan above
     * cannot see it: run it, and read the columns it asks for and the keys it answers.
     */
    public function testOfReadsEveryAdClickIdButTheGclid(): void
    {
        $others = array_values(array_diff(array_keys(ClickRecord::AD_CLICK_IDS), ['gclid']));
        sort($others);
        $db = new class () extends \mysqli {
            /** @var list<string> */
            public array $prepared = [];

            public function __construct()
            {
                // No server.
            }

            #[\ReturnTypeWillChange]
            public function prepare(string $query): object
            {
                $this->prepared[] = $query;

                // The window before the upgrade, so of() answers each id it reads as none.
                throw new \mysqli_sql_exception("Unknown column 'gbraid' in 'field list'", 1054);
            }
        };
        $ids = AdClickIdColumns::of(new Connection($db), 1);

        self::assertCount(1, $db->prepared, 'of() reads the ids in one statement');
        self::assertSame(
            1,
            preg_match('/\ASELECT (.+) FROM 202_google WHERE click_id = \?\z/', $db->prepared[0], $select),
            $db->prepared[0]
        );
        $selected = [];
        foreach (explode(', ', $select[1]) as $column) {
            self::assertSame(1, preg_match('/\AMAX\((\w+)\) AS (\w+)\z/', $column, $max), $column);
            self::assertSame($max[1], $max[2], $column);
            $selected[] = $max[1];
        }
        sort($selected);
        self::assertSame(
            $others,
            $selected,
            'AdClickIdColumns::of() selects every ad click id but the gclid (ClickRecord::AD_CLICK_IDS):'
            . ' a new one goes in ADDED, with the upgrade window it needs'
        );
        $answered = array_keys($ids);
        sort($answered);
        self::assertSame($others, $answered, 'AdClickIdColumns::of() answers every ad click id but the gclid');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function plantedSites(): iterable
    {
        yield 'a list of every id' => [
            "<?php \$ids = ['gclid', 'gbraid', 'wbraid', 'ttclid', 'msclkid', 'fbclid', 'oppref'];",
            true,
        ];
        yield 'a list that lacks one' => [
            "<?php \$ids = ['gclid', 'gbraid', 'wbraid', 'ttclid', 'msclkid', 'fbclid'];",
            false,
        ];
        yield 'a list that lacks the first of the others' => [
            "<?php \$ids = ['gclid', 'wbraid', 'ttclid', 'msclkid', 'fbclid', 'oppref'];",
            false,
        ];
        yield 'a statement across lines' => [
            "<?php f('gclid',\n 'gbraid',\n 'wbraid',\n 'ttclid',\n 'msclkid',\n 'fbclid',\n 'oppref');",
            true,
        ];
        yield 'SQL that lacks them' => ['<?php $sql = "SELECT g.gclid FROM 202_google AS g";', false];
        yield 'markup that lacks one' => [
            "<?php ?>\n\"gclid=\" + a, \"gbraid=\" + b, \"wbraid=\" + c, \"ttclid=\" + d, \"msclkid=\" + e,\n",
            false,
        ];
        yield 'markup that has them' => [
            "<?php ?>\n\"gclid=\" + a, \"gbraid=\" + b, \"wbraid=\" + c, \"ttclid=\" + d, \"msclkid=\" + e,"
                . " \"fbclid=\" + f, \"oppref=\" + g\n",
            true,
        ];
        yield 'a comment does not count' => [
            "<?php // gbraid wbraid ttclid msclkid fbclid oppref\n\$a = 'gclid';",
            false,
        ];
        yield 'another statement does not count' => [
            "<?php \$a = 'gclid'; \$b = ['gbraid', 'wbraid', 'ttclid', 'msclkid', 'fbclid', 'oppref'];",
            false,
        ];
        yield 'an interpolation does not end the statement' => [
            "<?php \$a = \"gclid {\$x['y']} gbraid\" . 'wbraid ttclid msclkid fbclid oppref';",
            true,
        ];
        yield 'a longer name is not the id' => [
            "<?php \$ids = ['gclid', 'gbraid', 'wbraid', 'ttclid', 'msclkid', 'fbclid', 'oppref_x'];",
            false,
        ];
    }

    /** @dataProvider plantedSites */
    public function testTheScanReadsEachShape(string $source, bool $carriesAll): void
    {
        $named = array_filter(self::sites($source), static fn (array $site): bool => self::names($site[1], 'gclid'));
        self::assertCount(1, $named, 'one statement names the gclid');
        $text = array_values($named)[0][1];
        $all = array_reduce(
            array_keys(ClickRecord::AD_CLICK_IDS),
            static fn (bool $carry, string $id): bool => $carry && self::names($text, $id),
            true
        );
        self::assertSame($carriesAll, $all);
    }

    private static function names(string $text, string $id): bool
    {
        return preg_match('/(?<![A-Za-z0-9_])' . preg_quote($id, '/') . '(?![A-Za-z0-9_])/i', $text) === 1;
    }

    /**
     * The statements of a source, each as its first line and the text of its
     * string literals and markup.
     *
     * @return list<array{int, string}>
     */
    private static function sites(string $source): array
    {
        $sites = [];
        $text = '';
        $line = null;
        $close = static function () use (&$sites, &$text, &$line): void {
            if ($text !== '') {
                $sites[] = [(int) $line, $text];
            }
            $text = '';
            $line = null;
        };
        // The `}` that ends a string's {$interpolation} ends no statement.
        $interpolations = 0;
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                if ($token === '}' && $interpolations > 0) {
                    $interpolations--;
                } elseif ($token === ';' || $token === '{' || $token === '}') {
                    $close();
                }
                continue;
            }
            [$id, $value, $at] = $token;
            if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $interpolations++;
                continue;
            }
            if ($id === T_INLINE_HTML) {
                $close();
                $sites[] = [$at, $value];
                continue;
            }
            if (in_array($id, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                $line ??= $at;
                $text .= ' ' . $value;
            }
        }
        $close();

        return $sites;
    }
}
