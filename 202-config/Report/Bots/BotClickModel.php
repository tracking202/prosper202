<?php

declare(strict_types=1);

namespace Prosper202\Report\Bots;

/**
 * Scores an account's clicks for how likely each is a bot or otherwise not a
 * real visitor, and totals what they cost. Each click collects the signals it
 * shows, each signal a weight; 5 or more is "likely", 3 or 4 "suspect". A
 * click that converted loses 3, unless Prosper202's bot check flagged it, so
 * a short visit or an odd hour alone never condemns a buyer. The odd hour is
 * the visitor's (nightWhereClicked()), never the account's.
 *
 * Fed one address at a time, each address's clicks in time order
 * (startAddress(), click(), endAddress(), or add() for a whole list), and it
 * holds at most three clicks at once: a click waits only for the next click
 * from its address (the minute check) and for its day's third click (the
 * repeat check). It keeps the costliest flagged addresses (KEEP_FLAGGED), the
 * excluded addresses, the placements (up to MAX_PLACES) and the /24 of every
 * IPv4 address it keeps out of the exclusions (one integer each), so its
 * memory is bounded by the addresses it reads, not by the clicks.
 * result() ranks them by the money likely-bot clicks cost.
 *
 * Prosper202 keeps no user agent text, time on site or page activity per
 * click, so those checks are made from what it does keep: its own bot check
 * at record time, the ISP name, the click's time and address, and whether a
 * landing-page visitor went on to the offer.
 */
final class BotClickModel
{
    /** A signal's weight and how it reads. Order is the order they are listed in. */
    public const array SIGNALS = [
        'botua' => [5, 'Flagged by Prosper202\'s bot check (a bot, crawler or script)'],
        'listed' => [5, 'From an address on your always-filtered list'],
        'dc' => [4, 'Data-centre or hosting network'],
        'fast' => [3, 'Clicked again within a minute from the same IP'],
        'repeat' => [3, 'Same IP clicked 3 or more times in a day'],
        'noact' => [1, 'Left the landing page without going on to the offer'],
        'hour' => [1, 'Clicked between 1 and 5 AM where the visitor was'],
        'geo' => [2, 'Outside your target countries'],
    ];

    public const int LIKELY = 5;
    public const int SUSPECT = 3;
    /** What a conversion takes off a click's score, unless Prosper202's bot check flagged it. */
    public const int CONVERTED_CREDIT = 3;
    /**
     * Likely clicks an address needs before it is offered for exclusion,
     * unless one of them was flagged by Prosper202's bot check, the
     * always-filtered list or the crawler ranges: one or two clicks that
     * only look odd (a data-centre ISP and a bounce, two quick clicks from
     * abroad) are not enough to block an address that may be a person's.
     */
    public const int EXCLUDE_LIKELY = 3;

    /**
     * ISP and organisation names of data centres, hosting, proxies and VPNs.
     * Short names match only as words ("Dawson" is not AWS). Networks that
     * also carry people are left out: Cloudflare (WARP, iCloud Private
     * Relay) and the transit carriers (Cogent, Hurricane Electric).
     */
    public const string DATA_CENTRE = '/amazon|\baws\b|\bec2\b|google cloud|googlecloud|\bgcp\b|microsoft azure'
        . '|\bazure\b|digitalocean|digital ocean|\bovh|hetzner|linode|akamai connected|vultr|choopa|leaseweb|contabo'
        . '|\bm247\b|datacamp|oracle cloud|alibaba|aliyun|tencent cloud|scaleway|hostinger|hostwinds|colocrossing'
        . '|quadranet|psychz|zenlayer|data ?cent(er|re)|hosting|\bvps\b|\bserver|cdn77|g-core|gcore|\bproxy\b'
        . '|\bvpn\b|tor exit/i';

    /** Keywords the review request names, at most. */
    public const int MAX_KEYWORDS = 10;
    /** Campaigns the answer names, at most. */
    public const int MAX_CAMPAIGNS = 25;
    /** Flagged addresses result() lists, the costliest first; flagged_total counts them all. */
    public const int KEEP_FLAGGED = 1000;
    /** /24 wildcards result() lists, the costliest first, at most; wildcards_total counts them all. */
    public const int MAX_WILDCARDS = 5000;
    /** Placements counted, at most; clicks from placements past it are counted in no placement. */
    public const int MAX_PLACES = 20000;

    private int $clicks = 0;
    private int $likely = 0;
    private int $suspect = 0;
    private float $likelyCost = 0.0;
    private float $suspectCost = 0.0;
    private float $totalCost = 0.0;
    private int $conversions = 0;
    private int $likelyConversions = 0;
    private int $likelyFiltered = 0;
    private int $likelyWithClickId = 0;
    private int $maskedClicks = 0;
    private int $ownClicks = 0;
    private int $landingClicks = 0;
    private int $ispClicks = 0;
    private int $countryClicks = 0;
    private int $unplacedClicks = 0;
    private bool $anyCost = false;
    private int $addresses = 0;
    private int $flaggedTotal = 0;
    private int $flaggedConversions = 0;
    private ?int $firstTime = null;
    private ?string $firstDay = null;
    private ?int $lastTime = null;
    private ?string $lastDay = null;
    /** @var array<string, int> */
    private array $signalClicks = [];
    /** @var array<string, int> */
    private array $likelySignals = [];
    /** @var array<string, true> */
    private array $campaigns = [];
    /** @var array<string, true> */
    private array $keywords = [];
    /** @var list<array<string, mixed>> the costliest flagged addresses, KEEP_FLAGGED to twice that */
    private array $flagged = [];
    /**
     * @var array<string, array{0: int, 1: int, 2: int, 3: float, 4: float, 5: int}>
     *   n, likely, suspect, cost, bad, conv
     */
    private array $places = [];
    /** @var list<string> excluded addresses, in the order they ended; $exBad, $exLikely and $exClicks rank them */
    private array $exAddress = [];
    /** @var list<float> */
    private array $exBad = [];
    /** @var list<int> */
    private array $exLikely = [];
    /** @var list<int> */
    private array $exClicks = [];
    /** @var array<string, int> excluded IPv4 addresses per /24 */
    private array $exBlocks = [];
    /**
     * @var array<int, true> the /24 (the address's top 24 bits) of every IPv4
     *   address read and not excluded: converting, unflagged, flagged too
     *   lightly, or masked (which stands for the whole /24)
     */
    private array $keptBlocks = [];

    /** The address being read, or null between addresses. */
    private ?string $address = null;
    private bool $byAddress = false;
    /** @var array<string, mixed> */
    private array $group = [];
    /**
     * @var list<array<string, mixed>> clicks read and not yet scored, each
     *   with 'fast' and 'repeat' (null: not known yet)
     */
    private array $pending = [];
    private ?string $day = null;
    private int $dayClicks = 0;
    private ?int $lastT = null;

    /** @var list<string> */
    private readonly array $targets;

    /**
     * @param list<string> $targets the countries the account targets, as
     *   two-letter codes; none means the country is not checked
     * @param ?float $cpc what a click with no recorded cost is counted at;
     *   null counts it at nothing
     */
    public function __construct(array $targets = [], private readonly ?float $cpc = null)
    {
        foreach ($targets as $code) {
            if (!is_string($code) || preg_match('/^[A-Z]{2}$/D', $code) !== 1) {
                throw new \InvalidArgumentException('A target country is two capital letters');
            }
        }
        if ($cpc !== null && !($cpc > 0)) {
            throw new \InvalidArgumentException('A cost per click is above 0');
        }
        $this->targets = array_values(array_unique($targets));
    }

    /**
     * One address's clicks, in any order (sorted here by time, stably). See
     * startAddress() for $address and $usable.
     *
     * @param list<array{t: int, day: string, country: string, isp: string, place: string,
     *   conv: bool, cost: float, bot: bool, listed: bool, crawler: bool, clicked_out: ?bool,
     *   campaign: string, keyword: string, click_id: bool, filtered: bool}> $clicks
     */
    public function add(string $address, bool $usable, array $clicks): void
    {
        if ($clicks === []) {
            return;
        }
        usort($clicks, static fn (array $a, array $b): int => $a['t'] <=> $b['t']);
        $this->startAddress($address, $usable);
        foreach ($clicks as $c) {
            $this->click($c);
        }
        $this->endAddress();
    }

    /**
     * Begins an address. $address is '' for clicks with no address, which are
     * scored without the address checks and listed under no address. $usable
     * is false for an address that stands for many visitors (masked by the
     * privacy setting): its clicks skip the repeat checks and it is never
     * offered for exclusion.
     */
    public function startAddress(string $address, bool $usable): void
    {
        if ($this->address !== null) {
            throw new \LogicException('BotClickModel: endAddress() the address being read first');
        }
        $this->address = $address;
        $this->byAddress = $address !== '' && $usable;
        $this->group = [
            'address' => $address, 'masked' => $address !== '' && !$usable, 'n' => 0, 'likely' => 0, 'suspect' => 0,
            'cost' => 0.0, 'bad' => 0.0, 'conv' => 0, 'sig' => [], 'country' => [], 'isp' => [], 'proved' => 0,
        ];
        $this->pending = [];
        $this->day = null;
        $this->dayClicks = 0;
        $this->lastT = null;
    }

    /**
     * The address's next click, no earlier than the one before it. "A day"
     * for the repeat check is a run of clicks with the same day: a day the
     * clock comes back to (a zone change at midnight) counts again.
     *
     * @param array{t: int, day: string, country: string, isp: string, place: string,
     *   conv: bool, cost: float, bot: bool, listed: bool, crawler: bool, clicked_out: ?bool,
     *   campaign: string, keyword: string, click_id: bool, filtered: bool} $c
     */
    public function click(array $c): void
    {
        if ($this->address === null) {
            throw new \LogicException('BotClickModel: startAddress() before its clicks');
        }
        if ($this->lastT !== null && $c['t'] < $this->lastT) {
            throw new \InvalidArgumentException('BotClickModel: an address\'s clicks come in time order');
        }
        if (!$this->byAddress) {
            $this->lastT = $c['t'];
            $this->score($c, false, false);

            return;
        }
        $c['fast'] = false;
        $c['repeat'] = null;
        $last = array_key_last($this->pending);
        if ($this->lastT !== null && $c['t'] - $this->lastT < 60) {
            $c['fast'] = true;
            if ($last !== null) {
                $this->pending[$last]['fast'] = true;
            }
        }
        if ($c['day'] !== $this->day) {
            foreach ($this->pending as $i => $p) {
                $this->pending[$i]['repeat'] ??= false;
            }
            $this->day = $c['day'];
            $this->dayClicks = 0;
        }
        $this->dayClicks++;
        if ($this->dayClicks >= 3) {
            foreach ($this->pending as $i => $p) {
                if ($p['day'] === $this->day) {
                    $this->pending[$i]['repeat'] = true;
                }
            }
            $c['repeat'] = true;
        }
        $this->lastT = $c['t'];
        // Every click but this one has had its next click, so its minute check is final.
        $this->flush();
        $this->pending[] = $c;
    }

    /**
     * A click of the address being read that came from where a user of
     * this install signed in (the owner's own test click): it is counted
     * here and not scored, and its address is never offered for exclusion.
     */
    public function ownClick(): void
    {
        if ($this->address === null) {
            throw new \LogicException('BotClickModel: startAddress() before its clicks');
        }
        $this->ownClicks++;
        $this->group['own'] = true;
    }

    /** Ends the address: scores what waits and keeps the address if any click was flagged. */
    public function endAddress(): void
    {
        if ($this->address === null) {
            throw new \LogicException('BotClickModel: no address to end');
        }
        foreach ($this->pending as $i => $p) {
            $this->pending[$i]['repeat'] ??= false;
        }
        $this->flush();
        $group = $this->group;
        $address = $this->address;
        $this->address = null;
        $this->group = [];
        if ($address === '') {
            return;
        }
        if ($group['n'] === 0) {
            // only the owner's own clicks: nothing scored, and nothing near it widened
            if (self::isV4($address)) {
                $this->keptBlocks[self::blockKey($address)] = true;
            }

            return;
        }
        $this->addresses++;
        $group['exclude'] = !$group['masked'] && !isset($group['own']) && $group['likely'] > 0 && $group['conv'] === 0
            && $group['likely'] >= $group['n'] / 2
            && ($group['likely'] >= self::EXCLUDE_LIKELY || $group['proved'] > 0);
        unset($group['own']);
        if (!$group['exclude'] && self::isV4($address)) {
            $this->keptBlocks[self::blockKey($address)] = true;
        }
        if ($group['likely'] + $group['suspect'] === 0) {
            return;
        }
        $this->flaggedTotal++;
        if ($group['likely'] > 0) {
            $this->flaggedConversions += $group['conv'];
        }
        if ($group['exclude']) {
            $this->exAddress[] = $address;
            $this->exBad[] = $group['bad'];
            $this->exLikely[] = $group['likely'];
            $this->exClicks[] = $group['n'];
            if (self::isV4($address)) {
                $block = implode('.', array_slice(explode('.', $address), 0, 3));
                $this->exBlocks[$block] = ($this->exBlocks[$block] ?? 0) + 1;
            }
        }
        $group['isp'] = array_slice($group['isp'], 0, 1, true);
        $this->flagged[] = $group;
        if (count($this->flagged) >= 2 * self::KEEP_FLAGGED) {
            $this->flagged = self::ranked($this->flagged, self::KEEP_FLAGGED);
        }
    }

    /** Scores the waiting clicks from the front while their checks are known. */
    private function flush(): void
    {
        while ($this->pending !== [] && $this->pending[0]['repeat'] !== null) {
            $c = array_shift($this->pending);
            $this->score($c, $c['fast'], $c['repeat']);
        }
    }

    /** @param array<string, mixed> $c */
    private function score(array $c, bool $fast, bool $repeat): void
    {
        $signals = [];
        if ($c['bot']) {
            $signals[] = 'botua';
        }
        if ($c['listed']) {
            $signals[] = 'listed';
        }
        if ($c['crawler'] || ($c['isp'] !== '' && preg_match(self::DATA_CENTRE, $c['isp']) === 1)) {
            $signals[] = 'dc';
        }
        if ($fast) {
            $signals[] = 'fast';
        }
        if ($repeat) {
            $signals[] = 'repeat';
        }
        if ($c['clicked_out'] === false) {
            $signals[] = 'noact';
        }
        if (self::nightWhereClicked($c['t'], $c['country'])) {
            $signals[] = 'hour';
        }
        if (
            $this->targets !== []
            && preg_match('/^[A-Z]{2}$/D', $c['country']) === 1
            && !in_array($c['country'], $this->targets, true)
        ) {
            $signals[] = 'geo';
        }
        $score = 0;
        foreach ($signals as $s) {
            $score += self::SIGNALS[$s][0];
        }
        if ($c['conv'] && !in_array('botua', $signals, true)) {
            $score = max(0, $score - self::CONVERTED_CREDIT);
        }
        $verdict = self::verdict($score);
        $cost = $c['cost'] > 0 ? $c['cost'] : ($this->cpc ?? 0.0);

        $this->clicks++;
        $this->totalCost += $cost;
        $this->anyCost = $this->anyCost || $c['cost'] > 0;
        if ($c['conv']) {
            $this->conversions++;
        }
        $this->maskedClicks += $this->group['masked'] ? 1 : 0;
        $this->landingClicks += $c['clicked_out'] === null ? 0 : 1;
        $this->ispClicks += $c['isp'] === '' ? 0 : 1;
        $this->countryClicks += $c['country'] === '' ? 0 : 1;
        if ($this->firstTime === null || $c['t'] < $this->firstTime) {
            $this->firstTime = $c['t'];
            $this->firstDay = $c['day'];
        }
        if ($this->lastTime === null || $c['t'] > $this->lastTime) {
            $this->lastTime = $c['t'];
            $this->lastDay = $c['day'];
        }
        foreach ($signals as $s) {
            $this->signalClicks[$s] = ($this->signalClicks[$s] ?? 0) + 1;
            $this->group['sig'][$s] = ($this->group['sig'][$s] ?? 0) + 1;
        }
        if ($verdict === 'likely') {
            $this->likely++;
            $this->likelyCost += $cost;
            foreach ($signals as $s) {
                $this->likelySignals[$s] = ($this->likelySignals[$s] ?? 0) + 1;
            }
            if ($c['campaign'] !== '' && count($this->campaigns) < self::MAX_CAMPAIGNS) {
                $this->campaigns[$c['campaign']] = true;
            }
            if ($c['keyword'] !== '' && count($this->keywords) < self::MAX_KEYWORDS) {
                $this->keywords[$c['keyword']] = true;
            }
            $this->likelyWithClickId += $c['click_id'] ? 1 : 0;
            $this->likelyConversions += $c['conv'] ? 1 : 0;
            $this->likelyFiltered += $c['filtered'] ? 1 : 0;
        } elseif ($verdict === 'suspect') {
            $this->suspect++;
            $this->suspectCost += $cost;
        }

        $this->group['n']++;
        $this->group['cost'] += $cost;
        $this->group['conv'] += $c['conv'] ? 1 : 0;
        if ($verdict === 'likely') {
            $this->group['likely']++;
            $this->group['bad'] += $cost;
            $this->group['proved'] += $c['bot'] || $c['listed'] || $c['crawler'] ? 1 : 0;
        } elseif ($verdict === 'suspect') {
            $this->group['suspect']++;
        }
        if ($c['country'] !== '') {
            $this->group['country'][$c['country']] = true;
        }
        if ($c['isp'] !== '') {
            $this->group['isp'][$c['isp']] = true;
        }

        if ($c['place'] !== '') {
            if (!isset($this->places[$c['place']]) && count($this->places) >= self::MAX_PLACES) {
                $this->unplacedClicks++;

                return;
            }
            $p = $this->places[$c['place']] ?? [0, 0, 0, 0.0, 0.0, 0];
            $p[0]++;
            $p[3] += $cost;
            $p[5] += $c['conv'] ? 1 : 0;
            if ($verdict === 'likely') {
                $p[1]++;
                $p[4] += $cost;
            } elseif ($verdict === 'suspect') {
                $p[2]++;
            }
            $this->places[$c['place']] = $p;
        }
    }

    public static function verdict(int $score): string
    {
        return $score >= self::LIKELY ? 'likely' : ($score >= self::SUSPECT ? 'suspect' : 'ok');
    }

    /**
     * The first $keep of $rows ranked by what their likely-bot clicks cost,
     * then by how many there were, then by clicks; ties keep their order.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function ranked(array $rows, ?int $keep = null): array
    {
        usort(
            $rows,
            static fn (array $a, array $b): int
                => [$b['bad'], $b['likely'], $b['n']] <=> [$a['bad'], $a['likely'], $a['n']]
        );

        return $keep === null ? $rows : array_slice($rows, 0, $keep);
    }

    /**
     * Everything the clicks came to. Addresses and placements are those with
     * a likely or suspect click, ranked by what their likely-bot clicks cost,
     * then by how many there were, then by clicks: the first KEEP_FLAGGED
     * addresses, with flagged_total counting them all, and every flagged
     * placement.
     *
     * @return array<string, mixed>
     */
    public function result(): array
    {
        if ($this->address !== null) {
            throw new \LogicException('BotClickModel: endAddress() before result()');
        }
        $flagged = self::ranked($this->flagged, self::KEEP_FLAGGED);
        $places = [];
        foreach ($this->places as $name => [$n, $likely, $suspect, $cost, $bad, $conv]) {
            if ($likely + $suspect === 0) {
                continue;
            }
            $places[] = ['place' => (string) $name, 'n' => $n, 'likely' => $likely, 'suspect' => $suspect,
                'cost' => $cost, 'bad' => $bad, 'conv' => $conv,
                'exclude' => $n >= 5 && $likely / $n >= 0.5 && $conv === 0];
        }
        $places = self::ranked($places);

        // Every excluded address, ranked; three or more IPv4 addresses in one /24 go as one wildcard, when
        // every address read in that /24 is excluded (a wildcard must not cover one that was kept).
        $order = array_keys($this->exAddress);
        usort($order, fn (int $a, int $b): int => ($this->exBad[$b] <=> $this->exBad[$a])
            ?: ($this->exLikely[$b] <=> $this->exLikely[$a])
            ?: ($this->exClicks[$b] <=> $this->exClicks[$a])
            ?: ($a <=> $b));
        $exclude = [];
        foreach ($order as $i) {
            $exclude[] = $this->exAddress[$i];
        }
        unset($order);
        // block => how many of its addresses the wildcard stands for; a count, not the addresses, since a farm
        // spread over tens of thousands of /24s would otherwise hold a list per block
        $inWildcard = [];
        foreach ($exclude as $ip) {
            if (self::isV4($ip) && $this->widens($ip)) {
                $block = substr($ip, 0, (int) strrpos($ip, '.'));
                $inWildcard[$block] = ($inWildcard[$block] ?? 0) + 1;
            }
        }
        $ipList = [];
        $wildcards = [];
        foreach ($inWildcard as $block => $n) {
            $ipList[] = $block . '.*';
            if (count($wildcards) < self::MAX_WILDCARDS) {
                $wildcards[] = ['block' => $block . '.*', 'addresses' => $n];
            }
        }
        foreach ($exclude as $ip) {
            if (!self::isV4($ip) || !isset($inWildcard[substr($ip, 0, (int) strrpos($ip, '.'))])) {
                $ipList[] = $ip;
            }
        }
        $excludePlaces = [];
        foreach ($places as $p) {
            if ($p['exclude']) {
                $excludePlaces[] = $p['place'];
            }
        }

        $signals = [];
        foreach (self::SIGNALS as $id => [$weight, $label]) {
            $signals[] = ['signal' => $id, 'label' => $label, 'weight' => $weight,
                'clicks' => $this->signalClicks[$id] ?? 0, 'likely_clicks' => $this->likelySignals[$id] ?? 0];
        }

        return [
            'clicks' => $this->clicks,
            'likely' => $this->likely,
            'suspect' => $this->suspect,
            'likely_cost' => $this->likelyCost,
            'suspect_cost' => $this->suspectCost,
            'total_cost' => $this->totalCost,
            'cost_known' => $this->anyCost || $this->cpc !== null,
            'conversions' => $this->conversions,
            'likely_conversions' => $this->likelyConversions,
            'likely_address_conversions' => $this->flaggedConversions,
            'likely_filtered' => $this->likelyFiltered,
            'likely_with_click_id' => $this->likelyWithClickId,
            'addresses' => $this->addresses,
            'masked_clicks' => $this->maskedClicks,
            'from' => $this->firstDay,
            'to' => $this->lastDay,
            'signals' => $signals,
            'campaigns' => array_map('strval', array_keys($this->campaigns)),
            'keywords' => array_map('strval', array_keys($this->keywords)),
            'flagged' => $flagged,
            'flagged_total' => $this->flaggedTotal,
            'places' => $places,
            'exclude_ips' => $exclude,
            'wildcards' => $wildcards,
            'wildcards_total' => count($inWildcard),
            'ip_list' => $ipList,
            'exclude_places' => $excludePlaces,
            'not_checked' => $this->notChecked(),
            'targets' => $this->targets,
        ];
    }

    /** @return list<string> */
    private function notChecked(): array
    {
        $out = [
            'User agents and time on site: Prosper202 records neither per click, so a visit that left in under a '
            . 'second counts only through the other checks; its own bot check at the time of the click is counted'
            . ' instead.',
        ];
        if ($this->clicks > 0 && $this->ispClicks === 0) {
            $out[] = 'Data-centre networks: no click here has an ISP name, so only addresses in the crawler ranges'
                . ' were checked.';
        }
        if ($this->clicks > 0 && $this->landingClicks === 0) {
            $out[] = 'Landing page activity: no click here went through a landing page, so leaving without going on'
                . ' to the offer was not checked.';
        }
        if ($this->targets === []) {
            $out[] = 'Countries: name the countries you target to flag clicks from elsewhere.';
        } elseif ($this->clicks > 0 && $this->countryClicks === 0) {
            $out[] = 'Countries: no click here has a country.';
        }
        if ($this->unplacedClicks > 0) {
            $out[] = sprintf(
                'Placements: only the first %d placements were counted; %d %s from others %s in no placement.',
                self::MAX_PLACES,
                $this->unplacedClicks,
                $this->unplacedClicks === 1 ? 'click' : 'clicks',
                $this->unplacedClicks === 1 ? 'is' : 'are'
            );
        }
        if ($this->ownClicks > 0) {
            $out[] = sprintf(
                'Your own clicks: %d %s from an address a user of this install signed in from, so %s not scored'
                . ' and those addresses are not offered for exclusion.',
                $this->ownClicks,
                $this->ownClicks === 1 ? 'click came' : 'clicks came',
                $this->ownClicks === 1 ? 'it was' : 'they were'
            );
        }
        if ($this->maskedClicks > 0) {
            $out[] = sprintf(
                'Repeat clicks: %d %s masked by your privacy setting, which stands for many visitors, so those were'
                . ' not checked for repeats or offered for exclusion.',
                $this->maskedClicks,
                $this->maskedClicks === 1 ? 'click has an address' : 'clicks have addresses'
            );
        }

        return $out;
    }

    /** Whether an excluded IPv4 address goes into its /24's wildcard. */
    private function widens(string $ip): bool
    {
        $block = implode('.', array_slice(explode('.', $ip), 0, 3));

        return ($this->exBlocks[$block] ?? 0) >= 3 && !isset($this->keptBlocks[self::blockKey($ip)]);
    }

    /** An IPv4 address's /24 as one integer (isV4() first). */
    private static function blockKey(string $ip): int
    {
        $parts = array_map('intval', explode('.', $ip));

        return ($parts[0] << 16) | ($parts[1] << 8) | $parts[2];
    }

    public static function isV4(string $ip): bool
    {
        if (preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/D', $ip, $m) !== 1) {
            return false;
        }
        for ($i = 1; $i <= 4; $i++) {
            if ((int) $m[$i] > 255) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether instant $t is between 1 and 5 AM in every time zone of the
     * click's country. The account's clock says nothing about a visitor's: a
     * 3 AM click in the account's zone is mid-afternoon in another country.
     * A country whose zones never agree on the small hours (the US spans
     * Hawaii to New York) and a click with no country read as not night.
     */
    public static function nightWhereClicked(int $t, string $country): bool
    {
        static $zones = [];
        if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
            return false;
        }
        $zones[$country] ??= array_map(
            static fn (string $name): \DateTimeZone => new \DateTimeZone($name),
            \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $country)
        );
        if ($zones[$country] === []) {
            return false;
        }
        $at = new \DateTimeImmutable('@' . $t);
        foreach ($zones[$country] as $zone) {
            $hour = (int) $at->setTimezone($zone)->format('G');
            if ($hour < 1 || $hour >= 5) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a stored address is one the privacy setting masked: an IPv4
     * address ending in .0 (its /24), an IPv6 one with nothing past its /48
     * (StoredVisitorIp::mask()). An address really ending in .0 reads as
     * masked too, which only skips checks.
     */
    public static function isMasked(string $ip): bool
    {
        if (self::isV4($ip)) {
            return str_ends_with($ip, '.0');
        }
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return false;
        }

        return substr($packed, 6) === str_repeat("\0", 10);
    }
}
