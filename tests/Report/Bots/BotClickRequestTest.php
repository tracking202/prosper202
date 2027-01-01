<?php

declare(strict_types=1);

namespace Tests\Report\Bots;

use Api\V3\Support\BotClickAnswer;
use PHPUnit\Framework\TestCase;
use Prosper202\Report\Bots\BotClickModel;
use Prosper202\Report\Bots\BotClickRequest;

/**
 * The review request and the exclusions for each platform, from a scored
 * click log: what the request says, what it leaves to the owner, and what
 * each platform's exclusions keep.
 */
final class BotClickRequestTest extends TestCase
{
    private const int NOON = 1780329600; // 2026-06-01 16:00 UTC

    /** @param array<string, mixed> $over */
    private static function click(int $t, array $over = []): array
    {
        return $over + [
            't' => $t, 'day' => gmdate('Y-m-d', $t), 'country' => 'US', 'isp' => 'Comcast Cable',
            'place' => '', 'conv' => false, 'cost' => 1.0, 'bot' => false, 'listed' => false, 'crawler' => false,
            'clicked_out' => null, 'campaign' => 'Spring sale', 'keyword' => 'running shoes', 'click_id' => false,
            'filtered' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function scored(bool $costs = true, int $farm = 3): array
    {
        $m = new BotClickModel();
        for ($i = 1; $i <= $farm; $i++) {
            $farmClick = ['isp' => 'Hetzner Online GmbH', 'cost' => $costs ? 2.0 : 0.0, 'place' => 'games.example'];
            $m->add("203.0.113.$i", true, [
                self::click(self::NOON + $i * 100, ['click_id' => $i === 1] + $farmClick),
                self::click(self::NOON + $i * 100 + 10, $farmClick),
                self::click(self::NOON + $i * 100 + 20, $farmClick),
            ]);
        }
        $m->add('2001:db8:5::9', true, [
            self::click(self::NOON, ['bot' => true, 'country' => 'DE', 'cost' => $costs ? 1.0 : 0.0]),
        ]);
        $m->add('198.51.100.0', false, [self::click(self::NOON + 5, ['bot' => true, 'cost' => $costs ? 1.0 : 0.0])]);
        $m->add('192.0.2.9', true, [self::click(self::NOON + 7, ['cost' => $costs ? 1.0 : 0.0, 'conv' => true])]);

        return $m->result();
    }

    public function testTheRequestStatesWhatTheTrackingShowsAndLeavesTheRestToTheOwner(): void
    {
        $text = BotClickRequest::draft(self::scored(), 'google', 'USD', null, true);

        self::assertStringStartsWith("Subject: Invalid click investigation request\n", $text);
        self::assertStringContainsString('shows 11 clicks on 2026-06-01 that it scores as likely automated', $text);
        self::assertStringContainsString('costing about $20.00', $text);
        self::assertStringContainsString('Account: [your 10-digit Customer ID]', $text);
        self::assertStringContainsString('Campaigns: Spring sale', $text);
        self::assertStringContainsString('Keywords: running shoes', $text);
        self::assertStringContainsString('- Data-centre or hosting network: 9 of the 11 clicks', $text);
        self::assertStringContainsString('- Conversions from these clicks: 0', $text);
        self::assertStringContainsString('- 3 addresses in 203.0.113.*', $text);
        self::assertStringContainsString('- 2001:db8:5::9: 1 of 1 click scored likely, Comcast Cable, DE', $text);
        self::assertStringContainsString('- 198.51.100.0 (masked, stands for its range): 1 of 1 click scored likely', $text);
        self::assertStringContainsString('My tracking recorded an ad click ID on 1 of these clicks.', $text);
        self::assertStringNotContainsString('attached', $text, 'nothing is attached to the request');
        self::assertStringContainsString('IP addresses with the most likely bot clicks:', $text);
        self::assertStringNotContainsString('192.0.2.9', $text, 'a buyer is not listed');
        self::assertStringEndsWith("[your name]", $text);
    }

    public function testTheRequestCountsOnlyTheLikelyClicksOwnFigures(): void
    {
        $m = new BotClickModel();
        // three clicks, one of them likely; the sale is on a click that is not
        $m->add('198.51.100.7', true, [
            self::click(self::NOON, ['bot' => true]),
            self::click(self::NOON + 3600),
            self::click(self::NOON + 7200, ['conv' => true]),
        ]);
        $m->add('203.0.113.4', true, [self::click(self::NOON, ['bot' => true]), self::click(self::NOON + 30, ['bot' => true])]);
        $text = BotClickRequest::draft($m->result(), 'google', 'USD');

        self::assertStringContainsString('- Conversions from these clicks: 0', $text);
        self::assertStringContainsString('- 198.51.100.7: 1 of 3 clicks scored likely, Comcast Cable, US', $text);
        self::assertStringContainsString('- 203.0.113.4: 2 of 2 clicks scored likely', $text);
    }

    public function testARequestOverEveryTrafficSourceSaysSoForTheOwnerToFix(): void
    {
        $result = self::scored();
        $scoped = BotClickRequest::draft($result, 'google', 'USD', null, true);
        self::assertStringNotContainsString('every traffic source', $scoped);
        self::assertStringContainsString('on my Google Ads account', $scoped);

        $text = BotClickRequest::draft($result, 'google', 'USD');
        self::assertStringContainsString(
            "Subject: Invalid click investigation request\n\n[These figures cover every traffic source you track,"
            . ' not only Google Ads. Pick its traffic source account in the report and copy this request again'
            . ' before you send it.]',
            $text
        );
        self::assertStringContainsString(
            'not only this network.',
            BotClickRequest::draft($result, 'other', 'USD')
        );
        self::assertStringContainsString(
            'every traffic source',
            BotClickRequest::exclusions($result, 'google')['ip_note']
        );
        self::assertStringNotContainsString(
            'every traffic source',
            BotClickRequest::exclusions($result, 'google', true)['ip_note']
        );
    }

    public function testOnlyATrafficSourceFilterScopesTheRequest(): void
    {
        foreach ([[], ['ppc_network_id' => 'none'], ['ppc_network_id' => '16777215'], ['ppc_account_id' => '0'],
            ['ppc_account_id' => ''], ['aff_campaign_id' => '4'], ['ppc_network_id' => 'none,3'],
            ['ppc_network_id' => '3,16777215'], ['ppc_account_id' => '7', 'ppc_network_id' => 'none']] as $params) {
            self::assertFalse(BotClickAnswer::trafficSourceScoped($params), json_encode($params));
        }
        foreach ([['ppc_account_id' => '7'], ['ppc_network_id' => '3'], ['ppc_network_id' => '3,4'],
            ['ppc_account_id' => 7], ['ppc_account_id' => '7', 'ppc_network_id' => '3']] as $params) {
            self::assertTrue(BotClickAnswer::trafficSourceScoped($params), json_encode($params));
        }
    }

    public function testEachPlatformHasItsOwnWording(): void
    {
        $result = self::scored();
        foreach (BotClickRequest::platforms() as $platform) {
            $text = BotClickRequest::draft($result, $platform, 'EUR', 'Acme 123');
            self::assertStringContainsString('Account: Acme 123', $text, $platform);
            self::assertStringContainsString('costing about €20.00', $text, $platform);
            if ($platform !== 'google') {
                self::assertStringStartsWith('Subject: Request to review suspected invalid clicks', $text, $platform);
                self::assertStringContainsString('whether any adjustment applies', $text, $platform);
            }
        }
        self::assertStringContainsString('Account: [your account ID]', BotClickRequest::draft($result, 'meta', 'USD'));
    }

    public function testWithNoCostTheRequestNamesNoAmount(): void
    {
        $text = BotClickRequest::draft(self::scored(false), 'google', 'USD');
        self::assertStringNotContainsString('costing about', $text);
        self::assertStringContainsString('that it scores as likely automated or non-genuine, on the signals below.', $text);
    }

    public function testTheRequestListsAtMostItsShareOfAddresses(): void
    {
        $m = new BotClickModel();
        for ($i = 1; $i <= 40; $i++) {
            $m->add("10.0.$i.1", true, [self::click(self::NOON + $i, ['bot' => true])]);
        }
        $text = BotClickRequest::draft($m->result(), 'google', 'USD');
        self::assertSame(BotClickRequest::REQUEST_ADDRESSES, preg_match_all('/^- 10\.0\.\d+\.1: /m', $text));
    }

    /**
     * Wildcards are listed up to MAX_WILDCARDS by the model and MAX_IP_LIST
     * in the answer, with a total,
     * and the request names REQUEST_WILDCARDS of them and counts the rest,
     * so a farm spread over many /24s cannot grow either without bound.
     */
    public function testWildcardsAreCappedInTheAnswerAndTheRequest(): void
    {
        $blocks = BotClickAnswer::MAX_IP_LIST + 2;
        $m = new BotClickModel();
        for ($b = 0; $b < $blocks; $b++) {
            for ($i = 1; $i <= 3; $i++) {
                $m->add(sprintf('10.%d.%d.%d', intdiv($b, 256), $b % 256, $i), true, [
                    self::click(self::NOON + $b, ['bot' => true]),
                ]);
            }
        }
        $result = $m->result();
        self::assertSame($blocks, $result['wildcards_total']);
        self::assertCount(BotClickModel::MAX_WILDCARDS, $result['wildcards'], 'the model keeps a bounded list');
        self::assertCount($blocks, array_filter($result['ip_list'], static fn (string $ip): bool => str_ends_with($ip, '.*')));

        $text = BotClickRequest::draft($result, 'google', 'USD', null, true);
        self::assertSame(1, preg_match('/^- (.*)$/m', substr($text, (int) strpos($text, '- 3 addresses in')), $line));
        self::assertSame(BotClickRequest::REQUEST_WILDCARDS, substr_count($line[1], '3 addresses in '));
        self::assertStringEndsWith(
            sprintf('; and %d more ranges like these', $blocks - BotClickRequest::REQUEST_WILDCARDS),
            $line[1]
        );

        $options = BotClickAnswer::options([]);
        $answer = BotClickAnswer::answer($result, $options, 'USD', true);
        self::assertCount(BotClickAnswer::MAX_IP_LIST, $answer['exclusions']['wildcards']);
        self::assertSame($blocks, $answer['exclusions']['wildcards_total']);
        self::assertSame(['block' => '10.0.0.*', 'addresses' => 3], $answer['exclusions']['wildcards'][0]);
    }

    public function testExclusionsKeepWhatEachPlatformTakes(): void
    {
        $result = self::scored();
        $google = BotClickRequest::exclusions($result, 'google');
        self::assertSame(['203.0.113.*', '2001:db8:5::9'], $google['ips'], 'the wildcard first; never the masked one');
        self::assertSame(500, $google['ip_max']);
        self::assertFalse($google['over_limit']);
        self::assertSame(['games.example'], $google['placements']);

        $microsoft = BotClickRequest::exclusions($result, 'microsoft');
        self::assertSame(['203.0.113.*'], $microsoft['ips'], 'IPv4 only');

        $meta = BotClickRequest::exclusions($result, 'meta');
        self::assertSame(0, $meta['ip_max']);
        self::assertFalse($meta['over_limit']);

        $m = new BotClickModel();
        for ($i = 1; $i <= 101; $i++) {
            $m->add("10.$i.0.1", true, [self::click(self::NOON + $i, ['bot' => true])]);
        }
        self::assertTrue(BotClickRequest::exclusions($m->result(), 'microsoft')['over_limit']);

        $this->expectException(\InvalidArgumentException::class);
        BotClickRequest::exclusions($result, 'myspace');
    }

    public function testAmountsReadAsTheRequestWritesThem(): void
    {
        self::assertSame('$12.50', BotClickRequest::amount(12.5, 'USD'));
        self::assertSame('£1,235', BotClickRequest::amount(1234.6, 'GBP'));
        self::assertSame('9.99 JPY', BotClickRequest::amount(9.99, 'JPY'));
    }
}
