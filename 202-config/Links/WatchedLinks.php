<?php

declare(strict_types=1);

namespace Prosper202\Links;

use Prosper202\Alerts\AccountActivity;
use Prosper202\Click\CampaignUrls;
use Prosper202\Database\Connection;
use Prosper202\Rotator\RuleDestination;

/**
 * The links an account sends visitors to now: the offers and landing pages
 * of its clicks of the last DAYS (202_dataengine), and every destination of
 * the redirectors those clicks went through, their default included. A link
 * nobody was sent to costs nothing when it breaks, so it is not watched. A
 * redirector with a rule RuleFailover switched off stays watched until the
 * rule is back.
 */
final class WatchedLinks
{
    public const DAYS = 7;

    /**
     * @param array<string, WatchedLink> $links by key()
     * @param list<WatchedRule> $rules
     */
    private function __construct(public readonly array $links, public readonly array $rules)
    {
    }

    public static function read(Connection $conn, int $userId, int $now): self
    {
        $stmt = $conn->prepareRead(
            'SELECT aff_campaign_id, landing_page_id, rotator_id FROM 202_dataengine'
            . ' WHERE user_id = ? AND click_time >= ? AND click_time <= ?'
            . ' GROUP BY aff_campaign_id, landing_page_id, rotator_id'
        );
        $conn->bind($stmt, 'iii', [$userId, $now - self::DAYS * 86400, $now]);
        $used = AccountActivity::withTimeLimit(
            $conn,
            AccountActivity::READ_MS,
            static fn (): array => $conn->fetchAll($stmt)
        );

        $redirectors = array_fill_keys(self::ids($used, 'rotator_id'), true);
        $stmt = $conn->prepareRead('SELECT DISTINCT rotator_id FROM 202_link_rule_switches WHERE user_id = ?');
        $conn->bind($stmt, 'i', [$userId]);
        $redirectors += array_fill_keys(self::ids($conn->fetchAll($stmt), 'rotator_id'), true);
        [$redirectors, $rules, $destinations] = $redirectors === []
            ? [[], [], []]
            : self::redirectors($conn, $userId, $redirectors);

        $campaigns = self::ids([...$used, ...$destinations, ...$redirectors], 'aff_campaign_id');
        $pages = self::ids([...$used, ...$destinations, ...$redirectors], 'landing_page_id');
        $links = [...self::offers($conn, $userId, $campaigns), ...self::pages($conn, $userId, $pages)];
        $byKey = [];
        foreach ($links as $link) {
            $byKey[$link->key()] = $link;
        }
        foreach ($redirectors as $r) {
            if (self::isUrlOnly($r, 'default_url')) {
                $link = new WatchedLink(
                    WatchedLink::REDIRECTOR_DEFAULT,
                    (int) $r['id'],
                    1,
                    (string) $r['default_url'],
                    'the default of redirector ' . $r['name'] . ' (#' . (int) $r['id'] . ')'
                );
                $byKey[$link->key()] = $link;
            }
        }
        foreach ($destinations as $d) {
            if (self::isUrlOnly($d, 'redirect_url')) {
                $link = new WatchedLink(
                    WatchedLink::REDIRECTOR_RULE,
                    (int) $d['id'],
                    1,
                    (string) $d['redirect_url'],
                    'rule '
                        . $d['rule_name']
                        . ' of redirector '
                        . $d['redirector_name']
                        . ' (#'
                        . (int) $d['rotator_id']
                        . ')'
                );
                $byKey[$link->key()] = $link;
            }
        }

        return new self($byKey, self::rules($rules, $destinations, $redirectors, $byKey));
    }

    /**
     * @param array<int, true> $wanted
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>, list<array<string, mixed>>}
     */
    private static function redirectors(Connection $conn, int $userId, array $wanted): array
    {
        $rows = self::own($conn, $userId, 'SELECT ro.id, ro.name, ro.default_url, ca.aff_campaign_id,'
            . ' lp.landing_page_id'
            . ' FROM 202_rotators AS ro'
            . ' LEFT JOIN 202_aff_campaigns AS ca ON ca.aff_campaign_id = ro.default_campaign'
            . ' AND ca.user_id = ro.user_id'
            . ' LEFT JOIN 202_landing_pages AS lp ON lp.landing_page_id = ro.default_lp AND lp.user_id = ro.user_id'
            . ' WHERE ro.user_id = ?');
        $redirectors = array_values(array_filter($rows, static fn (array $r): bool => isset($wanted[(int) $r['id']])));
        $rows = self::own($conn, $userId, 'SELECT ru.id, ru.rotator_id, ru.status'
            . ' FROM 202_rotators AS ro JOIN 202_rotator_rules AS ru ON ru.rotator_id = ro.id'
            . ' LEFT JOIN 202_link_rule_switches AS sw ON sw.rule_id = ru.id AND sw.user_id = ro.user_id'
            . ' WHERE ro.user_id = ? AND (ru.status = 1 OR sw.rule_id IS NOT NULL)');
        $rules = array_values(array_filter(
            $rows,
            static fn (array $r): bool => isset($wanted[(int) $r['rotator_id']])
        ));
        $live = array_fill_keys(self::ids($rules, 'id'), true);
        $rows = self::own($conn, $userId, 'SELECT rr.id, rr.rule_id, rr.redirect_url, rr.redirect_campaign,'
            . ' rr.redirect_lp,'
            . ' rr.auto_monetizer, ca.aff_campaign_id, lp.landing_page_id, ru.rule_name, ru.rotator_id,'
            . ' ro.name AS redirector_name'
            . ' FROM 202_rotators AS ro JOIN 202_rotator_rules AS ru ON ru.rotator_id = ro.id'
            . ' JOIN 202_rotator_rules_redirects AS rr ON rr.rule_id = ru.id'
            . ' LEFT JOIN 202_aff_campaigns AS ca ON ca.aff_campaign_id = rr.redirect_campaign'
            . ' AND ca.user_id = ro.user_id'
            . ' LEFT JOIN 202_landing_pages AS lp ON lp.landing_page_id = rr.redirect_lp AND lp.user_id = ro.user_id'
            . ' WHERE ro.user_id = ? ORDER BY rr.id');
        $destinations = array_values(array_filter(
            $rows,
            static fn (array $d): bool => isset($live[(int) $d['rule_id']]) && RuleDestination::isUsable($d)
        ));

        return [$redirectors, $rules, $destinations];
    }

    /**
     * @param list<int> $ids
     * @return list<WatchedLink>
     */
    private static function offers(Connection $conn, int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $wanted = array_fill_keys($ids, true);
        $links = [];
        foreach (
            self::own($conn, $userId, 'SELECT aff_campaign_id, aff_campaign_name, aff_campaign_rotate,'
            . ' aff_campaign_url,'
            . ' aff_campaign_url_2, aff_campaign_url_3, aff_campaign_url_4, aff_campaign_url_5'
            . ' FROM 202_aff_campaigns WHERE user_id = ? AND aff_campaign_deleted = 0') as $row
        ) {
            $id = (int) $row['aff_campaign_id'];
            if (!isset($wanted[$id])) {
                continue;
            }
            $urls = CampaignUrls::inRotation($row);
            foreach ($urls as $i => $url) {
                if (trim((string) $url) !== '') {
                    $place = count($urls) > 1 ? ', URL ' . ($i + 1) . ' of ' . count($urls) : '';
                    $label = 'offer ' . $row['aff_campaign_name'] . ' (campaign #' . $id . $place . ')';
                    $links[] = new WatchedLink(WatchedLink::OFFER, $id, $i + 1, (string) $url, $label, $id);
                }
            }
        }

        return $links;
    }

    /**
     * @param list<int> $ids
     * @return list<WatchedLink>
     */
    private static function pages(Connection $conn, int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $wanted = array_fill_keys($ids, true);
        $links = [];
        foreach (
            self::own($conn, $userId, 'SELECT landing_page_id, landing_page_nickname, landing_page_url, aff_campaign_id'
            . ' FROM 202_landing_pages WHERE user_id = ? AND landing_page_deleted = 0') as $row
        ) {
            $id = (int) $row['landing_page_id'];
            if (isset($wanted[$id]) && trim((string) $row['landing_page_url']) !== '') {
                $links[] = new WatchedLink(
                    WatchedLink::LANDING_PAGE,
                    $id,
                    1,
                    (string) $row['landing_page_url'],
                    'landing page ' . $row['landing_page_nickname'] . ' (#' . $id . ')',
                    (int) $row['aff_campaign_id']
                );
            }
        }

        return $links;
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $destinations
     * @param list<array<string, mixed>> $redirectors
     * @param array<string, WatchedLink> $links
     * @return list<WatchedRule>
     */
    private static function rules(array $rules, array $destinations, array $redirectors, array $links): array
    {
        $offers = [];
        foreach ($links as $key => $link) {
            if ($link->kind === WatchedLink::OFFER) {
                $offers[$link->id][] = $key;
            }
        }
        $keys = static function (array $row, string $urlKind) use ($offers, $links): array {
            if ((int) ($row['aff_campaign_id'] ?? 0) > 0) {
                return $offers[(int) $row['aff_campaign_id']] ?? [];
            }
            $url = WatchedLink::keyOf($urlKind, (int) $row['id'], 1);
            $page = WatchedLink::keyOf(WatchedLink::LANDING_PAGE, (int) ($row['landing_page_id'] ?? 0), 1);

            return isset($links[$url]) ? [$url] : (isset($links[$page]) ? [$page] : []);
        };
        $defaults = [];
        foreach ($redirectors as $r) {
            $defaults[(int) $r['id']] = $keys($r, WatchedLink::REDIRECTOR_DEFAULT);
        }
        $byRule = [];
        foreach ($destinations as $d) {
            $byRule[(int) $d['rule_id']][] = $keys($d, WatchedLink::REDIRECTOR_RULE);
        }
        $watched = [];
        foreach ($rules as $rule) {
            $watched[] = new WatchedRule(
                (int) $rule['id'],
                (int) $rule['rotator_id'],
                (int) $rule['status'] === 1,
                $byRule[(int) $rule['id']] ?? [],
                $defaults[(int) $rule['rotator_id']] ?? []
            );
        }

        return $watched;
    }

    /**
     * Whether the row sends to its own URL: a campaign it names comes first, a landing page after, as rtr.php reads it.
     *
     * @param array<string, mixed> $row
     */
    private static function isUrlOnly(array $row, string $column): bool
    {
        return (int) ($row['aff_campaign_id'] ?? 0) === 0 && trim((string) ($row[$column] ?? '')) !== '';
    }

    /** @return list<array<string, mixed>> */
    private static function own(Connection $conn, int $userId, string $sql): array
    {
        $stmt = $conn->prepareRead($sql);
        $conn->bind($stmt, 'i', [$userId]);

        return $conn->fetchAll($stmt);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private static function ids(array $rows, string $column): array
    {
        $ids = array_map(static fn (array $row): int => (int) ($row[$column] ?? 0), $rows);

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }
}
