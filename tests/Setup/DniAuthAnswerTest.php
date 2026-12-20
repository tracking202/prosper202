<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/202-config/functions-tracking202.php';

/**
 * Account › API integrations saves a DNI network only when the service's
 * answer to the authorization says whether its offers are imported
 * (`processed`, 0 or 1). A 200 without it was read as authorized, stored
 * processed as '' and logged undefined-index warnings (CLAUDE.md #4).
 */
final class DniAuthAnswerTest extends TestCase
{
    public function testTheServicesAnswerIsKept(): void
    {
        // As the service answers: no currency.
        self::assertSame(['auth' => true, 'processed' => 0], dniAuthAnswer(200, '{"code":200,"processed":0}'));
        self::assertSame(['auth' => true, 'processed' => 1], dniAuthAnswer(200, '{"code":200,"processed":1}'));
    }

    public function testAnotherStatusIsTheCredentialsRefused(): void
    {
        self::assertSame(['auth' => false], dniAuthAnswer(400, '{"code":400,"message":"Invalid API Key"}'));
        self::assertSame(['auth' => false], dniAuthAnswer(0, false));
    }

    /** @return iterable<string, array{string|bool}> */
    public static function notAnAnswer(): iterable
    {
        yield 'an empty object' => ['{}'];
        yield 'no processed' => ['{"code":200,"currency":"USD"}'];
        yield 'processed null' => ['{"code":200,"processed":null}'];
        yield 'processed as text' => ['{"code":200,"processed":"1"}'];
        yield 'processed out of range' => ['{"code":200,"processed":2}'];
        yield 'processed true' => ['{"code":200,"processed":true}'];
        yield 'a list' => ['[1]'];
        yield 'not JSON' => ['<html>maintenance</html>'];
        yield 'an empty body' => [''];
        yield 'nothing read' => [false];
    }

    /** @dataProvider notAnAnswer */
    public function testA200WithoutTheResultIsAFailedAuthorizationThatSaysSo(string|bool $body): void
    {
        $answer = dniAuthAnswer(200, $body);
        self::assertFalse($answer['auth']);
        self::assertSame(\P202_DNI_AUTH_UNANSWERED, $answer['error'] ?? null);
        self::assertStringContainsString('the network was not saved', \P202_DNI_AUTH_UNANSWERED);
        self::assertArrayNotHasKey('processed', $answer);
    }
}
