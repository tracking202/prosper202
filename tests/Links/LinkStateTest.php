<?php

declare(strict_types=1);

namespace Tests\Links;

use PHPUnit\Framework\TestCase;
use Prosper202\Links\LinkAnswer;
use Prosper202\Links\LinkState;

/** What one more check makes of a link: when it is down, and when its route is a change (LinkState). */
final class LinkStateTest extends TestCase
{
    private static function down(bool $certain = false): LinkAnswer
    {
        return new LinkAnswer(LinkAnswer::DOWN, 'shop.example.com answered HTTP 500', true, $certain, 500);
    }

    /** @param list<string> $hosts */
    private static function opened(array $hosts, ?bool $kept = true): LinkAnswer
    {
        return new LinkAnswer(LinkAnswer::OK, 'fine', true, false, 200, $hosts, $kept);
    }

    public function testTwoFailuresInARowAreDownSinceTheFirst(): void
    {
        $once = (new LinkState('u'))->after(self::down(), true, 100);
        self::assertSame([LinkState::FAILING, 1, 100], [$once->status, $once->failures, $once->downSince]);
        $twice = $once->after(self::down(), true, 3700);
        self::assertSame(
            [LinkState::DOWN, 2, 100, 500],
            [$twice->status, $twice->failures, $twice->downSince, $twice->httpStatus]
        );
        $back = $twice->after(self::opened(['a']), true, 7300);
        self::assertSame(
            [LinkState::OK, 0, null, 7300],
            [$back->status, $back->failures, $back->downSince, $back->checkedAt]
        );
        self::assertSame(
            LinkState::DOWN,
            (new LinkState('u'))->after(self::down(true), true, 100, 2)->status,
            'asked twice at once'
        );
    }

    public function testAnAnswerThatIsNoVerdictEndsTheRowOfFailures(): void
    {
        $asked = (new LinkState('u'))->after(self::down(), true, 1)->after(
            new LinkAnswer(LinkAnswer::UNKNOWN, 'HTTP 403', true),
            true,
            2
        );
        self::assertSame([LinkState::UNKNOWN, 0, null], [$asked->status, $asked->failures, $asked->downSince]);
        self::assertSame(LinkState::FAILING, $asked->after(self::down(), true, 3)->status);
    }

    public function testAServerThatSeemsOfflineTakesMoreFailuresAndAnswersNoLinkThatWasDown(): void
    {
        $state = new LinkState('u');
        foreach ([LinkState::FAILING, LinkState::FAILING, LinkState::FAILING, LinkState::DOWN] as $i => $expected) {
            $state = $state->after(self::down(), true, $i, 1, 4);
            self::assertSame($expected, $state->status, "check $i");
        }
        $down = (new LinkState('u'))->after(self::down(), true, 1)->after(self::down(), true, 2);
        self::assertSame(
            LinkState::DOWN,
            $down->after(self::down(), true, 3, 1, 4)->status,
            'one already down stays down'
        );
    }

    public function testANewRouteIsAChangeWhenItIsFoundTwice(): void
    {
        $known = (new LinkState('u'))->after(self::opened(['track.example.com', 'shop.example.com']), true, 1);
        self::assertNull($known->changedAt, 'the first route is nothing to compare');
        $once = $known->after(self::opened(['track.example.com', 'other.example.net']), true, 2);
        self::assertNull($once->changedAt);
        self::assertNotNull($once->newRoute);
        $twice = $once->after(self::opened(['track.example.com', 'other.example.net']), true, 3);
        self::assertSame(3, $twice->changedAt);
        self::assertSame(
            'now goes track.example.com → other.example.net (before: track.example.com → shop.example.com)',
            $twice->change
        );
        self::assertNull($twice->newRoute);
        $again = $twice->after(self::opened(['track.example.com', 'shop.example.com']), true, 4);
        self::assertSame(3, $again->changedAt, 'a route it was seen to take before is no change');
        self::assertCount(2, $again->routes);
    }

    public function testARouteSeenOnceAndGoneIsNoChange(): void
    {
        $state = (new LinkState('u'))->after(self::opened(['a.example']), true, 1);
        foreach (['b.example', 'c.example', 'd.example'] as $i => $host) {
            $state = $state->after(self::opened([$host]), true, 2 + $i);
        }
        self::assertNull($state->changedAt, 'a network that picks a domain for each click');
    }

    public function testValuesThatNoLongerArriveAreAChange(): void
    {
        $state = (new LinkState('u'))->after(self::opened(['a.example'], true), true, 1)
            ->after(self::opened(['a.example'], false), true, 2)->after(self::opened(['a.example'], false), true, 3);
        self::assertSame(
            [3, 'no longer carries your click\'s values to the page it ends on'],
            [$state->changedAt, $state->change]
        );
    }

    public function testWwwAndHttpsOnOneHostAreTheSameRoute(): void
    {
        $state = (new LinkState('u'))->after(self::opened(['Shop.example.com']), true, 1)
            ->after(self::opened(['shop.example.com', 'www.shop.example.com']), true, 2);
        self::assertSame(
            [[['hosts' => ['shop.example.com'], 'kept' => true]], null],
            [$state->routes, $state->newRoute]
        );
    }

    public function testACheckThatOnlyConnectedLeavesTheRouteAlone(): void
    {
        $known = (new LinkState('u'))->after(self::opened(['a.example']), true, 10);
        $connected = $known->after(new LinkAnswer(LinkAnswer::OK, 'a.example answers', true), false, 20);
        self::assertSame([$known->routes, 10, 20], [$connected->routes, $connected->openedAt, $connected->checkedAt]);
        self::assertSame($known->routes, $known->after(self::down(), true, 20)->routes, 'nor does one that failed');
    }

    public function testKnownRoutesAreBoundedWithTheLatestKept(): void
    {
        $state = new LinkState('u');
        for ($i = 0; $i < 14; $i++) {
            $state = $state->after(self::opened(["h$i.example"]), true, 2 * $i)->after(
                self::opened(["h$i.example"]),
                true,
                2 * $i + 1
            );
        }
        self::assertCount(10, $state->routes);
        self::assertSame(['h13.example'], $state->routes[9]['hosts']);
    }
}
