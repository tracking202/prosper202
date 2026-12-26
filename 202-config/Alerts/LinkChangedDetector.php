<?php

declare(strict_types=1);

namespace Prosper202\Alerts;

use Prosper202\Database\Connection;
use Prosper202\Links\LinkWatchStore;

/**
 * The links that two checks in a row found going through other hosts than
 * before, or no longer carrying the click's values: an offer swapped for
 * another, a landing page that redirects now (Prosper202\Links\LinkState).
 * Listed for a day after the change, and told once.
 */
final class LinkChangedDetector implements AlertDetector
{
    public const TOLD_FOR = 86400;

    public function kind(): AlertKind
    {
        return AlertKind::LinkChanged;
    }

    public function detect(Connection $conn, AccountActivity $activity, AlertSettings $settings): array
    {
        if (!$settings->checkLinks) {
            return [];
        }
        $lines = [];
        $links = [];
        $newest = 0;
        foreach ((new LinkWatchStore($conn))->rows($activity->userId) as ['link' => $link, 'state' => $state]) {
            if ($state->changedAt !== null && $state->changedAt > $activity->now - self::TOLD_FOR) {
                $newest = max($newest, $state->changedAt);
                $lines[] = $link->label . ' ' . $state->change;
                $links[] = LinkDownDetector::fact($link, $state->change, $state->changedAt);
            }
        }
        if ($lines === []) {
            return [];
        }

        return [LinkDownDetector::alert(
            $conn,
            $activity,
            AlertKind::LinkChanged,
            count($lines) === 1 ? 'a link you send visitors to' : count($lines) . ' links you send visitors to',
            $newest,
            (
                count($lines) === 1
                ? 'A link you send visitors to changed: '
                : count($lines)
                . ' links you send visitors to changed: '
            )
                . LinkDownDetector::named($lines) . '. Open it and see that it is still the page you are paying for.',
            ['links' => LinkDownDetector::facts($links), 'links_changed' => count($lines)]
        )];
    }
}
