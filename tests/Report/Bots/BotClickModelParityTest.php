<?php

declare(strict_types=1);

namespace Tests\Report\Bots;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Bots\BotClickModel;

/**
 * BotClickModel scores a click log as the reference scoring
 * (bot-engine.js) does, on the signals both read: data-centre networks,
 * clicks within a minute, three or more a day, the small hours and the
 * countries targeted. The logs mix bursts, data-centre ranges with several
 * addresses in one /24, buyers, placements and clicks with no address, with
 * every click's cost known or with a cost per click. The engine's guess at a
 * missing cost (the median) is not ported, so every case gives one or the
 * other.
 *
 * One rule departs from the engine on purpose: the engine widens three
 * excluded addresses in a /24 to a wildcard whatever else the /24 holds,
 * and the port widens only a /24 whose every address read is excluded, so
 * a wildcard never covers an address that converted or was kept. The
 * expected wildcards and IP list are the engine's excluded addresses put
 * through that rule (portWildcards()).
 *
 * The small hours depart too: the engine reads the hour of the clock it is
 * given, and the port the visitor's, in every zone of the click's country,
 * so the engine is handed the port's answer as an hour.
 *
 * Two more depart on purpose. The port offers an address for exclusion only
 * with BotClickModel::EXCLUDE_LIKELY likely clicks (these logs carry no bot
 * check, list or crawler flag, which lift that floor), so the engine's
 * excluded addresses are put through that floor first (portExclude()). And
 * the port's data-centre names match short names only as words and leave
 * out networks that also carry people; every ISP these logs use is read
 * alike by both, which the test asserts.
 */
final class BotClickModelParityTest extends TestCase
{
    private const array ISPS = [
        'Comcast Cable', 'Verizon Fios', 'Amazon.com AWS EC2', 'DigitalOcean LLC', 'OVH SAS', 'Spectrum',
        'Hetzner Online', 'BT Broadband', '',
    ];
    private const array COUNTRIES = ['US', 'US', 'US', 'CA', 'GB', 'IN', 'BR', ''];
    private const array PLACES = ['news.example', 'games.example', 'app::12345', 'blog.example', ''];

    /**
     * @return list<array{
     *     ip: string, t: int, isp: string, country: string, place: string, conv: bool, cost: ?float,
     *     campaign: string, keyword: string
     * }>
     */
    private static function log(int $seed, int $visitors, bool $costs): array
    {
        mt_srand($seed);
        $start = 1764547200; // 2025-12-01 00:00 UTC
        $rows = [];
        for ($v = 0; $v < $visitors; $v++) {
            $farm = mt_rand(0, 4) === 0;
            $ip = $farm
                ? '203.0.' . mt_rand(113, 114) . '.' . mt_rand(1, 40)
                : (mt_rand(0, 9) === 0
                    ? '2001:db8:' . dechex(mt_rand(1, 65535)) . '::' . dechex(mt_rand(1, 65535))
                    : mt_rand(11, 199) . '.' . mt_rand(0, 255) . '.' . mt_rand(0, 255) . '.' . mt_rand(1, 254));
            if (mt_rand(0, 30) === 0) {
                $ip = '';
            }
            $isp = $farm ? self::ISPS[mt_rand(2, 4)] : self::ISPS[array_rand(self::ISPS)];
            $country = self::COUNTRIES[array_rand(self::COUNTRIES)];
            $clicks = $farm ? mt_rand(2, 9) : (mt_rand(0, 5) === 0 ? mt_rand(2, 4) : 1);
            $t = $start + mt_rand(0, 6 * 86400);
            for ($c = 0; $c < $clicks; $c++) {
                $t += $farm ? mt_rand(1, 90) : mt_rand(20, 30000);
                $rows[] = [
                    'ip' => $ip,
                    't' => $t,
                    'isp' => $isp,
                    'country' => $country,
                    'place' => self::PLACES[array_rand(self::PLACES)],
                    'conv' => !$farm && mt_rand(0, 12) === 0,
                    'cost' => $costs ? mt_rand(5, 400) / 100 : null,
                    'campaign' => 'Campaign ' . mt_rand(1, 4),
                    'keyword' => 'kw ' . mt_rand(1, 6),
                ];
            }
        }
        // the log is in time order, as an export is
        usort($rows, static fn (array $a, array $b): int => $a['t'] <=> $b['t']);

        return $rows;
    }

    /**
     * Exactly three excluded addresses in 198.51.100.0/24 make a wildcard;
     * two in 192.0.2.0/24 do not.
     *
     * @return list<array<string, mixed>>
     */
    private static function smallFarms(): array
    {
        $rows = self::log(6, 40, false);
        $t = 1764600000;
        foreach (['198.51.100.7', '198.51.100.8', '198.51.100.9', '192.0.2.10', '192.0.2.11'] as $k => $ip) {
            for ($c = 0; $c < 3; $c++) {
                $rows[] = ['ip' => $ip, 't' => $t + $k * 1000 + $c * 5, 'isp' => 'Hetzner Online',
                    'country' => 'DE', 'place' => '', 'conv' => false, 'cost' => null,
                    'campaign' => 'Campaign 1', 'keyword' => 'kw 1'];
            }
        }
        usort($rows, static fn (array $a, array $b): int => $a['t'] <=> $b['t']);

        return $rows;
    }

    /** @return list<array{0: string, 1: list<array<string, mixed>>, 2: list<string>, 3: ?float}> */
    private static function cases(): array
    {
        return [
            ['costs known, no targets', self::log(1, 120, true), [], null],
            ['costs known, targets', self::log(2, 160, true), ['US', 'CA'], null],
            ['cost per click, targets', self::log(3, 140, false), ['US'], 0.85],
            ['cost per click, a bigger log', self::log(4, 600, false), ['US', 'GB', 'CA'], 1.4],
            ['costs known, a bigger log', self::log(5, 600, true), [], null],
            ['three addresses in one /24, and two in another', self::smallFarms(), [], 0.5],
        ];
    }

    /**
     * The engine's excluded addresses with fewer likely clicks than the port
     * excludes on left out.
     *
     * @param list<string> $exclude
     * @param list<array<string, mixed>> $ips the engine's addresses, with their likely clicks
     * @return array{0: list<string>, 1: int} the addresses, and how many the floor left out
     */
    private static function portExclude(array $exclude, array $ips): array
    {
        $likely = array_column($ips, 'likely', 'k');
        $kept = array_values(array_filter(
            $exclude,
            static fn (string $ip): bool => ($likely[$ip] ?? 0) >= BotClickModel::EXCLUDE_LIKELY
        ));

        return [$kept, count($exclude) - count($kept)];
    }

    /**
     * The engine's excluded addresses, widened as the port widens them.
     *
     * @param list<string> $exclude
     * @param list<string> $all every address the engine read
     * @return array{0: list<string>, 1: list<array{block: string, addresses: list<string>}>, 2: int}
     *   the IP list, the wildcards, and how many blocks the engine widened that the port does not
     */
    private static function portWildcards(array $exclude, array $all): array
    {
        $isV4 = static fn (string $ip): bool => BotClickModel::isV4($ip);
        $blockOf = static fn (string $ip): string => implode('.', array_slice(explode('.', $ip), 0, 3));
        $excluded = array_flip($exclude);
        $kept = [];
        foreach ($all as $ip) {
            if ($isV4($ip) && !isset($excluded[$ip])) {
                $kept[$blockOf($ip)] = true;
            }
        }
        $blocks = [];
        foreach ($exclude as $ip) {
            if ($isV4($ip)) {
                $blocks[$blockOf($ip)][] = $ip;
            }
        }
        $wild = [];
        $suppressed = 0;
        foreach ($blocks as $block => $ips) {
            if (count($ips) < 3) {
                continue;
            }
            if (isset($kept[$block])) {
                $suppressed++;
                continue;
            }
            $wild[] = ['block' => $block . '.*', 'addresses' => $ips];
        }
        $inWild = array_flip(array_merge([], ...array_column($wild, 'addresses')));
        $list = array_column($wild, 'block');
        foreach ($exclude as $ip) {
            if (!isset($inWild[$ip])) {
                $list[] = $ip;
            }
        }

        return [$list, $wild, $suppressed];
    }

    private static function close(float $want, float $got, string $what): void
    {
        self::assertEqualsWithDelta($want, $got, 1e-6 * max(1.0, abs($want)), $what);
    }

    public function testThePortAnswersAsTheEngineDoes(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('Node is required to run the reference scoring.');
        }
        $cases = self::cases();
        $input = array_map(
            // The engine reads the hour it is given; the port reads the
            // visitor's (nightWhereClicked()), so the engine is handed the
            // port's answer as an hour, 2 for night and 12 otherwise.
            static fn (array $c): array => ['rows' => array_map(
                static fn (array $r): array => $r + ['hour' => BotClickModel::nightWhereClicked($r['t'], $r['country']) ? 2 : 12],
                $c[1]
            ), 'targets' => $c[2], 'cpc' => $c[3]],
            $cases
        );

        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([$node, __DIR__ . '/bot-harness.js'], $spec, $pipes);
        self::assertIsResource($proc);
        fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), "the engine failed: $stderr");
        $engine = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(count($cases), $engine);

        $seen = [
            'dc' => false, 'fast' => false, 'repeat' => false, 'hour' => false, 'geo' => false,
            'wildcard' => false, 'suppressed wildcard' => false, 'place' => false, 'converted' => false,
            'below the exclusion floor' => false,
        ];
        $engineDc = trim((string) shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg(
            'const {DC}=require(' . json_encode(__DIR__ . '/bot-engine.js') . ');'
            . 'process.stdout.write(JSON.stringify(' . json_encode(self::ISPS) . '.map(i=>i!==""&&DC.test(i))))'
        )));
        self::assertSame(
            array_map(static fn (string $i): bool => $i !== '' && preg_match(BotClickModel::DATA_CENTRE, $i) === 1, self::ISPS),
            json_decode($engineDc, true, 512, JSON_THROW_ON_ERROR),
            'the logs\' ISPs read alike as data centres in the engine and the port'
        );
        foreach ($cases as $i => [$name, $rows, $targets, $cpc]) {
            $want = $engine[$i];
            $model = new BotClickModel($targets, $cpc);
            // one address at a time, in the order addresses first appear, as the engine groups them
            $byIp = [];
            $noAddress = [];
            foreach ($rows as $r) {
                $click = [
                    't' => $r['t'], 'day' => gmdate('Y-m-d', $r['t']),
                    'country' => $r['country'], 'isp' => $r['isp'], 'place' => $r['place'], 'conv' => $r['conv'],
                    'cost' => $r['cost'] ?? 0.0, 'bot' => false, 'listed' => false, 'crawler' => false,
                    'clicked_out' => null,
                    'campaign' => $r['campaign'], 'keyword' => $r['keyword'], 'click_id' => false, 'filtered' => false,
                ];
                if ($r['ip'] === '') {
                    $noAddress[] = $click;
                } else {
                    $byIp[$r['ip']][] = $click;
                }
            }
            foreach ($byIp as $ip => $clicks) {
                self::assertFalse(BotClickModel::isMasked((string) $ip), "$name: $ip is not a masked address");
                $model->add((string) $ip, true, $clicks);
            }
            $model->add('', false, $noAddress);
            $got = $model->result();

            self::assertSame($want['n'], $got['clicks'], "$name: clicks");
            self::assertSame($want['likely'], $got['likely'], "$name: likely");
            self::assertSame($want['suspect'], $got['suspect'], "$name: suspect");
            self::close($want['likelyCost'], $got['likely_cost'], "$name: likely cost");
            self::close($want['suspectCost'], $got['suspect_cost'], "$name: suspect cost");
            self::close($want['totalCost'], $got['total_cost'], "$name: total cost");
            self::assertSame($want['costKnown'], $got['cost_known'], "$name: cost known");
            self::assertSame($want['conv'], $got['conversions'], "$name: conversions");
            self::assertSame($want['from'], $got['from'], "$name: first day");
            self::assertSame($want['to'], $got['to'], "$name: last day");
            foreach ($got['signals'] as $s) {
                $sig = $s['signal'];
                self::assertSame($want['sigCount'][$sig] ?? 0, $s['clicks'], "$name: clicks showing $sig");
                self::assertSame($want['likelySig'][$sig] ?? 0, $s['likely_clicks'], "$name: likely showing $sig");
                if ($s['clicks'] > 0 && isset($seen[$s['signal']])) {
                    $seen[$s['signal']] = true;
                }
            }

            self::assertCount(count($want['ips']), $got['flagged'], "$name: flagged addresses");
            self::assertSame(count($want['ips']), $got['flagged_total'], "$name: flagged total");
            foreach ($want['ips'] as $j => $w) {
                $g = $got['flagged'][$j];
                $at = "$name, address $j";
                self::assertSame($w['k'], $g['address'], "$at: address, in rank order");
                self::assertSame(
                    [$w['n'], $w['likely'], $w['suspect'], $w['conv']],
                    [$g['n'], $g['likely'], $g['suspect'], $g['conv']],
                    "$at: counts"
                );
                self::close($w['cost'], $g['cost'], "$at: cost");
                self::close($w['bad'], $g['bad'], "$at: likely cost");
                self::assertEqualsCanonicalizing($w['sig'], $g['sig'], "$at: signals");
                self::assertEqualsCanonicalizing($w['country'], array_keys($g['country']), "$at: countries");
                self::assertSame(array_slice($w['isp'], 0, 1), array_map('strval', array_keys($g['isp'])), "$at: ISP");
                $seen['converted'] = $seen['converted'] || ($g['conv'] > 0 && $g['likely'] + $g['suspect'] > 0);
            }
            [$wantExclude, $belowFloor] = self::portExclude($want['excludeIps'], $want['ips']);
            self::assertSame($wantExclude, $got['exclude_ips'], "$name: excluded addresses");
            $seen['below the exclusion floor'] = $seen['below the exclusion floor'] || $belowFloor > 0;
            [$wantList, $wantWild, $suppressed] = self::portWildcards($wantExclude, $want['allIps']);
            self::assertSame($wantList, $got['ip_list'], "$name: the IP list");
            self::assertSame(
                array_map(static fn (array $w): array => ['block' => $w['block'], 'addresses' => count($w['addresses'])], $wantWild),
                $got['wildcards'],
                "$name: wildcards"
            );
            self::assertSame(count($wantWild), $got['wildcards_total'], "$name: wildcards total");
            $seen['wildcard'] = $seen['wildcard'] || $got['wildcards'] !== [];
            $seen['suppressed wildcard'] = $seen['suppressed wildcard'] || $suppressed > 0;

            // Placements gather clicks from many addresses, so ties fall in a different order: compare by name.
            $wantPlaces = [];
            foreach ($want['places'] as $p) {
                $wantPlaces[$p['k']] = [
                    $p['n'], $p['likely'], $p['suspect'], round($p['cost'], 6), round($p['bad'], 6), $p['conv'],
                ];
            }
            $gotPlaces = [];
            foreach ($got['places'] as $p) {
                $gotPlaces[$p['place']] = [
                    $p['n'], $p['likely'], $p['suspect'], round($p['cost'], 6), round($p['bad'], 6), $p['conv'],
                ];
            }
            ksort($wantPlaces);
            ksort($gotPlaces);
            self::assertSame($wantPlaces, $gotPlaces, "$name: placements");
            self::assertEqualsCanonicalizing(
                $want['excludePlaces'],
                $got['exclude_places'],
                "$name: excluded placements"
            );
            $seen['place'] = $seen['place'] || $got['exclude_places'] !== [];
            self::assertEqualsCanonicalizing($want['campaigns'], $got['campaigns'], "$name: campaigns");
            self::assertEqualsCanonicalizing($want['keywords'], $got['keywords'], "$name: keywords");
        }
        foreach ($seen as $what => $was) {
            self::assertTrue($was, "some case shows $what");
        }
    }
}
