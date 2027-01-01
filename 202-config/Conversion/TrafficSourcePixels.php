<?php

declare(strict_types=1);

namespace Prosper202\Conversion;

use Prosper202\Click\AdClickIdColumns;
use Prosper202\Click\FirstVisit;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationEventId;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\MinorUnits;
use Prosper202\Destinations\OpenAiAdsDestination;
use Prosper202\Destinations\OpenAiStrategy\StrategySettings;
use Prosper202\Notifications\PostbackResult;
use Prosper202\Notifications\PostbackSender;

/**
 * Telling a click's traffic source about a conversion: the one sender for
 * every 202_ppc_account_pixels pixel, and the token replacement it (and the
 * tracker's own URLs) use.
 *
 * It was two global functions — replaceTokens() in connect2.php and
 * p202FireTrafficSourcePixels() in static-endpoint-helpers.php — and both
 * still exist and delegate here, so every legacy caller is unchanged. It is
 * a class so that paths which never load connect2.php (the REST API's
 * POST /events, the goal engine's traffic-source notifier) send exactly
 * what gpb.php sends, rather than a second copy of the rules that could
 * drift from it.
 *
 * Pixel types, as the setup page defines them:
 *   1 image, 2 iframe, 3 script — markup for a browser, returned;
 *   4 server-to-server postback — fetched here, one GET per URL;
 *   5 raw code — returned with its tokens replaced;
 *   6 Bot202 Facebook Pixel Assistant — a Meta Pixel ID (FacebookPixelId):
 *     a Purchase event image for a browser, returned only for a visitor
 *     who may be tracked (visitorMayBeTracked()).
 *   7 ChatGPT Ads Pixel — an OpenAI pixel id (OpenAiPixelId): the pixel's
 *     conversion image for a browser (chatGptAdsEvent()), on the same terms
 *     as type 6.
 *
 * None of them, for a conversion whose visitor refused consent
 * (AdPlatformConsent): the rule the destinations follow.
 */
final class TrafficSourcePixels
{
    public const POSTBACK_USER_AGENT = PostbackSender::USER_AGENT;

    /**
     * The token holding the event id a browser pixel sends (Meta's `eid`):
     * for a conversion its DestinationEventId (withConversionEventId()), the name
     * the destinations send it under, so a platform given both counts it
     * once; for a goal outcome, its own key. Not a [[token]] in any URL.
     */
    public const EVENT_ID = 'p202_event_id';

    /** The conversion's campaign, which picks a ChatGPT Ads event's type (withConversionEventId()). */
    public const EVENT_CAMPAIGN = 'p202_event_campaign';

    /** The ledger conversion's time, used to apply the same strategy as the delivery queue. */
    private const EVENT_CONVERSION_TIME = 'p202_event_conversion_time';

    /** The ledger conversion, whose recorded queue decision a ChatGPT Ads event follows. */
    private const EVENT_CONVERSION = 'p202_event_conversion';

    /**
     * Every token replaceTokens() fills, in the order it fills them, as
     * [token key, pattern names]. `referer` also fills [[referrer]], and
     * `transactionid` also fills [[t202txid]]. The goal tokens (plan §5.5)
     * name the goal a notification is for and what it is worth there.
     */
    private const TOKENS = [
        'c1' => ['c1'], 'c2' => ['c2'], 'c3' => ['c3'], 'c4' => ['c4'],
        't202pubid' => ['t202pubid'], 'gclid' => ['gclid'], 'gbraid' => ['gbraid'], 'wbraid' => ['wbraid'],
        'ttclid' => ['ttclid'], 'msclkid' => ['msclkid'], 'fbclid' => ['fbclid'], 'oppref' => ['oppref'],
        'utm_source' => ['utm_source'], 'utm_medium' => ['utm_medium'], 'utm_campaign' => ['utm_campaign'],
        'utm_term' => ['utm_term'], 'utm_content' => ['utm_content'],
        'subid' => ['subid'], 't202ref' => ['t202ref'], 't202kw' => ['t202kw'], 'payout' => ['payout'], 'random' => ['random'],
        'cpc' => ['cpc'], 'cpc2' => ['cpc2'], 'cpa' => ['cpa'], 'timestamp' => ['timestamp'],
        'country' => ['country'], 'country_code' => ['country_code'], 'region' => ['region'], 'city' => ['city'],
        'referer' => ['referer', 'referrer'], 'sourceid' => ['sourceid'],
        'transactionid' => ['transactionid', 't202txid'],
        'p202_goal' => ['p202_goal'], 'p202_goal_id' => ['p202_goal_id'], 'p202_goal_value' => ['p202_goal_value'],
        // The Android install token (plan §5.1): computed by the caller from
        // the raw click id (connect2.php's replaceTokens(), which knows the
        // key); here only placed, like any other token.
        'p202_install_token' => ['p202_install_token'],
    ];

    private function __construct()
    {
    }

    /**
     * Replace `[[token]]` placeholders (case-insensitive) with URL-encoded
     * values. A token that is not set is left in place, unless $fillBlanks,
     * which empties every known placeholder the tokens do not set.
     *
     * @param array<string, scalar|null> $tokens
     */
    public static function replaceTokens(mixed $url, array $tokens = [], int|bool $fillBlanks = 0): string
    {
        $encoded = array_map(self::encode(...), $tokens);
        $url = (string) $url;
        foreach (self::TOKENS as $key => $names) {
            if (!isset($encoded[$key]) && !$fillBlanks) {
                continue;
            }
            $value = (string) ($encoded[$key] ?? '');
            foreach ($names as $name) {
                // preg_quote: token names are fixed here, but a replacement
                // string is taken literally only through a callback — "$1"
                // in a value must not become a back-reference.
                $url = (string) preg_replace_callback(self::pattern([$name]), static fn (): string => $value, $url);
            }
        }

        return $url;
    }

    /**
     * The token spellings replaceTokens() would find in $url, lower-case
     * (`referrer` and `referer` apart).
     *
     * @return list<string>
     */
    public static function tokensNamedIn(string $url): array
    {
        $found = [];
        foreach (self::TOKENS as $names) {
            foreach ($names as $name) {
                if (preg_match(self::pattern([$name]), $url) === 1) {
                    $found[] = $name;
                }
            }
        }

        return $found;
    }

    /**
     * $url less each placeholder of $names (spellings tokensNamedIn()
     * answers), found as replaceTokens() finds them, in one pass: what is
     * left is text no listed token accounts for.
     *
     * @param list<string> $names
     */
    public static function withoutTokens(string $url, array $names): string
    {
        $names = array_values(array_intersect(self::tokenSpellings(), $names));
        if ($names === []) {
            return $url;
        }
        $rest = preg_replace(self::pattern($names), '', $url);
        if (!is_string($rest)) {
            throw new \RuntimeException('Reading a URL for its tokens failed: ' . preg_last_error_msg());
        }

        return $rest;
    }

    /**
     * Every spelling replaceTokens() knows a token by.
     *
     * @return list<string>
     */
    public static function tokenSpellings(): array
    {
        return array_merge(...array_values(self::TOKENS));
    }

    /**
     * The one pattern a placeholder is found by.
     *
     * @param non-empty-list<string> $names
     */
    private static function pattern(array $names): string
    {
        return '/\[\[(?:' . implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), $names)) . ')\]\]/i';
    }

    /** rawurlencode() that leaves "@" readable, as the tracker always has. */
    public static function encode(mixed $token): ?string
    {
        if ($token === null) {
            return null;
        }

        return str_replace('%40', '@', rawurlencode((string) $token));
    }

    /**
     * Fire every pixel the traffic source (a 202_ppc_accounts row) has.
     *
     * $tokens are replaceTokens() tokens. The caller fills `transactionid`
     * with the conversion's transaction id, or its dedupe key when the
     * network sent none, so a network receiving several conversions for one
     * click can tell them apart.
     *
     * With $browser false (no browser on the other end: an API call, a
     * server-to-server intake) the markup types are counted in
     * `browser_skipped` and not rendered; only type 4 is sent. With $server
     * false the type-4 postbacks are not sent here but counted in
     * `server_skipped`: the goal engine queues them in the notification
     * outbox, which the worker sends with retries.
     *
     * $visitorMayBeTracked answers, when a type-6 pixel is met, whether the
     * click's visitor may be sent a Meta Purchase (visitorMayBeTracked()).
     * Without it the Purchase is held back; types 1-5 do not ask.
     *
     * $consent is the conversion's (AdPlatformConsent::ofConversion()). One
     * that does not allow it, or none given, fires no pixel of any type:
     * `withheld` says why, and `types` still lists what the account has.
     *
     * @param array<string, scalar|null> $tokens
     * @param (callable(string): (bool|PostbackResult))|null $fetch Performs a
     *        type-4 GET and says whether it succeeded (a 2xx or 3xx status);
     *        defaults to PostbackSender, which refuses an address it does not
     *        call. Injected by tests.
     * @param (\Closure(): bool)|null $visitorMayBeTracked
     * @return array{markup: string, types: list<int>, server_calls: int, server_failures: int, browser_skipped: int, server_skipped: int, withheld: string|null}
     */
    public static function fire(
        Connection $conn,
        int $ppcAccountId,
        array $tokens,
        ?callable $fetch = null,
        bool $browser = true,
        bool $server = true,
        ?\Closure $visitorMayBeTracked = null,
        ?AdPlatformConsent $consent = null,
    ): array {
        $out = ['markup' => '', 'types' => [], 'server_calls' => 0, 'server_failures' => 0, 'browser_skipped' => 0, 'server_skipped' => 0, 'withheld' => null];
        if ($ppcAccountId <= 0) {
            return $out;
        }

        $stmt = $conn->prepareRead(
            'SELECT pixel_id, pixel_code, pixel_type_id
             FROM 202_ppc_account_pixels WHERE ppc_account_id = ? ORDER BY pixel_id'
        );
        $conn->bind($stmt, 'i', [$ppcAccountId]);
        $pixels = $conn->fetchAll($stmt);
        $consent ??= AdPlatformConsent::unread('the caller did not say');
        if (!$consent->allows()) {
            $out['types'] = array_values(array_unique(array_map(static fn (array $p): int => (int) $p['pixel_type_id'], $pixels)));
            $out['withheld'] = $pixels !== [] ? $consent->reason() : null;

            return $out;
        }

        // The one server-to-server sender, shared with the notification
        // outbox's worker (PR 5): it answers whether the network heard us
        // (a status, not a body — an empty 200 and a failure both read as
        // ''), and refuses anything but http(s) to a public address,
        // redirects included.
        $fetch ??= (new PostbackSender())->send(...);
        $currency = null;
        $mayTrack = null;

        foreach ($pixels as $pixel) {
            $type = (int) $pixel['pixel_type_id'];
            $code = (string) $pixel['pixel_code'];
            $out['types'][] = $type;

            if ($type === 5) {
                if ($browser) {
                    $out['markup'] .= self::replaceTokens($code, $tokens) . "\n";
                } else {
                    $out['browser_skipped']++;
                }
                continue;
            }
            if ($type === FacebookPixelId::PIXEL_TYPE) {
                if (!$browser) {
                    $out['browser_skipped']++;
                    continue;
                }
                // Held back as the landing page's Meta Pixel events are.
                $mayTrack ??= $visitorMayBeTracked !== null && $visitorMayBeTracked() === true;
                if (!$mayTrack) {
                    continue;
                }
                $currency ??= self::payoutCurrency($conn, $ppcAccountId, $tokens);
                $markup = self::facebookPurchase($code, $tokens, $currency);
                if ($markup === null) {
                    error_log('traffic source pixel ' . (int) ($pixel['pixel_id'] ?? 0) . ' of ppc account ' . $ppcAccountId
                        . ' is a Bot202 Facebook Pixel Assistant pixel without a Meta Pixel ID; not fired');
                    continue;
                }
                $out['markup'] .= $markup;
                continue;
            }
            if ($type === OpenAiPixelId::PIXEL_TYPE) {
                if (!$browser) {
                    $out['browser_skipped']++;
                    continue;
                }
                // Held back as the landing page's pixel is.
                $mayTrack ??= $visitorMayBeTracked !== null && $visitorMayBeTracked() === true;
                if (!$mayTrack) {
                    continue;
                }
                $currency ??= self::payoutCurrency($conn, $ppcAccountId, $tokens);
                try {
                    $markup = self::chatGptAdsEvent($conn, $ppcAccountId, $code, $tokens, $currency);
                } catch (\Throwable $e) {
                    if ($conn->inTransaction() && Connection::isRetryableLockError($e)) {
                        throw $e;
                    }
                    // Under a guessed event type OpenAI would count the conversion twice.
                    error_log('traffic source pixel ' . (int) ($pixel['pixel_id'] ?? 0) . ' of ppc account ' . $ppcAccountId
                        . ': the ChatGPT Ads destinations could not be read; its event is not fired: ' . $e->getMessage());
                    continue;
                }
                $out['markup'] .= $markup ?? '';
                continue;
            }

            foreach (explode(' ', $code) as $url) {
                if ($url === '') {
                    continue;
                }
                $url = self::replaceTokens($url, $tokens);
                if ($type !== 4 && !$browser) {
                    $out['browser_skipped']++;
                    continue;
                }
                $attr = htmlspecialchars($url, ENT_QUOTES);
                switch ($type) {
                    case 1:
                        $out['markup'] .= "<img src='{$attr}' height='0' width='0' style='display:none' />\n";
                        break;
                    case 2:
                        $out['markup'] .= "<iframe src='{$attr}' height='0' width='0'></iframe>\n";
                        break;
                    case 3:
                        $out['markup'] .= "<script async src='{$attr}'></script>\n";
                        break;
                    case 4:
                        if (!$server) {
                            // Queued by the caller in the notification
                            // outbox instead (a goal outcome, plan §5.10).
                            $out['server_skipped']++;
                            break;
                        }
                        $out['server_calls']++;
                        $result = PostbackResult::of($fetch($url));
                        if (!$result->isDelivered()) {
                            $out['server_failures']++;
                            // The host only: a postback's path and query can carry the network's key.
                            error_log('traffic source postback ' . ($result->isRefused() ? 'refused' : 'failed')
                                . ' for pixel ' . (int) ($pixel['pixel_id'] ?? 0) . ' of ppc account ' . $ppcAccountId
                                . ' (' . PostbackSender::origin($url) . '): ' . $result->reason);
                        }
                        break;
                }
            }
        }
        $out['types'] = array_values(array_unique($out['types']));

        return $out;
    }

    /**
     * A Meta Pixel Purchase event as the image the Pixel's own <noscript>
     * code loads: the conversion's payout as its value, in the account's
     * currency, and EVENT_ID as the event id, so Meta counts a repeat of one
     * conversion, and the same conversion from a server destination, once.
     * Null for a code that holds no Pixel ID.
     *
     * @param array<string, scalar|null> $tokens
     */
    public static function facebookPurchase(string $code, array $tokens, string $currency): ?string
    {
        $pixelId = FacebookPixelId::fromCode($code);
        if ($pixelId === null) {
            return null;
        }
        $query = ['id' => $pixelId, 'ev' => 'Purchase', 'noscript' => '1'];
        $payout = $tokens['payout'] ?? null;
        if (is_numeric($payout) && preg_match('/^[A-Z]{3}$/D', $currency) === 1) {
            $query['cd[value]'] = number_format((float) $payout, 2, '.', '');
            $query['cd[currency]'] = $currency;
        }
        $eventId = (string) ($tokens[self::EVENT_ID] ?? '');
        if ($eventId !== '') {
            $query['eid'] = $eventId;
        }
        return self::eventImage('https://www.facebook.com/tr?', $query);
    }

    /**
     * The ChatGPT Ads pixel's conversion event as its image tag: EVENT_ID as
     * the event id, so OpenAI counts it and the same conversion from a
     * ChatGPT Ads destination once, under the event type that destination
     * sends the conversion's campaign as (OpenAiAdsDestination::eventType():
     * the account's enabled destination for the pixel that takes the
     * campaign, else order_created), with the click's oppref and the payout
     * in minor units. When that destination's optimization strategy applies,
     * the server queue alone reports the sale, and so does a sale the queue
     * has already decided under a strategy for this pixel (sent, withheld or
     * handed off), even after the strategy is switched off or the
     * destination disabled or deleted. Null in those cases, without a
     * pixel id, or without an event id to deduplicate the sale. A destination
     * that cannot be read throws: under a guessed type the event would be
     * counted twice too.
     *
     * @param array<string, scalar|null> $tokens
     */
    public static function chatGptAdsEvent(Connection $conn, int $ppcAccountId, string $code, array $tokens, string $currency): ?string
    {
        $pixelId = OpenAiPixelId::fromCode($code);
        $eventId = (string) ($tokens[self::EVENT_ID] ?? '');
        if ($pixelId === null || $eventId === '') {
            return null;
        }
        $convId = $tokens[self::EVENT_CONVERSION] ?? null;
        if (is_int($convId) && $convId > 0 && DestinationQueue::openAiStrategyDecided($conn, $ppcAccountId, $convId, $pixelId)) {
            return null;
        }
        $campaignId = is_numeric($tokens[self::EVENT_CAMPAIGN] ?? null) ? (int) $tokens[self::EVENT_CAMPAIGN] : 0;
        $oppref = is_string($tokens['oppref'] ?? null) ? trim($tokens['oppref']) : '';
        $convTime = $tokens[self::EVENT_CONVERSION_TIME] ?? null;
        $settings = self::chatGptAdsDestination($conn, $ppcAccountId, $oppref, $pixelId, $campaignId, is_int($convTime) ? $convTime : null);
        if ($settings === null) {
            return null;
        }
        $event = OpenAiAdsDestination::pixelEvent($settings, $campaignId, null);
        if ($event === null) {
            return null;
        }
        $type = $event['type'];
        $query = ['pid' => $pixelId, 'event' => $type, 'event_id' => $eventId];
        if ($type === 'custom') {
            $query['custom_event_name'] = (string) ($event['custom_event_name'] ?? '');
        }
        if ($oppref !== '') {
            $query['oppref'] = $oppref;
        }
        $query['data[type]'] = OpenAiAdsDestination::EVENT_TYPES[$type];
        $payout = $tokens['payout'] ?? null;
        if (is_numeric($payout) && preg_match('/^[A-Z]{3}$/D', $currency) === 1) {
            try {
                $units = MinorUnits::of((string) $payout, $currency);
            } catch (\Prosper202\Destinations\DestinationInputException) {
                // A currency without a known minor unit, or a payout below zero: the event goes without an amount.
                $units = 0;
            }
            if ($units > 0) {
                $query['data[amount]'] = (string) $units;
                $query['data[currency]'] = $currency;
            }
        }
        return self::eventImage('https://bzr.openai.com/v1/sdk/events?', $query);
    }

    /**
     * An ad platform's conversion event as a hidden image tag.
     *
     * @param array<string, string> $query
     */
    private static function eventImage(string $endpoint, array $query): string
    {
        $src = htmlspecialchars($endpoint . http_build_query($query, '', '&', PHP_QUERY_RFC3986), ENT_QUOTES);

        return "<img src='{$src}' height='1' width='1' style='display:none' alt='' />\n";
    }

    /**
     * The settings whose event type the browser's image for $pixelId and
     * $campaignId carries: the source's account's first enabled ChatGPT Ads
     * destination for them whose scope takes this click, else the first of
     * them at all; [] when there is none. Null when a destination whose scope
     * takes the click has its strategy in force at $convTime: that sale is
     * the queue's alone to report, whichever destination comes first. A row
     * whose settings are not JSON is skipped, logged.
     *
     * @return array<string, mixed>|null
     */
    private static function chatGptAdsDestination(Connection $conn, int $ppcAccountId, string $oppref, string $pixelId, int $campaignId, ?int $convTime): ?array
    {
        // Strategy changes must be visible before the browser can emit an event.
        $stmt = $conn->prepareWrite(
            'SELECT d.destination_id, d.settings
               FROM `' . \Prosper202\Database\Schema\TableRegistry::DESTINATIONS . '` AS d
               JOIN 202_ppc_accounts AS a ON a.user_id = d.user_id AND a.ppc_account_id = ?
              WHERE d.type = ? AND d.enabled = 1 AND d.deleted_at IS NULL
              ORDER BY d.destination_id'
        );
        $conn->bind($stmt, 'is', [$ppcAccountId, OpenAiAdsDestination::TYPE]);
        $first = null;
        $firstInScope = null;
        foreach ($conn->fetchAll($stmt) as $row) {
            $settings = json_decode((string) ($row['settings'] ?? ''), true);
            if (!is_array($settings)) {
                error_log('traffic source pixels: destination ' . (int) ($row['destination_id'] ?? 0) . '\'s settings cannot be read; skipped for a ChatGPT Ads event');
                continue;
            }
            $campaigns = DestinationStore::storedCampaigns((string) $row['settings']);
            if (($settings['pixel_id'] ?? null) !== $pixelId || $campaigns === null) {
                continue;
            }
            if ($campaigns !== [] && !in_array($campaignId, $campaigns, true)) {
                continue;
            }
            $first ??= $settings;
            if (OpenAiAdsDestination::scopeRefusal($settings, $ppcAccountId, $oppref) !== null) {
                continue;
            }
            if ($convTime !== null && StrategySettings::inForce($settings, $convTime) !== null) {
                return null;
            }
            $firstInScope ??= $settings;
        }

        return $firstInScope ?? $first ?? [];
    }

    /**
     * $tokens with EVENT_ID set to conversion $convId's DestinationEventId.
     * When the ledger cannot be read the pixels go without one, logged: the
     * conversion is recorded and its visitor is not kept waiting.
     *
     * @param array<string, scalar|null> $tokens
     * @return array<string, scalar|null>
     */
    public static function withConversionEventId(Connection $conn, array $tokens, int $userId, int $clickId, int $convId, ?string $transactionId): array
    {
        try {
            $tokens[self::EVENT_ID] = DestinationEventId::of($conn, $userId, $clickId, $convId, $transactionId);
            $tokens[self::EVENT_CONVERSION] = $convId;
            $conversion = $conn->prepareWrite('SELECT campaign_id, conv_time FROM 202_conversion_logs WHERE conv_id = ? AND user_id = ? LIMIT 1');
            $conn->bind($conversion, 'ii', [$convId, $userId]);
            $row = $conn->fetchOne($conversion);
            if ($row !== null) {
                $tokens[self::EVENT_CAMPAIGN] = (int) $row['campaign_id'];
                $tokens[self::EVENT_CONVERSION_TIME] = (int) $row['conv_time'];
            }
        } catch (\Throwable $e) {
            // Inside a transaction a lock error ended it, and its owner must hear (CLAUDE.md #34); after one, the visitor goes on.
            if ($conn->inTransaction() && Connection::isRetryableLockError($e)) {
                throw $e;
            }
            unset($tokens[self::EVENT_ID], $tokens[self::EVENT_CAMPAIGN], $tokens[self::EVENT_CONVERSION_TIME], $tokens[self::EVENT_CONVERSION]);
            error_log('traffic source pixels: conversion ' . $convId . '\'s event id could not be read; its pixels go without one: ' . $e->getMessage());
        }

        return $tokens;
    }

    /**
     * Whether the click's visitor may be sent a Meta Pixel Purchase: the
     * check the landing page's events pass (FacebookPixelAssistantScript::
     * mayTrack()): the privacy setting in force tracks them in full, the
     * request did not refuse consent (p202_consent) and the click's campaign
     * has identity capture on. The setting is the campaign of the click's
     * own account, as ClickIdentity::attachToStoredClick() reads it; a click
     * that cannot be read is held back, logged.
     *
     * @param array<string, mixed> $get
     */
    public static function visitorMayBeTracked(Connection $conn, int $clickId, bool $trackingEnabled, array $get): bool
    {
        if (!$trackingEnabled || $clickId <= 0) {
            return false;
        }
        try {
            $stmt = $conn->prepareRead(
                'SELECT ac.identity_signals
                 FROM ' . \Prosper202\Click\LatestVisit::of('?') . ' AS c
                 LEFT JOIN 202_aff_campaigns AS ac ON ac.aff_campaign_id = c.aff_campaign_id AND ac.user_id = c.user_id'
            );
            $conn->bind($stmt, 'i', [$clickId]);
            $row = $conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            error_log('traffic source pixels: could not read click ' . $clickId . '\'s campaign; Meta Purchase held back: ' . $e->getMessage());

            return false;
        }
        if ($row === null) {
            return false;
        }

        return \Prosper202\Click\FacebookPixelAssistantScript::mayTrack(true, $get, $row['identity_signals'] ?? null);
    }

    /**
     * The currency an event states its payout in: the one the conversion's
     * row recorded (`row_currency`), or '' when that row recorded none, and
     * the event then carries no value, as a destination sends none. The
     * account's only for a caller that names no row.
     *
     * @param array<string, scalar|null> $tokens
     */
    private static function payoutCurrency(Connection $conn, int $ppcAccountId, array $tokens): string
    {
        return array_key_exists('row_currency', $tokens)
            ? RowCurrency::read($tokens['row_currency'])
            : self::accountCurrency($conn, $ppcAccountId);
    }

    /** The account's owner's currency (202_users_pref); '' when unknown or unreadable. */
    private static function accountCurrency(Connection $conn, int $ppcAccountId): string
    {
        try {
            $stmt = $conn->prepareRead(
                'SELECT up.user_account_currency FROM 202_ppc_accounts AS a
                 LEFT JOIN 202_users_pref AS up ON up.user_id = a.user_id
                 WHERE a.ppc_account_id = ?'
            );
            $conn->bind($stmt, 'i', [$ppcAccountId]);
            $row = $conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            // The conversion is recorded; its Purchase is still sent, without a value.
            error_log('traffic source pixels: the currency of ppc account ' . $ppcAccountId . ' could not be read: ' . $e->getMessage());

            return '';
        }

        // No such account or preferences row is no known currency: '' sends no value.
        return is_string($row['user_account_currency'] ?? null) ? $row['user_account_currency'] : '';
    }

    /**
     * The click-level tokens gpb.php and upx.php send (subid, the c1-c4
     * values, keyword, click ids, UTM values, CPC, referrer), plus the
     * click's traffic source. The source and the CPC are the click's first
     * visit's (FirstVisit): a re-click keeps the source the visitor came
     * from. A traffic source account of another account is no source (0).
     * Null when the click is not this user's.
     *
     * $inTransaction reads through the write connection: the notification
     * outbox resolves a postback inside the transaction that records the
     * conversion it announces.
     *
     * @return array{ppc_account_id: int, tokens: array<string, scalar>}|null
     */
    public static function clickTokens(Connection $conn, int $userId, int $clickId, bool $inTransaction = false): ?array
    {
        // The click's one 202_google row (AdClickIdColumns::rowJoin()): a plain join repeats the click per row.
        $sql =
            'SELECT c.click_id, pa.ppc_account_id, c.click_cpc, c1.c1, c2.c2, c3.c3, c4.c4, kw.keyword, g.gclid,
                    us.utm_source, um.utm_medium, uca.utm_campaign, ut.utm_term, uco.utm_content, su.site_url_address
             FROM ' . FirstVisit::of('?') . ' AS c
             LEFT JOIN 202_ppc_accounts AS pa ON (pa.ppc_account_id = c.ppc_account_id AND pa.user_id = c.user_id)
             LEFT JOIN 202_clicks_tracking AS ct ON ct.click_id = c.click_id
             LEFT JOIN 202_clicks_advance AS ca ON ca.click_id = c.click_id
             ' . AdClickIdColumns::rowJoin('g', 'c.click_id') . '
             LEFT JOIN 202_tracking_c1 AS c1 ON c1.c1_id = ct.c1_id
             LEFT JOIN 202_tracking_c2 AS c2 ON c2.c2_id = ct.c2_id
             LEFT JOIN 202_tracking_c3 AS c3 ON c3.c3_id = ct.c3_id
             LEFT JOIN 202_tracking_c4 AS c4 ON c4.c4_id = ct.c4_id
             LEFT JOIN 202_utm_source AS us ON us.utm_source_id = g.utm_source_id
             LEFT JOIN 202_utm_medium AS um ON um.utm_medium_id = g.utm_medium_id
             LEFT JOIN 202_utm_campaign AS uca ON uca.utm_campaign_id = g.utm_campaign_id
             LEFT JOIN 202_utm_term AS ut ON ut.utm_term_id = g.utm_term_id
             LEFT JOIN 202_utm_content AS uco ON uco.utm_content_id = g.utm_content_id
             LEFT JOIN 202_keywords AS kw ON kw.keyword_id = ca.keyword_id
             LEFT JOIN 202_clicks_site AS cs ON cs.click_id = c.click_id
             LEFT JOIN 202_site_urls AS su ON su.site_url_id = cs.click_referer_site_url_id
             WHERE c.user_id = ?
             LIMIT 1';
        $stmt = $inTransaction ? $conn->prepareWrite($sql) : $conn->prepareRead($sql);
        $conn->bind($stmt, 'ii', [$clickId, $userId]);
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $cpc = (string) ($row['click_cpc'] ?? '0');
        $adClickIds = AdClickIdColumns::of($conn, $clickId);

        return [
            'ppc_account_id' => (int) ($row['ppc_account_id'] ?? 0),
            'tokens' => [
                'subid' => (string) $clickId,
                't202kw' => (string) ($row['keyword'] ?? ''),
                'c1' => (string) ($row['c1'] ?? ''),
                'c2' => (string) ($row['c2'] ?? ''),
                'c3' => (string) ($row['c3'] ?? ''),
                'c4' => (string) ($row['c4'] ?? ''),
                'gclid' => (string) ($row['gclid'] ?? ''),
                'gbraid' => $adClickIds['gbraid'],
                'wbraid' => $adClickIds['wbraid'],
                'ttclid' => $adClickIds['ttclid'],
                'msclkid' => $adClickIds['msclkid'],
                'fbclid' => $adClickIds['fbclid'],
                'oppref' => $adClickIds['oppref'],
                'utm_source' => (string) ($row['utm_source'] ?? ''),
                'utm_medium' => (string) ($row['utm_medium'] ?? ''),
                'utm_campaign' => (string) ($row['utm_campaign'] ?? ''),
                'utm_term' => (string) ($row['utm_term'] ?? ''),
                'utm_content' => (string) ($row['utm_content'] ?? ''),
                'cpc' => round((float) $cpc, 2),
                'cpc2' => $cpc,
                'timestamp' => time(),
                'random' => random_int(1000000, 9999999),
                // gpb.php sends the referrer url-encoded once before
                // replaceTokens() encodes it again; kept identical.
                'referer' => urlencode((string) ($row['site_url_address'] ?? '')),
            ],
        ];
    }
}
