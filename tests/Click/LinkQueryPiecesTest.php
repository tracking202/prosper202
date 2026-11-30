<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\PassOnClickIds;
use Prosper202\Click\TrackingLinkVariables;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * Query strings built and cut piece by piece
 * (documentation/invariants/click.md, CLICK-17 and CLICK-18): a tracking
 * link's variables, and the parameters a redirect passes on to its
 * destination.
 */
final class LinkQueryPiecesTest extends TestCase
{
    /** A value that passes problem() adds no parameter and is read back, by PHP's own reader, under its token. */
    public function testAnAcceptedValueIsReadBackUnderItsTokenAndAddsNoParameter(): void
    {
        Property::forAll(
            'query() carries each built-in token at most once, t202kw always, and no key the inputs did not name',
            static function (Randomizer $r): array {
                $pieces = ['a', 'B', '1', '{keyword}', '[kw]', '=', '%20', '+', ';', '/', ':', '@', '&', '#', '?', ' ', "\t", "\0", 'é', '{', '}'];
                $text = static function () use ($r, $pieces): string {
                    $out = '';
                    for ($n = $r->getInt(0, 4), $i = 0; $i < $n; $i++) {
                        $out .= $pieces[$r->getInt(0, count($pieces) - 1)];
                    }

                    return $out;
                };
                $values = [];
                foreach (TrackingLinkVariables::BUILT_IN as $token) {
                    if ($r->getInt(0, 2) === 0) {
                        $values[$token] = $text();
                    }
                }
                $custom = [];
                for ($n = $r->getInt(0, 3), $i = 0; $i < $n; $i++) {
                    $names = ['sub1', 'src', 'c1', 't202kw', 'utm_source', 'zone'];
                    $custom[] = ['parameter' => $names[$r->getInt(0, 5)] . ($r->getInt(0, 3) === 0 ? $i : ''), 'placeholder' => '{p' . $i . '}'];
                }

                return [$custom, $values];
            },
            static function (array $case): void {
                [$custom, $values] = $case;
                $accepted = array_filter($values, static fn (string $v): bool => TrackingLinkVariables::problem($v) === null);
                $query = TrackingLinkVariables::query($custom, $accepted);

                self::assertStringStartsWith('&', $query);
                $names = array_map(static fn (string $piece): string => explode('=', $piece, 2)[0], explode('&', substr($query, 1)));
                foreach (TrackingLinkVariables::BUILT_IN as $token) {
                    self::assertLessThanOrEqual(1, count(array_keys($names, $token, true)), $token . ' in ' . $query);
                }
                self::assertSame(1, count(array_keys($names, 't202kw', true)));
                $allowed = array_merge(TrackingLinkVariables::BUILT_IN, array_column($custom, 'parameter'));
                self::assertSame([], array_values(array_diff($names, $allowed)), $query);

                // The click scripts read the link with PHP's parser: a given value arrives under its token.
                parse_str(substr($query, 1), $read);
                foreach ($accepted as $token => $given) {
                    if (trim($given) !== '') {
                        self::assertSame(urldecode(trim($given)), $read[$token] ?? null, $token . ' in ' . $query);
                    }
                }
            },
            1500
        );
    }

    public function testARefusedValueIsExactlyOneThatWouldEndItsParameter(): void
    {
        $checked = Property::exhaust(
            'problem(v) is null exactly when v has no &, #, ?, whitespace or control character',
            (static function (): iterable {
                for ($a = 0; $a < 256; $a++) {
                    yield 'x' . chr($a) . 'y';
                }
            })(),
            static function (string $value): void {
                $byte = ord($value[1]);
                $ends = in_array($value[1], ['&', '#', '?', ' '], true) || $byte < 0x20 || $byte === 0x7F;
                self::assertSame($ends, TrackingLinkVariables::problem($value) !== null, (string) $byte);
            }
        );
        self::assertSame(256, $checked);
        self::assertNull(TrackingLinkVariables::problem(str_repeat('a', 255)));
        self::assertNotNull(TrackingLinkVariables::problem(str_repeat('a', 256)));
    }

    public function testWhatIsPassedOnIsTheLinksPiecesLessTheIdsTheDestinationCarries(): void
    {
        $ids = array_keys(ClickRecord::AD_CLICK_IDS);
        Property::forAll(
            'withoutCarried() keeps every other piece byte for byte in order, and none naming an id the URL carries',
            static function (Randomizer $r) use ($ids): array {
                $names = [...$ids, 'a', 'gclid2', 'GCLID', 'g%63lid', 'utm_source', ''];
                $values = ['', 'x', '[[gclid]]', '[[]]', 'a%26b', '1=2', '%5B%5Bgclid%5D%5D'];
                $piece = static function () use ($r, $names, $values): string {
                    $name = $names[$r->getInt(0, count($names) - 1)];

                    return $r->getInt(0, 5) === 0 ? $name : $name . '=' . $values[$r->getInt(0, count($values) - 1)];
                };
                $join = static function (int $max) use ($r, $piece): string {
                    $pieces = [];
                    for ($n = $r->getInt(0, $max), $i = 0; $i < $n; $i++) {
                        $pieces[] = $piece();
                    }

                    return implode('&', $pieces);
                };
                $url = 'https://offer.test/p' . ($r->getInt(0, 4) === 0 ? '' : '?' . $join(4)) . ($r->getInt(0, 3) === 0 ? '#' . $join(2) : '');

                return [$join(6) . ($r->getInt(0, 1) === 0 ? '&' : ''), $url];
            },
            static function (array $case) use ($ids): void {
                [$passOn, $url] = $case;
                $carried = PassOnClickIds::carriedBy($url);
                $kept = PassOnClickIds::withoutCarried($passOn, $url);

                // Reference: PHP's own reading of the destination's query.
                $query = (string) parse_url($url, PHP_URL_QUERY);
                $expected = [];
                foreach (explode('&', $query) as $piece) {
                    $parts = explode('=', $piece, 2);
                    $name = urldecode($parts[0]);
                    $value = urldecode($parts[1] ?? '');
                    if (in_array($name, $ids, true) && $value !== '' && preg_match('/^\[\[[^\[\]]*\]\]$/', $value) !== 1) {
                        $expected[$name] = true;
                    }
                }
                self::assertSame($expected, $carried, $url);

                $wanted = [];
                foreach (explode('&', $passOn) as $piece) {
                    if (!isset($carried[urldecode(explode('=', $piece, 2)[0])])) {
                        $wanted[] = $piece;
                    }
                }
                $wanted = implode('&', $wanted);
                self::assertSame($carried === [] ? $passOn : (trim($wanted, '&') === '' ? '' : $wanted), $kept);
                self::assertSame($kept, PassOnClickIds::withoutCarried($kept, $url), 'cut again, it is the same');
            },
            2000
        );
    }
}
