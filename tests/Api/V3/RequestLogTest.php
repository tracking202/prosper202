<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\RequestContext;
use Api\V3\Router;
use Api\V3\Support\RequestLog;
use PHPUnit\Framework\TestCase;

/**
 * The request id is the caller's word: kept only when it can neither end a
 * log line nor pass for another of its fields. The dispatcher's use of it is
 * RequestLogServedIntegrationTest's.
 */
final class RequestLogTest extends TestCase
{
    protected function setUp(): void
    {
        RequestContext::reset();
    }

    protected function tearDown(): void
    {
        RequestContext::reset();
    }

    /** @dataProvider usableIds */
    public function testAUsableIdIsKept(string $id): void
    {
        self::assertSame($id, RequestLog::of($id, 'GET', 0.0)->id);
    }

    /** @return iterable<array{string}> */
    public static function usableIds(): iterable
    {
        yield ['agent-7f3a'];
        yield ['01J9.Z_x'];
        yield [str_repeat('a', 64)];
        yield ['3f0c2f6e-9a53-4a53-8f4c-1b1f5d1f7a10'];
    }

    /** @dataProvider unusableIds */
    public function testAnyOtherIdIsReplaced(mixed $sent): void
    {
        $first = RequestLog::of($sent, 'GET', 0.0)->id;
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $first);
        self::assertNotSame($first, RequestLog::of($sent, 'GET', 0.0)->id);
    }

    /** @return iterable<string, array{mixed}> */
    public static function unusableIds(): iterable
    {
        yield 'none' => [null];
        yield 'empty' => [''];
        yield 'short' => ['short77'];
        yield 'long' => [str_repeat('a', 65)];
        yield 'a trailing newline' => ["agent-7f3a\n"];
        yield 'a second line' => ["agent-7f3a\np202 api request id=other-one"];
        yield 'a carriage return' => ["agent\r7f3a"];
        yield 'another field' => ['agent-7f3a status=200'];
        yield 'an equals sign' => ['id=agent7f3a'];
        yield 'a terminal escape' => ["agent\x1b[2J7f3a"];
        yield 'not ASCII' => ['agent-7f3é'];
        yield 'two headers joined' => ['agent-7f3a, agent-7f3b'];
        yield 'a list' => [['agent-7f3a']];
    }

    public function testTheLineSaysWhoAskedForWhatAndHowItEnded(): void
    {
        $log = RequestLog::of('agent-7f3a', 'get', 100.0);
        self::assertSame('p202 api request id=agent-7f3a method=GET route=- status=503 user=0 key=- ms=0', $log->line(503, 99.0));

        RequestContext::setActorUserId(7);
        RequestContext::setApiKeyRef('apikey:0123abcd');
        $log->asked('/clicks/12');
        self::assertSame('p202 api request id=agent-7f3a method=GET route=/clicks/... status=402 user=7 key=apikey:0123abcd ms=250', $log->line(402, 100.25));
    }

    public function testAMethodThatIsNoneIsNotWritten(): void
    {
        self::assertStringContainsString(' method=- ', RequestLog::of('agent-7f3a', "GET status=200\n", 0.0)->line(405, 0.0));
    }

    /** @dataProvider routes */
    public function testOnlyTheApisOwnWordsAndNumbersAreWrittenOfAPath(string $path, ?string $pattern, string $written): void
    {
        $log = RequestLog::of('agent-7f3a', 'GET', 0.0);
        $log->asked($path);
        if ($pattern !== null) {
            $router = new Router();
            $router->get($pattern, static fn (): array => []);
            $match = $router->match('GET', $path);
            self::assertNotNull($match);
            $log->matched($match);
        }
        self::assertStringContainsString(" route=$written status=", $log->line(200, 0.0));
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function routes(): iterable
    {
        yield 'a list' => ['/campaigns', '/campaigns', '/campaigns'];
        yield 'a number' => ['/rotators/4/rules/19', '/rotators/{id}/rules/{ruleId}', '/rotators/4/rules/19'];
        yield 'a key in a matched route' => ['/users/3/api-keys/5f5e100abc', '/users/{id}/api-keys/{key}', '/users/3/api-keys/{key}'];
        yield 'a line in a matched route' => ["/clicks/1\nx", '/clicks/{id}', '/clicks/{id}'];
        yield 'a key before a route matched' => ['/offline-conversions/5f5e100abc', null, '/offline-conversions/...'];
        yield 'an edge\'s call' => ['/edge/clicks', null, '/edge/...'];
        yield 'no route of the API' => ['/wp-login status=200', null, '-'];
        yield 'the root' => ['/', null, '-'];
    }

    public function testAFailureNamesTheRequest(): void
    {
        self::assertSame('API v3 answered 500 (request agent-7f3a)', RequestLog::of('agent-7f3a', 'GET', 0.0)->failed('API v3 answered 500'));
    }
}
