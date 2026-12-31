<?php

declare(strict_types=1);

namespace Prosper202\Alerts;

use Prosper202\Database\Connection;
use Prosper202\Links\LinkState;
use Prosper202\Links\LinkWatchStore;
use Prosper202\Links\WatchedLink;

/**
 * The links the account sends visitors to that failed two checks
 * (Prosper202\Links\LinkWatch). One alert about the account, naming them
 * all: its incident is the latest link to go down, so one more is told and
 * one coming back is not.
 */
final class LinkDownDetector implements AlertDetector
{
    /** A link not checked for this long is not known to be down any more. */
    public const FRESH_SECONDS = 6 * 3600;
    /** Links a message names; the rest are counted. */
    public const NAMED = 5;
    /** Links a webhook's payload carries. */
    public const FACTS = 50;

    public function kind(): AlertKind
    {
        return AlertKind::LinkDown;
    }

    public function detect(Connection $conn, AccountActivity $activity, AlertSettings $settings): array
    {
        if (!$settings->checkLinks) {
            return [];
        }
        $store = new LinkWatchStore($conn);
        $lines = [];
        $links = [];
        $newest = 0;
        foreach ($store->rows($activity->userId) as ['link' => $link, 'state' => $state]) {
            if ($state->status !== LinkState::DOWN || $state->checkedAt < $activity->now - self::FRESH_SECONDS) {
                continue;
            }
            $since = $state->downSince ?? $state->checkedAt;
            $newest = max($newest, $since);
            $lines[] = $link->label . ': ' . $state->detail . ', first seen '
                . AlertText::duration(max(0, $activity->now - $since)) . ' ago';
            $links[] = self::fact($link, $state->detail, $since);
        }
        if ($lines === []) {
            return [];
        }
        $rules = array_map(
            static fn (array $r): string => 'rule ' . $r['rule'] . ' of redirector ' . $r['redirector'],
            array_values($store->switchedOff($activity->userId))
        );

        return [self::alert(
            $conn,
            $activity,
            AlertKind::LinkDown,
            count($lines) === 1 ? 'a link you send visitors to' : count($lines) . ' links you send visitors to',
            $newest,
            (count($lines) === 1
                ? 'A link you send visitors to is not working: '
                : count($lines) . ' links you send visitors to are not working: ') . self::named($lines)
                . '. Pause their ads or change the link.'
                . ($rules === [] ? '' : ' Switched off until their links answer, so their visitors go to the next'
                    . ' rule or the default: ' . self::named($rules) . '.'),
            ['links' => self::facts($links), 'links_down' => count($lines), 'rules_switched_off' => count($rules)]
        )];
    }

    /** @return array{kind: string, id: int, url_number: int, campaign_id: int, name: string, problem: string, since: int} */
    public static function fact(WatchedLink $link, string $problem, int $since): array
    {
        return [
            'kind' => $link->kind, 'id' => $link->id, 'url_number' => $link->slot, 'campaign_id' => $link->campaignId,
            'name' => $link->label, 'problem' => $problem, 'since' => $since,
        ];
    }

    /** @param list<array<string, int|string>> $links the payload's first FACTS of them, as JSON text */
    public static function facts(array $links): string
    {
        return json_encode(
            array_slice($links, 0, self::FACTS),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /** @param list<string> $lines */
    public static function named(array $lines): string
    {
        $more = count($lines) - self::NAMED;

        return implode('; ', array_slice($lines, 0, self::NAMED)) . ($more > 0 ? '; and ' . $more . ' more' : '');
    }

    /**
     * The alert with its incident: $at, or the incident last told when that
     * is later, since what it told of included these.
     *
     * @param array<string, int|float|string|null> $facts
     */
    public static function alert(
        Connection $conn,
        AccountActivity $activity,
        AlertKind $kind,
        string $subject,
        int $at,
        string $message,
        array $facts
    ): Alert {
        $told = (new MysqlAlertStore($conn))->sentIncidents($activity->userId)[$kind->stateKey() . ':0'][0] ?? 0;

        return new Alert($kind, $activity->userId, 0, $subject, max($at, $told), $message, $facts);
    }
}
