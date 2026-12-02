<?php

declare(strict_types=1);

namespace Tests\Destinations\Capi;

use PHPUnit\Framework\TestCase;
use Prosper202\Destinations\Capi\HashMatch;

/**
 * Each platform's clean-up gives what the browser tool's engine gives for the
 * same email or phone number, and the matcher names the platform whose
 * clean-up produced a hash.
 */
final class HashMatchTest extends TestCase
{
    /** @return list<array{0: string, 1: string}> */
    private static function values(): array
    {
        return [
            ['Jane.Doe+gifts@Gmail.com', '1'], ['  JANE@Example.COM ', ''], ['j a n e@example.com', ''], ['jane@googlemail.com', ''],
            ['not an email', '1'], ['a@b', ''], ['a@@b.com', ''],
            ['+1 (212) 555-0187', ''], ['(212) 555-0187', '1'], ['12125550187', '1'], ['212 555 0187', ''], ['0044 7700 900123', ''],
            ['07700 900123', '44'], ['+44 (0)7700 900123', ''], ['+0 123', ''], ['123', '1'], ['+1234567890123456', ''], ['', '1'],
            ['555-0187', '+1'], ['ÉLODIE@exemple.fr', ''],
        ];
    }

    public function testCleanUpsMatchTheEngine(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('Node is required to run the engine.');
        }
        $values = self::values();
        $file = tempnam(sys_get_temp_dir(), 'capi');
        self::assertIsString($file);
        try {
            file_put_contents($file, json_encode(['values' => $values], JSON_THROW_ON_ERROR));
            $out = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/capi-harness.js') . ' ' . escapeshellarg($file));
        } finally {
            unlink($file);
        }
        self::assertIsString($out, 'the engine did not run');
        $engine = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(count($values), $engine);
        foreach ($values as $i => [$value, $cc]) {
            self::assertSame($engine[$i], [HashMatch::email($value, false), HashMatch::email($value, true), HashMatch::phone($value, $cc), hash('sha256', $value)], $value);
        }
    }

    public function testNamesTheCleanUpThatProducedTheHash(): void
    {
        $google = HashMatch::match('Jane.Doe+gifts@Gmail.com', '1', hash('sha256', 'janedoe@gmail.com'));
        self::assertSame('match', $google['verdict']);
        self::assertSame('Google email (Gmail clean-up)', $google['matched']);
        self::assertSame(['Meta, TikTok, LinkedIn email', 'Google email (Gmail clean-up)'], array_column($google['candidates'], 'used_by'));

        $meta = HashMatch::match('(212) 555-0187', '1', strtoupper(hash('sha256', '12125550187')));
        self::assertSame('Meta and LinkedIn phone (no +)', $meta['matched']);
        self::assertSame('+12125550187', $meta['candidates'][0]['value']);

        self::assertSame('no_cleanup', HashMatch::match('Jane@Example.com', '', hash('sha256', 'Jane@Example.com'))['verdict']);
        self::assertSame('no_match', HashMatch::match('jane@example.com', '', hash('sha256', 'other'))['verdict']);
        self::assertSame('not_a_hash', HashMatch::match('jane@example.com', '', 'abc')['verdict']);
        self::assertSame('listed', HashMatch::match('jane@example.com', '', '')['verdict']);
        self::assertSame('unreadable', HashMatch::match('hello', '', 'abc')['verdict']);
        self::assertSame('none', HashMatch::match('  ', '1', 'abc')['verdict']);
    }
}
