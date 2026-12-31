<?php

declare(strict_types=1);

namespace Prosper202\Report\Bots;

/**
 * What to do with BotClickModel's result on one ad platform: the review
 * request to send the platform's support, and the addresses and placements
 * to exclude within what the platform takes. Nothing here contacts a
 * platform: the text is for the account's owner to send.
 */
final class BotClickRequest
{
    /**
     * Each platform's limits and where a request goes. ip_max 0: the
     * platform has no IP exclusion setting.
     */
    public const array PLATFORMS = [
        'google' => [
            'name' => 'Google Ads',
            'ip_max' => 500,
            'ipv4_only' => false,
            'ip_note' => 'Google Ads takes up to 500 IP exclusions per campaign, plus account-level IP exclusions (the'
                . ' only kind that covers Performance Max). An asterisk can replace the last block of digits, like'
                . ' 203.0.113.*',
            'place_note' => 'Add these as placement exclusions, or to an exclusion list you apply to Display, Video and'
                . ' Performance Max campaigns.',
            'where' => 'Google\'s invalid click investigation request (the Click Quality Form in Google Ads Help), for'
                . ' activity in the last 60 days.',
            'what' => 'Google removes invalid clicks it detects before billing, and credits invalid activity it finds'
                . ' after an invoice where appropriate. A request asks for a review; Google decides what, if'
                . ' anything, is credited.',
        ],
        'microsoft' => [
            'name' => 'Microsoft Advertising',
            'ip_max' => 100,
            'ipv4_only' => true,
            'ip_note' => 'Microsoft Advertising takes up to 100 IP addresses or ranges per campaign, IPv4 only, at'
                . ' campaign level. Only the last block can be a wildcard, like 203.0.113.*',
            'place_note' => 'Add these as website exclusions (up to 2,500 URLs). Search traffic on Bing, Yahoo and AOL'
                . ' itself can\'t be excluded.',
            'where' => 'Microsoft Advertising Support: ask them to open an invalid click investigation.',
            'what' => 'Microsoft filters known bots and invalid clicks before billing. If an investigation finds more,'
                . ' your bill may be adjusted; nothing is promised in advance.',
        ],
        'meta' => [
            'name' => 'Meta',
            'ip_max' => 0,
            'ipv4_only' => false,
            'ip_note' => 'Meta has no IP exclusion setting, so the addresses are for your own records and for Meta'
                . ' support.',
            'place_note' => 'Put the sites and apps in a publisher block list (up to 10,000 URLs per list). Block lists'
                . ' cover Audience Network apps and some in-stream and feed placements.',
            'where' => 'Meta Business Support, from the Business Help Center.',
            'what' => 'Meta doesn\'t publish a claim process for invalid clicks. It filters invalid and non-human'
                . ' traffic from its standard metrics. Treat this as a request for a review, not a claim.',
        ],
        'tiktok' => [
            'name' => 'TikTok',
            'ip_max' => 0,
            'ipv4_only' => false,
            'ip_note' => 'TikTok Ads Manager has no IP exclusion setting that we could confirm, so the addresses are'
                . ' for your own records and for support.',
            'place_note' => 'Share these placements with TikTok support or your account manager and ask how to block'
                . ' them.',
            'where' => 'Your TikTok account manager, or support from TikTok Ads Manager.',
            'what' => 'TikTok says it filters invalid traffic and is certified by third-party verification bodies, but'
                . ' it doesn\'t publish a credit process. Ask for a review.',
        ],
        'other' => [
            'name' => 'another ad network',
            'ip_max' => 0,
            'ipv4_only' => false,
            'ip_note' => 'Use whatever IP blocking the network offers; check its limit first.',
            'place_note' => 'Ask the network to block these sources for your campaigns.',
            'where' => 'Your account manager or the network\'s support desk.',
            'what' => 'Policies vary. Ask what the network does with invalid traffic before you count on any credit.',
        ],
    ];

    /** What the exclusions add when the clicks were not narrowed to a traffic source. */
    public const string UNSCOPED_IPS = 'These addresses come from every traffic source you track: pick the traffic'
        . ' source account in the report to list only this platform\'s.';

    /** Addresses the request lists, at most. */
    public const int REQUEST_ADDRESSES = 15;
    /** /24 blocks the request names, at most; the rest are counted. */
    public const int REQUEST_WILDCARDS = 10;

    private function __construct()
    {
    }

    /** @return list<string> */
    public static function platforms(): array
    {
        return array_keys(self::PLATFORMS);
    }

    /**
     * What to exclude on $platform: the addresses (wildcards first) it
     * takes, and the placements.
     *
     * @param array<string, mixed> $result BotClickModel::result()
     * @param bool $scoped whether the clicks were narrowed to a traffic source
     *   (the platform's); unscoped, the note says the list covers every one
     * @return array{
     *     ips: list<string>,
     *     ip_max: int,
     *     over_limit: bool,
     *     ip_note: string,
     *     placements: list<string>,
     *     placement_note: string
     * }
     */
    public static function exclusions(array $result, string $platform, bool $scoped = false): array
    {
        $p = self::PLATFORMS[$platform] ?? throw new \InvalidArgumentException("No platform named $platform");
        $ips = $result['ip_list'];
        if ($p['ipv4_only']) {
            $ips = array_values(array_filter(
                $ips,
                static fn (string $ip): bool => preg_match('/^[\d.*]+$/D', $ip) === 1
            ));
        }

        return [
            'ips' => $ips,
            'ip_max' => $p['ip_max'],
            'over_limit' => $p['ip_max'] > 0 && count($ips) > $p['ip_max'],
            'ip_note' => $p['ip_note'] . ($scoped ? '' : ' ' . self::UNSCOPED_IPS),
            'placements' => $result['exclude_places'],
            'placement_note' => $p['place_note'],
        ];
    }

    /**
     * The review request to send $platform, from BotClickModel::result():
     * the clicks, what they show, and the addresses with the most of them.
     * Bracketed parts are for the owner to fill in. Unless $scoped (the
     * clicks narrowed to a traffic source), the request opens with a
     * bracketed note that its figures cover every traffic source, since it
     * calls them clicks on the platform's account.
     *
     * @param array<string, mixed> $result
     */
    public static function draft(
        array $result,
        string $platform,
        string $currency,
        ?string $account = null,
        bool $scoped = false
    ): string {
        $p = self::PLATFORMS[$platform] ?? throw new \InvalidArgumentException("No platform named $platform");
        $acct = $account ?? ($platform === 'google' ? '[your 10-digit Customer ID]' : '[your account ID]');
        $from = $result['from'];
        $to = $result['to'];
        $range = $from === null ? '[date range]' : ($from === $to ? $from : "$from to $to");
        $span = $from === null ? 'in [date range]' : ($from === $to ? "on $from" : "between $from and $to");
        $camps = $result['campaigns'] === [] ? '[campaign names]' : implode(', ', $result['campaigns']);
        $likely = (int) $result['likely'];

        $l = [];
        $l[] = $platform === 'google'
            ? 'Subject: Invalid click investigation request'
            : 'Subject: Request to review suspected invalid clicks';
        $l[] = '';
        if (!$scoped) {
            $l[] = sprintf(
                '[These figures cover every traffic source you track, not only %s. Pick its traffic source account'
                . ' in the report and copy this request again before you send it.]',
                $platform === 'other' ? 'this network' : $p['name']
            );
            $l[] = '';
        }
        $l[] = 'Hello,';
        $l[] = '';
        $l[] = sprintf(
            'I\'d like a review of clicks on my %s account that look invalid. My own click tracking shows %d %s %s'
            . ' that it scores as likely automated or non-genuine, on the signals below%s.',
            $p['name'],
            $likely,
            $likely === 1 ? 'click' : 'clicks',
            $span,
            $result['cost_known'] ? ', costing about ' . self::amount((float) $result['likely_cost'], $currency) : ''
        );
        $l[] = '';
        $l[] = "Account: $acct";
        $l[] = "Date range: $range";
        $l[] = "Campaigns: $camps";
        if ($result['keywords'] !== []) {
            $l[] = 'Keywords: ' . implode(', ', $result['keywords']);
        }
        $l[] = '';
        $l[] = 'What the tracking shows:';
        $shown = array_values(array_filter($result['signals'], static fn (array $s): bool => $s['likely_clicks'] > 0));
        usort($shown, static fn (array $a, array $b): int => $b['likely_clicks'] <=> $a['likely_clicks']);
        foreach ($shown as $s) {
            $l[] = sprintf('- %s: %d of the %d clicks', $s['label'], $s['likely_clicks'], $likely);
        }
        $l[] = sprintf('- Conversions from these clicks: %d', $result['likely_conversions']);
        if ($result['wildcards'] !== []) {
            $named = array_map(
                static fn (array $w): string => $w['addresses'] . ' addresses in ' . $w['block'],
                array_slice($result['wildcards'], 0, self::REQUEST_WILDCARDS)
            );
            $more = (int) $result['wildcards_total'] - count($named);
            $l[] = '- ' . implode('; ', $named) . ($more > 0
                ? sprintf('; and %d more %s like these', $more, $more === 1 ? 'range' : 'ranges')
                : '');
        }
        $l[] = '';
        $l[] = 'IP addresses with the most likely bot clicks:';
        $listed = 0;
        foreach ($result['flagged'] as $g) {
            if ($g['likely'] === 0 || $g['address'] === '') {
                continue;
            }
            if ($listed++ >= self::REQUEST_ADDRESSES) {
                break;
            }
            $isp = array_keys($g['isp']);
            $countries = array_keys($g['country']);
            $l[] = sprintf(
                '- %s: %d of %d %s scored likely%s%s',
                $g['address'] . ($g['masked'] ? ' (masked, stands for its range)' : ''),
                $g['likely'],
                $g['n'],
                $g['n'] === 1 ? 'click' : 'clicks',
                $isp === [] ? '' : ', ' . $isp[0],
                $countries === [] ? '' : ', ' . implode('/', $countries)
            );
        }
        if ($result['likely_with_click_id'] > 0) {
            $l[] = '';
            $l[] = sprintf(
                'My tracking recorded an ad click ID on %d of these clicks.',
                $result['likely_with_click_id']
            );
        }
        $l[] = '';
        $l[] = $platform === 'google'
            ? 'Please investigate these clicks and credit any you confirm as invalid. I can send the full click export.'
            : 'Please review these clicks and let me know what you find, and whether any adjustment applies.'
                . ' I can send the full click export.';
        $l[] = '';
        $l[] = 'Thank you,';
        $l[] = '[your name]';

        return implode("\n", $l);
    }

    /** An amount as the request writes it: whole above 1,000, cents below. */
    public static function amount(float $x, string $currency): string
    {
        $text = abs($x) >= 1000 ? number_format(round($x)) : number_format($x, 2, '.', '');
        $symbol = ['USD' => '$', 'EUR' => '€', 'GBP' => '£', 'AUD' => 'A$', 'CAD' => 'C$'][$currency] ?? null;

        return $symbol === null ? "$text $currency" : $symbol . $text;
    }
}
