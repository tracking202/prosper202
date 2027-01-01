<?php

declare(strict_types=1);

namespace Prosper202\Click;

use LogicException;
use Prosper202\Consent\ConsentState;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Report\RollupDirty;

/**
 * The one writer of a click's rows, for every path that records one or
 * sends one on from its landing page (recordExit(), which writes another
 * account's click never).
 *
 * 202_clicks and 202_clicks_spy have no key on click_id (they are
 * partitioned by time), so a re-click gives the click a second row there at
 * the time of the re-click (one in a second it already has a row at rewrites
 * that row), which ClickRetention, SubidBatch and LastClickFromAddress count
 * on, and records it as the latest (LatestVisit). The tables keyed on
 * click_id are upserted with only the columns the redirector sets: the
 * REPLACE this replaced deleted the row first, so a re-click reset the
 * click's customer, its reviewed flag, its public id (and with it every
 * cl.php and pci.php link already handed out) and its landing and cloaking
 * URLs.
 *
 * A redirect URL resolved inside the transaction (rtr.php) reads the click's
 * rows back for its placeholders, so every row but 202_clicks_site is
 * written before it runs. rtr.php looks it up uncached (it is the click's
 * own) and runs the write inside p202WithHeldCacheWrites(), so a cached
 * lookup made there later cannot leave the cache naming a row a rollback
 * took back.
 */
final class MysqlClickRepository implements ClickRepositoryInterface
{
    private const PUBLISHER_COLUMNS = 'click_id, publisher_user_id, tracker_id_public';

    private const REQUEST_FLAG_COLUMNS = 'click_id, entry, http_version, fetch_dest, fetch_mode, fetch_site,'
        . ' ch_platform, chrome_major, flags, requested_with, recorded_at';

    private const FILTER_REASON_INSERT = 'INSERT INTO 202_clicks_filter_reason (click_id, filter_reason, entry_id)';

    public function __construct(private Connection $conn)
    {
    }

    #[\Override]
    public function allocateClickId(): int
    {
        $stmt = $this->conn->prepareWrite('INSERT INTO 202_clicks_counter SET click_id = DEFAULT');
        $clickId = $this->conn->executeInsert($stmt);
        // The one writer of the counter (ClickCounterWrittenOnlyByAllocatorTest),
        // so only a write outside the code moves it this far.
        if (ClickId::isEdge($clickId)) {
            throw new EdgeClickIdRefused($clickId);
        }
        RecordedClicks::note($clickId);

        return $clickId;
    }

    #[\Override]
    public function recordClick(ClickRecord $click, ?\Closure $redirectSiteUrlId = null): void
    {
        if ($redirectSiteUrlId !== null && $click->clickRedirectSiteUrlId !== 0) {
            throw new LogicException('A click carries its redirect URL id or has it resolved, not both');
        }
        $this->conn->transaction(function () use ($click, $redirectSiteUrlId): void {
            $this->writeClickRows(
                $click,
                self::arrivalOf($click),
                ['click_lead' => 0, 'click_payout' => $click->clickPayout]
            );
            // A visitor's refusal is stored with the click's rows, or not at
            // all: it holds for every conversion of the click (ConsentRefusal).
            if ($click->identity?->refused === true) {
                ConsentRefusal::record($this->conn, $click->clickId, $click->clickTime);
            }
            ConsentState::record($this->conn, $click->clickId, $click->identity?->consentState, $click->clickTime);
            $this->write(
                'INSERT INTO 202_clicks_advance (click_id, text_ad_id, keyword_id, ip_id, country_id, region_id,'
                    . ' isp_id, city_id, platform_id, browser_id, device_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiiiiiiiiii',
                self::advanceValues($click)
            );
            $this->write(
                'INSERT INTO 202_clicks_tracking (click_id, c1_id, c2_id, c3_id, c4_id) VALUES (?, ?, ?, ?, ?)',
                'iiiii',
                [$click->clickId, $click->c1Id, $click->c2Id, $click->c3Id, $click->c4Id]
            );
            if ($click->recordsCampaignRows) {
                $this->write(
                    'INSERT INTO 202_clicks_variable (click_id, variable_set_id) VALUES (?, ?)',
                    'ii',
                    [$click->clickId, $click->variableSetId]
                );
                $this->writeGoogleRow($click);
            }
            if ($click->rotator !== null) {
                $this->write(
                    'INSERT INTO 202_clicks_rotator (click_id, rotator_id, rule_id, rule_redirect_id)'
                        . ' VALUES (?, ?, ?, ?)',
                    'iiii',
                    self::rotatorValues($click, $click->rotator)
                );
            }
            $this->write(
                'INSERT INTO 202_clicks_record (click_id, click_id_public, click_cloaking, click_in, click_out)'
                    . ' VALUES (?, ?, ?, ?, ?)',
                'isiii',
                self::recordValues($click)
            );
            $redirectId = $redirectSiteUrlId !== null ? $redirectSiteUrlId() : $click->clickRedirectSiteUrlId;
            $this->write(
                'INSERT INTO 202_clicks_site (click_id, click_referer_site_url_id, click_landing_site_url_id,'
                    . ' click_outbound_site_url_id, click_cloaking_site_url_id, click_redirect_site_url_id)'
                    . ' VALUES (?, ?, ?, ?, ?, ?)',
                'iiiiii',
                [
                    $click->clickId, $click->clickRefererSiteUrlId, $click->clickLandingSiteUrlId,
                    $click->clickOutboundSiteUrlId, $click->clickCloakingSiteUrlId, $redirectId,
                ]
            );
        });
        $this->recordFilterReason($click);
        $this->recordPublisher($click);
        $this->recordRequestFlags($click);
        $this->recordAgent($click);
        $this->recordLastSeen($click);
        $this->link($click);
    }

    /**
     * New clicks of any accounts, one INSERT a table, in the caller's
     * transaction: the rows recordClick() writes in its own. The caller
     * commits them and then calls finishClicks() for the rest.
     *
     * For clicks whose ids came from the edge (Prosper202\Edge\EdgeIngest):
     * nothing here allocates one, and it runs only on a schema that has the
     * edge's tables, so no column of an earlier version is worked around.
     *
     * @param non-empty-list<ClickRecord> $clicks
     */
    public function recordClicksInTransaction(array $clicks): void
    {
        $this->conn->joinTransaction(function () use ($clicks): void {
            $this->insertRows('INSERT INTO 202_clicks (click_id, user_id, aff_campaign_id, landing_page_id, ppc_account_id,'
                . ' click_cpc, click_payout, click_lead, click_filtered, click_bot, click_alp, click_time,'
                . ' rotator_id, rule_id)', 'iiiiissiiiiiii', array_map(static fn (ClickRecord $c): array => [
                    ...self::newClickValues($c), $c->rotator->rotatorId ?? 0, $c->rotator->ruleRedirectId ?? 0,
                ], $clicks));
            $this->insertRows('INSERT INTO 202_clicks_spy (click_id, user_id, aff_campaign_id, landing_page_id, ppc_account_id,'
                . ' click_cpc, click_payout, click_lead, click_filtered, click_bot, click_alp, click_time)',
                'iiiiissiiiii', array_map(self::newClickValues(...), $clicks));
            foreach ($clicks as $click) {
                if ($click->identity?->refused === true) {
                    ConsentRefusal::record($this->conn, $click->clickId, $click->clickTime);
                }
                ConsentState::record($this->conn, $click->clickId, $click->identity?->consentState, $click->clickTime);
            }
            $this->insertRows('INSERT INTO 202_clicks_advance (click_id, text_ad_id, keyword_id, ip_id, country_id, region_id,'
                . ' isp_id, city_id, platform_id, browser_id, device_id)', 'iiiiiiiiiii',
                array_map(self::advanceValues(...), $clicks));
            $this->insertRows('INSERT INTO 202_clicks_tracking (click_id, c1_id, c2_id, c3_id, c4_id)', 'iiiii', array_map(
                static fn (ClickRecord $c): array => [$c->clickId, $c->c1Id, $c->c2Id, $c->c3Id, $c->c4Id],
                $clicks
            ));
            $campaign = array_values(array_filter($clicks, static fn (ClickRecord $c): bool => $c->recordsCampaignRows));
            $this->insertRows('INSERT INTO 202_clicks_variable (click_id, variable_set_id)', 'ii', array_map(
                static fn (ClickRecord $c): array => [$c->clickId, $c->variableSetId],
                $campaign
            ));
            $this->insertRows('INSERT INTO 202_google (click_id, gclid, gbraid, wbraid, ttclid, msclkid, fbclid, oppref,'
                . ' utm_source_id, utm_medium_id, utm_campaign_id, utm_term_id, utm_content_id)', 'isssssssiiiii',
                array_map(static fn (ClickRecord $c): array => [
                    $c->clickId, $c->gclid, $c->gbraid, $c->wbraid, $c->ttclid, $c->msclkid, $c->fbclid, $c->oppref,
                    $c->utmSourceId, $c->utmMediumId, $c->utmCampaignId, $c->utmTermId, $c->utmContentId,
                ], $campaign));
            foreach ($campaign as $click) {
                $this->writeAdClickIdRows($click);
            }
            $routes = [];
            foreach ($clicks as $click) {
                if ($click->rotator !== null) {
                    $routes[] = self::rotatorValues($click, $click->rotator);
                }
            }
            $this->insertRows('INSERT INTO 202_clicks_rotator (click_id, rotator_id, rule_id, rule_redirect_id)', 'iiii', $routes);
            $this->insertRows('INSERT INTO 202_clicks_record (click_id, click_id_public, click_cloaking, click_in, click_out)',
                'isiii', array_map(self::recordValues(...), $clicks));
            $this->insertRows('INSERT INTO 202_clicks_site (click_id, click_referer_site_url_id, click_landing_site_url_id,'
                . ' click_outbound_site_url_id, click_cloaking_site_url_id, click_redirect_site_url_id)', 'iiiiii',
                array_map(static fn (ClickRecord $c): array => [
                    $c->clickId, $c->clickRefererSiteUrlId, $c->clickLandingSiteUrlId, $c->clickOutboundSiteUrlId,
                    $c->clickCloakingSiteUrlId, $c->clickRedirectSiteUrlId,
                ], $clicks));
            // With the click, not after it: a request that dies in between
            // leaves nothing that could work the verdict out again.
            $this->insertRows(self::FILTER_REASON_INSERT, 'isi', array_map(
                static fn (ClickRecord $c): array => [$c->clickId, $c->clickFilterReason, $c->clickFilterEntryId],
                array_values(array_filter($clicks, self::hasFilterReason(...)))
            ));
        });
    }

    /**
     * What recordClick() writes once a click's own rows are committed, for
     * clicks written by recordClicksInTransaction(). A failure is logged and
     * leaves the click without that row, as there. It may run again for
     * clicks an earlier request committed and did not finish.
     *
     * @param non-empty-list<ClickRecord> $clicks
     */
    public function finishClicks(array $clicks): void
    {
        $publishers = [];
        $flags = [];
        $agents = [];
        $pages = [];
        foreach ($clicks as $click) {
            if ($click->publisherUserId !== 0) {
                $publishers[$click->clickId] = [$click->clickId, $click->publisherUserId, $click->publisherTrackerPublicId];
            }
            if ($click->requestFlags !== null) {
                $flags[$click->clickId] = self::requestFlagValues($click, $click->requestFlags);
            }
            if ($click->agent !== null) {
                $agents[$click->clickId] = [$click->clickId, $click->agent->agentId, $click->agent->proof()];
            }
            $page = $click->userId . ':' . $click->landingPageId;
            if ($click->landingPageId > 0 && $click->clickTime > ($pages[$page]->clickTime ?? 0)) {
                $pages[$page] = $click;
            }
        }
        $keep = ' ON DUPLICATE KEY UPDATE click_id = VALUES(click_id)';
        try {
            $this->insertRowsOfStoredClicks($clicks, 'INSERT INTO 202_clicks_publisher (' . self::PUBLISHER_COLUMNS . ')', 'iii', $publishers, $keep);
        } catch (\Throwable $e) {
            error_log('Prosper202 publisher credit: the publishers of ' . count($publishers)
                . ' clicks were not recorded: ' . $e->getMessage());
        }
        try {
            $this->insertRowsOfStoredClicks($clicks, 'INSERT INTO 202_click_request_flags (' . self::REQUEST_FLAG_COLUMNS . ')', 'iiiiiiiiisi', $flags, $keep);
        } catch (\Throwable $e) {
            error_log('Prosper202 request flags: the request headers of ' . count($flags)
                . ' clicks were not recorded: ' . $e->getMessage());
        }
        try {
            $this->insertRowsOfStoredClicks($clicks, 'INSERT INTO 202_click_agents (click_id, agent_id, proof)', 'iii', $agents, $keep);
        } catch (\Throwable $e) {
            error_log('Prosper202 agents: the agents of ' . count($agents) . ' clicks were not recorded: ' . $e->getMessage());
        }
        foreach ($pages as $click) {
            $this->recordLastSeen($click);
        }
        ClickIdentity::attachAll($this->conn, $clicks);
        foreach ($clicks as $click) {
            $click->identity?->withdrawVisitor($this->conn, $click->userId, $click->clickId, $click->clickTime);
        }
    }

    /**
     * The visit's row takes the traffic source, cost and filtered and bot
     * flags of the click's first visit (FirstVisit), not the record's: they
     * belong to its arrival from the traffic source, and the duplicate filter
     * reads a re-click, which comes from its click's address, as a second
     * arrival. A click that is a lead gives the row its lead and value, as
     * the ledger's recompute leaves every row of it; one that is not gives it
     * no lead and the record's payout. All of it is read under the click's
     * lock (MysqlConversionLedger::clickTransaction()), the one a conversion
     * rewrites the cost and value under: a caller reading them first could
     * copy a value already replaced. The click keeps its keyword, and the
     * c1-c4 the record does not bring (an id of 0); the campaign, landing
     * page, route and time are the record's.
     *
     * A visit in a second the click already has a row at rewrites that row
     * (writeVisitRows()), and the click's latest visit is recorded
     * (LatestVisit::refresh()), so a click has one latest row.
     *
     * With $mayBeLate, a visit the click has a later one than writes its own
     * rows alone: the tables keyed on click_id say what the latest visit is.
     * rtr.php's visit is now, and fills its redirect from those rows.
     */
    #[\Override]
    public function recordReClick(ClickRecord $click, \Closure $redirectSiteUrlId, bool $mayBeLate = false): void
    {
        $route = $click->rotator;
        if ($route === null || $click->recordsCampaignRows) {
            throw new LogicException('Only the redirector re-clicks a click');
        }
        if ($click->clickRedirectSiteUrlId !== 0) {
            throw new LogicException('A click carries its redirect URL id or has it resolved, not both');
        }
        $ledger = new MysqlConversionLedger($this->conn);
        $ledger->clickTransaction($click->clickId, $click->userId, function (?array $locked) use (
            $click,
            $route,
            $redirectSiteUrlId,
            $mayBeLate
        ): void {
            // The click's lock, as every ledger writer takes it, is the
            // transaction's first statement, so the reads after it see what
            // it holds. rtr.php finds the click among its account's: anything
            // else is a caller's mistake.
            $times = $locked === null ? null : $this->accountsClickTimes($click->userId, $click->clickId);
            if ($times === null) {
                throw new LogicException(
                    "A re-click names click {$click->clickId}, which is not account {$click->userId}'s"
                );
            }
            $arrival = $this->firstVisitArrival($click->clickId);
            $value = $this->leadValue($click->clickId) ?? ['click_lead' => 0, 'click_payout' => $click->clickPayout];
            // The rollup has summed the click into its hours and those of
            // every conversion whose journey holds it; the mark sends them
            // back to exact (AttributionRollup rule 2).
            RollupDirty::click($this->conn, $click->userId, $click->clickId);
            $this->writeVisitRows($click, $arrival, $value);
            $this->recordLatestVisit($click->clickId);
            // One the visitor refused holds for the click, whatever a later
            // request or visit of it carries (ConsentRefusal).
            if ($click->identity?->refused === true) {
                ConsentRefusal::record($this->conn, $click->clickId, $click->clickTime);
            }
            ConsentState::record($this->conn, $click->clickId, $click->identity?->consentState, $click->clickTime);
            if ($mayBeLate && max($times) > $click->clickTime) {
                $redirectSiteUrlId();

                return;
            }
            // A visit that brings no browser signal takes back the earlier
            // visits' marks with its own rows, so a visit in the second of
            // the one before it is not read as having brought them.
            if (!($click->identity?->bringsBrowserSignal() ?? false)) {
                IdentityGraph::withdrawBrowserSignals($this->conn, $click->clickId);
            }
            // The redirector records no text ad: the click's is kept unless
            // the re-click brings one. The keyword is the click's.
            $this->write(
                'INSERT INTO 202_clicks_advance (click_id, text_ad_id, keyword_id, ip_id, country_id, region_id,'
                    . ' isp_id, city_id, platform_id, browser_id, device_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    . ' ON DUPLICATE KEY UPDATE'
                    . ' text_ad_id = IF(VALUES(text_ad_id) = 0, text_ad_id, VALUES(text_ad_id)),'
                    . ' ip_id = VALUES(ip_id), country_id = VALUES(country_id), region_id = VALUES(region_id),'
                    . ' isp_id = VALUES(isp_id), city_id = VALUES(city_id), platform_id = VALUES(platform_id),'
                    . ' browser_id = VALUES(browser_id), device_id = VALUES(device_id)',
                'iiiiiiiiiii',
                self::advanceValues($click)
            );
            // customer_id is the click's, set by a conversion: kept.
            $this->write(
                'INSERT INTO 202_clicks_tracking (click_id, c1_id, c2_id, c3_id, c4_id) VALUES (?, ?, ?, ?, ?)'
                    . ' ON DUPLICATE KEY UPDATE c1_id = IF(VALUES(c1_id) = 0, c1_id, VALUES(c1_id)),'
                    . ' c2_id = IF(VALUES(c2_id) = 0, c2_id, VALUES(c2_id)),'
                    . ' c3_id = IF(VALUES(c3_id) = 0, c3_id, VALUES(c3_id)),'
                    . ' c4_id = IF(VALUES(c4_id) = 0, c4_id, VALUES(c4_id))',
                'iiiii',
                [$click->clickId, $click->c1Id, $click->c2Id, $click->c3Id, $click->c4Id]
            );
            $this->write(
                'INSERT INTO 202_clicks_rotator (click_id, rotator_id, rule_id, rule_redirect_id) VALUES (?, ?, ?, ?)'
                    . ' ON DUPLICATE KEY UPDATE rotator_id = VALUES(rotator_id), rule_id = VALUES(rule_id),'
                    . ' rule_redirect_id = VALUES(rule_redirect_id)',
                'iiii',
                self::rotatorValues($click, $route)
            );
            // The public id is kept unless the re-click brings one (rtr.php
            // reuses the click's own when it has one), and click_reviewed
            // always.
            $this->write(
                'INSERT INTO 202_clicks_record (click_id, click_id_public, click_cloaking, click_in, click_out)'
                    . ' VALUES (?, ?, ?, ?, ?)'
                    . ' ON DUPLICATE KEY UPDATE'
                    . ' click_id_public = IF(VALUES(click_id_public) = 0, click_id_public, VALUES(click_id_public)),'
                    . ' click_cloaking = VALUES(click_cloaking), click_in = VALUES(click_in),'
                    . ' click_out = VALUES(click_out)',
                'isiii',
                self::recordValues($click)
            );
            $redirectId = $redirectSiteUrlId();
            // The landing URL is the page the click was made on: kept, as is
            // the cloaking URL unless the re-click brings one.
            $this->write(
                'INSERT INTO 202_clicks_site (click_id, click_referer_site_url_id, click_landing_site_url_id,'
                    . ' click_outbound_site_url_id, click_cloaking_site_url_id, click_redirect_site_url_id)'
                    . ' VALUES (?, ?, ?, ?, ?, ?)'
                    . ' ON DUPLICATE KEY UPDATE click_referer_site_url_id = VALUES(click_referer_site_url_id),'
                    . ' click_outbound_site_url_id = VALUES(click_outbound_site_url_id),'
                    . ' click_cloaking_site_url_id = IF(VALUES(click_cloaking_site_url_id) = 0,'
                    . ' click_cloaking_site_url_id, VALUES(click_cloaking_site_url_id)),'
                    . ' click_redirect_site_url_id = VALUES(click_redirect_site_url_id)',
                'iiiiii',
                [
                    $click->clickId, $click->clickRefererSiteUrlId, $click->clickLandingSiteUrlId,
                    $click->clickOutboundSiteUrlId, $click->clickCloakingSiteUrlId, $redirectId,
                ]
            );
        });
        $this->recordLastSeen($click);
        $this->link($click);
    }

    /**
     * Name these clicks' addresses by another row: the shortened one, once
     * the account's address window is past (Prosper202\Privacy\AccountRetention).
     * The clicks are the account's own. The attribution rollup sums no address.
     *
     * @param list<int> $clickIds
     */
    public function shortenAddresses(int $userId, int $ipId, int $shortenedIpId, array $clickIds): int
    {
        $in = implode(',', array_map('intval', $clickIds));
        $stmt = $this->conn->prepareWrite("UPDATE 202_clicks_advance SET ip_id = ? WHERE ip_id = ? AND click_id IN ($in)");
        $this->conn->bind($stmt, 'ii', [$shortenedIpId, $ipId]);
        $shortened = $this->conn->executeUpdate($stmt);
        $stmt = $this->conn->prepareWrite("UPDATE 202_dataengine SET ip_id = ? WHERE user_id = ? AND ip_id = ? AND click_id IN ($in)");
        $this->conn->bind($stmt, 'iii', [$shortenedIpId, $userId, $ipId]);
        $this->conn->executeUpdate($stmt);

        return $shortened;
    }

    /**
     * Take from a click that stays (an app install counts from it) what its
     * visitor's browser sent: ad click ids, pages, request headers. In the
     * caller's transaction.
     */
    public function forgetVisitorDetails(int $userId, int $clickId): void
    {
        $this->requireClickOf($userId, $clickId);
        // The gclid is in the key: a click visited with several has a row of each.
        $this->write('DELETE FROM 202_google WHERE click_id = ?'
            . ' AND gclid > (SELECT first FROM (SELECT MIN(gclid) AS first FROM 202_google WHERE click_id = ?) AS f)', 'ii', [$clickId, $clickId]);
        foreach (
            [
            "UPDATE 202_google SET gclid = '', gbraid = '', wbraid = '', ttclid = '', msclkid = '', fbclid = '', oppref = '' WHERE click_id = ?",
            'UPDATE 202_clicks_site SET click_referer_site_url_id = 0, click_landing_site_url_id = 0 WHERE click_id = ?',
            'DELETE FROM 202_clicks_ad_ids WHERE click_id = ?',
            'DELETE FROM 202_click_openai_refs WHERE click_id = ?',
            'DELETE FROM 202_click_request_flags WHERE click_id = ?',
            ] as $sql
        ) {
            $this->write($sql, 'i', [$clickId]);
        }
        $this->write('UPDATE 202_dataengine SET click_referer_site_url_id = 0 WHERE user_id = ? AND click_id = ?', 'ii', [$userId, $clickId]);
    }

    /** @throws \UnexpectedValueException when the click is not the account's */
    private function requireClickOf(int $userId, int $clickId): void
    {
        $stmt = $this->conn->prepareWrite('SELECT c.click_id FROM 202_clicks AS c WHERE c.click_id = ? AND c.user_id = ? AND '
            . LatestVisit::isLatest('c') . ' LIMIT 1');
        $this->conn->bind($stmt, 'ii', [$clickId, $userId]);
        if ($this->conn->fetchOne($stmt) === null) {
            throw new \UnexpectedValueException('Click ' . $clickId . ' is not the account\'s, so nothing of it was changed');
        }
    }

    #[\Override]
    public function recordExit(ClickExit $exit, ?\Closure $redirectSiteUrlId = null): bool
    {
        return $this->conn->transaction(fn (): bool => $this->recordExitLocked(
            $exit,
            $redirectSiteUrlId,
            (new MysqlConversionLedger($this->conn))->lockClickUnread($exit->clickId, $exit->userId)
        ));
    }

    /**
     * Record an exit as part of the caller's transaction, under the click lock.
     *
     * @param (\Closure(): int)|null $redirectSiteUrlId as for recordExit()
     */
    public function recordExitInTransaction(ClickExit $exit, ?\Closure $redirectSiteUrlId = null): bool
    {
        return $this->conn->joinTransaction(fn (): bool => $this->recordExitLocked(
            $exit,
            $redirectSiteUrlId,
            (new MysqlConversionLedger($this->conn))->lockClickUnread($exit->clickId, $exit->userId)
        ));
    }

    /** @param (\Closure(): int)|null $redirectSiteUrlId */
    private function recordExitLocked(ClickExit $exit, ?\Closure $redirectSiteUrlId, bool $locked): bool
    {
        if (($redirectSiteUrlId === null) !== ($exit->outboundSiteUrlId === 0)) {
            throw new LogicException('A click exit records its outbound and redirect URLs together, or neither');
        }
        if ($exit->offer === null && $exit->rotator === null && !$exit->clickedOut) {
            throw new LogicException('A click exit that writes nothing');
        }

        // The click's lock first, as recordReClick() and the ledger take
        // it: a re-click holds it while it upserts the route, so an exit
        // that took the route first and the click's rows after could
        // deadlock with it.
        if (!$locked) {
            return false;
        }
        $times = $this->accountsClickTimes($exit->userId, $exit->clickId);
        if ($times === null || !$this->namesTheAccountsRecords($exit)) {
            return false;
        }
        // Every visit the click has: a re-click waits for its lock.
        $span = [min($times), max($times)];
        $route = $exit->rotator;
        if ($route !== null) {
            $this->write(
                'INSERT INTO 202_clicks_rotator (click_id, rotator_id, rule_id, rule_redirect_id)'
                    . ' VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE rotator_id = VALUES(rotator_id),'
                    . ' rule_id = VALUES(rule_id), rule_redirect_id = VALUES(rule_redirect_id)',
                'iiii',
                [$exit->clickId, $route->rotatorId, $route->ruleId, $route->ruleRedirectId]
            );
            // rule_id holds the rule's redirect, as rtr.php writes it. No sum reads either column.
            $this->write(
                'UPDATE 202_clicks SET rotator_id = ?, rule_id = ? WHERE click_id = ? AND click_time BETWEEN ? AND ?',
                'iiiii',
                [$route->rotatorId, $route->ruleRedirectId, $exit->clickId, ...$span]
            );
        }
        $offer = $exit->offer;
        if ($offer !== null) {
            // A click old enough to be summed is marked in the rewrite's
            // transaction (AttributionRollup rule 2).
            if (RollupDirty::hotPathRewriteNeedsMark($span[0])) {
                RollupDirty::click($this->conn, $exit->userId, $exit->clickId);
            }
            $this->write(
                'UPDATE 202_clicks AS c'
                    . ' LEFT JOIN 202_clicks_spy AS s ON (s.click_id = c.click_id AND s.user_id = c.user_id)'
                    . ' SET c.aff_campaign_id = ?, s.aff_campaign_id = ?, c.click_payout = ?, s.click_payout = ?'
                    . ' WHERE c.click_id = ? AND c.click_time BETWEEN ? AND ? AND c.click_lead = 0',
                'iissiii',
                [$offer->campaignId, $offer->campaignId, $offer->payout, $offer->payout, $exit->clickId, ...$span]
            );
        }
        if ($exit->clickedOut) {
            if ($exit->cloaking === null) {
                $this->write(
                    'UPDATE 202_clicks_record SET click_out = 1 WHERE click_id = ?',
                    'i',
                    [$exit->clickId]
                );
            } else {
                $this->write(
                    'UPDATE 202_clicks_record SET click_out = 1, click_cloaking = ? WHERE click_id = ?',
                    'ii',
                    [$exit->cloaking, $exit->clickId]
                );
            }
        }
        if ($redirectSiteUrlId !== null) {
            $this->write(
                'UPDATE 202_clicks_site SET click_outbound_site_url_id = ?, click_redirect_site_url_id = ?'
                    . ' WHERE click_id = ?',
                'iii',
                [$exit->outboundSiteUrlId, $redirectSiteUrlId(), $exit->clickId]
            );
        }

        return true;
    }

    /** Record the direct-link CPA tracker while the account still owns the click. */
    public function recordDirectLinkCpaTracker(int $userId, int $clickId, int $trackerId): void
    {
        (new MysqlConversionLedger($this->conn))->clickTransaction(
            $clickId,
            $userId,
            function (?array $locked) use ($userId, $clickId, $trackerId): void {
                if ($locked !== null && $this->accountsClickFirstTime($userId, $clickId) !== null) {
                    $this->write(
                        'INSERT INTO 202_cpa_trackers SET click_id = ?, tracker_id_public = ?',
                        'ii',
                        [$clickId, $trackerId]
                    );
                }
            }
        );
    }

    /**
     * A landing page's dcs.updateDataObj() (PageUpdate): the click's c1-c4
     * and keyword, under its lock, only while every row of it is the
     * account's and its latest visit is on $landingPageId, so a re-click to
     * another page ends that page's proof. False when refused.
     *
     * @param array<string, int> $ids 'c1'..'c4' and 'keyword' => their lookup ids
     */
    public function recordPageValues(int $userId, int $clickId, int $landingPageId, array $ids): bool
    {
        $columns = ['c1' => 'c1_id', 'c2' => 'c2_id', 'c3' => 'c3_id', 'c4' => 'c4_id'];
        if (array_diff_key($ids, $columns + ['keyword' => true]) !== []) {
            throw new LogicException('A page changes only a click\'s c1-c4 and keyword');
        }

        return (new MysqlConversionLedger($this->conn))->clickTransaction(
            $clickId,
            $userId,
            function (?array $locked) use ($userId, $clickId, $landingPageId, $ids, $columns): bool {
                if ($locked === null) {
                    return false;
                }
                $firstClickTime = $this->accountsClickFirstTime($userId, $clickId);
                if ($firstClickTime === null) {
                    return false;
                }
                $stmt = $this->conn->prepareWrite('SELECT c.landing_page_id FROM ' . LatestVisit::of('?') . ' AS c');
                $this->conn->bind($stmt, 'i', [$clickId]);
                $latest = $this->conn->fetchOne($stmt);
                if ($latest === null || self::intColumn($latest, 'landing_page_id') !== $landingPageId) {
                    return false;
                }
                if (RollupDirty::hotPathRewriteNeedsMark($firstClickTime)) {
                    RollupDirty::click($this->conn, $userId, $clickId);
                }
                $set = [];
                $values = [];
                foreach ($columns as $field => $column) {
                    if (isset($ids[$field])) {
                        $set[] = $column . ' = ?';
                        $values[] = $ids[$field];
                    }
                }
                if ($set !== []) {
                    $values[] = $clickId;
                    $this->write(
                        'UPDATE 202_clicks_tracking SET ' . implode(', ', $set) . ' WHERE click_id = ?',
                        str_repeat('i', count($values)),
                        $values
                    );
                }
                if (isset($ids['keyword'])) {
                    $this->write(
                        'UPDATE 202_clicks_advance SET keyword_id = ? WHERE click_id = ?',
                        'ii',
                        [$ids['keyword'], $clickId]
                    );
                }

                return true;
            }
        );
    }

    /**
     * The click tables purgeAccount() deletes a purged account's rows from:
     * what a visitor's browser told the page, not the click itself.
     * UserDataPurge's preview lists them.
     */
    public const ACCOUNT_PURGED_TABLES = [TableRegistry::CLICK_OPENAI_REFS];

    /**
     * Delete the account's rows of ACCOUNT_PURGED_TABLES, joined to its
     * clicks, inside UserDataPurge's transaction.
     */
    public function purgeAccount(int $userId): void
    {
        $this->write(
            'DELETE r FROM `' . TableRegistry::CLICK_OPENAI_REFS . '` AS r'
                . ' JOIN 202_clicks AS c ON c.click_id = r.click_id WHERE c.user_id = ?',
            'i',
            [$userId]
        );
    }

    /**
     * A landing page's ChatGPT Ads pixel browser reference (OpenAiBrowserRef):
     * $obref stored for the click, or with null the stored one removed (the
     * visitor withdrew consent on the page), under the click's lock and only
     * while every row of it is the account's and its latest visit is on
     * $landingPageId, as recordPageValues() asks. False when refused.
     */
    public function recordOpenAiRef(int $userId, int $clickId, int $landingPageId, ?string $obref, int $now): bool
    {
        return (new MysqlConversionLedger($this->conn))->clickTransaction(
            $clickId,
            $userId,
            function (?array $locked) use ($userId, $clickId, $landingPageId, $obref, $now): bool {
                if ($locked === null || $this->accountsClickFirstTime($userId, $clickId) === null) {
                    return false;
                }
                $stmt = $this->conn->prepareWrite('SELECT c.landing_page_id FROM ' . LatestVisit::of('?') . ' AS c');
                $this->conn->bind($stmt, 'i', [$clickId]);
                $latest = $this->conn->fetchOne($stmt);
                if ($latest === null || self::intColumn($latest, 'landing_page_id') !== $landingPageId) {
                    return false;
                }
                if ($obref === null) {
                    $this->write(
                        'DELETE r FROM 202_click_openai_refs AS r'
                            . ' JOIN 202_clicks AS c ON c.click_id = r.click_id AND c.user_id = ?'
                            . ' WHERE r.click_id = ? AND ' . LatestVisit::isLatest('c'),
                        'ii',
                        [$userId, $clickId]
                    );

                    return true;
                }
                $this->write(
                    'INSERT INTO 202_click_openai_refs (click_id, obref, recorded_at) VALUES (?, ?, ?)'
                        . ' ON DUPLICATE KEY UPDATE obref = VALUES(obref), recorded_at = VALUES(recorded_at)',
                    'isi',
                    [$clickId, $obref, max(0, $now)]
                );

                return true;
            }
        );
    }

    #[\Override]
    public function isAccountsClick(int $userId, int $clickId): bool
    {
        return $this->accountsClickFirstTime($userId, $clickId) !== null;
    }

    /**
     * A click re-clicked before 1.9.79 brought to the rule recordReClick()
     * writes by (ReClickBackfill): every row takes the first visit's traffic
     * source, cost and filtered and bot flags, and, when a row is a lead,
     * the lead and value leadValue() reads; the click's latest visit is
     * recorded and the click marked for the attribution rollup, under its
     * lock, in one transaction. Its report rows are the caller's to roll up,
     * after the commit. Run again, it writes the same values.
     *
     * A click whose rows name more than one account is left as it is
     * (`accounts`): no rule says whose source it keeps. `gone` is a click
     * with no rows (deleted since the caller found it), `one_visit` one with
     * a single row.
     *
     * @return array{outcome: 'repaired'|'accounts'|'gone'|'one_visit', tie: bool}
     *     tie: the click's latest second holds more than one of its rows
     */
    public function repairVisits(int $clickId): array
    {
        $ledger = new MysqlConversionLedger($this->conn);

        return $ledger->clickTransaction($clickId, null, function (?array $locked) use ($clickId): array {
            if ($locked === null) {
                return ['outcome' => 'gone', 'tie' => false];
            }
            $stmt = $this->conn->prepareWrite('SELECT user_id, click_time FROM 202_clicks WHERE click_id = ?');
            $this->conn->bind($stmt, 'i', [$clickId]);
            $users = [];
            $times = [];
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $users[self::intColumn($row, 'user_id')] = true;
                $times[] = self::intColumn($row, 'click_time');
            }
            if (count($users) > 1) {
                return ['outcome' => 'accounts', 'tie' => false];
            }
            if (count($times) < 2) {
                return ['outcome' => count($times) === 0 ? 'gone' : 'one_visit', 'tie' => false];
            }
            $latest = max($times);
            $tie = count(array_keys($times, $latest, true)) > 1;
            $arrival = $this->firstVisitArrival($clickId);
            $value = $this->leadValue($clickId);
            // Each table's rows named by click and the span of its visits, and
            // the UPDATE stopped at as many as were read: it reads and locks
            // nothing past them (the gap after the newest click's rows is
            // where new clicks go), nor any partition of 202_clicks outside
            // the span. The span, not a list of the visits' seconds: a click
            // re-clicked every minute for months has more seconds than a
            // statement takes placeholders (65,535), and its repair failed on
            // every run, holding the walk at it. The Spy view keeps a day, so
            // an older click has no rows there.
            $span = [min($times), max($times)];
            $spyRows = $this->rowCount('SELECT COUNT(*) AS n FROM 202_clicks_spy WHERE click_id = ?', 'i', [$clickId]);
            $source = [
                $arrival['ppc_account_id'], $arrival['click_cpc'], $arrival['click_filtered'], $arrival['click_bot'],
            ];
            $lead = $value === null ? [] : [$value['click_payout']];
            foreach ([[false, count($times)], [true, $spyRows]] as [$spy, $rows]) {
                if ($rows === 0) {
                    continue;
                }
                $sql = match (true) {
                    !$spy && $value === null => 'UPDATE 202_clicks SET ppc_account_id = ?, click_cpc = ?,'
                        . ' click_filtered = ?, click_bot = ? WHERE click_id = ? AND click_time BETWEEN ? AND ? LIMIT ?',
                    !$spy => 'UPDATE 202_clicks SET ppc_account_id = ?, click_cpc = ?, click_filtered = ?,'
                        . ' click_bot = ?, click_lead = 1, click_payout = ? WHERE click_id = ? AND click_time BETWEEN ? AND ?'
                        . ' LIMIT ?',
                    $value === null => 'UPDATE 202_clicks_spy SET ppc_account_id = ?, click_cpc = ?,'
                        . ' click_filtered = ?, click_bot = ? WHERE click_id = ? AND click_time BETWEEN ? AND ? LIMIT ?',
                    default => 'UPDATE 202_clicks_spy SET ppc_account_id = ?, click_cpc = ?, click_filtered = ?,'
                        . ' click_bot = ?, click_lead = 1, click_payout = ? WHERE click_id = ? AND click_time BETWEEN ? AND ?'
                        . ' LIMIT ?',
                };
                $this->write(
                    $sql,
                    'isii' . str_repeat('s', count($lead)) . 'iiii',
                    [...$source, ...$lead, $clickId, ...$span, $rows]
                );
            }
            LatestVisit::refresh($this->conn, $clickId);
            RollupDirty::click($this->conn, (int) array_key_first($users), $clickId);

            return ['outcome' => 'repaired', 'tie' => $tie];
        });
    }

    /**
     * Filter a click recorded as counted, after the fact, because
     * IPQualityScore scored its address as fraud (Prosper202\Fraud\IpqsScoring):
     * every row of it in 202_clicks and 202_clicks_spy, and its reason
     * (fraud_score), under its lock. False, writing nothing, for a click that
     * is not the account's, is already filtered (its first visit decides, as
     * a re-click copies it) or is a lead: a converting click is never left
     * filtered. Its report row is the caller's to roll up after the commit;
     * the attribution rollup sums no filter flag, so nothing is marked.
     */
    public function filterAsFraud(int $userId, int $clickId): bool
    {
        $ledger = new MysqlConversionLedger($this->conn);

        return $ledger->clickTransaction($clickId, $userId, function (?array $locked) use ($userId, $clickId): bool {
            if ($locked === null || self::intColumn($locked, 'click_lead') !== 0) {
                return false;
            }
            $times = $this->accountsClickTimes($userId, $clickId);
            if ($times === null || $this->firstVisitArrival($clickId)['click_filtered'] !== 0) {
                return false;
            }
            // Stopped at the rows read, so the UPDATE locks no gap past
            // them, where new clicks are inserted (as repairVisits()).
            $span = [min($times), max($times)];
            $spyRows = $this->rowCount(
                'SELECT COUNT(*) AS n FROM 202_clicks_spy WHERE click_id = ? AND user_id = ?',
                'ii',
                [$clickId, $userId]
            );
            $this->write(
                'UPDATE 202_clicks SET click_filtered = 1'
                    . ' WHERE click_id = ? AND user_id = ? AND click_time BETWEEN ? AND ? LIMIT ?',
                'iiiii',
                [$clickId, $userId, ...$span, count($times)]
            );
            if ($spyRows > 0) {
                $this->write(
                    'UPDATE 202_clicks_spy SET click_filtered = 1'
                        . ' WHERE click_id = ? AND user_id = ? AND click_time BETWEEN ? AND ? LIMIT ?',
                    'iiiii',
                    [$clickId, $userId, ...$span, $spyRows]
                );
            }
            // A reason left by an earlier filter that a conversion lifted is replaced.
            $this->write(
                'INSERT INTO 202_clicks_filter_reason (click_id, filter_reason, entry_id) VALUES (?, ?, 0)'
                    . ' ON DUPLICATE KEY UPDATE filter_reason = VALUES(filter_reason), entry_id = 0',
                'is',
                [$clickId, \Prosper202\Click\Filter\ClickFilterVerdict::FRAUD_SCORE]
            );

            return true;
        });
    }

    /**
     * Undo filterAsFraud(): the account says the score was wrong
     * (Prosper202\Fraud\FraudVerdictUndo). Every row of the click in
     * 202_clicks and 202_clicks_spy counts again and its reason is removed,
     * under its lock. False, writing nothing, for a click that is not the
     * account's or whose reason is not fraud_score: a click one of the
     * account's own rules filtered is not this method's. Its report row is
     * the caller's to roll up after the commit, as filterAsFraud()'s is.
     * What its conversions were held back from an ad platform for is gone,
     * so they are queued again (BotHold).
     */
    public function unfilterFraud(int $userId, int $clickId): bool
    {
        $ledger = new MysqlConversionLedger($this->conn);

        return $ledger->clickTransaction($clickId, $userId, function (?array $locked) use ($userId, $clickId): bool {
            if ($locked === null) {
                return false;
            }
            $times = $this->accountsClickTimes($userId, $clickId);
            $reasons = $this->rowCount(
                'SELECT COUNT(*) AS n FROM 202_clicks_filter_reason WHERE click_id = ? AND filter_reason = ?',
                'is',
                [$clickId, \Prosper202\Click\Filter\ClickFilterVerdict::FRAUD_SCORE]
            );
            if ($times === null || $reasons === 0) {
                return false;
            }
            $span = [min($times), max($times)];
            $spyRows = $this->rowCount(
                'SELECT COUNT(*) AS n FROM 202_clicks_spy WHERE click_id = ? AND user_id = ?',
                'ii',
                [$clickId, $userId]
            );
            $this->write(
                'UPDATE 202_clicks SET click_filtered = 0'
                    . ' WHERE click_id = ? AND user_id = ? AND click_time BETWEEN ? AND ? LIMIT ?',
                'iiiii',
                [$clickId, $userId, ...$span, count($times)]
            );
            if ($spyRows > 0) {
                $this->write(
                    'UPDATE 202_clicks_spy SET click_filtered = 0'
                        . ' WHERE click_id = ? AND user_id = ? AND click_time BETWEEN ? AND ? LIMIT ?',
                    'iiiii',
                    [$clickId, $userId, ...$span, $spyRows]
                );
            }
            $this->write(
                'DELETE FROM 202_clicks_filter_reason WHERE click_id = ? AND filter_reason = ?',
                'is',
                [$clickId, \Prosper202\Click\Filter\ClickFilterVerdict::FRAUD_SCORE]
            );
            // A conversion held back for the score is sent now, checked again.
            \Prosper202\Conversion\BotHold::verdictLifted($this->conn, $userId, $clickId, time());

            return true;
        });
    }

    /**
     * Before a click's filter flag is cleared because it converted: a
     * filtered click that is no bot and has no reason recorded gets the
     * marker ClickFilterVerdict::NOT_RECORDED, since the flag was the only
     * thing that said it was filtered (Prosper202\Conversion\BotHold reads
     * it). A failure costs the marker, logged, never the conversion, unless
     * it ended the caller's transaction.
     */
    public function keepUnrecordedVerdict(int $clickId): void
    {
        try {
            $stmt = $this->conn->prepareWrite('SELECT 1 AS unrecorded FROM ' . FirstVisit::of('?') . ' AS c'
                . ' LEFT JOIN 202_clicks_filter_reason AS fr ON fr.click_id = c.click_id'
                . ' WHERE c.click_filtered <> 0 AND c.click_bot = 0 AND fr.click_id IS NULL');
            $this->conn->bind($stmt, 'i', [$clickId]);
            if ($this->conn->fetchOne($stmt) === null) {
                return;
            }
            $this->write(
                'INSERT INTO 202_clicks_filter_reason (click_id, filter_reason, entry_id) VALUES (?, ?, 0)'
                    . ' ON DUPLICATE KEY UPDATE filter_reason = filter_reason',
                'is',
                [$clickId, \Prosper202\Click\Filter\ClickFilterVerdict::NOT_RECORDED]
            );
        } catch (\Throwable $e) {
            if (Connection::isRetryableLockError($e) || $this->conn->isRollbackOnly()) {
                throw $e;
            }
            error_log('Prosper202 click filter: click ' . $clickId . ' was filtered for a reason nothing recorded, and that was not noted'
                . ' before it was counted for its conversion: ' . $e->getMessage());
        }
    }

    /**
     * The tracking template's hit (pt.php) found a click the page's script
     * recorded first (ParallelTrackingClick): the template brings what the
     * page's URL does not (its tracker's traffic source, cost and text ad,
     * keyword, c1-c4, the source's variables, UTMs and publisher), and fills
     * only what the click has none of; only a bid the template names ($bidNamed)
     * replaces the cost, which the page can have taken from the tracker's CPC.
     * An advanced page's click also takes the
     * tracker's campaign with its payout, and its cloaking setting, while the
     * visitor has chosen no offer and nothing has converted. Under the
     * click's lock, as every ledger writer takes it, and only on the
     * account's own click; marked for the rollup.
     */
    public function fillFromTemplate(ClickRecord $template, bool $bidNamed): void
    {
        $clickId = $template->clickId;
        $userId = $template->userId;
        $ledger = new MysqlConversionLedger($this->conn);
        $ledger->clickTransaction($clickId, $userId, function (?array $locked) use ($template, $bidNamed, $clickId, $userId): void {
            if ($locked === null || $this->accountsClickFirstTime($userId, $clickId) === null) {
                return;
            }
            // The Spy row first, by what 202_clicks still lacks: its own cost has two decimals, so a small one reads 0.
            // A campaign brings its payout; an assignment reads the values the ones before it set, so it goes last.
            $values = [
                $template->ppcAccountId, (int) $bidNamed, $template->clickCpc, $template->clickPayout,
                $template->affCampaignId, $clickId, $userId,
            ];
            $this->write(
                'UPDATE 202_clicks_spy AS s JOIN 202_clicks AS c ON (c.click_id = s.click_id AND c.user_id = s.user_id)'
                    . ' SET s.ppc_account_id = IF(c.ppc_account_id = 0, ?, s.ppc_account_id),'
                    . ' s.click_cpc = IF(c.click_cpc = 0 OR ? = 1, ?, s.click_cpc),'
                    . ' s.click_payout = IF(c.aff_campaign_id = 0 AND c.click_lead = 0, ?, s.click_payout),'
                    . ' s.aff_campaign_id = IF(c.aff_campaign_id = 0 AND c.click_lead = 0, ?, s.aff_campaign_id)'
                    . ' WHERE s.click_id = ? AND s.user_id = ? AND ' . LatestVisit::isLatest('c'),
                'iissiii',
                $values
            );
            $this->write(
                'UPDATE 202_clicks SET ppc_account_id = IF(ppc_account_id = 0, ?, ppc_account_id),'
                    . ' click_cpc = IF(click_cpc = 0 OR ? = 1, ?, click_cpc),'
                    . ' click_payout = IF(aff_campaign_id = 0 AND click_lead = 0, ?, click_payout),'
                    . ' aff_campaign_id = IF(aff_campaign_id = 0 AND click_lead = 0, ?, aff_campaign_id)'
                    . ' WHERE click_id = ? AND user_id = ?',
                'iissiii',
                $values
            );
            $this->write(
                'UPDATE 202_clicks_record AS r JOIN 202_clicks AS c ON (c.click_id = r.click_id AND c.user_id = ?)'
                    . ' SET r.click_cloaking = ?'
                    . ' WHERE r.click_id = ? AND r.click_cloaking = ? AND r.click_out = 0'
                    . ' AND ' . LatestVisit::isLatest('c'),
                'iiii',
                [$userId, $template->clickCloaking, $clickId, ClickCloaking::CAMPAIGN_DECIDES]
            );
            $this->write(
                'UPDATE 202_clicks_advance SET keyword_id = IF(keyword_id = 0, ?, keyword_id),'
                    . ' text_ad_id = IF(text_ad_id = 0, ?, text_ad_id) WHERE click_id = ?',
                'iii',
                [$template->keywordId, $template->textAdId, $clickId]
            );
            // A click with no c1 names the empty value's row, so that row is as good as none.
            $this->write(
                'UPDATE 202_clicks_tracking AS t JOIN 202_clicks AS c ON (c.click_id = t.click_id AND c.user_id = ?) SET'
                    . ' t.c1_id = IF(t.c1_id = 0 OR EXISTS(SELECT 1 FROM 202_tracking_c1 AS v WHERE v.c1_id = t.c1_id'
                    . " AND v.c1 = ''), ?, t.c1_id),"
                    . ' t.c2_id = IF(t.c2_id = 0 OR EXISTS(SELECT 1 FROM 202_tracking_c2 AS v WHERE v.c2_id = t.c2_id'
                    . " AND v.c2 = ''), ?, t.c2_id),"
                    . ' t.c3_id = IF(t.c3_id = 0 OR EXISTS(SELECT 1 FROM 202_tracking_c3 AS v WHERE v.c3_id = t.c3_id'
                    . " AND v.c3 = ''), ?, t.c3_id),"
                    . ' t.c4_id = IF(t.c4_id = 0 OR EXISTS(SELECT 1 FROM 202_tracking_c4 AS v WHERE v.c4_id = t.c4_id'
                    . " AND v.c4 = ''), ?, t.c4_id)"
                    . ' WHERE t.click_id = ? AND ' . LatestVisit::isLatest('c'),
                'iiiiii',
                [$userId, $template->c1Id, $template->c2Id, $template->c3Id, $template->c4Id, $clickId]
            );
            if ($template->variableSetId !== 0) {
                $this->write(
                    'UPDATE 202_clicks_variable AS v JOIN 202_clicks AS c ON (c.click_id = v.click_id AND c.user_id = ?)'
                        . ' SET v.variable_set_id = ? WHERE v.click_id = ? AND v.variable_set_id = 0'
                        . ' AND ' . LatestVisit::isLatest('c'),
                    'iii',
                    [$userId, $template->variableSetId, $clickId]
                );
            }
            $this->write(
                'UPDATE 202_google AS g JOIN 202_clicks AS c ON (c.click_id = g.click_id AND c.user_id = ?) SET'
                    . ' g.utm_source_id = IF(g.utm_source_id = 0, ?, g.utm_source_id),'
                    . ' g.utm_medium_id = IF(g.utm_medium_id = 0, ?, g.utm_medium_id),'
                    . ' g.utm_campaign_id = IF(g.utm_campaign_id = 0, ?, g.utm_campaign_id),'
                    . ' g.utm_term_id = IF(g.utm_term_id = 0, ?, g.utm_term_id),'
                    . ' g.utm_content_id = IF(g.utm_content_id = 0, ?, g.utm_content_id)'
                    . ' WHERE g.click_id = ? AND ' . LatestVisit::isLatest('c'),
                'iiiiiii',
                [
                    $userId, $template->utmSourceId, $template->utmMediumId, $template->utmCampaignId,
                    $template->utmTermId, $template->utmContentId, $clickId,
                ]
            );
            // A granted publisher (PublisherCredit) is credited once; an earlier credit stands.
            if ($template->publisherUserId !== 0) {
                $this->write(
                    'INSERT INTO 202_clicks_publisher (click_id, publisher_user_id, tracker_id_public) VALUES (?, ?, ?)'
                        . ' ON DUPLICATE KEY UPDATE publisher_user_id = publisher_user_id',
                    'iii',
                    [$clickId, $template->publisherUserId, $template->publisherTrackerPublicId]
                );
            }
            RollupDirty::click($this->conn, $userId, $clickId);
        });
    }

    /**
     * The time of the click's first row when every row is the account's;
     * null when it has none or one is another's. Not locked: a click's
     * account never changes, and FOR UPDATE on the non-unique click_id key
     * would hold the gap after it, where new clicks are inserted, until the
     * exit commits.
     */
    private function accountsClickFirstTime(int $userId, int $clickId): ?int
    {
        $times = $this->accountsClickTimes($userId, $clickId);

        return $times === null ? null : min($times);
    }

    /**
     * The times of the click's rows when every row is the account's; null
     * when it has none or one is another's. Not locked, as above.
     *
     * @return non-empty-list<int>|null
     */
    private function accountsClickTimes(int $userId, int $clickId): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT user_id, click_time FROM 202_clicks WHERE click_id = ?');
        $this->conn->bind($stmt, 'i', [$clickId]);
        $times = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            if (self::intColumn($row, 'user_id') !== $userId) {
                return null;
            }
            $times[] = self::intColumn($row, 'click_time');
        }

        return $times === [] ? null : $times;
    }

    /**
     * The first visit's traffic source, cost and filtered and bot flags.
     *
     * @return array{ppc_account_id: int, click_cpc: string, click_filtered: int, click_bot: int}
     */
    private function firstVisitArrival(int $clickId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT fv.ppc_account_id, fv.click_cpc, fv.click_filtered, fv.click_bot FROM '
                . FirstVisit::of('?') . ' AS fv'
        );
        $this->conn->bind($stmt, 'i', [$clickId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new LogicException("Click {$clickId} has no first visit under its lock");
        }
        $cpc = $row['click_cpc'] ?? null;
        if (!is_string($cpc) || preg_match('/\A-?\d+(?:\.\d+)?\z/', $cpc) !== 1) {
            throw new \UnexpectedValueException('202_clicks.click_cpc read as ' . get_debug_type($cpc));
        }
        $flags = [];
        foreach (['click_filtered', 'click_bot'] as $column) {
            $flags[$column] = self::intColumn($row, $column);
            if ($flags[$column] !== 0 && $flags[$column] !== 1) {
                throw new \UnexpectedValueException("202_clicks.$column read as {$flags[$column]}");
            }
        }

        return [
            'ppc_account_id' => self::intColumn($row, 'ppc_account_id'), 'click_cpc' => $cpc,
            'click_filtered' => $flags['click_filtered'], 'click_bot' => $flags['click_bot'],
        ];
    }

    /**
     * The click's lead and value when it is a lead: what the ledger's
     * recompute writes to every row it has (MysqlConversionLedger::recompute()),
     * from the latest visit that is a lead (a row written since the last
     * recompute is none), as ensureManaged() takes a pre-ledger lead's. Null
     * when no row is a lead.
     *
     * @return array{click_lead: int, click_payout: string}|null
     */
    private function leadValue(int $clickId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT c.click_payout FROM 202_clicks AS c'
            . ' LEFT JOIN 202_clicks_rotator AS r ON r.click_id = c.click_id'
            . ' WHERE c.click_id = ? AND c.click_lead = 1 ' . LatestVisit::orderBy('c', 'r') . ' LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$clickId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $payout = $row['click_payout'] ?? null;
        if (!is_string($payout) || preg_match('/\A-?\d+(?:\.\d+)?\z/', $payout) !== 1) {
            throw new \UnexpectedValueException('202_clicks.click_payout read as ' . get_debug_type($payout));
        }

        return ['click_lead' => 1, 'click_payout' => $payout];
    }

    /**
     * A new click's own traffic source, cost and filtered and bot flags.
     *
     * @return array{ppc_account_id: int, click_cpc: string, click_filtered: int, click_bot: int}
     */
    private static function arrivalOf(ClickRecord $click): array
    {
        return [
            'ppc_account_id' => $click->ppcAccountId, 'click_cpc' => $click->clickCpc,
            'click_filtered' => $click->clickFiltered, 'click_bot' => $click->clickBot,
        ];
    }

    /** Whether the offer's campaign and the rotator, its rule and redirect, are the exit's account's. */
    private function namesTheAccountsRecords(ClickExit $exit): bool
    {
        if ($exit->landingPageId !== null) {
            // A proof for an earlier landing page must not authorize an exit
            // after a re-click has moved this click to another page. This is
            // read under the click lock held by recordExit().
            $sql =
                'SELECT c.landing_page_id FROM ' . LatestVisit::of('?') . ' AS c'
                    . ' JOIN 202_landing_pages AS lp ON lp.landing_page_id = c.landing_page_id'
                    . ' AND lp.user_id = c.user_id AND (? = 1 OR lp.landing_page_deleted = 0)'
                    . ' WHERE c.user_id = ? AND lp.landing_page_id = ?';
            $types = 'iiii';
            $values = [$exit->clickId, $exit->deletedRecordsCount ? 1 : 0, $exit->userId, $exit->landingPageId];
            $offer = $exit->offer;
            if ($offer !== null) {
                // A simple page can only send its own campaign; an advanced
                // page may send any campaign of its account.
                $sql .= ' AND (lp.landing_page_type = 1 OR lp.aff_campaign_id = ?)';
                $types .= 'i';
                $values[] = $offer->campaignId;
            }
            $stmt = $this->conn->prepareWrite($sql);
            $this->conn->bind($stmt, $types, $values);
            if ($this->conn->fetchOne($stmt) === null) {
                return false;
            }
        }
        $offer = $exit->offer;
        if ($offer !== null) {
            $stmt = $this->conn->prepareWrite(
                'SELECT aff_campaign_id FROM 202_aff_campaigns WHERE aff_campaign_id = ? AND user_id = ?'
                    . ($exit->landingPageId !== null && !$exit->deletedRecordsCount ? ' AND aff_campaign_deleted = 0' : '')
            );
            $this->conn->bind($stmt, 'ii', [$offer->campaignId, $exit->userId]);
            if ($this->conn->fetchOne($stmt) === null) {
                return false;
            }
        }
        $route = $exit->rotator;
        if ($route !== null) {
            $stmt = $this->conn->prepareWrite(
                'SELECT r.id, ru.id AS rule_id, rr.id AS redirect_id FROM 202_rotators AS r'
                    . ' LEFT JOIN 202_rotator_rules AS ru ON (ru.id = ? AND ru.rotator_id = r.id)'
                    . ' LEFT JOIN 202_rotator_rules_redirects AS rr ON (rr.id = ? AND rr.rule_id = ?)'
                    . ' WHERE r.id = ? AND r.user_id = ?'
            );
            $this->conn->bind(
                $stmt,
                'iiiii',
                [$route->ruleId, $route->ruleRedirectId, $route->ruleId, $route->rotatorId, $exit->userId]
            );
            $row = $this->conn->fetchOne($stmt);
            if ($row === null) {
                return false;
            }
            if ($route->ruleId !== 0 && ($row['rule_id'] ?? null) === null) {
                return false;
            }
            if ($route->ruleRedirectId !== 0 && ($row['redirect_id'] ?? null) === null) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $row */
    private static function intColumn(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?\d+\z/', $value) === 1) {
            return (int) $value;
        }
        throw new \UnexpectedValueException("202_clicks.$column read as " . get_debug_type($value));
    }

    /**
     * 202_clicks (with the route, 0 off the redirector) and its 202_clicks_spy
     * copy, with the traffic source, cost and filtered and bot flags given
     * (the record's for a new click, the first visit's for a re-click) and
     * the lead and value given (none and the record's payout, or the click's
     * own when a re-click is of a lead).
     *
     * @param array{ppc_account_id: int, click_cpc: string, click_filtered: int, click_bot: int} $arrival
     * @param array{click_lead: int, click_payout: string} $value
     */
    private function writeClickRows(ClickRecord $click, array $arrival, array $value): void
    {
        $this->insertClickRow($click, $arrival, $value);
        $this->insertSpyRow($click, $arrival, $value);
    }

    /**
     * A re-click's rows as writeClickRows() writes them, except in a table
     * where the click already has a row at the record's second: there the
     * click's rows at that click_time are rewritten with what the visit sets
     * (campaign, landing page, payout, route, the arrival and value given),
     * and none is added. No key tells a click's visits apart but their time
     * (LatestVisit), so a second row in that second would be a second
     * latest visit, counted again by every per-row sum. Two requests in one
     * second are the same visit as far as any reader can tell; the one
     * written last is the visit. Known limit: a postback naming the earlier
     * request's campaign is then refused (p202ClickVisitedCampaign()).
     *
     * The rows are counted with a plain read: the click's lock, taken first,
     * is taken by every writer of its rows, so the read sees each committed
     * before it. Click and time name one partition of 202_clicks, and the
     * UPDATE stops at the rows counted (LIMIT), so it reads and locks
     * nothing past them: the index gap after the newest click's rows is
     * where new clicks go.
     *
     * @param array{ppc_account_id: int, click_cpc: string, click_filtered: int, click_bot: int} $arrival
     * @param array{click_lead: int, click_payout: string} $value
     */
    private function writeVisitRows(ClickRecord $click, array $arrival, array $value): void
    {
        $route = [$click->rotator->rotatorId ?? 0, $click->rotator->ruleRedirectId ?? 0];
        $visit = [
            $click->affCampaignId, $click->landingPageId, $arrival['ppc_account_id'], $arrival['click_cpc'],
            $value['click_payout'], $value['click_lead'], $arrival['click_filtered'], $arrival['click_bot'],
            $click->clickAlp,
        ];
        $at = [$click->clickId, $click->userId, $click->clickTime];

        $rows = $this->rowCount(
            'SELECT COUNT(*) AS n FROM 202_clicks WHERE click_id = ? AND user_id = ? AND click_time = ?',
            'iii',
            $at
        );
        if ($rows === 0) {
            $this->insertClickRow($click, $arrival, $value);
        } else {
            $this->write(
                'UPDATE 202_clicks SET aff_campaign_id = ?, landing_page_id = ?, ppc_account_id = ?, click_cpc = ?,'
                    . ' click_payout = ?, click_lead = ?, click_filtered = ?, click_bot = ?, click_alp = ?,'
                    . ' rotator_id = ?, rule_id = ? WHERE click_id = ? AND user_id = ? AND click_time = ? LIMIT ?',
                'iiissiiiiiiiiii',
                [...$visit, ...$route, ...$at, $rows]
            );
        }

        $rows = $this->rowCount(
            'SELECT COUNT(*) AS n FROM 202_clicks_spy WHERE click_id = ? AND user_id = ? AND click_time = ?',
            'iii',
            $at
        );
        if ($rows === 0) {
            $this->insertSpyRow($click, $arrival, $value);
        } else {
            $this->write(
                'UPDATE 202_clicks_spy SET aff_campaign_id = ?, landing_page_id = ?, ppc_account_id = ?,'
                    . ' click_cpc = ?, click_payout = ?, click_lead = ?, click_filtered = ?, click_bot = ?,'
                    . ' click_alp = ? WHERE click_id = ? AND user_id = ? AND click_time = ? LIMIT ?',
                'iiissiiiiiiii',
                [...$visit, ...$at, $rows]
            );
        }
    }

    /** @param list<int|string> $values */
    private function rowCount(string $sql, string $types, array $values): int
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, $types, $values);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new \UnexpectedValueException('A COUNT(*) answered no row: ' . $sql);
        }

        return self::intColumn($row, 'n');
    }

    /**
     * LatestVisit::refresh(), or, while the 1.9.79 upgrade has not created
     * its table, a log line: rtr.php does not ask whether the database is
     * upgraded, so this code can run first. The visit is kept, and the click
     * counts at each of its visits, as every re-click from before 1.9.79
     * does, until ReClickBackfill records it: the click is older than the
     * table, and the upgrade marks the newest click for the backfill after
     * creating the table. Any other failure fails the re-click.
     */
    private function recordLatestVisit(int $clickId): void
    {
        try {
            LatestVisit::refresh($this->conn, $clickId);
        } catch (\RuntimeException $e) {
            if (!LatestVisit::tableMissing($e)) {
                throw $e;
            }
            error_log('p202 re-click: click ' . $clickId . ' was re-clicked before the 1.9.79 upgrade created '
                . TableRegistry::CLICK_LATEST_VISITS . '; its visit is stored, and the upgrade\'s backfill records'
                . ' which visit is its latest. Until then the reports count it at each visit. Run the upgrade.');
        }
    }

    /**
     * The click's ad click ids and UTM values, or, while the upgrade has not
     * added the ids beside the gclid (AdClickIdColumns), the row without the
     * ones it lacks: the 1.9.79 ids without the 1.9.80 oppref, or the gclid
     * alone. dl.php and the landing pages do not ask whether the database is
     * upgraded either. A statement the server will not prepare changes
     * nothing, so the transaction stands and the row is written after; a
     * click that came with an id says in the log that it was not kept. Any
     * other failure fails the click.
     */
    private function writeGoogleRow(ClickRecord $click): void
    {
        try {
            $this->write(
                'INSERT INTO 202_google (click_id, gclid, gbraid, wbraid, ttclid, msclkid, fbclid, oppref,'
                    . ' utm_source_id, utm_medium_id, utm_campaign_id, utm_term_id, utm_content_id)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'isssssssiiiii',
                [
                    $click->clickId, $click->gclid, $click->gbraid, $click->wbraid, $click->ttclid,
                    $click->msclkid, $click->fbclid, $click->oppref, $click->utmSourceId, $click->utmMediumId,
                    $click->utmCampaignId, $click->utmTermId, $click->utmContentId,
                ]
            );
            $this->writeAdClickIdRows($click);

            return;
        } catch (\RuntimeException $e) {
            if (!AdClickIdColumns::missing($e)) {
                throw $e;
            }
            $missing = $e;
        }
        $ids = [
            'gbraid' => $click->gbraid, 'wbraid' => $click->wbraid, 'ttclid' => $click->ttclid,
            'msclkid' => $click->msclkid, 'fbclid' => $click->fbclid, 'oppref' => $click->oppref,
        ];
        if (AdClickIdColumns::missingSince1980($missing)) {
            try {
                $this->write(
                    'INSERT INTO 202_google (click_id, gclid, gbraid, wbraid, ttclid, msclkid, fbclid, utm_source_id,'
                        . ' utm_medium_id, utm_campaign_id, utm_term_id, utm_content_id)'
                        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'issssssiiiii',
                    [
                        $click->clickId, $click->gclid, $click->gbraid, $click->wbraid, $click->ttclid,
                        $click->msclkid, $click->fbclid, $click->utmSourceId, $click->utmMediumId,
                        $click->utmCampaignId, $click->utmTermId, $click->utmContentId,
                    ]
                );
                $this->logDroppedAdClickIds(
                    $click,
                    array_intersect_key($ids, array_flip(AdClickIdColumns::ADDED_IN_1_9_80))
                );
                $this->writeAdClickIdRows($click);

                return;
            } catch (\RuntimeException $e) {
                if (!AdClickIdColumns::missing($e)) {
                    throw $e;
                }
            }
        }
        $this->logDroppedAdClickIds($click, $ids);
        $this->write(
            'INSERT INTO 202_google (click_id, gclid, utm_source_id, utm_medium_id, utm_campaign_id,'
                . ' utm_term_id, utm_content_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
            'isiiiii',
            [
                $click->clickId, $click->gclid, $click->utmSourceId, $click->utmMediumId,
                $click->utmCampaignId, $click->utmTermId, $click->utmContentId,
            ]
        );
    }

    /** @param array<string, string> $ids the ones the row could not keep, by name */
    private function logDroppedAdClickIds(ClickRecord $click, array $ids): void
    {
        $dropped = array_keys(array_filter($ids, static fn (string $id): bool => $id !== ''));
        if ($dropped !== []) {
            error_log('p202 click: click ' . $click->clickId . ' is stored without the ' . implode(', ', $dropped)
                . ' it came with: the upgrade has not added the 202_google columns yet. Run the upgrade.');
        }
    }

    /**
     * @param array{ppc_account_id: int, click_cpc: string, click_filtered: int, click_bot: int} $arrival
     * @param array{click_lead: int, click_payout: string} $value
     */
    private function insertClickRow(ClickRecord $click, array $arrival, array $value): void
    {
        $this->write(
            'INSERT INTO 202_clicks (click_id, user_id, aff_campaign_id, landing_page_id, ppc_account_id,'
                . ' click_cpc, click_payout, click_lead, click_filtered, click_bot, click_alp, click_time,'
                . ' rotator_id, rule_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'iiiiissiiiiiii',
            [
                $click->clickId, $click->userId, $click->affCampaignId, $click->landingPageId,
                $arrival['ppc_account_id'], $arrival['click_cpc'], $value['click_payout'], $value['click_lead'],
                $arrival['click_filtered'], $arrival['click_bot'], $click->clickAlp, $click->clickTime,
                // rule_id holds the rule's redirect, as it always has.
                $click->rotator->rotatorId ?? 0, $click->rotator->ruleRedirectId ?? 0,
            ]
        );
    }

    /**
     * @param array{ppc_account_id: int, click_cpc: string, click_filtered: int, click_bot: int} $arrival
     * @param array{click_lead: int, click_payout: string} $value
     */
    private function insertSpyRow(ClickRecord $click, array $arrival, array $value): void
    {
        $this->write(
            'INSERT INTO 202_clicks_spy (click_id, user_id, aff_campaign_id, landing_page_id, ppc_account_id,'
                . ' click_cpc, click_payout, click_lead, click_filtered, click_bot, click_alp, click_time)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'iiiiissiiiii',
            [
                $click->clickId, $click->userId, $click->affCampaignId, $click->landingPageId,
                $arrival['ppc_account_id'], $arrival['click_cpc'], $value['click_payout'], $value['click_lead'],
                $arrival['click_filtered'], $arrival['click_bot'], $click->clickAlp, $click->clickTime,
            ]
        );
    }

    private static function hasFilterReason(ClickRecord $click): bool
    {
        return $click->clickFiltered === 1 && $click->clickFilterReason !== '';
    }

    /**
     * Why a filtered click is filtered (202_clicks_filter_reason), written once
     * the click is committed and outside its transaction: the row is the
     * reason's only, so a failure (the table not there yet while an upgrade
     * waits) costs the reason, logged, and never the click, which then reads
     * as "not recorded". A re-click keeps its first visit's filter flag, and
     * so its reason.
     */
    private function recordFilterReason(ClickRecord $click): void
    {
        if (!self::hasFilterReason($click)) {
            return;
        }
        try {
            $this->recordIfClickExists(
                $click,
                self::FILTER_REASON_INSERT . ' VALUES (?, ?, ?)',
                'isi',
                [$click->clickId, $click->clickFilterReason, $click->clickFilterEntryId]
            );
        } catch (\Throwable $e) {
            error_log('Prosper202 click filter: click ' . $click->clickId . '\'s filter reason ('
                . $click->clickFilterReason . ') was not recorded: ' . $e->getMessage());
        }
    }

    /**
     * Which clicks carry each ad click id (AdClickIdIndex): a row for each
     * id the click's 202_google row keeps, in the click's transaction, for a
     * postback that sends one back and no SubID. Nothing while the 1.9.80
     * upgrade has not made the table: a statement the server will not
     * prepare changes nothing, and the upgrade writes the rows. Any other
     * failure fails the click, as the 202_google row's does.
     */
    private function writeAdClickIdRows(ClickRecord $click): void
    {
        $hashes = [];
        $ids = [
            $click->gclid, $click->gbraid, $click->wbraid, $click->ttclid, $click->msclkid, $click->fbclid,
            $click->oppref,
        ];
        foreach ($ids as $id) {
            if ($id !== '') {
                $hashes[AdClickIdIndex::hash($id)] = true;
            }
        }
        if ($hashes === []) {
            return;
        }
        $values = [];
        foreach (array_keys($hashes) as $hash) {
            $values[] = $click->clickId;
            // As hexadecimal: the bytes are not text, and a server may refuse them as a string.
            $values[] = bin2hex((string) $hash);
        }
        try {
            $this->write(
                'INSERT IGNORE INTO 202_clicks_ad_ids (click_id, id_hash) VALUES '
                    . implode(', ', array_fill(0, count($hashes), '(?, UNHEX(?))')),
                str_repeat('is', count($hashes)),
                $values
            );
        } catch (\RuntimeException $e) {
            if (!AdClickIdIndex::tableMissing($e)) {
                throw $e;
            }
        }
    }

    /**
     * The publisher a publisher link credits (202_clicks_publisher), written as
     * the filter reason is: after the click commits, a failure logged and never
     * the click's. A re-click keeps its first visit's credit.
     */
    private function recordPublisher(ClickRecord $click): void
    {
        if ($click->publisherUserId === 0) {
            return;
        }
        try {
            $this->recordIfClickExists(
                $click,
                'INSERT INTO 202_clicks_publisher (click_id, publisher_user_id, tracker_id_public) VALUES (?, ?, ?)',
                'iii',
                [$click->clickId, $click->publisherUserId, $click->publisherTrackerPublicId]
            );
        } catch (\Throwable $e) {
            error_log('Prosper202 publisher credit: click ' . $click->clickId . '\'s publisher (user '
                . $click->publisherUserId . ') was not recorded: ' . $e->getMessage());
        }
    }

    /** @param list<int|string|null> $values */
    private function recordIfClickExists(ClickRecord $click, string $sql, string $types, array $values): void
    {
        // Serialize late side rows with deletion, even at READ COMMITTED
        // when a missing credit or reason does not take a gap lock.
        $ledger = new MysqlConversionLedger($this->conn);
        $ledger->clickTransaction($click->clickId, $click->userId, function (?array $locked) use ($sql, $types, $values): void {
            if ($locked !== null) {
                $this->write($sql, $types, $values);
            }
        });
    }

    /**
     * The request headers bot checks read (RequestHeaderFlags), written as the
     * publisher is: after the click commits, a failure logged and never the
     * click's. Until the 1.9.80 upgrade makes the table, nothing is written.
     * A re-click keeps its first visit's. recorded_at is the click's time,
     * which RequestFlagsRetention ages the row by.
     */
    private function recordRequestFlags(ClickRecord $click): void
    {
        $flags = $click->requestFlags;
        if ($flags === null) {
            return;
        }
        try {
            $this->recordIfClickExists(
                $click,
                'INSERT INTO 202_click_request_flags (' . self::REQUEST_FLAG_COLUMNS . ')'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiiiiiiiisi',
                self::requestFlagValues($click, $flags)
            );
        } catch (\Throwable $e) {
            if (self::tableMissing($e, TableRegistry::CLICK_REQUEST_FLAGS)) {
                return;
            }
            error_log('Prosper202 request flags: click ' . $click->clickId . '\'s request headers were not recorded: '
                . $e->getMessage());
        }
    }

    /**
     * The AI agent the click came from (ClickAgent), written as the request
     * headers are: after the click commits, a failure logged and never the
     * click's. Until the 1.9.80 upgrade makes the table, nothing is written.
     * A re-click keeps its first visit's.
     */
    private function recordAgent(ClickRecord $click): void
    {
        if ($click->agent === null) {
            return;
        }
        try {
            $this->recordIfClickExists(
                $click,
                'INSERT INTO 202_click_agents (click_id, agent_id, proof) VALUES (?, ?, ?)',
                'iii',
                [$click->clickId, $click->agent->agentId, $click->agent->proof()]
            );
        } catch (\Throwable $e) {
            if (self::tableMissing($e, TableRegistry::CLICK_AGENTS)) {
                return;
            }
            error_log('Prosper202 agents: click ' . $click->clickId . '\'s agent was not recorded: '
                . $e->getMessage());
        }
    }

    private static function tableMissing(\Throwable $e, string $table): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (
                Connection::isMysqlError($current, 1146, '')
                && str_contains($current->getMessage(), $table)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * When the click's landing page last had a click (LandingPageLastSeen),
     * written as the filter reason is: after the click commits, a failure
     * logged and never the click's.
     */
    private function recordLastSeen(ClickRecord $click): void
    {
        if ($click->landingPageId < 1) {
            return;
        }
        try {
            (new LandingPageLastSeen($this->conn))->stamp($click->userId, $click->landingPageId, $click->clickTime);
        } catch (\Throwable $e) {
            error_log('Prosper202 landing page last seen: click ' . $click->clickId . '\'s landing page ('
                . $click->landingPageId . ') was not noted as seen: ' . $e->getMessage());
        }
    }

    /**
     * Linking runs in its own transaction once the click is committed: a
     * failure there is logged by ClickIdentity and never costs the click.
     */
    private function link(ClickRecord $click): void
    {
        $click->identity?->attach($this->conn, $click->userId, $click->clickId, $click->clickTime);
        $click->identity?->withdrawVisitor($this->conn, $click->userId, $click->clickId, $click->clickTime);
    }

    /** @return list<int> */
    private static function advanceValues(ClickRecord $click): array
    {
        return [
            $click->clickId, $click->textAdId, $click->keywordId, $click->ipId, $click->countryId,
            $click->regionId, $click->ispId, $click->cityId, $click->platformId, $click->browserId,
            $click->deviceId,
        ];
    }

    /** @return list<int> */
    private static function rotatorValues(ClickRecord $click, RotatorRoute $route): array
    {
        return [$click->clickId, $route->rotatorId, $route->ruleId, $route->ruleRedirectId];
    }

    /** @return list<int|string> */
    private static function recordValues(ClickRecord $click): array
    {
        return [$click->clickId, $click->clickIdPublic, $click->clickCloaking, $click->clickIn, $click->clickOut];
    }

    /**
     * A new click's columns up to its time: no lead yet, its arrival its own.
     *
     * @return list<int|string>
     */
    private static function newClickValues(ClickRecord $click): array
    {
        return [
            $click->clickId, $click->userId, $click->affCampaignId, $click->landingPageId, $click->ppcAccountId,
            $click->clickCpc, $click->clickPayout, 0, $click->clickFiltered, $click->clickBot, $click->clickAlp,
            $click->clickTime,
        ];
    }

    /** @return non-empty-list<int|string|null> */
    private static function requestFlagValues(ClickRecord $click, RequestHeaderFlags $flags): array
    {
        return [
            $click->clickId, $flags->entry, $flags->httpVersion, $flags->fetchDest, $flags->fetchMode,
            $flags->fetchSite, $flags->chPlatform, $flags->chromeMajor, $flags->flags, $flags->requestedWith,
            $click->clickTime,
        ];
    }

    /**
     * recordIfClickExists() for many clicks.
     *
     * @param non-empty-list<ClickRecord> $clicks
     * @param array<int, non-empty-list<int|string|null>> $rows by click id; none writes nothing
     */
    private function insertRowsOfStoredClicks(array $clicks, string $insert, string $types, array $rows, string $onDuplicate): void
    {
        $clicks = array_values(array_filter($clicks, static fn (ClickRecord $c): bool => isset($rows[$c->clickId])));
        if ($clicks === []) {
            return;
        }
        $this->conn->transaction(function () use ($clicks, $insert, $types, $rows, $onDuplicate): void {
            $stored = (new MysqlConversionLedger($this->conn))->lockStoredVisits($clicks);
            $this->insertRows($insert, $types, array_values(array_intersect_key($rows, $stored)), $onDuplicate);
        });
    }

    /** @param list<list<int|string|null>> $rows none writes nothing */
    private function insertRows(string $insert, string $types, array $rows, string $onDuplicate = ''): void
    {
        $row = '(' . implode(', ', array_fill(0, strlen($types), '?')) . ')';
        // A statement takes 65,535 placeholders.
        foreach (array_chunk($rows, 1000) as $some) {
            $this->write(
                $insert . ' VALUES ' . implode(', ', array_fill(0, count($some), $row)) . $onDuplicate,
                str_repeat($types, count($some)),
                array_merge(...$some)
            );
        }
    }

    /** @param list<int|string|null> $values null binds SQL NULL */
    private function write(string $sql, string $types, array $values): void
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, $types, $values);
        $this->conn->executeUpdate($stmt);
    }
}
