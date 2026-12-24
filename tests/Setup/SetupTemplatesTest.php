<?php

declare(strict_types=1);

namespace Tests\Setup;

use Api\V3\Controllers\PpcNetworkVariablesController;
use PHPUnit\Framework\TestCase;
use Prosper202\Links\TrackingLinkLint;
use Prosper202\Setup\LinkAssistant;
use Prosper202\Setup\PostbackCode;
use Prosper202\Setup\SetupTemplates;

/**
 * The setup templates against what else here knows the same platforms:
 * TrackingLinkLint's macros and click ids, LinkAssistant's link parameters,
 * PostbackCode's URL and the rules a stored variable is held to.
 */
final class SetupTemplatesTest extends TestCase
{
    /** Parameters the click path reads for itself. t202kw and the c1-c4 kind are a link's own, and a variable may give them. */
    private const array READ_BY_THE_CLICK_PATH = ['t202id', 't202ref', 't202b', 't202pubid', 'lpip', 'acip', 'rpi', 'pci', 'cid', 'subid', 'sid', 'amount'];

    public function testEveryTokenOfAPlatformTheLinkCheckKnowsIsThatPlatforms(): void
    {
        $known = array_intersect_key(SetupTemplates::sources(), TrackingLinkLint::PLATFORMS);
        self::assertSame(['google', 'meta', 'tiktok'], array_keys($known));
        foreach ($known as $key => $source) {
            self::assertSame([TrackingLinkLint::PLATFORMS[$key]['name'], TrackingLinkLint::PLATFORMS[$key]['click']], [$source['name'], $source['click_id']]);
            foreach ($source['variables'] as $variable) {
                self::assertContains($key, TrackingLinkLint::whatMacro($variable['placeholder'])['platforms'], "$key: {$variable['placeholder']}");
            }
        }
    }

    public function testTheLinkCheckKnowsEveryTemplatesTokens(): void
    {
        foreach (SetupTemplates::sources() as $key => $source) {
            $link = 'https://t.example/tracking202/redirect/dl.php?t202id=123';
            foreach ($source['variables'] as $variable) {
                $link .= "&{$variable['parameter']}={$variable['placeholder']}";
            }
            $about = preg_grep('/^macro/', array_column(TrackingLinkLint::check($link)['issues'], 'code'));
            self::assertSame([], $about, $key);
        }
        self::assertContains('macrounknown', array_column(TrackingLinkLint::check('https://t.example/?t202id=1&a={foo}')['issues'], 'code'));
        self::assertContains(
            'macrocase',
            array_column(TrackingLinkLint::check('https://t.example/?t202id=1&a={{campaign_id}}')['issues'], 'code'),
            'alone, it is LinkedIn\'s in the wrong capitals'
        );
        self::assertContains(
            'macrounknown',
            array_column(TrackingLinkLint::check('https://t.example/?t202id=1&a={campaign_item_id}', 'google')['issues'], 'code'),
            'Google does not fill Taboola\'s token'
        );
    }

    public function testEveryVariableCanBeStoredAndTakesNoParameterTheClickPathReads(): void
    {
        foreach (SetupTemplates::sources() as $key => $source) {
            $parameters = array_column($source['variables'], 'parameter');
            self::assertSame($parameters, array_unique($parameters), $key);
            self::assertSame([], array_intersect($parameters, self::READ_BY_THE_CLICK_PATH), $key);
            self::assertLessThanOrEqual(42, strlen($source['name']), 'the name and " account" fit the columns');
            foreach ($source['variables'] as $variable) {
                self::assertSame([], PpcNetworkVariablesController::errors($variable), "$key: {$variable['parameter']}");
            }
        }
    }

    /** Taboola's {cpc} is encrypted, and TikTok documents no click id macro. */
    public function testNoTokenIsMappedToACostOrIsOneThePlatformDoesNotDocument(): void
    {
        $placeholders = array_merge(...array_values(array_map(
            static fn (array $source): array => array_column($source['variables'], 'placeholder'),
            SetupTemplates::sources()
        )));
        self::assertSame([], preg_grep('/cpc|cost|price|bid|__CLICKID__/i', $placeholders));
    }

    public function testANetworksParameterIsTheOneTheLinkAssistantUses(): void
    {
        $assistant = array_column(LinkAssistant::networks(), 'param', 'id');
        $templates = array_filter(array_column(array_map(
            static fn (string $key, array $network): array => ['key' => $key] + $network,
            array_keys(SetupTemplates::networks()),
            SetupTemplates::networks()
        ), 'click_id_parameter', 'key'));
        $shared = array_intersect_key($templates, $assistant);
        self::assertSame(['clickbank', 'cake'], array_keys($shared));
        self::assertSame($shared, array_replace($shared, array_intersect_key($assistant, $shared)));
    }

    public function testANetworksPostbackReturnsTheParameterTheLinkSendsAndReadsAsAUrl(): void
    {
        $root = 'https://t.example/tracking202/static/';
        foreach (SetupTemplates::networks() as $key => $network) {
            self::assertSame($network['click_id_parameter'] ?? 'sub1', trim($network['subid'], '{}[]#'), $key);
            foreach (['subid', 'payout', 'transaction_id'] as $field) {
                self::assertNull(PostbackCode::problem($network[$field]), "$key: $field");
            }
            self::assertSame(
                "{$root}gpb.php?amount={$network['payout']}&subid={$network['subid']}&txid={$network['transaction_id']}&p202_token=abc",
                SetupTemplates::postbackUrl($key, $root, 'abc')
            );
        }
    }

    /** The values that record a wrong amount or lose a sale when swapped for their neighbour. */
    public function testTheMacrosThatAreEasyToMistake(): void
    {
        $networks = SetupTemplates::networks();
        self::assertSame('{receipt_id}', $networks['clickbank']['transaction_id'], '{order_id} is shared by a sale and its upsells');
        self::assertSame('[payout_decimal]', $networks['mylead']['payout'], '[payout] is in pennies');
        self::assertNull($networks['affise']['click_id_parameter'], 'its page does not name it');
        self::assertArrayNotHasKey('digistore24', $networks);
        self::assertArrayNotHasKey('tune', $networks);
        self::assertArrayNotHasKey('maxbounty', $networks);
    }

    public function testTheMcpToolNamesTheTemplatesThereAre(): void
    {
        $spec = (string) file_get_contents(dirname(__DIR__, 2) . '/go-cli/cmd/mcp_deferred.go');
        self::assertStringContainsString('source_template (' . implode(', ', array_keys(SetupTemplates::sources())) . ')', $spec);
        self::assertStringContainsString('network_template (' . implode(', ', array_keys(SetupTemplates::networks())) . ')', $spec);
    }

    /** @dataProvider places */
    public function testTheClickIdGoesInTheParameterNamed(string $url, string $action, ?string $previous, string $placed): void
    {
        self::assertSame(['url' => $placed, 'action' => $action, 'previous' => $previous], LinkAssistant::placeParameter($url, 'tid'));
    }

    /** @return array<string, array{string, string, ?string, string}> */
    public static function places(): array
    {
        return [
            'no query' => ['https://o.example/x', 'add', null, 'https://o.example/x?tid=[[subid]]'],
            'before a fragment' => ['https://o.example/?a=1#top', 'add', null, 'https://o.example/?a=1&tid=[[subid]]#top'],
            'empty' => ['https://o.example/?tid=&a=1', 'fill', null, 'https://o.example/?tid=[[subid]]&a=1'],
            'taken' => ['https://o.example/?tid=me', 'replace', 'me', 'https://o.example/?tid=[[subid]]'],
            'part of another name' => ['https://o.example/?xtid=me', 'add', null, 'https://o.example/?xtid=me&tid=[[subid]]'],
        ];
    }
}
