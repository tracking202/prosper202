<?php

declare(strict_types=1);

namespace Tests\Repository;

use PHPUnit\Framework\TestCase;
use Prosper202\Repository\Cached\CachedDeviceRepository;
use Prosper202\Repository\Cached\CachedLocationRepository;
use Prosper202\Repository\Cached\CachedTrackingRepository;
use Prosper202\Repository\DeviceType;
use Prosper202\Repository\InMemory\InMemoryDeviceRepository;
use Prosper202\Repository\InMemory\InMemoryLocationRepository;
use Prosper202\Repository\InMemory\InMemoryTrackingRepository;
use Prosper202\Repository\Mysql\MysqlLocationRepository;
use Tests\Support\Property;

/**
 * One cache key, one row (documentation/invariants/click.md, CLICK-06): two
 * lookups that name different rows never share a key, in one table or across
 * tables, whatever their values hold. A shared key answers the second lookup
 * with the first one's id, unread, for the cache's 30 days.
 *
 * Every lookup the cached repositories key, over every value of up to three
 * characters from an alphabet of the keys' own delimiter, a digit (the ids
 * joined to names are digits), a letter and the dash of the keys' prefixes.
 */
final class CacheKeySubjectsAreInjectiveTest extends TestCase
{
    private const ALPHABET = ['|', '1', 'a', '-'];

    public function testNoTwoLookupsOfDifferentRowsShareAKey(): void
    {
        /** @var array<string, string> $rowOf key => the row it was written for */
        $rowOf = [];
        $checked = Property::exhaust(
            'the key a lookup is cached under names its table and its stored values, and nothing else does',
            self::lookups(),
            static function (array $lookup) use (&$rowOf): void {
                [$row, $call] = $lookup;
                $cache = new ArrayIdCache();
                $call($cache);
                self::assertCount(1, $cache->writes, $row . ' was cached under one key');
                $key = $cache->writes[0][0];
                self::assertSame($row, $rowOf[$key] ??= $row, 'two rows, one key');
            }
        );

        self::assertSame(2980, $checked);
        self::assertSame(count(array_unique($rowOf)), count($rowOf));
    }

    /** @return iterable<array{string, \Closure(ArrayIdCache): mixed}> the row a lookup names, and the lookup */
    private static function lookups(): iterable
    {
        $ns = 'hash' . "\0" . '1.9.81';
        $tracking = static fn (ArrayIdCache $c) => new CachedTrackingRepository(new InMemoryTrackingRepository(), $c, $ns);
        $location = static fn (ArrayIdCache $c) => new CachedLocationRepository(new InMemoryLocationRepository(), $c, $ns);
        $device = static fn (ArrayIdCache $c) => new CachedDeviceRepository(new InMemoryDeviceRepository(), $c, $ns);
        $ids = [0, 1, 11, 2];

        foreach (self::texts() as $text) {
            $shown = bin2hex($text);
            foreach (['C1', 'C2', 'C3', 'C4'] as $c) {
                yield ["tracking_$c:$shown", static fn (ArrayIdCache $cache) => $tracking($cache)->{'findOrCreate' . $c}($text)];
            }
            foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'] as $type) {
                yield ["$type:$shown", static fn (ArrayIdCache $cache) => $tracking($cache)->findOrCreateUtm($text, $type)];
            }
            foreach (['c1', 'a', 'a1', 'id'] as $name) {
                yield ["customvar $name:$shown", static fn (ArrayIdCache $cache) => $tracking($cache)->findOrCreateCustomVar($name, $text)];
            }
            foreach ([1, 11, 2] as $variable) {
                yield ["variable $variable:$shown", static fn (ArrayIdCache $cache) => $tracking($cache)->findOrCreateVariable($text, $variable)];
            }
            foreach ($ids as $country) {
                yield ["city $country:$shown", static fn (ArrayIdCache $cache) => $location($cache)->findOrCreateCity($text, $country)];
                yield ["region $country:$shown", static fn (ArrayIdCache $cache) => $location($cache)->findOrCreateRegion($text, $country)];
            }
            yield ["isp:$shown", static fn (ArrayIdCache $cache) => $location($cache)->findOrCreateIsp($text)];
            yield ["country:$shown", static fn (ArrayIdCache $cache) => $location($cache)->findOrCreateCountry('Name', $text)];
            if ($text === '') {
                continue;
            }
            yield ["keyword:$shown", static fn (ArrayIdCache $cache) => $tracking($cache)->findOrCreateKeyword($text)];
            yield ["browser:$shown", static fn (ArrayIdCache $cache) => $device($cache)->findOrCreateBrowser($text)];
            yield ["platform:$shown", static fn (ArrayIdCache $cache) => $device($cache)->findOrCreatePlatform($text)];
            foreach (DeviceType::cases() as $type) {
                yield ["device {$type->value}:$shown", static fn (ArrayIdCache $cache) => $device($cache)->findOrCreateDevice($text, $type)];
            }
            yield ["url:$shown", static fn (ArrayIdCache $cache) => $location($cache)->findOrCreateSiteUrl($text)];
            // A domain's row is its host's: two texts with one host are one row.
            $host = MysqlLocationRepository::storedDomainHost($text);
            if ($host !== '') {
                yield ['domain:' . bin2hex($host), static fn (ArrayIdCache $cache) => $location($cache)->findOrCreateSiteDomain($text)];
            }
        }
        foreach (['1', '11', '1,1', '1,11', '11,1', '2'] as $set) {
            yield ["variable_set:$set", static fn (ArrayIdCache $cache) => $tracking($cache)->findOrCreateVariableSet($set)];
        }
        foreach (['1.1.1.1', '11.1.1.1', '1.1.1.11', '::1', '::11', '1::', '::1.1.1.1', '::ffff:1.1.1.1'] as $address) {
            yield ["ip:$address", static fn (ArrayIdCache $cache) => $location($cache)->findOrCreateIp($address)];
        }
    }

    /** @return list<string> every text over ALPHABET up to three characters */
    private static function texts(): array
    {
        $all = [''];
        $level = [''];
        for ($n = 1; $n <= 3; $n++) {
            $next = [];
            foreach ($level as $prefix) {
                foreach (self::ALPHABET as $character) {
                    $next[] = $prefix . $character;
                }
            }
            $all = array_merge($all, $next);
            $level = $next;
        }

        return $all;
    }
}
