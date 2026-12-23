<?php

declare(strict_types=1);

namespace Tests\Ltv;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\OfferPoolEngine;
use Prosper202\Ltv\OfferPoolPolicy;

final class OfferPoolEngineTest extends TestCase
{
    private const CAMPAIGNS = [
        1 => ['category' => 10, 'name' => 'Entry', 'url' => 'https://one.example/'],
        2 => ['category' => 10, 'name' => 'More', 'url' => 'https://one.example/more'],
        3 => ['category' => 20, 'name' => 'Workshop', 'url' => 'https://two.example/'],
        4 => ['category' => 30, 'name' => 'Ticket', 'url' => 'https://three.example/'],
        5 => ['category' => 10, 'name' => 'Bad', 'url' => 'https://one.example@elsewhere.example/'],
    ];
    private const CATALOG = [
        'campaigns' => self::CAMPAIGNS,
        'categories' => [10 => true, 20 => true, 30 => true],
        'products' => [100 => true],
    ];
    private const FACTS = [
        'owned' => ['plan:Basic' => 'active'], 'blocked' => [], 'paid' => [1 => true],
        'interest' => [], 'shown' => [],
    ];
    private const DRAFT = [
        'pools' => [
            ['id' => 'one', 'name' => 'A', 'categories' => [10], 'mode' => 'manual'],
            ['id' => 'two', 'name' => 'B', 'skus' => ['W'], 'allow' => ['three']],
            ['id' => 'three', 'name' => 'C', 'domains' => ['THREE.EXAMPLE']],
        ],
        'offers' => [
            ['campaign' => 1, 'kind' => 'context', 'plan' => 'Basic'],
            ['campaign' => 2, 'kind' => 'upgrade', 'requires' => ['campaign:1'], 'priority' => 10],
            ['campaign' => 3, 'sku' => 'W', 'priority' => 50],
            ['campaign' => 4, 'priority' => 100, 'product' => 100],
            ['campaign' => 5, 'priority' => 99],
        ],
    ];

    private function engine(array $draft): OfferPoolEngine
    {
        return new OfferPoolEngine(OfferPoolPolicy::validate($draft, self::CATALOG), self::CAMPAIGNS);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCatalogGrowthAfterSavingSharedDomainsFitsTheWebWorker(): void
    {
        ini_set('memory_limit', '128M');
        $pools = [];
        foreach (range(1, 100) as $n) {
            $pools[] = ['id' => "brand$n", 'name' => "Brand $n", 'mode' => 'automatic', 'domains' => ['catalog.example']];
        }
        $saved = OfferPoolPolicy::validate(['pools' => $pools, 'offers' => []], self::CATALOG);
        $db = new \Tests\Support\FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('SELECT customer_id FROM 202_customers', [['customer_id' => 42]]);
        $db->whenQueryContainsReturnRows('SELECT first_click_id FROM 202_customers', [['first_click_id' => 1]]);
        $db->whenQueryContainsReturnRows('SELECT revision, policy FROM 202_offer_pools', [
            ['revision' => 1, 'policy' => json_encode($saved, JSON_THROW_ON_ERROR)],
        ]);
        $catalog = [];
        foreach (range(1000, 9499) as $id) {
            $catalog[] = ['id' => $id, 'category' => 1, 'name' => "Plan $id", 'url' => "https://catalog.example/$id"];
        }
        $db->whenQueryContainsReturnRows('SELECT aff_campaign_id AS id', $catalog);
        $db->whenQueryContainsReturnRows('MAX(ck.click_time) AS last_at', [['id' => 1000, 'last_at' => time()]]);
        $api = new \Api\V3\Controllers\LtvController($db, 1);
        self::assertNull($api->customerNextOffer(42)['data']);
        self::assertSame(1000, $api->customerNextOffer(42, ['pool' => 'brand1'])['data']['campaign_id']);
        $preview = $api->previewOfferPools(['customer_id' => 42])['data'];
        self::assertCount(100, $preview['decisions']);
        self::assertSame(8499, $preview['decisions'][99]['excluded_total']);
        self::assertSame(1000, $preview['decisions'][99]['offer']['campaign_id']);
        self::assertLessThan(2000000, strlen(json_encode($preview, JSON_THROW_ON_ERROR)));
        self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/i', implode("\n", $db->preparedSql));
    }

    public function testCrossSellsAreOneHopAndOneWayEvenWithAutomaticMembership(): void
    {
        $policy = self::DRAFT;
        $engine = $this->engine($policy);
        self::assertSame(['one'], $engine->sources(self::FACTS, null));
        self::assertSame([], $engine->sources(['owned' => ['sku:w' => 1]] + self::FACTS, null));
        self::assertSame(['two'], $engine->sources(['owned' => ['sku:W' => 1]] + self::FACTS, null));
        self::assertSame(['one', 'three'], $engine->sources(['interest' => [4 => 100]] + self::FACTS, null));
        self::assertSame(2, $engine->rank(['one'], self::FACTS, [], [], 100)['one']['offer']['campaign_id']);
        $policy['pools'][0]['allow'] = ['two'];
        $ranked = $this->engine($policy)->rank(['one', 'two', 'three'], self::FACTS, [], [], 100);
        self::assertSame(3, $ranked['one']['offer']['campaign_id']);
        self::assertSame('two', $ranked['one']['offer']['why']['destination']);
        self::assertSame([2], array_column($ranked['one']['alternatives'], 'campaign_id'));
        self::assertSame(4, $ranked['two']['offer']['campaign_id']);
        self::assertSame([], $ranked['three']['alternatives']);
        $policy['pools'][0]['exclude'] = [3];
        $policy['offers'][1]['excludes'] = ['plan:Basic'];
        self::assertNull($this->engine($policy)->rank(['one'], self::FACTS, [], [], 100)['one']['offer']);
    }

    public function testComparisonRetainsWinnerTotalsAndFirstEightExclusions(): void
    {
        $campaigns = [];
        foreach (range(16, 1) as $id) {
            $campaigns[$id] = ['category' => $id === 1 ? 10 : 20, 'name' => "Plan $id", 'url' => "https://studio.example/$id"];
        }
        $policy = OfferPoolPolicy::validate(['pools' => [
            ['id' => 'entry', 'name' => 'Entry', 'categories' => [10], 'allow' => ['closed', 'workshops']],
            ['id' => 'closed', 'name' => 'Closed', 'categories' => [20], 'paused' => true],
            ['id' => 'workshops', 'name' => 'Workshops', 'categories' => [20]],
        ], 'offers' => []], ['campaigns' => $campaigns, 'categories' => [10 => true, 20 => true], 'products' => []]);
        $engine = new OfferPoolEngine($policy, $campaigns);
        $sale = ['buyers' => 1, 'orders' => 1, 'net' => 20, 'currency' => 'USD'];
        $sales = [1 => $sale, 2 => $sale, 3 => $sale];
        $facts = ['owned' => ['campaign:1' => 'purchased']] + self::FACTS;
        $full = $engine->rank(['entry'], $facts, $sales, [], 100)['entry'];
        $compact = $engine->rank(['entry'], $facts, $sales, [], 100, comparison: true)['entry'];

        self::assertSame(2, $full['offer']['campaign_id']);
        self::assertSame('workshops', $full['offer']['why']['destination']);
        self::assertSame([3], array_column($full['alternatives'], 'campaign_id'));
        self::assertSame(14, $full['excluded_total']);
        self::assertSame($full['offer'], $compact['offer']);
        self::assertSame($full['alternatives_total'], $compact['alternatives_total']);
        self::assertSame($full['excluded_total'], $compact['excluded_total']);
        self::assertSame(array_slice($full['excluded'], 0, 8), $compact['excluded']);
        self::assertSame([], $compact['alternatives']);
    }

    public function testNoGlobalPopularityOrUnrelatedTransitionsCanLeakThrough(): void
    {
        $draft = self::DRAFT;
        $draft['pools'][0]['mode'] = 'automatic';
        $engine = $this->engine($draft);
        $path = ['from_customers' => 20, 'transition_count' => 13, 'last_seen_at' => 100];
        $facts = ['paid' => [1 => true, 4 => true]] + self::FACTS;
        $decision = $engine->rank(['one'], $facts, [], [2 => [4 => $path]], 100);
        self::assertNull($decision['one']['offer']);
        $decision = $engine->rank(['one'], $facts, [], [2 => [4 => $path, 1 => $path]], 100);
        self::assertSame(13, $decision['one']['offer']['why']['follow_on']);
        self::assertSame('high', $decision['one']['offer']['why']['confidence']);
        $facts['interest'] = [2 => 99];
        self::assertSame('engagement', $engine->rank(['one'], $facts, [], [], 100)['one']['offer']['why']['basis']);
        $draft['pools'][0]['mode'] = 'manual';
        $draft['offers'][1]['priority'] = 0;
        self::assertNull($this->engine($draft)->rank(['one'], $facts, [], [], 100)['one']['offer']);
    }

    public function testInvalidSettingsNeverBroadenMembership(): void
    {
        foreach (
            [
            ['id' => 'two'], ['allow' => ['one']], ['allow' => ['unknown']], ['mode' => 'random'],
            ['days' => 0], ['limit' => -1], ['paused' => 'false'], ['campaigns' => ['2']],
            ['domains' => ['*.example']], ['domains' => ['https://one.example/']], ['extra' => 1],
            ] as $invalid
        ) {
            $policy = self::DRAFT;
            $policy['pools'][0] = $invalid + $policy['pools'][0];
            try {
                $this->engine($policy);
                self::fail('Accepted ' . json_encode($invalid));
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        $policy = self::DRAFT;
        $policy['offers'][1]['requires'] = [];
        $this->expectException(InvalidArgumentException::class);
        $this->engine($policy);
    }
}
