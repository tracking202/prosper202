<?php

declare(strict_types=1);

namespace Tests\Click;

use Api\V3\Controllers\ClicksController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ChatGptVisit;
use Prosper202\Click\ClickRecordBuilder;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;

/**
 * A ChatGPT ad's click told apart from a visit out of an ordinary answer
 * (ChatGptVisit), as the breakdown, the group level, the filter of every
 * report and of the click list, over rows the click writer and the rollup
 * wrote on a real server. Each click carries one sign, or two that disagree.
 *
 * @group integration
 */
final class ChatGptVisitIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 990981;
    private const OTHER = 990982;
    private const FIRST_CLICK = 99098101;
    private const REFERERS = ['chatgpt' => 'https://chatgpt.com/', 'old' => 'https://chat.openai.com/c/1',
        'search' => 'https://www.google.com/', 'lookalike' => 'https://notchatgpt.com/', 'offsite' => 'https://chatgpt.com.example/'];

    /** what the click carries => its kind: source (own, plain or other's), referer, utm_source, utm_medium, oppref */
    private const CLICKS = [
        ['paid', ['oppref' => 'op-1', 'referer' => 'chatgpt']],
        ['paid', ['oppref' => 'op-2']],
        ['paid', ['oppref' => 'op-3', 'utm_source' => 'chatgpt.com', 'referer' => 'chatgpt']],
        ['paid', ['utm_source' => 'ChatGPT', 'utm_medium' => 'Paid_social']],
        ['paid', ['utm_source' => 'chatgpt.com', 'utm_medium' => 'cpc', 'referer' => 'search']],
        ['paid', ['source' => 'chatgpt']],
        ['paid', ['source' => 'chatgpt', 'referer' => 'chatgpt']],
        ['unpaid', ['referer' => 'chatgpt']],
        ['unpaid', ['referer' => 'old']],
        ['unpaid', ['utm_source' => 'chatgpt.com']],
        ['unpaid', ['utm_source' => 'openai', 'utm_medium' => 'referral']],
        ['unpaid', ['source' => 'chatgpt', 'utm_source' => 'chatgpt.com', 'referer' => 'chatgpt']],
        ['unpaid', ['source' => 'others', 'referer' => 'chatgpt']],
        ['paid', ['source' => 'chatgpt', 'utm_source' => 'chatgpt']],
        ['paid', ['source' => 'chatgpt', 'utm_source' => 'openai.com', 'referer' => 'chatgpt']],
        ['paid', ['source' => 'plain', 'oppref' => 'op-4', 'utm_source' => 'google']],
        ['unpaid', ['source' => 'plain', 'utm_source' => 'chatgpt.com', 'referer' => 'search']],
        ['unpaid', ['utm_source' => 'google', 'utm_medium' => 'cpc', 'referer' => 'chatgpt']],
        [null, ['source' => 'others']],
        [null, ['source' => 'plain', 'referer' => 'search', 'utm_source' => 'google', 'utm_medium' => 'cpc']],
        [null, ['referer' => 'lookalike', 'utm_medium' => 'paid']],
        [null, ['referer' => 'offsite', 'utm_source' => 'perplexity', 'utm_medium' => 'cpc']],
        [null, []],
    ];

    private static int $now = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::$db->query("SET SESSION sql_mode=''");
        self::seed();
        self::$db->query(self::$strict);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function cleanUp(): void
    {
        $users = self::OWNER . ', ' . self::OTHER;
        foreach (['202_users', '202_aff_campaigns', '202_dataengine', '202_ppc_networks', '202_ppc_accounts'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
        $range = 'BETWEEN ' . self::FIRST_CLICK . ' AND ' . (self::FIRST_CLICK + 40);
        foreach (
            ['202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_record',
            '202_clicks_site', '202_click_latest_visits', '202_attribution_rollup_dirty_clicks', '202_google',
            '202_clicks_variable', '202_clicks_ad_ids'] as $table
        ) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
    }

    private static function seed(): void
    {
        $source = static function (int $user, string $platform): string {
            $network = self::insert("INSERT INTO 202_ppc_networks SET user_id = $user, ppc_network_name = 'S',"
                . " ppc_network_time = 0, ppc_network_platform = '$platform'");

            return (string) self::insert("INSERT INTO 202_ppc_accounts SET user_id = $user, ppc_network_id = $network,"
                . " ppc_account_name = 'A', ppc_account_time = 0");
        };
        self::user(self::OWNER);
        self::user(self::OTHER);
        // A click naming another account's source is one an old tracker could make.
        $sources = ['chatgpt' => $source(self::OWNER, 'chatgpt_ads'), 'plain' => $source(self::OWNER, ''),
            'others' => $source(self::OTHER, 'chatgpt_ads')];
        $campaign = self::insert('INSERT INTO 202_aff_campaigns SET user_id = ' . self::OWNER . ', aff_network_id = 0,'
            . " aff_campaign_name = 'C', aff_campaign_url = 'https://shop.example/', aff_campaign_payout = 1,"
            . ' aff_campaign_foreign_payout = 0, aff_campaign_time = 0');
        $referers = [];
        foreach (self::REFERERS as $name => $url) {
            $domain = self::insert("INSERT INTO 202_site_domains SET site_domain_host = '" . parse_url($url, PHP_URL_HOST) . "'");
            $referers[$name] = self::insert("INSERT INTO 202_site_urls SET site_domain_id = $domain, site_url_address = '$url'");
        }
        $utm = static fn (string $column, ?string $value): string => $value === null ? '0'
            : (string) self::insert("INSERT INTO 202_$column SET $column = '$value'");

        self::$now = time() - 7200;
        $conn = new Connection(self::$db);
        $repo = new MysqlClickRepository($conn);
        foreach (self::CLICKS as $n => [, $has]) {
            $clickId = self::FIRST_CLICK + $n;
            $repo->recordClick(ClickRecordBuilder::fromLegacyArray([
                'user_id' => (string) self::OWNER,
                'aff_campaign_id' => (string) $campaign,
                'ppc_account_id' => $sources[$has['source'] ?? ''] ?? '0',
                'click_time' => (string) (self::$now + $n),
                'click_cpc' => '0.25',
                'click_referer_site_url_id' => (string) ($referers[$has['referer'] ?? ''] ?? 0),
                'utm_source_id' => $utm('utm_source', $has['utm_source'] ?? null),
                'utm_medium_id' => $utm('utm_medium', $has['utm_medium'] ?? null),
                'oppref' => $has['oppref'] ?? '',
            ], $clickId));
            ClickRollupSql::rollUpClick($conn, $clickId);
        }
    }

    /** @return array<string, string> */
    private static function window(): array
    {
        return ['time_from' => (string) (self::$now - 60), 'time_to' => (string) (self::$now + 3600)];
    }

    private static function reports(): ReportsController
    {
        return new ReportsController(self::requireScratch(), self::OWNER);
    }

    /** @return list<int> the numbers of the CLICKS of $kinds */
    private static function numbers(?string ...$kinds): array
    {
        return array_keys(array_filter(self::CLICKS, static fn (array $c): bool => in_array($c[0], $kinds, true)));
    }

    /** @return list<int> the numbers of the clicks the click list answers */
    private static function listed(array $params): array
    {
        $rows = (new ClicksController(self::requireScratch(), self::OWNER))->list($params + self::window())['data'];
        $numbers = array_map(static fn (array $r): int => (int) $r['click_id'] - self::FIRST_CLICK, $rows);
        sort($numbers);

        return $numbers;
    }

    public function testEachClickIsReadByItsSigns(): void
    {
        self::assertSame(self::numbers('paid'), self::listed(['chatgpt' => 'paid']));
        self::assertSame(self::numbers('unpaid'), self::listed(['chatgpt' => 'unpaid']));
        self::assertSame(self::numbers('paid', 'unpaid'), self::listed(['chatgpt' => 'paid,unpaid']));
        self::assertCount(count(self::CLICKS), self::listed([]));
    }

    public function testTheReportsCountTheSameClicks(): void
    {
        $ads = count(self::numbers('paid'));
        $unpaid = count(self::numbers('unpaid'));
        $rows = array_map(
            static fn (array $r): array => [(int) $r['id'], $r['name'], $r['total_clicks']],
            self::reports()->breakdown(['breakdown' => 'chatgpt'] + self::window())['data']
        );
        sort($rows);
        self::assertSame([[1, 'ChatGPT Ads', $ads], [2, 'ChatGPT, unpaid', $unpaid]], $rows);

        $groups = self::reports()->groups(['by' => 'chatgpt,campaign'] + self::window())['data'];
        $clicks = array_column($groups, 'total_clicks', 'name');
        self::assertSame([$ads, $unpaid], [$clicks['ChatGPT Ads'], $clicks['ChatGPT, unpaid']]);
        self::assertSame(count(self::CLICKS), array_sum(array_column($groups, 'total_clicks')), 'the rest stay in the totals');

        foreach ([['paid', $ads], ['unpaid', $unpaid], ['paid,unpaid', $ads + $unpaid], ['', count(self::CLICKS)]] as [$value, $count]) {
            foreach (['all', 'real'] as $show) {
                self::assertSame(
                    $count,
                    self::reports()->summary(['chatgpt' => $value, 'show' => $show] + self::window())['data']['total_clicks'],
                    "$value, $show"
                );
            }
        }
    }

    public function testAnotherAccountSeesNoneOfThem(): void
    {
        $other = new ReportsController(self::requireScratch(), self::OTHER);
        self::assertSame([], $other->breakdown(['breakdown' => 'chatgpt'] + self::window())['data']);
    }

    public function testAnotherValueIsRefused(): void
    {
        foreach (['ads', 'paid,ads', '1', 'PAID'] as $bad) {
            try {
                self::reports()->summary(['chatgpt' => $bad] + self::window());
                self::fail("chatgpt=$bad was accepted");
            } catch (ValidationException $e) {
                self::assertStringContainsString('One of: paid, unpaid', $e->getFieldErrors()['chatgpt']);
            }
        }
    }

    public function testTheKindsAreTheRowsIds(): void
    {
        self::assertSame([1, 2], [ChatGptVisit::id('paid'), ChatGptVisit::id('unpaid')]);
        $this->expectException(\InvalidArgumentException::class);
        ChatGptVisit::id('ads');
    }
}
