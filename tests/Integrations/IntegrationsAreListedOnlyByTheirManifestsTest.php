<?php

declare(strict_types=1);

namespace Tests\Integrations;

use PHPUnit\Framework\TestCase;
use Prosper202\Integrations\Manifest;
use Prosper202\Integrations\Registry;
use Tests\Support\SourceScan;

/**
 * A second list of integrations is the one a new integration is left out of.
 * A file whose code names two of them holds such a list unless it is below,
 * with what it names them for. The names come from the registry, so a file
 * below that starts to name one more fails as well.
 *
 * Read: every token but a comment, so a name in a string, an array key, a
 * constant's class, an enum case or inline HTML counts. Not read: a name put
 * together from parts at run time, and what a file names an integration for.
 */
final class IntegrationsAreListedOnlyByTheirManifestsTest extends TestCase
{
    /** Files that name more than one, each with the ones it names and what for. Shrinks. */
    private const NAMES_SEVERAL = [
        '202-account/api-integrations.php' => [['clickbank', 'ipqs', 'jvzoo', 'paykickstart', 'shopify', 'telegram'],
            'the cards written by hand, and what ClickBank\'s and IPQualityScore\'s cards say beside the key'],
        '202-config/Audit/AuditTables.php' => [['ipqs', 'shopify'], 'tables of theirs'],
        '202-config/Click/ClickRetention.php' => [['ipqs', 'shopify'], 'tables of theirs that hold a click\'s id'],
        '202-config/Conversion/MysqlConversionRepository.php' => [['paykickstart', 'shopify'], 'their refunds\' own rules'],
        '202-config/Database/Schema/TableRegistry.php' => [['ipqs', 'shopify'], 'tables of theirs'],
        '202-config/Database/Tables/UserTables.php' => [
            ['clickbank', 'ipqs', 'jvzoo', 'paykickstart', 'slack', 'zaxaa'],
            'the columns that hold a secret stored in one; a new secret is sealed and has none'],
        '202-config/Privacy/OutboundFlows.php' => [
            ['ipqs', 'slack', 'telegram'],
            'what each is sent, in words, not every integration',
        ],
        '202-config/Setup/LinkAssistant.php' => [
            ['clickbank', 'digistore24', 'jvzoo', 'paykickstart', 'stripe', 'zaxaa'],
            'selling platforms\' link shapes, most of them no integration'],
        '202-config/User/UserDataPurge.php' => [['ipqs', 'shopify'], 'tables of theirs'],
        '202-config/functions-tracking202.php' => [['clickbank', 'slack'], 'help articles\' addresses'],
        '202-config/functions-upgrade.php' => [
            ['clickbank', 'ipqs', 'jvzoo', 'shopify', 'slack', 'zaxaa'],
            'the ladder\'s frozen steps'],
        '202-config/upgrade.php' => [['clickbank', 'shopify'], 'what OpenSSL is for, and one step\'s report'],
        '202-cronjobs/index.php' => [['ipqs', 'slack'], 'the scoring job and the notice queue'],
        'go-cli/cmd/search_action.go' => [['shopify', 'stripe'], 'words people name a command\'s record with'],
        'go-cli/cmd/search_order.go' => [['shopify', 'stripe'], 'words people name a command\'s record with'],
        'go-cli/cmd/search_tasks.go' => [['shopify', 'telegram'], 'commands of theirs, by the words people look for them with'],
    ];

    /** Where notices go: a file that names these two alone sends, logs or switches notices. */
    private const CHATS = ['slack', 'telegram'];

    /** The values the ledger stores, one for each integration that notifies: the enum a manifest names its case of. */
    private const SOURCES = '202-config/Conversion/Ledger/ConversionSource.php';

    /** Lists in the docs that are of something else than the integrations, by the words of the list. */
    private const DOC_LISTS = [
        'documentation/features/measurement-rewrite-plan.md: clickbank, paykickstart, jvzoo'
            => 'a plan, as it was written',
    ];

    public function testNoFileListsIntegrationsButTheirManifests(): void
    {
        $files = SourceScan::phpFiles();
        self::assertGreaterThan(1000, count($files), 'the scan read almost nothing');
        $found = [];
        foreach ($files as $path => $source) {
            if (!str_starts_with($path, '202-config/Integrations/Providers/')) {
                $found[$path] = self::namedInPhp($source);
            }
        }
        foreach (self::goFiles() as $path => $source) {
            $found[$path] = self::namedIn(self::goCode($source));
        }
        $found = array_filter($found, static fn (array $named): bool => count($named) > 1 && $named !== self::CHATS);
        $listed = array_map(static fn (array $entry): array => $entry[0], self::NAMES_SEVERAL)
            + [self::SOURCES => array_keys(Registry::inbound())];
        ksort($found);
        ksort($listed);

        self::assertSame($listed, $found, 'a list of integrations is read from Prosper202\Integrations\Registry '
            . '(in Go, from integrations_gen.go); a file that names several for another reason goes in NAMES_SEVERAL');
    }

    /** A list in the docs names every integration, every one that notifies, or every one that holds. */
    public function testAListInTheDocsIsWhole(): void
    {
        $whole = [];
        foreach ([array_keys(Registry::all()), array_keys(Registry::inbound()), Registry::holding()] as $list) {
            sort($list);
            $whole[] = implode(',', $list);
        }
        $lists = 0;
        $short = [];
        foreach (self::docs() as $path => $text) {
            foreach (self::docLists($text) as $list) {
                $lists++;
                $names = $list;
                sort($names);
                if (!in_array(implode(',', $names), $whole, true)) {
                    $short[$path . ': ' . implode(', ', $list)] = true;
                }
            }
        }
        self::assertGreaterThan(8, $lists, 'the scan found almost no list');
        self::assertSame([], array_keys(array_diff_key($short, self::DOC_LISTS)),
            'these lists leave an integration out: name them all, or none and link the table in '
            . 'documentation/tutorials-and-guides/09-3rd-party-integrations.md');
        self::assertSame([], array_keys(array_diff_key(self::DOC_LISTS, $short)), 'these are gone: drop them here');
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function shapes(): array
    {
        return [
            'ids in an array' => ['<?php $a = [\'jvzoo\', "zaxaa"];', ['jvzoo', 'zaxaa']],
            'a secret\'s name as a key' => ['<?php $a = [\'cb_key\' => 1, \'ipqs_api_key\' => 2];', ['clickbank', 'ipqs']],
            'names in one string' => ['<?php $a = "ClickBank, PayKickstart";', ['clickbank', 'paykickstart']],
            'a constant\'s class' => ['<?php $a = [ShopifyWebhookSecret::NAME, ZaxaaSignature::COLUMN];', ['shopify', 'zaxaa']],
            'a qualified name' => ['<?php $a = [\Prosper202\PaymentNotification\JVZoo\Key::X, \'slack\'];', ['jvzoo', 'slack']],
            'enum cases' => ['<?php match ($s) { ConversionSource::JVZOO, ConversionSource::SHOPIFY => 1 };', ['jvzoo', 'shopify']],
            'a heredoc' => ["<?php \$a = <<<X\nshopify zaxaa\nX;\n", ['shopify', 'zaxaa']],
            'inline HTML' => ['<option>IPQualityScore</option><option>JVZoo</option>', ['ipqs', 'jvzoo']],
            'flags' => ['<?php $a = \'--cb-key --user-slack-incoming-webhook\';', ['clickbank', 'slack']],
            'a comment is no list' => ["<?php // clickbank, jvzoo\n/** shopify */ \$a = 1;", []],
            'the Slack class is no list' => ['<?php $slack = new Slack($x); $a = \'jvzoo\';', ['jvzoo']],
        ];
    }

    /**
     * @dataProvider shapes
     * @param list<string> $names
     */
    public function testTheScanReadsEveryWayAFileNamesOne(string $source, array $names): void
    {
        self::assertSame($names, self::namedInPhp($source));
    }

    public function testTheScanReadsGoAndTheDocs(): void
    {
        self::assertSame(['jvzoo', 'zaxaa'], self::namedIn(self::goCode(
            "// clickbank\nvar a = []string{\"jvzoo\", /* shopify */ `zaxaa // x`}\n"
        )));
        self::assertSame([['clickbank', 'jvzoo', 'zaxaa']], self::docLists("the `clickbank`,\n  `jvzoo` and `zaxaa` ones"));
        self::assertSame([['clickbank', 'jvzoo', 'zaxaa']], self::docLists('[--endpoint pb|clickbank|jvzoo|zaxaa]'));
        self::assertSame([['clickbank', 'ipqs', 'slack']], self::docLists('`--cb-key`, `--ipqs-api-key`, `user_slack_incoming_webhook`'));
        self::assertSame([], self::docLists('ClickBank and JVZoo. Zaxaa sends another.'), 'two are no list');
    }

    /** @return list<string> the ids of the integrations the code names */
    private static function namedInPhp(string $source): array
    {
        $code = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text;
        }

        return self::namedIn($code);
    }

    /** @return list<string> */
    private static function namedIn(string $code): array
    {
        $named = [];
        foreach (Registry::all() as $id => $manifest) {
            if (preg_match('/' . self::pattern($manifest) . '/i', $code) === 1) {
                $named[] = $id;
            }
        }

        return $named;
    }

    private static function pattern(Manifest $manifest): string
    {
        $secret = str_replace('_', '[_-]', $manifest->secret->name);
        // "slack" or "telegram" alone is the notifier, all over the code; as a whole string it is the integration.
        $name = in_array(
            $manifest->id,
            self::CHATS,
            true
        ) ? '[\'"`]' . $manifest->id . '[\'"`]' : $manifest->id . '|' . preg_quote($manifest->name, '/');

        return '(?:' . $secret . '|' . $name . ')';
    }

    /** Go source without its comments. */
    private static function goCode(string $source): string
    {
        return (string) preg_replace_callback(
            '~"(?:\\\\.|[^"\\\\\n])*"|`[^`]*`|\'(?:\\\\.|[^\'\\\\\n])+\'|//[^\n]*|/\*.*?\*/~s',
            static fn (array $m): string => str_starts_with($m[0], '/') ? ' ' : $m[0],
            $source
        );
    }

    /** @return array<string, string> the CLI's Go sources but its tests and the generated lists */
    private static function goFiles(): array
    {
        $files = [];
        $root = SourceScan::repoRoot() . '/';
        foreach (['go-cli/*.go', 'go-cli/cmd/*.go', 'go-cli/internal/*/*.go'] as $glob) {
            foreach (glob($root . $glob) ?: [] as $file) {
                $path = substr($file, strlen($root));
                if (!str_ends_with($path, '_test.go') && $path !== 'go-cli/cmd/integrations_gen.go') {
                    $files[$path] = (string) file_get_contents($file);
                }
            }
        }
        self::assertGreaterThan(50, count($files), 'the CLI\'s sources were not found');

        return $files;
    }

    /** @return array<string, string> */
    private static function docs(): array
    {
        $root = SourceScan::repoRoot() . '/';
        $files = [];
        foreach (['docs/*.md', 'docs/openapi.yaml', 'documentation/*.md', 'documentation/*/*.md'] as $glob) {
            foreach (glob($root . $glob) ?: [] as $file) {
                $files[substr($file, strlen($root))] = (string) file_get_contents($file);
            }
        }
        self::assertGreaterThan(50, count($files), 'the docs were not found');

        return $files;
    }

    /**
     * The runs of three or more integrations, by id, joined by nothing but
     * a comma, a bar, "and" or "or".
     *
     * @return list<list<string>>
     */
    private static function docLists(string $text): array
    {
        $any = [];
        foreach (Registry::all() as $id => $manifest) {
            $any[$id] = '[`"\']?(?:--)?(?:' . str_replace('_', '[_-]', $manifest->secret->name) . '|' . $id . '(?:_\w+)?|'
                . preg_quote($manifest->name, '/') . ')[`"\']?';
        }
        $one = '(?:' . implode('|', $any) . ')';
        $join = '(?:\s*[,|]\s*(?:(?:and|or)\s+)?|\s+(?:and|or)\s+)(?:the\s+)?';
        if (preg_match_all('/(?<![\w-])' . $one . '(?:' . $join . $one . ')+(?![\w-])/i', $text, $runs) === false) {
            self::fail('the docs could not be read');
        }
        $lists = [];
        foreach ($runs[0] as $run) {
            $list = [];
            foreach (preg_split('/' . $join . '/i', $run) ?: [] as $item) {
                foreach ($any as $id => $pattern) {
                    if (preg_match('/^' . $pattern . '$/iD', trim($item)) === 1) {
                        $list[$id] = $id;
                    }
                }
            }
            if (count($list) > 2) {
                $lists[] = array_values($list);
            }
        }

        return $lists;
    }
}
