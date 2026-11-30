<?php

declare(strict_types=1);

namespace Tests\Apps\Android;

use Api\V3\Apps\Android\InstallToken;
use Api\V3\Apps\Android\ReferrerParser;
use Api\V3\Apps\AppIdentity;
use Api\V3\Apps\StoreLink;
use PHPUnit\Framework\TestCase;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * The install token and the referrer it rides in
 * (documentation/invariants/schema.md, SCHEMA-03 to -06).
 */
final class InstallTokenAndReferrerInvariantsTest extends TestCase
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    private static function key(): string
    {
        return (string) hex2bin(str_repeat('ab', 32));
    }

    /** @return list<int> */
    private static function clickIds(): array
    {
        $ids = range(1, 3000);
        for ($k = 1, $p = 10; $k <= 18; $k++, $p *= 10) {
            array_push($ids, $p - 1, $p, $p + 1);
        }
        array_push($ids, PHP_INT_MAX - 1, PHP_INT_MAX);

        return $ids;
    }

    public function testATokenNamesItsClickThroughTheLinkAndTheReferrer(): void
    {
        $key = self::key();
        $checked = Property::exhaust(
            'verify(forClick(n)) = n, and the token is the same bytes after the link builder, Play and the parser',
            self::clickIds(),
            static function (int $id) use ($key): void {
                $token = InstallToken::forClick($id, $key);
                self::assertSame($id, InstallToken::verify($token, $key));
                self::assertSame($id, InstallToken::clickIdOf($token));
                self::assertSame($token, rawurlencode($token), 'the redirect writes it into the link unchanged');
                self::assertSame($token, InstallToken::expand($id, static fn (): string => $key));
                self::assertSame($token, InstallToken::expand((string) $id, static fn (): string => $key));

                // The link as the redirect sends it, read as Play reads it
                // (the referrer parameter decoded once), then as the intake does.
                $link = str_replace(StoreLink::INSTALL_TOKEN, $token, StoreLink::template(AppIdentity::ANDROID, 'com.example.app'));
                parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
                $parsed = ReferrerParser::parse((string) $query['referrer']);
                self::assertSame('ours', $parsed['class']);
                self::assertSame([$token], $parsed['tokens']);
            }
        );
        self::assertSame(3000 + 54 + 2, $checked);
    }

    public function testNoOtherSpellingVerifies(): void
    {
        $key = self::key();
        $domain = [];
        foreach ([1, 42, 999_999_999, PHP_INT_MAX] as $id) {
            for ($at = 0; $at < 16; $at++) {
                foreach (str_split(self::ALPHABET) as $char) {
                    $domain[] = [$id, $at, $char];
                }
            }
        }
        $checked = Property::exhaust(
            'a token with one signature character replaced does not verify',
            $domain,
            static function (array $in) use ($key): void {
                [$id, $at, $char] = $in;
                $token = InstallToken::forClick($id, $key);
                $dot = (int) strpos($token, '.');
                $forged = substr_replace($token, $char, $dot + 1 + $at, 1);
                self::assertSame($forged === $token ? $id : null, InstallToken::verify($forged, $key));
            }
        );
        self::assertSame(4 * 16 * 64, $checked);

        $token = InstallToken::forClick(42, $key);
        $mac = substr($token, 3);
        foreach (['042.' . $mac, '+42.' . $mac, ' ' . $token, $token . "\n", $token . '=', '42.' . $mac . 'A', '42' . $mac, '4２.' . $mac,
            '9223372036854775808.' . $mac, '0.' . $mac, '-42.' . $mac, '42.0.' . $mac] as $other) {
            self::assertNull(InstallToken::clickIdOf($other), var_export($other, true) . ' is not a token');
            self::assertNull(InstallToken::verify($other, $key));
        }
        self::assertNull(InstallToken::verify($token, (string) hex2bin(str_repeat('ac', 32))), 'another key');
    }

    public function testASignatureIsForItsOwnClickOnly(): void
    {
        $key = self::key();
        $macs = [];
        foreach (range(1, 400) as $id) {
            $macs[$id] = substr(InstallToken::forClick($id, $key), strlen((string) $id) + 1);
        }
        self::assertCount(400, array_unique($macs));
        $pairs = (static function () use ($macs): \Generator {
            foreach ($macs as $signed => $mac) {
                foreach (array_keys($macs) as $claimed) {
                    yield [$signed, $claimed, $mac];
                }
            }
        })();
        $checked = Property::exhaust(
            'the signature of click a verifies under click b only when a = b',
            $pairs,
            static function (array $in) use ($key): void {
                [$signed, $claimed, $mac] = $in;
                self::assertSame($signed === $claimed ? $claimed : null, InstallToken::verify($claimed . '.' . $mac, $key));
            }
        );
        self::assertSame(400 * 400, $checked);
    }

    public function testAnyReferrerIsReadIntoOneClassAndValuesAColumnHolds(): void
    {
        $fragments = ['p202', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'x', '=', '=', '&', '&', '&&',
            'google-play', 'organic', '%FF', '%26', '%3D', '%', '+', ' ', "\xC3", "\xF0\x9F\x98\x80", 'é', '{"source":{"data":"a","nonce":"b"}}',
            '42.AAAAAAAAAAAAAAAA', "\0", str_repeat('a', 300), str_repeat("\xF0\x9F\x98\x80", 80)];
        Property::forAll(
            'parse() never throws; ours exactly when a p202 pair is there; every field fits varchar(255) as UTF-8; raw fits 2048 bytes',
            static function (Randomizer $r) use ($fragments): string {
                $out = '';
                for ($n = $r->getInt(0, 14), $i = 0; $i < $n; $i++) {
                    $out .= $fragments[$r->getInt(0, count($fragments) - 1)];
                }

                return $out;
            },
            static function (string $referrer): void {
                $parsed = ReferrerParser::parse($referrer);
                self::assertContains($parsed['class'], ['ours', 'organic', 'third_party']);
                self::assertSame($parsed['tokens'] !== [], $parsed['class'] === 'ours');
                $named = false;
                foreach (explode('&', $referrer) as $pair) {
                    $named = $named || ($pair !== '' && urldecode(explode('=', $pair, 2)[0]) === 'p202');
                }
                self::assertSame(trim($referrer) !== '' && $named, $parsed['class'] === 'ours');
                self::assertSame(['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid'], array_keys($parsed['fields']));
                foreach ($parsed['fields'] as $value) {
                    if ($value !== null) {
                        self::assertNotSame('', $value);
                        self::assertLessThanOrEqual(ReferrerParser::FIELD_LIMIT, strlen($value));
                        self::assertTrue(mb_check_encoding($value, 'UTF-8'));
                    }
                }
                self::assertLessThanOrEqual(ReferrerParser::RAW_LIMIT, strlen($parsed['raw']));
                self::assertSame(strlen($referrer) > ReferrerParser::RAW_LIMIT, $parsed['truncated']);
                if ($parsed['class'] === 'organic') {
                    self::assertSame([], array_filter([$parsed['fields']['utm_campaign'], $parsed['fields']['utm_term'],
                        $parsed['fields']['utm_content'], $parsed['fields']['gclid']], static fn (?string $v): bool => $v !== null));
                }
            },
            600
        );
    }

    /** Meta's envelope is longer than the column its field is cut to; it is still Meta's. */
    public function testAMetaEnvelopeOfAnyLengthIsRecognised(): void
    {
        $checked = Property::exhaust(
            'utm_content holding {"source":{"data":…,"nonce":…}} is the Meta envelope whatever its length',
            range(0, 600, 3),
            static function (int $dataLength): void {
                $envelope = (string) json_encode(['app' => 123456789, 't' => 1727200000,
                    'source' => ['data' => str_repeat('a', $dataLength), 'nonce' => str_repeat('cd', 12)]]);
                $parsed = ReferrerParser::parse('utm_source=apps.facebook.com&utm_campaign=fb4a&utm_content=' . rawurlencode($envelope));
                self::assertTrue($parsed['meta_envelope'], strlen($envelope) . ' bytes');
                self::assertSame('third_party', $parsed['class']);
                self::assertLessThanOrEqual(ReferrerParser::FIELD_LIMIT, strlen((string) $parsed['fields']['utm_content']));
            }
        );
        self::assertSame(201, $checked);
        self::assertFalse(ReferrerParser::parse('utm_content=' . rawurlencode('{"source":{"data":"a"}}'))['meta_envelope']);
        self::assertFalse(ReferrerParser::parse('utm_content=x&utm_content=' . rawurlencode('{"source":{"data":"a","nonce":"b"}}'))['meta_envelope'],
            'the first utm_content is the one stored, so the one judged');
    }
}
