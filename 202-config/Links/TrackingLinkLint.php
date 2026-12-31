<?php

declare(strict_types=1);

namespace Prosper202\Links;

use Prosper202\Setup\SetupTemplates;

/**
 * The checker for a tracking link pasted into an ad platform (Google Ads,
 * Microsoft Ads, Meta, TikTok, LinkedIn): a click id copied from one click,
 * a second "?", parameters after "#", an unencoded link inside a redirect
 * parameter, utm names in capitals, another platform's macros, a medium
 * Google Analytics files as unpaid. Each problem is named with what it
 * costs, and the link is given back with every fix it can make.
 *
 * Pure string work: nothing is fetched and nothing is stored. Whether the
 * link names a tracker of the account is TrackerLinkCheck's.
 *
 * An issue's `code` is part of the answer's contract: clients key on it.
 */
final class TrackingLinkLint
{
    /** The most links one check takes; the rest of a longer paste is reported as cut. */
    public const MAX_LINKS = 300;

    /** The longest link read, in bytes: browsers and ad platforms cut far shorter ones. */
    public const MAX_LINK_BYTES = 8192;

    /** The most issues one link lists. The rest are counted in one `more` issue. */
    public const MAX_ISSUES = 20;

    /** The most parameters a link's `params` lists; `params_total` counts them all. */
    public const MAX_PARAMS = 50;

    /** The most macros a link's `macros` lists and checks; `macros_total` counts them all. */
    public const MAX_MACROS = 50;

    /** The most other spellings a `split` issue names; the rest are counted. */
    public const MAX_SPELLINGS = 3;

    /** The longest key or value quoted in an issue's text, in characters. */
    private const QUOTE_CHARS = 100;

    /** Listed in `params` whatever their place, since TrackerLinkCheck and the split check read them. */
    private const PARAMS_ALWAYS_LISTED = ['t202id', 't202kw', 'utm_source', 'utm_medium', 'utm_campaign'];

    /** Set while a fixed link is checked again, so that check stops at one level. */
    private static bool $rechecking = false;

    /**
     * @var array<string, array{
     *     name: string, short: string, kind: string, source: string, medium: string, click: string, where: string
     * }>
     */
    public const PLATFORMS = [
        'google' => [
            'name' => 'Google Ads', 'short' => 'Google', 'kind' => 'search', 'source' => 'google', 'medium' => 'cpc',
            'click' => 'gclid', 'where' => 'Final URL suffix (account, campaign or ad group settings)',
        ],
        'microsoft' => [
            'name' => 'Microsoft Ads', 'short' => 'Microsoft', 'kind' => 'search', 'source' => 'bing',
            'medium' => 'cpc', 'click' => 'msclkid',
            'where' => 'Final URL suffix (account, campaign or ad group settings)',
        ],
        'meta' => [
            'name' => 'Meta Ads', 'short' => 'Meta', 'kind' => 'social', 'source' => 'facebook',
            'medium' => 'paid_social', 'click' => 'fbclid', 'where' => 'URL parameters, in each ad under Tracking',
        ],
        'tiktok' => [
            'name' => 'TikTok Ads', 'short' => 'TikTok', 'kind' => 'social', 'source' => 'tiktok',
            'medium' => 'paid_social', 'click' => 'ttclid', 'where' => 'URL parameters on the ad’s destination URL',
        ],
        'linkedin' => [
            'name' => 'LinkedIn Ads', 'short' => 'LinkedIn', 'kind' => 'social', 'source' => 'linkedin',
            'medium' => 'paid_social', 'click' => 'li_fat_id',
            'where' => 'Campaign Manager, in the campaign’s URL parameters',
        ],
    ];

    /**
     * Each platform's macros. `ci`: the platform fills a macro whatever its
     * case. The role ties equivalents together, so a foreign macro can be
     * swapped for this platform's.
     *
     * @var array<string, array{ci: bool, list: list<array{0: string, 1?: string}>, re?: list<string>}>
     */
    private const MACROS = [
        'google' => [
            'ci' => true,
            'list' => [
                ['{campaignid}', 'campaign_id'], ['{adgroupid}', 'adgroup_id'], ['{creative}', 'ad_id'],
                ['{keyword}', 'keyword'], ['{placement}', 'placement'], ['{matchtype}', 'match'],
                ['{network}', 'network'], ['{device}', 'device'], ['{targetid}', 'target'], ['{gclid}', 'clickid'],
                ['{lpurl}', 'lpurl'], ['{feeditemid}'], ['{extensionid}'], ['{loc_physical_ms}'], ['{loc_interest_ms}'],
                ['{devicemodel}'], ['{adtype}'], ['{merchant_id}'], ['{product_id}'], ['{product_channel}'],
                ['{product_country}'], ['{product_language}'], ['{product_partition_id}'], ['{store}'], ['{sourceid}'],
                ['{adposition}'], ['{gbraid}'], ['{wbraid}'],
            ],
            're' => [
                '/^\{(ifmobile|ifnotmobile|ifsearch|ifcontent):[^{}]*\}$/i', '/^\{_[a-z0-9]+\}$/i',
                '/^\{keyword:[^{}]*\}$/i',
            ],
        ],
        'microsoft' => [
            'ci' => true,
            'list' => [
                ['{CampaignId}', 'campaign_id'], ['{Campaign}', 'campaign_name'], ['{AdGroupId}', 'adgroup_id'],
                ['{AdGroup}', 'adgroup_name'], ['{AdId}', 'ad_id'], ['{keyword}', 'keyword'], ['{MatchType}', 'match'],
                ['{BidMatchType}'], ['{Network}', 'network'], ['{Device}', 'device'], ['{TargetId}', 'target'],
                ['{msclkid}', 'clickid'], ['{lpurl}', 'lpurl'], ['{QueryString}'], ['{OrderItemId}'],
            ],
            're' => ['/^\{keyword:[^{}]*\}$/i', '/^\{_[a-z0-9]+\}$/i'],
        ],
        'meta' => [
            'ci' => false,
            'list' => [
                ['{{campaign.id}}', 'campaign_id'], ['{{campaign.name}}', 'campaign_name'],
                ['{{adset.id}}', 'adgroup_id'], ['{{adset.name}}', 'adgroup_name'], ['{{ad.id}}', 'ad_id'],
                ['{{ad.name}}', 'ad_name'], ['{{placement}}', 'placement'], ['{{site_source_name}}', 'site'],
            ],
        ],
        'tiktok' => [
            'ci' => false,
            'list' => [
                ['__CAMPAIGN_ID__', 'campaign_id'], ['__CAMPAIGN_NAME__', 'campaign_name'], ['__AID__', 'adgroup_id'],
                ['__AID_NAME__', 'adgroup_name'], ['__CID__', 'ad_id'], ['__CID_NAME__', 'ad_name'],
                ['__PLACEMENT__', 'placement'], ['__ADID_V2__'], ['__ADID_V2_NAME__'],
                ['__CALLBACK_PARAM__', 'clickid'],
            ],
        ],
        'linkedin' => [
            'ci' => false,
            'list' => [
                ['{{CAMPAIGN_ID}}', 'campaign_id'], ['{{CAMPAIGN_NAME}}', 'campaign_name'],
                ['{{CAMPAIGN_GROUP_ID}}', 'adgroup_id'], ['{{CAMPAIGN_GROUP_NAME}}', 'adgroup_name'],
                ['{{CREATIVE_ID}}', 'ad_id'], ['{{CREATIVE_NAME}}', 'ad_name'], ['{{ACCOUNT_ID}}'],
                ['{{ACCOUNT_NAME}}'],
            ],
        ],
    ];

    private const TOKEN = '/\{\{[^{}]*\}\}|\{[^{}]*\}|__[A-Za-z_]+__/';

    /** Click ids a platform adds per click, and who adds each. */
    public const CLICK_IDS = [
        'gclid' => 'Google Ads', 'gbraid' => 'Google Ads', 'wbraid' => 'Google Ads', 'dclid' => 'Google',
        'fbclid' => 'Meta', 'ttclid' => 'TikTok', 'msclkid' => 'Microsoft Ads', 'li_fat_id' => 'LinkedIn',
        'oppref' => 'ChatGPT Ads', 'twclid' => 'X', 'epik' => 'Pinterest', 'sccid' => 'Snapchat', 'rdt_cid' => 'Reddit',
        'irclickid' => 'impact.com',
    ];

    /**
     * The parameters Prosper202's click path reads by name besides the utm_
     * ones and CLICK_IDS: a name sent with brackets reaches it as a list and
     * is not read.
     */
    private const TRACKER_PARAMS = ['t202id', 't202kw', 't202ref', 't202b', 'c1', 'c2', 'c3', 'c4'];

    /** The click ids whose auto-tagging gives Google Analytics a visit's source, or adds the missing utm tags. */
    private const AUTO_TAG_IDS = ['gclid' => 'google', 'gbraid' => 'google', 'wbraid' => 'google', 'msclkid' => 'microsoft'];

    private const SHORTENERS = [
        'bit.ly', 'tinyurl.com', 't.co', 'ow.ly', 'buff.ly', 'rebrand.ly', 'cutt.ly', 'is.gd', 'lnkd.in', 'goo.gl',
        'tiny.cc', 'shorturl.at', 'rb.gy', 'bl.ink', 't.ly', 'dub.sh', 'short.io',
    ];
    private const REDIRECT_KEYS = [
        'url', 'u', 'dest', 'destination', 'redirect', 'redirect_url', 'redirect_uri', 'target', 'lp', 'link', 'to',
        'r', 'goto', 'next', 'return', 'returnurl', 'continue',
    ];

    // Google Analytics 4's default channel rules, the ones ad links meet.
    private const SEARCH = [
        'google', 'bing', 'yahoo', 'duckduckgo', 'baidu', 'yandex', 'ecosia', 'ask', 'aol', 'naver', 'seznam',
        'startpage', 'brave', 'qwant', 'sogou', 'msn', 'adwords', 'googleads', 'microsoft',
    ];
    private const SOCIAL = [
        'facebook', 'fb', 'instagram', 'ig', 'meta', 'linkedin', 'lnkd.in', 'tiktok', 'twitter', 't.co', 'x', 'x.com',
        'pinterest', 'reddit', 'snapchat', 'threads', 'quora', 'tumblr', 'messenger', 'whatsapp', 'discord',
        'facebook.com', 'instagram.com', 'linkedin.com', 'm.facebook.com', 'l.facebook.com', 'lm.facebook.com',
    ];
    private const VIDEO = ['youtube', 'youtube.com', 'vimeo', 'twitch', 'dailymotion'];
    private const PAID = '/^(.*cp.*|ppc|retargeting|paid.*)$/';

    private const SOURCE_PLATFORM = [
        'google' => 'google', 'adwords' => 'google', 'googleads' => 'google', 'bing' => 'microsoft',
        'microsoft' => 'microsoft', 'msads' => 'microsoft', 'facebook' => 'meta', 'fb' => 'meta', 'instagram' => 'meta',
        'ig' => 'meta', 'meta' => 'meta', 'tiktok' => 'tiktok', 'linkedin' => 'linkedin',
    ];

    private const SEVERITY_RANK = ['break' => 0, 'warn' => 1, 'info' => 2];

    private function __construct()
    {
    }

    /**
     * The lines of a paste to check: trimmed, blank lines and `#` comments
     * left out, at most MAX_LINKS.
     *
     * @return array{links: list<string>, cut: bool}
     */
    public static function linesOf(string $text): array
    {
        // Walked line by line and left at the first line past MAX_LINKS, so a
        // paste of any size holds no more than that many lines in memory.
        $lines = [];
        $length = strlen($text);
        $at = 0;
        while ($at < $length) {
            $end = strpos($text, "\n", $at);
            if ($end === false) {
                $end = $length;
            }
            $line = self::trim(rtrim(substr($text, $at, $end - $at), "\r"));
            $at = $end + 1;
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (count($lines) === self::MAX_LINKS) {
                return ['links' => $lines, 'cut' => true];
            }
            $lines[] = $line;
        }

        return ['links' => $lines, 'cut' => false];
    }

    /**
     * Check several links together: each one, then across them for the same
     * utm value spelled two ways, which Google Analytics counts as two.
     *
     * A link whose `params` were cut carries `_keys`, every parameter name
     * it has, for TrackerLinkCheck::apply(), which takes it off.
     *
     * @param list<string> $links at most MAX_LINKS
     * @return array{links: list<array<string, mixed>>, counts: array{break: int, warn: int, ok: int}, total: int}
     */
    public static function checkAll(array $links, ?string $platform = null): array
    {
        if (count($links) > self::MAX_LINKS) {
            throw new \InvalidArgumentException('At most ' . self::MAX_LINKS . ' links are checked at once.');
        }
        $results = array_map(
            static fn (string $link): array => self::inspect($link, $platform),
            array_values($links)
        );

        foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $key) {
            /** @var array<string, array<string, list<int>>> $byLower */
            $byLower = [];
            foreach ($results as $i => $result) {
                $utm = $result['_utm'][$key] ?? null;
                if ($utm === null) {
                    continue;
                }
                $value = $utm['value'];
                if ($value !== '' && !self::isMacro($value)) {
                    $byLower[mb_strtolower($value)][$value][] = $i;
                }
            }
            foreach ($byLower as $spellings) {
                if (count($spellings) < 2) {
                    continue;
                }
                // Read once per group: the first spellings are all a split
                // names, so its text is bounded however many links there are.
                $first = array_map('strval', array_slice(array_keys($spellings), 0, self::MAX_SPELLINGS + 1));
                foreach ($spellings as $value => $indexes) {
                    $value = (string) $value;
                    $others = array_slice(
                        array_values(array_filter($first, static fn (string $s): bool => $s !== $value)),
                        0,
                        self::MAX_SPELLINGS
                    );
                    $rest = count($spellings) - 1 - count($others);
                    $text = sprintf(
                        '%s is “%s” here and “%s”%s in other links. Google Analytics counts them as different %ss.',
                        $key,
                        self::quote($value),
                        implode('”, “', array_map(self::quote(...), $others)),
                        $rest > 0 ? sprintf(' and %d other spelling%s', $rest, $rest === 1 ? '' : 's') : '',
                        substr($key, 4)
                    );
                    foreach ($indexes as $i) {
                        // A link already told to lowercase its source or medium is not told twice.
                        $valcase = ($results[$i]['_utm']['utm_source']['valcase'] ?? false)
                            || ($results[$i]['_utm']['utm_medium']['valcase'] ?? false);
                        if ($key !== 'utm_campaign' && $valcase) {
                            continue;
                        }
                        $results[$i]['issues'][] = [
                            'severity' => 'warn', 'code' => 'split', 'text' => $text, 'fix' => null, 'count' => 1,
                        ];
                        if ($results[$i]['status'] === 'ok') {
                            $results[$i]['status'] = 'warn';
                        }
                    }
                }
            }
        }

        $counts = ['break' => 0, 'warn' => 0, 'ok' => 0];
        foreach ($results as $i => $result) {
            unset($results[$i]['_utm']);
            $counts[$result['status']]++;
        }

        return ['links' => $results, 'counts' => $counts, 'total' => count($results)];
    }

    /**
     * Check one link.
     *
     * @param ?string $platform a PLATFORMS key, or null to tell it from the link
     * @return array<string, mixed>
     */
    public static function check(string $raw, ?string $platform = null): array
    {
        $result = self::inspect($raw, $platform);
        unset($result['_utm']);

        return $result;
    }

    /**
     * check()'s answer, with what the cross-link checks read: `_utm`, each
     * utm value and whether it had a `valcase` issue.
     *
     * @return array<string, mixed>
     */
    private static function inspect(string $raw, ?string $platform): array
    {
        if ($platform !== null && !isset(self::PLATFORMS[$platform])) {
            throw new \InvalidArgumentException('Unknown platform: ' . $platform);
        }
        if (strlen($raw) > self::MAX_LINK_BYTES) {
            return self::notALink(mb_strcut(mb_scrub($raw, 'UTF-8'), 0, 200, 'UTF-8') . '…', 'toolong', sprintf(
                'Is %s bytes long. Links are read up to %s bytes; no ad platform takes one this long.',
                number_format(strlen($raw)),
                number_format(self::MAX_LINK_BYTES)
            ));
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return self::notALink(
                mb_scrub($raw, 'UTF-8'),
                'encoding',
                'Isn’t valid UTF-8 text, so it can’t be read as a link.'
            );
        }
        $issues = [];
        /** @var array<string, int> $issueAt */
        $issueAt = [];
        // One issue per code and subject (a parameter, a macro): a repeat
        // counts on the first.
        $add = static function (
            string $severity,
            string $code,
            string $text,
            ?string $fix = null,
            ?string $subject = null,
            int $times = 1
        ) use (
            &$issues,
            &$issueAt
        ): void {
            $id = $code . "\0" . ($subject ?? '');
            if (isset($issueAt[$id])) {
                $issues[$issueAt[$id]]['count'] += $times;

                return;
            }
            $issueAt[$id] = count($issues);
            $issues[] = ['severity' => $severity, 'code' => $code, 'text' => $text, 'fix' => $fix, 'count' => $times];
        };

        $s = self::trim(str_replace(["\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}"], '', $raw));
        if ($s !== self::trim($raw)) {
            $add(
                'break',
                'invisible',
                'Has invisible characters from copying. They can break the link.',
                'Removed them.'
            );
        }
        if (preg_match('/[.,;:!)\]>"\'”’]+$/u', $s, $trail) === 1) {
            $tail = mb_substr($s, -(mb_strlen($trail[0]) + 20));
            if (!str_contains($tail, '(')) {
                $s = mb_substr($s, 0, mb_strlen($s) - mb_strlen($trail[0]));
                $add(
                    'warn',
                    'trail',
                    sprintf(
                        'Ends with “%s”, probably copied with the sentence around it. It becomes part of the last '
                        . 'value.',
                        self::quote($trail[0])
                    ),
                    'Trimmed it off.'
                );
            }
        }

        $kind = 'url';
        $base = '';
        $rest = $s;
        if (preg_match('/^\{lpurl\}/i', $s, $m) === 1) {
            $kind = 'template';
            $base = $m[0];
            $rest = substr($s, strlen($base));
        } elseif (preg_match('/^([a-z][a-z0-9+.-]*:\/\/)([^\/?#]*)/i', $s, $m) === 1) {
            $base = $m[0];
            $rest = substr($s, strlen($base));
        } elseif (preg_match('/^\??[A-Za-z0-9_.\-\[\]]+=/', $s) === 1) {
            $kind = 'params';
            if ($s[0] === '?') {
                $s = substr($s, 1);
                $add(
                    'warn',
                    'leadq',
                    'Starts with “?”. A Final URL suffix or URL parameters field adds that itself, so this can end up '
                    . 'as “??”.',
                    'Removed the leading “?”.'
                );
            }
            $rest = '?' . $s;
        } elseif (preg_match('/^(www\.)?[a-z0-9-]+(\.[a-z0-9-]+)+([\/?#:]|$)/i', $s) === 1) {
            $add(
                'break',
                'scheme',
                'Has no https://. Most ad platforms reject it, and some treat it as a page on their own site.',
                'Added https://.'
            );
            preg_match('/^[^\/?#]*/', $s, $m);
            $base = 'https://' . $m[0];
            $rest = substr($s, strlen($m[0]));
        } else {
            return self::notALink($raw, 'notlink', 'This doesn’t look like a link.');
        }

        $host = '';
        if ($kind === 'url') {
            preg_match('/^([a-z][a-z0-9+.-]*):\/\/([^\/?#]*)/i', $base, $m);
            $scheme = strtolower($m[1]);
            $host = strtolower($m[2]);
            if ($scheme === 'http') {
                $add(
                    'warn',
                    'http',
                    'Uses http, not https. The site redirects it, and some redirects drop the parameters.',
                    'Switched to https.'
                );
                $base = 'https://' . substr($base, strpos($base, '://') + 3);
            }
            if ($m[2] !== $host) {
                $at = strpos($base, $m[2]);
                if ($at !== false) {
                    $base = substr_replace($base, $host, $at, strlen($m[2]));
                }
            }
            foreach (self::SHORTENERS as $shortener) {
                if ($host === $shortener || str_ends_with($host, '.' . $shortener)) {
                    $add(
                        'info',
                        'short',
                        sprintf(
                            '%s is a link shortener, so this can’t see the link behind it. Check that the final page '
                            . 'still gets the parameters and the click ID.',
                            self::quote($host)
                        )
                    );
                    break;
                }
            }
        }

        if (preg_match('/\s/u', $rest) === 1) {
            $add(
                'break',
                'space',
                'Has a space in it. Everything after the space can be cut off.',
                'Encoded the spaces as %20.'
            );
            $rest = (string) preg_replace_callback(
                '/\s+/u',
                static fn (array $w): string => str_contains($w[0], "\n") ? '' : '%20',
                $rest
            );
        }

        $path = $rest;
        $query = '';
        $fragment = '';
        $qi = strpos($rest, '?');
        $hi = strpos($rest, '#');
        if ($hi !== false && ($qi === false || $hi < $qi)) {
            $path = substr($rest, 0, $hi);
            $after = substr($rest, $hi + 1);
            $q2 = strpos($after, '?');
            if ($q2 !== false) {
                $add(
                    'break',
                    'hashfirst',
                    'The parameters sit after a “#”. Browsers never send what follows “#” to the server, and analytics '
                    . 'ignores parameters there.',
                    'Moved the parameters before the “#”.'
                );
                $fragment = substr($after, 0, $q2);
                $query = substr($after, $q2 + 1);
            } else {
                $fragment = $after;
            }
        } elseif ($qi !== false) {
            $path = substr($rest, 0, $qi);
            $after = substr($rest, $qi + 1);
            $h2 = strpos($after, '#');
            $query = $h2 !== false ? substr($after, 0, $h2) : $after;
            $fragment = $h2 !== false ? substr($after, $h2 + 1) : '';
        }

        // Copied from a page's HTML source: the platform sends "amp;utm_medium"
        // as the name, so the parameter after each one is lost.
        if (preg_match('/&amp;/i', $query) === 1) {
            $add(
                'break',
                'htmlamp',
                'Has “&amp;” where “&” belongs, copied from a web page’s code. The parameter after each one is read as '
                . '“amp;…” and lost.',
                'Changed “&amp;” to “&”.'
            );
            // Escaped more than once ("&amp;amp;") when copied from code that was
            // itself escaped: each pass takes one layer off and shortens the query.
            while (preg_match('/&amp;/i', $query) === 1) {
                $query = (string) preg_replace('/&amp;/i', '&', $query);
            }
        }

        if (preg_match('/&&|^&|&$/', $query) === 1) {
            $add('info', 'amp', 'Has an empty “&&” or a stray “&”. Harmless, but sloppy.', 'Removed the extra “&”.');
        }

        // A redirect parameter holding an unencoded link: everything after
        // key= belongs to the inner link.
        $inner = null;
        $parts = explode('&', $query);
        $redirectAt = null;
        foreach ($parts as $i => $part) {
            $pieces = explode('=', $part);
            $k = array_shift($pieces);
            if (
                in_array(strtolower($k), self::REDIRECT_KEYS, true)
                && preg_match('/^https?(:|%3A)/i', implode('=', $pieces)) === 1
            ) {
                $redirectAt = $i;
                break;
            }
        }
        if ($redirectAt !== null) {
            $head = array_slice($parts, 0, $redirectAt);
            $tail = implode('&', array_slice($parts, $redirectAt));
            $eq = (int) strpos($tail, '=');
            $k = substr($tail, 0, $eq);
            $v = substr($tail, $eq + 1);
            if (preg_match('/^https?:/i', $v) === 1 && preg_match('/[?&]/', $v) === 1) {
                $inner = ['key' => $k, 'value' => $v];
                $innerQuery = explode('?', $v)[1] ?? '';
                $innerKeys = array_slice(array_values(array_filter(
                    array_map(static fn (string $x): string => explode('=', $x)[0], explode('&', $innerQuery)),
                    static fn (string $x): bool => $x !== ''
                )), 0, 4);
                $add('break', 'inner', sprintf(
                    'The link inside “%s=” isn’t encoded, so its own parameters (%s) get read by the redirect, not '
                    . 'passed to your page.',
                    self::quote($k),
                    implode(', ', array_map(self::quote(...), $innerKeys))
                ), 'Encoded the inner link.');
                $query = implode('&', $head);
            }
        }
        if (str_contains($query, '?')) {
            $add(
                'break',
                'secondq',
                'Has a second “?”. Everything after it is glued onto the value before it, so those parameters are '
                . 'lost.',
                'Changed the second “?” to “&”.'
            );
            $query = str_replace('?', '&', $query);
        }

        /** @var list<array{k: string, v: string, noeq?: bool}> $pairs */
        $pairs = [];
        foreach (explode('&', $query) as $piece) {
            if ($piece === '') {
                continue;
            }
            $eq = strpos($piece, '=');
            $pairs[] = $eq === false
                ? ['k' => $piece, 'v' => '', 'noeq' => true]
                : ['k' => substr($piece, 0, $eq), 'v' => substr($piece, $eq + 1)];
        }
        if ($inner !== null) {
            $pairs[] = ['k' => $inner['key'], 'v' => self::encodeComponent($inner['value'])];
        }

        // A name with brackets ("c1[]", "c1%5B%5D") is a list to PHP, which
        // Prosper202 runs on: parse_str() turns c1[]=a&c1[]=b into
        // c1 = [a, b], and the click path reads only a value, so it takes none.
        /** @var array<string, int> $bracketed base name => how many times it is sent with brackets */
        $bracketed = [];
        /** @var array<string, string> $autoTagKeys the auto-tagging click ids the link names, as the platform's */
        $autoTagKeys = [];
        foreach ($pairs as $i => $p) {
            $name = strtolower(rawurldecode($p['k']));
            if (
                preg_match('/\A([^\[\]]+)\[[^\]]*\]/', rawurldecode($p['k']), $b) === 1
                && self::readByTracker(strtolower($b[1]))
                && (strtolower($b[1]) !== 't202id' || $b[1] === 't202id')   // read only as spelled
            ) {
                $name = strtolower($b[1]);
                $pairs[$i]['bracket'] = $p['k'];
                $pairs[$i]['k'] = $name;
                $bracketed[$name] = ($bracketed[$name] ?? 0) + 1;
            }
            if (isset(self::AUTO_TAG_IDS[$name])) {
                $autoTagKeys[$name] = self::AUTO_TAG_IDS[$name];
            }
        }
        foreach ($bracketed as $name => $times) {
            $sent = '';
            foreach ($pairs as $p) {
                if (($p['bracket'] ?? null) !== null && $p['k'] === $name) {
                    $sent = (string) $p['bracket'];
                    break;
                }
            }
            $add('break', 'bracket', sprintf(
                '%s, so PHP, which Prosper202 runs on, reads %s as a list instead of one value, and Prosper202 records '
                . 'no %s for these clicks%s.',
                $times === 1
                    ? sprintf('“%s” has brackets', self::quote(self::decode($sent)))
                    : sprintf('“%s” is sent %d times with brackets', self::quote(self::decode($sent)), $times),
                $name,
                $name,
                str_starts_with($name, 'utm_')
                    ? sprintf('. Google Analytics reads only the exact name %s, so it ignores this one too', $name)
                    : ''
            ), $times === 1 ? 'Renamed to ' . $name . '.' : 'Renamed to ' . $name . ', keeping the first value.', $name);
        }

        /** @var array<string, array{k: string, v: string, noeq?: bool, bracket?: string}> $seen */
        $seen = [];
        $keep = [];
        /** @var array<string, array{n: int, values: list<string>, differs: bool, more: bool}> $dups */
        $dups = [];
        foreach ($pairs as $p) {
            $lower = self::parameterIdentity($p['k']);
            if (preg_match('/^utm_/i', $p['k']) === 1 && $p['k'] !== $lower) {
                $add(
                    'break',
                    'utmcase',
                    sprintf(
                        '“%s” is in capitals. Google Analytics only reads lowercase utm_ names, so this one is '
                        . 'ignored.',
                        self::quote($p['k'])
                    ),
                    'Renamed to ' . self::quote($lower) . '.',
                    $p['k']
                );
                $p['k'] = $lower;
            }
            if (($p['noeq'] ?? false) && str_starts_with($lower, 'utm_')) {
                $add('warn', 'noval', sprintf('“%s” has no value.', self::quote($p['k'])), null, $lower);
            }
            if (preg_match('/%(?![0-9a-fA-F]{2})/', $p['v']) === 1) {
                $add(
                    'break',
                    'pct',
                    sprintf(
                        'The value of “%s” has a “%%” that isn’t encoded. Servers can reject the link or mangle the '
                        . 'value.',
                        self::quote($p['k'])
                    ),
                    'Encoded it as %25.',
                    $lower
                );
                $p['v'] = (string) preg_replace('/%(?![0-9a-fA-F]{2})/', '%25', $p['v']);
            }
            if (preg_match('/[<>"`]/', $p['v']) === 1) {
                $add(
                    'warn',
                    'chars',
                    sprintf('The value of “%s” has characters links can’t carry as they are.', self::quote($p['k'])),
                    'Encoded them.',
                    $lower
                );
                $p['v'] = strtr($p['v'], ['<' => '%3C', '>' => '%3E', '"' => '%22', '`' => '%60']);
            }
            if (isset(self::CLICK_IDS[$lower]) && $p['v'] !== '' && !self::isMacro($p['v'])) {
                $shown = mb_strlen($p['v']) > 14 ? mb_substr($p['v'], 0, 12) . '…' : $p['v'];
                $owner = self::CLICK_IDS[$lower];
                $add('break', 'clickid', sprintf(
                    'Has a fixed %s (%s), copied from one click. Every visitor now carries that same ID, so %s credits '
                    . 'conversions to the wrong click or rejects them.',
                    $lower,
                    $shown,
                    $owner
                ), sprintf('Removed %s. %s adds a fresh one per click.', $lower, $owner), $lower);
                continue;
            }
            if (isset($seen[$lower]) && str_ends_with(rawurldecode($lower), '[]')) {
                $keep[] = $p;   // a list by design ("filter[]=a&filter[]=b"): each value counts
                continue;
            }
            if (isset($seen[$lower])) {
                if (($p['bracket'] ?? null) !== null && ($seen[$lower]['bracket'] ?? null) !== null) {
                    continue;   // the bracket issue above names it and keeps the first
                }
                $dups[$lower] ??= [
                    'n' => 1, 'values' => [self::decode($seen[$lower]['v'])], 'differs' => false, 'more' => false,
                ];
                $dups[$lower]['n']++;
                if ($p['v'] !== $seen[$lower]['v']) {
                    $dups[$lower]['differs'] = true;
                    $value = self::decode($p['v']);
                    if (!in_array($value, $dups[$lower]['values'], true)) {
                        if (count($dups[$lower]['values']) < self::MAX_SPELLINGS) {
                            $dups[$lower]['values'][] = $value;
                        } else {
                            $dups[$lower]['more'] = true;
                        }
                    }
                }
                continue;
            }
            $seen[$lower] = $p;
            $keep[] = $p;
        }
        foreach ($dups as $lower => $dup) {
            $lower = (string) $lower;
            $times = $dup['n'] === 2 ? 'twice' : $dup['n'] . ' times';
            $shown = array_map(self::quote(...), $dup['values']);
            if (!$dup['differs']) {
                $add(
                    'info',
                    'dupsame',
                    sprintf('“%s” appears %s with the same value.', self::quote($lower), $times),
                    'Kept one.',
                    $lower,
                    $dup['n'] - 1
                );
            } else {
                $add('break', 'dup', sprintf(
                    '“%s” appears %s (“%s”%s). PHP, which Prosper202 runs on, keeps the last one, and other tools '
                    . 'can read the first, so reports won’t match.',
                    self::quote($lower),
                    $times,
                    implode(count($shown) === 2 ? '” and “' : '”, “', $shown),
                    $dup['more'] ? ' and more' : ''
                ), sprintf('Kept the first, “%s”.', $shown[0]), $lower, $dup['n'] - 1);
            }
        }

        // The macros the link holds. The first MAX_MACROS distinct ones are
        // checked, each with how often it appears, and the first MAX_MACROS
        // listed; the rest are counted.
        /** @var list<string> $macros */
        $macros = [];
        $macrosTotal = 0;
        /** @var array<string, array{n: int, query: bool, info: array{platforms: list<string>, wrong: array<string, string>, role: ?string}}> $tokens */
        $tokens = [];
        $collect = static function (string $value, bool $query) use (&$macros, &$macrosTotal, &$tokens): void {
            if (preg_match_all(self::TOKEN, $value, $found) === 0) {
                return;
            }
            foreach ($found[0] as $token) {
                $macrosTotal++;
                if (count($macros) < self::MAX_MACROS) {
                    $macros[] = $token;
                }
                if (isset($tokens[$token])) {
                    $tokens[$token]['n']++;
                    $tokens[$token]['query'] = $tokens[$token]['query'] || $query;
                } elseif (count($tokens) < self::MAX_MACROS) {
                    $tokens[$token] = ['n' => 1, 'query' => $query, 'info' => self::whatMacro($token)];
                }
            }
        };
        foreach ($keep as $p) {
            $collect($p['v'], true);
        }
        $collect($path, false);
        $macrosChecked = $macrosTotal === array_sum(array_column($tokens, 'n'));

        $src = $seen['utm_source'] ?? null;
        $srcPlatform = $src !== null ? (self::SOURCE_PLATFORM[mb_strtolower(self::decode($src['v']))] ?? null) : null;
        // A link for a source that is none of PLATFORMS: told by a macro only that source has, as
        // {{campaign_id}} alone may be LinkedIn's in the wrong capitals.
        if ($platform === null && $srcPlatform === null && array_filter(array_column(array_column($tokens, 'info'), 'platforms')) === []) {
            $elsewhere = null;
            foreach ($tokens as $token => $macro) {
                $elsewhere ??= $macro['info']['wrong'] === [] ? SetupTemplates::sourceFilling((string) $token) : null;
            }
            $filled = $elsewhere === null ? [] : array_column(SetupTemplates::sources()[$elsewhere]['variables'], 'placeholder');
            foreach (array_intersect($filled, array_keys($tokens)) as $token) {
                $tokens[$token]['info'] = ['platforms' => [], 'wrong' => [], 'role' => null, 'elsewhere' => true];
            }
        }

        // The platform: the one asked for, else the macros', else utm_source's.
        $count = [];
        foreach ($tokens as $macro) {
            foreach ($macro['info']['platforms'] as $p) {
                $count[$p] = ($count[$p] ?? 0) + (count($macro['info']['platforms']) === 1 ? 2 : 1) * $macro['n'];
            }
            foreach (array_keys($macro['info']['wrong']) as $p) {
                $count[$p] = ($count[$p] ?? 0) + 2 * $macro['n'];
            }
        }
        $med = $seen['utm_medium'] ?? null;
        $cmp = $seen['utm_campaign'] ?? null;
        $chosen = $platform;
        $from = $platform !== null ? 'chosen' : null;
        if ($chosen === null) {
            if ($srcPlatform !== null && isset($count[$srcPlatform])) {
                $count[$srcPlatform] += 2;
            }
            if ($count !== []) {
                uasort($count, static fn (int $a, int $b): int => $b <=> $a);
                $chosen = (string) array_key_first($count);
                $from = 'macros';
            } elseif ($srcPlatform !== null) {
                $chosen = $srcPlatform;
                $from = 'source';
            } elseif ($kind === 'template') {
                $chosen = 'google';
                $from = 'template';
            }
        }
        if ($chosen === 'google' && $srcPlatform === 'microsoft' && $platform === null) {
            $chosen = 'microsoft';
        }
        $P = $chosen !== null ? self::PLATFORMS[$chosen] : null;

        /** @var array<string, string> $fixMacro */
        $fixMacro = [];
        foreach ($tokens as $token => $macro) {
            $token = (string) $token;
            $info = $macro['info'];
            if ($info['platforms'] === [] && $info['wrong'] !== []) {
                $want = ($chosen !== null ? ($info['wrong'][$chosen] ?? null) : null) ?? (string) reset($info['wrong']);
                $add(
                    'break',
                    'macrocase',
                    sprintf(
                        '%s has the wrong capitals. The platform only fills %s, so this one shows up as plain text.',
                        self::quote($token),
                        $want
                    ),
                    'Changed to ' . $want . '.',
                    $token,
                    $macro['n']
                );
                $fixMacro[$token] = $want;
                continue;
            }
            if ($info['platforms'] === []) {
                if ($info['elsewhere'] ?? false) {
                    continue;
                }
                $add(
                    'warn',
                    'macrounknown',
                    sprintf(
                        '%s isn’t a macro any major ad platform fills, so it may arrive as plain text.',
                        self::quote($token)
                    ),
                    null,
                    $token,
                    $macro['n']
                );
                continue;
            }
            if ($P !== null && !in_array($chosen, $info['platforms'], true)) {
                $alt = self::macroFor((string) $chosen, $info['role']);
                $owners = implode(
                    ' and ',
                    array_map(static fn (string $p): string => self::PLATFORMS[$p]['short'], $info['platforms'])
                );
                $add(
                    'break',
                    'macroforeign',
                    sprintf(
                        '%s is a %s macro%s. %s won’t fill it, so it arrives as plain text.',
                        self::quote($token),
                        $owners,
                        $platform !== null ? '' : ', but the rest of this link is ' . $P['short'],
                        $P['name']
                    ),
                    $alt !== null ? 'Changed to ' . $alt . '.' : 'No equivalent here; remove or replace it.',
                    $token,
                    $macro['n']
                );
                if ($alt !== null) {
                    $fixMacro[$token] = $alt;
                }
            }
            if ($info['role'] === 'lpurl' && $kind !== 'template' && $macro['query']) {
                $add('warn', 'lpurl', '{lpurl} only works at the start of a Google or Microsoft tracking template.');
            }
        }

        $hasUtm = false;
        foreach (array_keys($seen) as $key) {
            if (str_starts_with((string) $key, 'utm_')) {
                $hasUtm = true;
                break;
            }
        }
        // Auto-tagging: Google Ads adds a gclid to each click and Google
        // Analytics takes a linked account's clicks' source and medium from it
        // rather than from utm_; Microsoft Ads' auto-tagging of UTM tags adds
        // the ones a link lacks. Either is an account setting this can't see.
        $autoTag = in_array($chosen, ['google', 'microsoft'], true)
            ? (string) $chosen
            : ($autoTagKeys !== [] ? (string) reset($autoTagKeys) : null);
        if ($hasUtm) {
            if ($src === null) {
                $add(
                    $autoTag !== null ? 'warn' : 'break',
                    'nosource',
                    match ($autoTag) {
                        'google' => 'Has utm_ parameters but no utm_source. With Google Ads auto-tagging on and the '
                            . 'Ads account linked to Google Analytics, the gclid gives the visit its source (google / '
                            . 'cpc); with auto-tagging off, Google Analytics shows the source as “(not set)”.',
                        'microsoft' => 'Has utm_ parameters but no utm_source. Microsoft Ads’ auto-tagging of UTM '
                            . 'tags adds utm_source=bing when it is on; with it off, Google Analytics shows the source '
                            . 'as “(not set)”.',
                        default => 'Has utm_ parameters but no utm_source. Google Analytics shows the visit as '
                            . '“(not set)”.',
                    },
                    $P !== null ? 'Added utm_source=' . $P['source'] . '.' : null
                );
            }
            if ($med === null) {
                $add(
                    'warn',
                    'nomedium',
                    'No utm_medium, so Google Analytics can’t put it in a channel.',
                    $P !== null ? 'Added utm_medium=' . $P['medium'] . '.' : null
                );
            }
            if ($cmp === null) {
                $add('warn', 'nocampaign', 'No utm_campaign. Every campaign on this link lands in one bucket.');
            }
        } elseif ($kind !== 'template' && $P !== null && in_array($chosen, ['meta', 'tiktok', 'linkedin'], true)) {
            $add(
                'warn',
                'noutm',
                sprintf('No utm_ parameters. Google Analytics will file %s clicks as referral or direct.', $P['short']),
                $chosen === 'linkedin' ? null : 'Added a standard set.'
            );
        }
        /** @var array<string, array{value: string, valcase: bool}> $utm */
        $utm = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $key) {
            $p = $seen[$key] ?? null;
            if ($p === null) {
                continue;
            }
            $valcase = $key !== 'utm_campaign' && !self::isMacro($p['v']) && $p['v'] !== mb_strtolower($p['v']);
            $utm[$key] = ['value' => self::decode($p['v']), 'valcase' => $valcase];
            if ($valcase) {
                $add(
                    'warn',
                    'valcase',
                    sprintf(
                        '%s is “%s”. Google Analytics is case-sensitive, so this splits from the lowercase version in '
                        . 'reports.',
                        $key,
                        self::quote(self::decode($p['v']))
                    ),
                    'Lowercased it.',
                    $key
                );
            }
        }
        foreach ($keep as $p) {
            if (str_starts_with($p['k'], 'utm_') && str_contains($p['v'], '+')) {
                $add(
                    'info',
                    'plus',
                    sprintf(
                        '“%s” uses “+” for spaces. Most tools read it as a space, some keep the “+”.',
                        self::quote($p['k'])
                    ),
                    null,
                    $p['k']
                );
            }
        }

        $channel = $hasUtm
            ? self::channel(
                $src !== null ? self::decode($src['v']) : null,
                $med !== null ? self::decode($med['v']) : null
            )
            : null;
        $paid = $channel !== null && preg_match('/^Paid|Display/', $channel) === 1;
        $paidFix = $channel !== null && $P !== null && $from !== 'source' && !$paid;
        if ($paidFix && $autoTag === 'google') {
            $add(
                'warn',
                'channel',
                sprintf(
                    'With Google Ads auto-tagging on, Google Analytics takes these clicks’ source and medium from the '
                    . 'gclid and files them as paid; with it off, it files them as %s, not paid, so the spend has '
                    . 'nothing to match against.',
                    $channel
                ),
                'Set utm_medium=' . $P['medium'] . '.'
            );
        } elseif ($paidFix) {
            $add(
                'break',
                'channel',
                sprintf(
                    'Google Analytics files this as %s, not paid, so the spend has nothing to match against.',
                    $channel
                ),
                'Set utm_medium=' . $P['medium'] . '.'
            );
        } elseif ($channel !== null && $P !== null && !$paid) {
            $add('warn', 'channel', sprintf(
                'Google Analytics files this as %s. Fine for unpaid posts, but if this link is in a %s ad, use '
                . 'utm_medium=%s so the clicks count as paid.',
                $channel,
                $P['short'],
                $P['medium']
            ));
        } elseif ($channel === 'Unassigned') {
            $add(
                'warn',
                'unassigned',
                'Google Analytics can’t place this source and medium in a channel. It shows as Unassigned.'
            );
        }

        $length = mb_strlen($s);
        if ($length > 2000) {
            $add(
                'warn',
                'long',
                sprintf(
                    'It’s %s characters. Some browsers and platforms cut links over about 2,000.',
                    number_format($length)
                )
            );
        }
        if ($kind === 'url' && $keep === [] && $inner === null && $chosen === null) {
            $add(
                'info',
                'bare',
                'No tracking parameters. Fine for Google and Microsoft with auto-tagging on; other traffic shows as '
                . 'referral or direct.'
            );
        }

        // The fixed link.
        $out = $keep;
        foreach ($out as $i => $p) {
            if ($fixMacro !== []) {
                $p['v'] = strtr($p['v'], $fixMacro);
            }
            if (($p['k'] === 'utm_source' || $p['k'] === 'utm_medium') && !self::isMacro($p['v'])) {
                $p['v'] = mb_strtolower($p['v']);
            }
            $out[$i] = $p;
        }
        if ($P !== null && $hasUtm && $src === null) {
            array_unshift($out, ['k' => 'utm_source', 'v' => $P['source']]);
        }
        if ($P !== null && $hasUtm && $med === null) {
            $at = 0;
            foreach ($out as $i => $p) {
                if ($p['k'] === 'utm_source') {
                    $at = $i + 1;
                    break;
                }
            }
            array_splice($out, $at, 0, [['k' => 'utm_medium', 'v' => $P['medium']]]);
        }
        if ($paidFix) {
            foreach ($out as $i => $p) {
                if ($p['k'] === 'utm_medium') {
                    $out[$i]['v'] = $P['medium'];
                    break;
                }
            }
        }
        if ($P !== null && !$hasUtm && $kind !== 'template' && in_array($chosen, ['meta', 'tiktok'], true)) {
            foreach (self::standard((string) $chosen) as [$k, $v]) {
                $out[] = ['k' => $k, 'v' => $v];
            }
        }
        $fixedPath = $fixMacro !== [] ? strtr($path, $fixMacro) : $path;
        $qs = implode(
            '&',
            array_map(static fn (array $p): string => ($p['noeq'] ?? false) ? $p['k'] : $p['k'] . '=' . $p['v'], $out)
        );
        $fixed = $kind === 'params'
            ? $qs
            : $base . $fixedPath . ($qs !== '' ? '?' . $qs : '') . ($fragment !== '' ? '#' . $fragment : '');
        $anyFix = false;
        foreach ($issues as $issue) {
            if ($issue['fix'] !== null) {
                $anyFix = true;
                break;
            }
        }

        foreach ($issues as $i => $issue) {
            // dup and dupsame say how many times in their own words.
            if ($issue['count'] > 1 && $issue['code'] !== 'dup' && $issue['code'] !== 'dupsame') {
                $issues[$i]['text'] .= sprintf(' Found %d times in this link.', $issue['count']);
            }
        }
        $issues = self::sortIssues($issues);
        $status = self::statusOf($issues);
        $issues = self::capIssues($issues);

        // The fixed link is handed back to be pasted, so it is offered only
        // when a check of it no longer breaks: a foreign macro with no
        // equivalent is advice, and leaves a link that still breaks. Nor is
        // it offered when macros past the first MAX_MACROS went unchecked.
        $fixedLink = $anyFix && $fixed !== $raw && $macrosChecked ? $fixed : null;
        if ($fixedLink !== null && !self::$rechecking) {
            self::$rechecking = true;
            try {
                // As this check was asked: an inferred platform passed as the
                // caller's choice turns its warnings into breaks.
                $again = self::check($fixedLink, $platform);
            } finally {
                self::$rechecking = false;
            }
            if ($again['status'] === 'break') {
                $fixedLink = null;
            }
        }

        // The first MAX_PARAMS parameters, and the ones read across links or
        // against the trackers wherever they are.
        $params = [];
        foreach ($keep as $i => $p) {
            if ($i < self::MAX_PARAMS
                || in_array(strtolower(self::parameterIdentity($p['k'])), self::PARAMS_ALWAYS_LISTED, true)
            ) {
                $params[] = ['key' => $p['k'], 'value' => self::decode($p['v'])];
            }
        }

        return [
            'link' => $raw,
            'kind' => $kind,
            'host' => $host,
            'platform' => $chosen,
            'platform_from' => $from,
            'status' => $status,
            'issues' => $issues,
            'fixed' => $fixedLink,
            'params' => $params,
            'params_total' => count($keep),
            'macros' => $macros,
            'macros_total' => $macrosTotal,
            'channel' => $channel,
            '_utm' => $utm,
        ];
    }

    /**
     * The standard parameter set for a platform, by ids (they survive a
     * rename).
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function standard(string $platform): array
    {
        $P = self::PLATFORMS[$platform] ?? throw new \InvalidArgumentException('Unknown platform: ' . $platform);

        return match ($platform) {
            'google' => [
                ['utm_source', $P['source']], ['utm_medium', $P['medium']], ['utm_campaign', '{campaignid}'],
                ['utm_content', '{creative}'], ['utm_term', '{keyword}'], ['utm_id', '{campaignid}'],
            ],
            'microsoft' => [
                ['utm_source', $P['source']], ['utm_medium', $P['medium']], ['utm_campaign', '{CampaignId}'],
                ['utm_content', '{AdId}'], ['utm_term', '{keyword}'],
            ],
            'meta' => [
                ['utm_source', $P['source']], ['utm_medium', $P['medium']], ['utm_campaign', '{{campaign.id}}'],
                ['utm_content', '{{ad.id}}'], ['utm_term', '{{adset.id}}'],
            ],
            'tiktok' => [
                ['utm_source', $P['source']], ['utm_medium', $P['medium']], ['utm_campaign', '__CAMPAIGN_ID__'],
                ['utm_content', '__CID__'], ['utm_term', '__AID__'],
            ],
            default => [
                ['utm_source', $P['source']], ['utm_medium', $P['medium']], ['utm_campaign', '{{CAMPAIGN_ID}}'],
                ['utm_content', '{{CREATIVE_ID}}'], ['utm_term', '{{CAMPAIGN_GROUP_ID}}'],
            ],
        };
    }

    /** Google Analytics 4's default channel for a source and medium, or null with neither. */
    public static function channel(?string $source, ?string $medium): ?string
    {
        $s = mb_strtolower(self::trim((string) $source));
        $m = mb_strtolower(self::trim((string) $medium));
        if ($s === '' && $m === '') {
            return null;
        }
        $paid = preg_match(self::PAID, $m) === 1;
        if (self::inList($s, self::SEARCH) && $paid) {
            return 'Paid Search';
        }
        if (self::inList($s, self::SOCIAL) && $paid) {
            return 'Paid Social';
        }
        if (self::inList($s, self::VIDEO) && $paid) {
            return 'Paid Video';
        }
        if (in_array($m, ['display', 'banner', 'expandable', 'interstitial', 'cpm'], true)) {
            return 'Display';
        }
        if ($paid) {
            return 'Paid Other';
        }
        $socialMedium = ['social', 'social-network', 'social-media', 'sm', 'social network', 'social media'];
        if (self::inList($s, self::SOCIAL) || in_array($m, $socialMedium, true)) {
            return 'Organic Social';
        }
        if (self::inList($s, self::VIDEO) || str_contains($m, 'video')) {
            return 'Organic Video';
        }
        if ($m === 'organic' || self::inList($s, self::SEARCH)) {
            return 'Organic Search';
        }
        $email = '/^(email|e-mail|e_mail|e mail)$/';
        if (preg_match($email, $s) === 1 || preg_match($email, $m) === 1) {
            return 'Email';
        }
        if ($m === 'affiliate') {
            return 'Affiliates';    // GA4's own name for this default channel group
        }
        if (in_array($m, ['referral', 'app', 'link'], true)) {
            return 'Referral';
        }
        if ($m === 'sms' || $s === 'sms') {
            return 'SMS';
        }

        return 'Unassigned';
    }

    /**
     * What a macro is: the platforms that fill it as written, the platforms
     * that would fill it in other capitals (with their spelling), and its role.
     *
     * @return array{platforms: list<string>, wrong: array<string, string>, role: ?string}
     */
    public static function whatMacro(string $token): array
    {
        $hit = [];
        $wrong = [];
        $role = null;
        foreach (self::MACROS as $platform => $table) {
            foreach ($table['list'] as $entry) {
                $macro = $entry[0];
                $entryRole = $entry[1] ?? null;
                if ($token === $macro || ($table['ci'] && strtolower($token) === strtolower($macro))) {
                    $hit[] = $platform;
                    $role ??= $entryRole;
                    break;
                }
                if (!$table['ci'] && strtolower($token) === strtolower($macro)) {
                    $wrong[$platform] = $macro;
                    $role ??= $entryRole;
                }
            }
            if (!in_array($platform, $hit, true)) {
                foreach ($table['re'] ?? [] as $re) {
                    if (preg_match($re, $token) === 1) {
                        $hit[] = $platform;
                        break;
                    }
                }
            }
        }

        return ['platforms' => $hit, 'wrong' => $wrong, 'role' => $role];
    }

    public static function macroFor(string $platform, ?string $role): ?string
    {
        if ($role === null || !isset(self::MACROS[$platform])) {
            return null;
        }
        foreach (self::MACROS[$platform]['list'] as $entry) {
            if (($entry[1] ?? null) === $role) {
                return $entry[0];
            }
        }

        return null;
    }

    /** The tracker reads its decoded key, while the displayed key retains its spelling. */
    private static function parameterIdentity(string $key): string
    {
        $decoded = str_contains($key, '%') ? self::decode($key) : $key;

        return strtolower($decoded) === 't202id' ? $decoded : strtolower($key);
    }

    public static function isMacro(string $value): bool
    {
        return preg_match('/\{[^{}]*\}|__[A-Za-z_]+__/', $value) === 1;
    }

    /**
     * A value as it reads: `+` as a space and %-escapes decoded, or the value
     * as written when it does not decode to text.
     */
    public static function decode(string $value): string
    {
        if (preg_match('/%(?![0-9a-fA-F]{2})/', $value) === 1) {
            return $value;
        }
        $decoded = rawurldecode(str_replace('+', ' ', $value));

        return mb_check_encoding($decoded, 'UTF-8') ? $decoded : $value;
    }

    /**
     * @param list<array{severity: string, code: string, text: string, fix: ?string, count: int}> $issues
     * @return list<array{severity: string, code: string, text: string, fix: ?string, count: int}>
     */
    public static function sortIssues(array $issues): array
    {
        usort(
            $issues,
            static fn (array $a, array $b): int
                => self::SEVERITY_RANK[$a['severity']] <=> self::SEVERITY_RANK[$b['severity']]
        );

        return $issues;
    }

    /**
     * At most MAX_ISSUES issues, worst first: past that the last is a `more`
     * issue counting the ones not listed. An earlier `more` is folded in, so
     * issues added after the lint (TrackerLinkCheck's) keep the bound.
     *
     * @param list<array{severity: string, code: string, text: string, fix: ?string, count: int}> $issues
     * @return list<array{severity: string, code: string, text: string, fix: ?string, count: int}>
     */
    public static function capIssues(array $issues): array
    {
        $notListed = 0;
        $listed = [];
        foreach ($issues as $issue) {
            if ($issue['code'] === 'more') {
                $notListed += $issue['count'];
            } else {
                $listed[] = $issue;
            }
        }
        $listed = self::sortIssues($listed);
        $room = $notListed > 0 ? self::MAX_ISSUES - 1 : self::MAX_ISSUES;
        if (count($listed) > $room) {
            // Sorted first, so the issues cut are never worse than the ones listed.
            $notListed += count($listed) - (self::MAX_ISSUES - 1);
            $listed = array_slice($listed, 0, self::MAX_ISSUES - 1);
        }
        if ($notListed > 0) {
            $listed[] = [
                'severity' => 'info',
                'code' => 'more',
                'text' => sprintf(
                    '%d more problems in this link are not listed. Fix the ones above and check it again.',
                    $notListed
                ),
                'fix' => null,
                'count' => $notListed,
            ];
        }

        return $listed;
    }

    /** @param list<array{severity: string, code: string, text: string, fix: ?string, count: int}> $issues */
    public static function statusOf(array $issues): string
    {
        $status = 'ok';
        foreach ($issues as $issue) {
            if ($issue['severity'] === 'break') {
                return 'break';
            }
            if ($issue['severity'] === 'warn') {
                $status = 'warn';
            }
        }

        return $status;
    }

    /** @return array<string, mixed> */
    private static function notALink(string $raw, string $code, string $text): array
    {
        return [
            'link' => $raw, 'kind' => 'bad', 'host' => '', 'platform' => null, 'platform_from' => null,
            'status' => 'break',
            'issues' => [['severity' => 'break', 'code' => $code, 'text' => $text, 'fix' => null, 'count' => 1]],
            'fixed' => null, 'params' => [], 'params_total' => 0, 'macros' => [], 'macros_total' => 0,
            'channel' => null, '_utm' => [],
        ];
    }

    /**
     * A key or value as an issue's text quotes it: up to QUOTE_CHARS
     * characters, then "…", so a long value does not make every issue
     * naming it as long.
     */
    public static function quote(string $value): string
    {
        return mb_strlen($value) > self::QUOTE_CHARS ? mb_substr($value, 0, self::QUOTE_CHARS - 1) . '…' : $value;
    }

    /** Whether Prosper202's click path reads a parameter of this (lowercase) name. */
    private static function readByTracker(string $name): bool
    {
        return in_array($name, self::TRACKER_PARAMS, true) || str_starts_with($name, 'utm_')
            || isset(self::CLICK_IDS[$name]);
    }

    /** @param list<string> $list */
    private static function inList(string $s, array $list): bool
    {
        if (in_array($s, $list, true)) {
            return true;
        }
        foreach ($list as $x) {
            if ($s === $x . '.com' || str_ends_with($s, '.' . $x . '.com')) {
                return true;
            }
        }

        return false;
    }

    /** encodeURIComponent: rawurlencode leaves ~ alone too, and encodes !*'() which it does not. */
    private static function encodeComponent(string $value): string
    {
        return strtr(rawurlencode($value), ['%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')']);
    }

    /** Trims Unicode white space as well as ASCII, as a browser's trim() does. */
    private static function trim(string $value): string
    {
        $space = '[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+';

        return (string) preg_replace('/^' . $space . '|' . $space . '$/u', '', $value);
    }
}
