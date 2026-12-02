<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Exception\ValidationException;
use Api\V3\Support\ClientReportOptions;
use PHPUnit\Framework\TestCase;

/** GET /reports/client's own parameters: each malformed value is refused naming its field (CLAUDE.md #4). */
final class ClientReportOptionsTest extends TestCase
{
    public function testNothingAskedReadsAsTheDefaults(): void
    {
        self::assertSame(['goal' => '', 'target' => null, 'client' => '', 'prepared_by' => '', 'conversion_word' => '', 'html' => false],
            ClientReportOptions::read([]));
    }

    public function testWellFormedValuesAreReadAsGiven(): void
    {
        self::assertSame([
            'goal' => 'roas', 'target' => 2.5, 'client' => 'Café Nord & Co', 'prepared_by' => 'Sam Lee',
            'conversion_word' => "sign-up", 'html' => true,
        ], ClientReportOptions::read([
            'goal' => 'roas', 'target' => ' 2.5 ', 'client' => 'Café Nord & Co', 'prepared_by' => 'Sam Lee',
            'conversion_word' => 'sign-up', 'html' => '1',
        ]));
        self::assertSame(25.0, ClientReportOptions::read(['goal' => 'cpa', 'target' => 25])['target'], 'a JSON number is a number');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusals(): array
    {
        return [
            'unknown goal' => [['goal' => 'cheap'], 'goal'],
            'goal in capitals' => [['goal' => 'CPA'], 'goal'],
            'currency sign' => [['goal' => 'cpa', 'target' => '$25'], 'target'],
            'trailing letters' => [['goal' => 'cpa', 'target' => '25abc'], 'target'],
            'exponent' => [['goal' => 'cpa', 'target' => '1e3'], 'target'],
            'zero' => [['goal' => 'cpa', 'target' => '0.00'], 'target'],
            'negative' => [['goal' => 'cpa', 'target' => '-5'], 'target'],
            'target without goal' => [['target' => '25'], 'target'],
            'word with a sign' => [['conversion_word' => 'lead!'], 'conversion_word'],
            'word starting with a digit' => [['conversion_word' => '2nd sale'], 'conversion_word'],
            'word too long' => [['conversion_word' => str_repeat('a', ClientReportOptions::WORD_MAX + 1)], 'conversion_word'],
            'name with a tab' => [['client' => "Acme\tLtd"], 'client'],
            'name with a newline' => [['prepared_by' => "Sam\nLee"], 'prepared_by'],
            'name too long' => [['client' => str_repeat('é', ClientReportOptions::NAME_MAX + 1)], 'client'],
            'name given twice' => [['client' => ['Acme', 'Other']], 'client'],
            'not UTF-8' => [['client' => "Acme \xC3\x28"], 'client'],
            'flag not a flag' => [['html' => 'yes please'], 'html'],
            'goal as a list' => [['goal' => ['cpa']], 'goal'],
        ];
    }

    /** @dataProvider refusals */
    public function testAMalformedValueIsRefusedNamingItsField(array $params, string $field): void
    {
        try {
            ClientReportOptions::read($params);
            self::fail('read() accepted ' . json_encode($params, JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (ValidationException $refused) {
            self::assertSame([$field], array_keys($refused->getFieldErrors()));
        }
    }

    public function testANameAtTheLimitIsKept(): void
    {
        $name = str_repeat('é', ClientReportOptions::NAME_MAX);
        self::assertSame($name, ClientReportOptions::read(['client' => $name])['client']);
    }
}
