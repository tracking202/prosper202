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
