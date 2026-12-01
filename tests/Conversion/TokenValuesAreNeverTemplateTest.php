<?php

declare(strict_types=1);

namespace Tests\Conversion;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\TrafficSourcePixels;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * A token's value is written into a URL as data, never as template
 * (documentation/invariants/click.md, CLICK-03 to CLICK-05): it is encoded
 * to characters that hold no bracket, and the template is filled in one
 * pass, so nothing a visitor sends is read as a placeholder, not even one
 * its value completes with the brackets around it, and each placeholder is
 * filled once.
 */
final class TokenValuesAreNeverTemplateTest extends TestCase
{
    /** Every byte, alone and after every other byte: the encoding is the byte's own. */
    public function testEveryByteIsEncodedToUrlSafeTextThatDecodesBack(): void
    {
        $checked = Property::exhaust(
            'rawurldecode(encode(s)) is s, and encode(s) holds only unreserved characters, % and @',
            (static function (): iterable {
                for ($a = 0; $a < 256; $a++) {
                    yield chr($a);
                    for ($b = 0; $b < 256; $b++) {
                        yield chr($a) . chr($b);
                    }
                }
            })(),
            static function (string $value): void {
                $encoded = TrafficSourcePixels::encode($value);
                self::assertIsString($encoded);
                self::assertSame(strlen($encoded), strspn($encoded, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~%@'));
                self::assertSame($value, rawurldecode($encoded));
            }
        );

        self::assertSame(256 + 65536, $checked);
    }

    /** A value that spells a placeholder is that text, encoded, wherever its token stands. */
    public function testAValueThatSpellsAPlaceholderIsNotFilled(): void
    {
        self::assertSame(
            'https://offer.test/?a=%5B%5Bsubid%5D%5D&b=777&c=%5B%5Bc1%5D%5D',
            TrafficSourcePixels::replaceTokens(
                'https://offer.test/?a=[[c1]]&b=[[subid]]&c=[[c2]]',
                ['subid' => '777', 'c1' => '[[subid]]', 'c2' => '[[c1]]'],
                1
            )
        );
        self::assertSame(
            'https://offer.test/?a=%241&b=%5C1&c=x@y',
            TrafficSourcePixels::replaceTokens('https://offer.test/?a=[[c1]]&b=[[c2]]&c=[[c3]]', ['c1' => '$1', 'c2' => '\\1', 'c3' => 'x@y'], 1)
        );
    }

    public function testEveryTemplateIsFilledAsOnePassFillsIt(): void
    {
        $spellings = TrafficSourcePixels::tokenSpellings();
        Property::forAll(
            'replaceTokens() is the template with each placeholder replaced once, stray brackets and all',
            static function (Randomizer $r) use ($spellings): array {
                $literals = ['sub', 'id', 'c', '1', '=', '&', 'https://o.test/?', '$1', '\\1', '%', ' ', 'subid', 'c1', '[[', ']]', '[', ']', 'cp', 'c2'];
                $values = ['', 'id', '1', '2', 'c', '[[subid]]', ']]', '[[', 'a b', '$0', '\\0', "\xFF", 'é', 'x@y', 'c1', 'subid'];
                $template = '';
                for ($n = $r->getInt(0, 12), $i = 0; $i < $n; $i++) {
                    if ($r->getInt(0, 2) === 0) {
                        // Half from a few names whose pieces are the literals, so values and brackets can meet.
                        $name = $r->getInt(0, 1) === 0
                            ? ['subid', 'c1', 'c2', 'cpc', 'cpc2'][$r->getInt(0, 4)]
                            : $spellings[$r->getInt(0, count($spellings) - 1)];
                        $template .= '[[' . ($r->getInt(0, 3) === 0 ? strtoupper($name) : $name) . ']]';
                    } else {
                        $template .= $literals[$r->getInt(0, count($literals) - 1)];
                    }
                }
                $tokens = [];
                foreach (['subid', 'c1', 'c2', 't202kw', 'referer', 'cpc', 'cpc2', 'transactionid', 'payout'] as $key) {
                    $pick = $r->getInt(0, count($values) + 1);
                    if ($pick < count($values)) {
                        $tokens[$key] = $values[$pick];
                    } elseif ($pick === count($values)) {
                        $tokens[$key] = null;
                    }
                }

                return [$template, $tokens, $r->getInt(0, 1)];
            },
            static function (array $case): void {
                [$template, $tokens, $fill] = $case;
                self::assertSame(
                    self::onePass($template, $tokens, $fill === 1),
                    TrafficSourcePixels::replaceTokens($template, $tokens, $fill)
                );
            },
            3000
        );
    }

    /** With every blank filled, a template of placeholders and bracket-free text is left with no placeholder. */
    public function testEveryPlaceholderIsFilledWhenBlanksAre(): void
    {
        $spellings = TrafficSourcePixels::tokenSpellings();
        $template = 'https://o.test/?';
        foreach ($spellings as $i => $name) {
            $template .= "p$i=[[" . $name . ']]&';
        }
        $filled = TrafficSourcePixels::replaceTokens($template, ['subid' => '5'], 1);

        self::assertSame([], TrafficSourcePixels::tokensNamedIn($filled));
        self::assertStringNotContainsString('[', $filled);
        self::assertSame(count($spellings), substr_count($filled, '='));
    }

    /**
     * The reference: no regex, one index walking the template.
     *
     * @param array<string, ?string> $tokens
     */
    private static function onePass(string $template, array $tokens, bool $fill): string
    {
        $keyOf = [];
        foreach (TrafficSourcePixels::tokenSpellings() as $name) {
            $keyOf[$name] = match ($name) {
                'referrer' => 'referer',
                't202txid' => 'transactionid',
                default => $name,
            };
        }
        $out = '';
        for ($i = 0, $length = strlen($template); $i < $length;) {
            $close = substr($template, $i, 2) === '[[' ? strpos($template, ']]', $i + 2) : false;
            $name = $close === false ? null : strtolower(substr($template, $i + 2, $close - $i - 2));
            if ($name === null || !isset($keyOf[$name])) {
                $out .= $template[$i++];
                continue;
            }
            $value = $tokens[$keyOf[$name]] ?? null;
            if ($value !== null) {
                $out .= str_replace('%40', '@', rawurlencode($value));
            } elseif (!$fill) {
                $out .= substr($template, $i, $close + 2 - $i);
            }
            $i = $close + 2;
        }

        return $out;
    }
}
