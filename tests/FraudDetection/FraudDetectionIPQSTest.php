<?php

declare(strict_types=1);

namespace Tests\FraudDetection;

use FraudDetectionIPQS;
use PHPUnit\Framework\TestCase;

/** Exercise IPQS response handling without calling the service. */
final class FraudDetectionIPQSTest extends TestCase
{
    private function detector(?array $response): FraudDetectionIPQS
    {
        require_once __DIR__ . '/../../202-config/FraudDetectionIPQS.class.php';

        $detector = $this->getMockBuilder(FraudDetectionIPQS::class)
            ->setConstructorArgs([[
                'key' => 'test',
                'ip' => (object) ['address' => '127.0.0.1'],
                'user_agent' => 'test',
                'language' => 'en',
            ]])
            ->onlyMethods(['get_IPQ_URL'])
            ->getMock();
        $detector->method('get_IPQ_URL')->willReturn($response === null ? null : json_encode($response));

        return $detector;
    }

    /** A successful account lookup authorizes the key. */
    public function testVerifyKeyWithValidResponse(): void
    {
        self::assertTrue($this->detector(['success' => true])->verifyKey());
    }

    /** A refusal carries the service's explanation. */
    public function testVerifyKeyWithInvalidKeyResponse(): void
    {
        $detector = $this->detector(['success' => false, 'message' => 'Invalid API key']);
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid API key');
        $detector->verifyKey();
    }

    /** A missing response cannot authorize a key. */
    public function testVerifyKeyWithNullResponse(): void
    {
        $detector = $this->detector(null);
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid or unauthorized key');
        $detector->verifyKey();
    }

    /** @return iterable<string, array{int, bool}> */
    public static function scores(): iterable
    {
        yield 'minimum' => [0, false];
        yield 'low' => [50, false];
        yield 'just below' => [79, false];
        yield 'at threshold' => [80, true];
        yield 'high' => [85, true];
        yield 'maximum' => [100, true];
    }

    /** @dataProvider scores */
    public function testFraudThreshold(int $score, bool $expected): void
    {
        $detector = $this->detector(['fraud_score' => $score]);
        self::assertSame($expected, $detector->isFraud((object) ['address' => '127.0.0.1']));
    }

    /** A failed lookup carries the provider's message. */
    public function testIsFraudThrowsExceptionForErrorResponse(): void
    {
        $detector = $this->detector(['message' => 'Rate limit exceeded']);
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Rate limit exceeded');
        $detector->isFraud((object) ['address' => '127.0.0.1']);
    }

    /** A missing response cannot be interpreted as a safe score. */
    public function testIsFraudThrowsExceptionForNullResponse(): void
    {
        $detector = $this->detector(null);
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('No Response');
        $detector->isFraud((object) ['address' => '127.0.0.1']);
    }
}
