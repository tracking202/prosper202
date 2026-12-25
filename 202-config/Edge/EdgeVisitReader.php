<?php

declare(strict_types=1);

namespace Prosper202\Edge;

use Prosper202\Click\ClickAgent;
use Prosper202\Click\ClickBotDetector;
use Prosper202\Click\ClickPathReads;
use Prosper202\Click\ClickRecordBuilder;
use Prosper202\Click\ClickRequest;
use Prosper202\Click\Filter\ClickFilterDecision;
use Prosper202\Click\Filter\ClickPathFilterRules;
use Prosper202\Click\Filter\CrawlerRanges;
use Prosper202\Click\PublisherCredit;
use Prosper202\Click\RequestHeaderFlags;
use Prosper202\Click\SignedInFromAddress;
use Prosper202\Click\TrackerVariables;
use Prosper202\Consent\Signals\SignalPolicy;
use Prosper202\Database\Connection;
use Prosper202\Http\EuropeanVisitor;
use Prosper202\Http\PrivacyPurpose;
use Prosper202\Http\PrivacyRules;
use Prosper202\Http\PrivacySetting;
use Prosper202\Http\StoredVisitorIp;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Identity\RequestSignals;
use Prosper202\Identity\VisitorWithdrawal;
use Prosper202\Repository\LookupRepositoryFactory;
use Prosper202\Repository\Mysql\MysqlLookupBatch;
use Prosper202\Rotator\Criterion;

/**
 * What dl.php and rtr.php work out from a visit's request, for clicks the
 * edge answered: read a chunk at a time, at each click's own time, through
 * the functions those two call. EdgeParityIntegrationTest holds the rows
 * equal to theirs.
 *
 * The account is the tracking link's. The campaign, landing page, rotator
 * and rule the edge names are the account's own or the click is refused.
 */
final class EdgeVisitReader
{
    private const DAY = 86400;
    private const UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    /** @var array<string, mixed> one answer a question, for the life of the batch */
    private array $known = [];

    public function __construct(private readonly \mysqli $db, private readonly Connection $conn)
    {
        require_once dirname(__DIR__) . '/functions-click-visitor.php';
        if (!class_exists(\DeviceDetect::class)) {
            require_once dirname(__DIR__) . '/DeviceDetect.php';
        }
    }

    /**
     * @param list<EdgeClick> $clicks
     * @return array{visits: list<EdgeVisit>, refused: array<int, EdgeClickRefused>} refusals by position in $clicks
     */
    public function read(array $clicks): array
    {
        $drafts = [];
        $refused = [];
        foreach ($clicks as $n => $click) {
            try {
                $drafts[$n] = $this->draft($click);
            } catch (EdgeClickRefused $e) {
                $refused[$n] = $e;
            }
        }
        $lookups = new MysqlLookupBatch($this->conn);
        $this->resolve($lookups, $drafts);

        // The repeat check counts the first visit from an address: in the order they were made.
        uasort($drafts, static fn (array $a, array $b): int => [$a['click']->at, $a['click']->id] <=> [$b['click']->at, $b['click']->id]);
        $seen = $this->seen($lookups, $drafts);
        $visits = [];
        foreach ($drafts as $n => $draft) {
            try {
                $visits[] = $visit = $this->visit($lookups, $draft, $seen);
                if ($visit->firstFromAddress) {
                    $seen["{$visit->record->userId}:{$visit->record->ipId}"][] = $visit->click->at;
                }
            } catch (\RuntimeException | \InvalidArgumentException $e) {
                if (!EdgeIngest::isTheClicksOwn($e)) {
                    throw $e;
                }
                error_log('Prosper202 edge clicks: click ' . $draft['click']->id . ' is refused: ' . $e->getMessage());
                $refused[$n] = new EdgeClickRefused(
                    EdgeClickRefused::DATABASE,
                    'A value of the click cannot be stored; the install\'s PHP error log says which',
                    $e
                );
            }
        }

        return ['visits' => $visits, 'refused' => $refused];
    }

    /**
     * What the request says, before any dictionary is asked.
     *
     * @return array<string, mixed>
     */
    private function draft(EdgeClick $click): array
    {
        $reads = $this->once('reads', fn (): ClickPathReads => ClickPathReads::uncached($this->conn));
        $row = $this->once('tracker:' . $click->tracker, static fn (): ?array => $reads->tracker($click->tracker));
        if ($row === null) {
            throw new EdgeClickRefused(EdgeClickRefused::TRACKER, "No tracking link has the t202id {$click->tracker}");
        }
        $userId = (int) $row['user_id'];
        $rotatorId = 0;
        $rotator = null;
        if ($click->entry === EdgeClick::REDIRECTOR) {
            $rotator = $this->once('rotator:' . $click->tracker, static fn (): ?array => $reads->redirectorTracker($click->tracker));
            $rotatorId = (int) ($rotator['rotator_id'] ?? 0);
            if ($rotatorId < 1) {
                throw new EdgeClickRefused(EdgeClickRefused::TRACKER, "The tracking link {$click->tracker} names no redirector");
            }
        }
        $this->ownedByTheAccount($click, $userId);
        $rotatorId = $this->rotatorOfTheRule($click, $userId) ?? $rotatorId;

        $get = $click->sentParams();
        $server = $click->server();
        $direct = $click->entry === EdgeClick::DIRECT;
        $rules = $this->once('privacy:' . $userId, fn (): PrivacyRules => PrivacySetting::rules($this->conn, $userId));
        $masked = $rules->switches->holdsBack(PrivacyPurpose::Masking, fn (): bool => $this->mayBeInEurope($click));

        $refererQuery = [];
        $refererUrl = (string) ($server['HTTP_REFERER'] ?? '');
        $refererParts = parse_url($refererUrl);
        if (is_array($refererParts) && isset($refererParts['query'])) {
            parse_str($refererParts['query'], $refererQuery);
        }

        $custom = [];
        foreach (['c1', 'c2', 'c3', 'c4'] as $name) {
            $custom[$name] = str_replace('%20', ' ', ClickRequest::text($get, $name));
        }
        $utm = [];
        $variables = [];
        if (!$click->reclick) {
            foreach (self::UTM as $name) {
                $utm[$name] = str_replace('%20', ' ', ClickRequest::text($get, $name));
            }
            foreach (TrackerVariables::pairs($row) as [$parameter, $variableId]) {
                $value = str_replace('%20', ' ', ClickRequest::text($get, $parameter));
                if ($value !== '') {
                    $variables[] = [$value, $variableId];
                }
            }
            LookupRepositoryFactory::noteUnrecordedVariables(
                $this->db,
                $userId,
                (int) $row['ppc_account_id'],
                (int) $row['own_ppc_network_id'] > 0,
                $get
            );
        }

        return [
            'click' => $click,
            'row' => $row,
            'userId' => $userId,
            'rotatorId' => $rotatorId,
            'get' => $get,
            'server' => $server,
            'privacy' => $rules,
            'storedIp' => $masked ? StoredVisitorIp::mask($click->ip) : $click->ip,
            'keyword' => ClickRequest::keyword($get, $refererQuery, $row['user_keyword_searched_or_bidded'] ?? null),
            'custom' => $custom,
            'utm' => $utm,
            'variables' => $variables,
            'geo' => $this->once('geo:' . $click->ip, static fn (): array => getGeoData($click->ip)),
            'isp' => (string) $row['maxmind_isp'] === '1'
                ? $this->once('isp:' . $click->ip, static fn (): string => Criterion::visitorIsp((string) getIspData($click->ip)))
                : null,
            'refererUrl' => self::refererOf($direct, $row, $get, $refererQuery, $refererUrl),
            'cloakingUrl' => $click->publicId === '' ? '' : self::cloakingUrl($click),
        ];
    }

    /** The referer a click is filed under: the referring page's own ?url= first, or t202ref where the account asks. */
    private static function refererOf(bool $direct, array $row, array $get, array $refererQuery, string $referer): string
    {
        if ($direct && ($row['user_pref_referer_data'] ?? null) === 't202ref') {
            $named = $get['t202ref'] ?? null;
            if (is_string($named) && $named !== '') {
                return $named;
            }
        }
        $named = $refererQuery['url'] ?? null;

        return is_string($named) && $named !== '' ? $named : $referer;
    }

    /** cl.php beside the endpoint the visitor asked for. */
    private static function cloakingUrl(EdgeClick $click): string
    {
        $page = preg_replace('/[?#].*\z/s', '', $click->url);

        return preg_replace('#[^/]*\z#', '', (string) $page) . 'cl.php?pci=' . $click->publicId;
    }

    /** @throws EdgeClickRefused when a record the edge names is not the link's account's */
    private function ownedByTheAccount(EdgeClick $click, int $userId): void
    {
        $records = [
            'campaign_id' => [
                'SELECT 1 FROM 202_aff_campaigns WHERE aff_campaign_id = ? AND user_id = ?', [$click->campaignId, $userId],
            ],
            'landing_page_id' => [
                'SELECT 1 FROM 202_landing_pages WHERE landing_page_id = ? AND user_id = ?', [$click->landingPageId, $userId],
            ],
        ];
        foreach ($records as $field => [$sql, $values]) {
            if ($values[0] === 0) {
                continue;
            }
            $found = $this->once($field . ':' . implode(':', $values), function () use ($sql, $values): bool {
                $stmt = $this->conn->prepareWrite($sql);
                $this->conn->bind($stmt, 'ii', $values);

                return $this->conn->fetchOne($stmt) !== null;
            });
            if (!$found) {
                throw self::notTheAccounts($field, $values[0]);
            }
        }
    }

    /**
     * The redirector whose rule sent the click, or null when no rule did or
     * the rule is gone. Editing a redirector deletes rules and destinations
     * that clicks still on their way name: such a click is stored with the
     * ids it was sent by, as one stored before the edit is. An id that is
     * there and is another's is refused.
     *
     * @throws EdgeClickRefused
     */
    private function rotatorOfTheRule(EdgeClick $click, int $userId): ?int
    {
        $rule = $click->ruleId === 0 ? null : $this->once("rule:$userId:" . $click->ruleId, fn (): ?array => $this->rowOf(
            'SELECT rl.rotator_id, ro.id AS the_accounts FROM 202_rotator_rules AS rl'
                . ' LEFT JOIN 202_rotators AS ro ON ro.id = rl.rotator_id AND ro.user_id = ? WHERE rl.id = ?',
            $userId,
            $click->ruleId
        ));
        if ($rule !== null && $rule['the_accounts'] === null) {
            throw self::notTheAccounts('rule_id', $click->ruleId);
        }
        $redirect = $click->redirectId === 0 ? null : $this->once('redirect:' . $click->redirectId, fn (): ?array => $this->rowOf(
            'SELECT rule_id FROM 202_rotator_rules_redirects WHERE id = ?',
            $click->redirectId
        ));
        if ($click->redirectId !== 0 && ($click->ruleId === 0 || ($redirect !== null && (int) $redirect['rule_id'] !== $click->ruleId))) {
            throw self::notTheAccounts('redirect_id', $click->redirectId);
        }

        return $rule === null ? null : (int) $rule['rotator_id'];
    }

    /** @return array<string, mixed>|null */
    private function rowOf(string $sql, int ...$ids): ?array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, str_repeat('i', count($ids)), array_values($ids));

        return $this->conn->fetchOne($stmt);
    }

    private static function notTheAccounts(string $field, int $id): EdgeClickRefused
    {
        return new EdgeClickRefused(EdgeClickRefused::NOT_ACCOUNTS, "$field $id is not one of the tracking link's account");
    }

    /** @param array<int, array<string, mixed>> $drafts */
    private function resolve(MysqlLookupBatch $lookups, array $drafts): void
    {
        $lookups->keywords(array_values(array_map(static fn (array $d): string => $d['keyword'], $drafts)));
        foreach (['c1', 'c2', 'c3', 'c4'] as $name) {
            $lookups->customs($name, array_values(array_map(static fn (array $d): string => $d['custom'][$name], $drafts)));
        }
        foreach (self::UTM as $name) {
            $lookups->utms($name, array_values(array_filter(
                array_map(static fn (array $d): string => $d['utm'][$name] ?? '', $drafts),
                static fn (string $v): bool => $v !== ''
            )));
        }
        $lookups->variables(array_merge(...array_values(array_map(static fn (array $d): array => $d['variables'], $drafts))));
        $lookups->addresses(array_values(array_map(static fn (array $d): string => $d['storedIp'], $drafts)));
        $lookups->countries(array_values(array_map(
            static fn (array $d): array => [(string) $d['geo']['country'], (string) $d['geo']['country_code']],
            $drafts
        )));
        $lookups->isps(array_values(array_filter(
            array_map(static fn (array $d): ?string => $d['isp'], $drafts),
            static fn (?string $v): bool => $v !== null
        )));
        $urls = [];
        $sets = [];
        $regions = [];
        $cities = [];
        foreach ($drafts as $draft) {
            array_push($urls, $draft['refererUrl'], $draft['click']->url, $draft['cloakingUrl'], $draft['click']->destination);
            try {
                $countryId = $lookups->country((string) $draft['geo']['country'], (string) $draft['geo']['country_code']);
                $regions[] = [(string) $draft['geo']['region'], $countryId];
                $cities[] = [(string) $draft['geo']['city'], $countryId];
                $set = self::variableSet($lookups, $draft['variables']);
                if ($set !== '') {
                    $sets[] = $set;
                }
            } catch (\RuntimeException) {
                // visit() asks again for this click alone, and answers for it.
                continue;
            }
        }
        $lookups->regions($regions);
        $lookups->cities($cities);
        $lookups->variableSets($sets);
        $lookups->siteUrls($urls);
    }

    /** @param list<array{string, int}> $variables */
    private static function variableSet(MysqlLookupBatch $lookups, array $variables): string
    {
        return implode(',', array_map(static fn (array $v): int => $lookups->variable($v[0], $v[1]), $variables));
    }

    /**
     * @param array<string, mixed> $draft
     * @param array<string, list<int>> $seen by account and address row, when visits came from it
     */
    private function visit(MysqlLookupBatch $lookups, array $draft, array $seen): EdgeVisit
    {
        /** @var EdgeClick $click */
        $click = $draft['click'];
        $row = $draft['row'];
        $get = $draft['get'];
        $direct = $click->entry === EdgeClick::DIRECT;
        $userId = $draft['userId'];

        $override = ClickRequest::text($get, 'ua');
        $agent = $override !== '' ? $override : (string) ($draft['server']['HTTP_USER_AGENT'] ?? '');
        $device = \PLATFORMS::applyAddressVerdict(
            $this->db,
            $this->once('agent:' . $agent, fn (): array => \PLATFORMS::parseUserAgentInfo(
                $this->db,
                (new \DeviceDetect())->setUserAgent($agent)
            )),
            $agent,
            $click->ip,
            $click->at
        );
        $isBot = ClickBotDetector::isBot($agent, $device);
        $ipId = $lookups->address($draft['storedIp']);
        $first = false;
        $verdict = null;
        if (!$isBot) {
            [$settings, $entry] = $this->once(
                'filter:' . $userId . ':' . $click->ip,
                fn (): array => ClickPathFilterRules::forClick($this->conn, $userId, $click->ip)
            );
            $verdict = ClickFilterDecision::decide(
                $settings,
                $entry,
                fn (): bool => $this->once(
                    'signed-in:' . $click->ip,
                    fn (): bool => SignedInFromAddress::any($this->conn, $click->ip)
                ),
                static fn (): bool => CrawlerRanges::contains($click->ip),
                static function (?int $within) use ($seen, &$first, $userId, $ipId, $click): bool {
                    foreach ($seen["$userId:$ipId"] ?? [] as $at) {
                        // The daily cleanup's window (null) has no time of its own: a visit made after
                        // this one, stored before it, is taken as that window's day.
                        $most = $at > $click->at ? ($within ?? self::DAY) : $within;
                        if ($most === null || abs($click->at - $at) <= $most) {
                            return true;
                        }
                    }
                    $first = true;

                    return false;
                }
            );
        }

        $geo = $draft['geo'];
        $countryId = $lookups->country((string) $geo['country'], (string) $geo['country_code']);
        $set = self::variableSet($lookups, $draft['variables']);
        $publisher = $click->reclick ? null : $this->publisher($userId, PublisherCredit::requested($get));
        $mysql = [
            'user_id' => $userId,
            'click_time' => $click->at,
            'aff_campaign_id' => $click->campaignId,
            'landing_page_id' => $click->landingPageId,
            'ppc_account_id' => (int) $row['ppc_account_id'],
            'click_cpc' => $click->cpc,
            'click_payout' => $click->payout,
            'click_filtered' => $isBot ? 1 : ($verdict?->flag() ?? 0),
            'click_bot' => $isBot ? 1 : 0,
            'click_alp' => 0,
            'text_ad_id' => $direct ? (int) $row['text_ad_id'] : 0,
            'keyword_id' => $lookups->keyword($draft['keyword']),
            'ip_id' => $ipId,
            'country_id' => $countryId,
            'region_id' => $lookups->region((string) $geo['region'], $countryId),
            'city_id' => $lookups->city((string) $geo['city'], $countryId),
            'isp_id' => $draft['isp'] === null ? 0 : $lookups->isp($draft['isp']),
            'platform_id' => (int) $device['platform'],
            'browser_id' => (int) $device['browser'],
            'device_id' => (int) $device['device'],
            'variable_set_id' => $set === '' ? 0 : $lookups->variableSet($set),
            'click_id_public' => $click->publicId,
            'click_cloaking' => $click->publicId === '' ? 0 : 1,
            'click_in' => 1,
            'click_out' => 1,
            'click_referer_site_url_id' => $lookups->siteUrl($draft['refererUrl']),
            'click_outbound_site_url_id' => $lookups->siteUrl($click->url),
            'click_cloaking_site_url_id' => $lookups->siteUrl($draft['cloakingUrl']),
            'click_redirect_site_url_id' => $click->reclick ? 0 : $lookups->siteUrl($click->destination),
            'rotator_id' => $draft['rotatorId'],
            'rule_id' => $click->ruleId,
            'rule_redirect_id' => $click->redirectId,
            'click_filter_reason' => $click->reclick ? '' : (string) $verdict?->reason,
            'click_filter_entry_id' => !$click->reclick && $verdict?->filtered ? ($verdict->entryId ?? 0) : 0,
            'publisher_user_id' => $publisher['user_id'] ?? 0,
            'publisher_tracker_id_public' => $publisher === null ? 0 : $click->tracker,
        ];
        foreach ($draft['custom'] as $name => $value) {
            // A re-click that names no value keeps the click's.
            $mysql[$name . '_id'] = $click->reclick && $value === '' ? 0 : $lookups->custom($name, $value);
        }
        foreach ($draft['utm'] as $name => $value) {
            $mysql[$name . '_id'] = $value === '' ? 0 : $lookups->utm($name, $value);
        }
        if (!$click->reclick) {
            $mysql += ClickRequest::adClickIds($get);
        }

        $identity = $this->identity($draft);
        $flags = RequestHeaderFlags::fromServer(
            $draft['server'],
            $direct ? RequestHeaderFlags::ENTRY_DIRECT_LINK : RequestHeaderFlags::ENTRY_REDIRECTOR,
            $click->isHttps()
        );
        $aiAgent = ClickAgent::forRequest($this->db, $agent, $device, $draft['server'], $click->ip, $click->at);

        return new EdgeVisit(
            $click,
            $direct
                ? ClickRecordBuilder::fromLegacyArray($mysql, $click->id, $identity, $flags, $aiAgent)
                : ClickRecordBuilder::forRedirector($mysql, $click->id, $identity, !$click->reclick, $flags, $aiAgent),
            $first,
            $direct && $row['click_cpa'] !== null && (string) $row['click_cpa'] !== '' ? $click->tracker : 0
        );
    }

    /** @param array<string, mixed> $draft */
    private function identity(array $draft): ClickIdentity
    {
        /** @var EdgeClick $click */
        $click = $draft['click'];
        // The campaign the visitor was sent to; a direct link may have been given another since, which must allow it too.
        $allows = $this->campaignAllows($draft['userId'], $click->campaignId)
            && ($click->entry !== EdgeClick::DIRECT || RequestSignals::trackerRowAllows($draft['row']));
        $get = RequestSignals::withGlobalPrivacyControl($draft['get'], $draft['server']);
        /** @var PrivacyRules $rules */
        $rules = $draft['privacy'];
        // The edge sends no consent cookie: where they are read for everyone, only a yes in the link is one.
        $mayBe = fn (bool $saidYes): bool => ($saidYes || $rules->signals !== SignalPolicy::ALL)
            && $rules->switches->mayRecognise($saidYes, fn (): bool => $this->mayBeInEurope($click));
        $saidYes = RequestSignals::consentSaidYes($get);
        $recognised = $mayBe($saidYes) && RequestSignals::consentGiven($get, $allows);
        $held = $click->visitorId;
        // As p202ClickIdentity(): someone who withdrew is not known by the cookie they still hold.
        $withdrew = $recognised && $held !== null && $this->once(
            'withdrew:' . $draft['userId'] . ':' . $held,
            fn (): bool => (new VisitorWithdrawal($this->conn))->isWithdrawn($draft['userId'], $held)
        );
        $identity = ClickIdentity::fromRequest(
            $get,
            $recognised && $held !== null && !$withdrew ? [RequestSignals::VISITOR_COOKIE => $held] : [],
            $allows,
            false,
            !$mayBe(false),
            held: $held
        );
        if ($identity->refused && $held !== null) {
            // The batch's later clicks come from someone who withdrew, before anything is stored that says so.
            $this->known['withdrew:' . $draft['userId'] . ':' . $held] = true;
        }

        return $withdrew && !$saidYes ? $identity->withoutWithdrawnVisitor($held) : $identity;
    }

    private function mayBeInEurope(EdgeClick $click): bool
    {
        return $this->once('eu:' . $click->ip, static fn (): bool => EuropeanVisitor::mayBe($click->ip));
    }

    private function campaignAllows(int $userId, int $campaignId): bool
    {
        if ($campaignId === 0) {
            return true;
        }

        return $this->once("identity:$userId:$campaignId", function () use ($userId, $campaignId): bool {
            $stmt = $this->conn->prepareWrite(
                'SELECT identity_signals FROM 202_aff_campaigns WHERE aff_campaign_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'ii', [$campaignId, $userId]);
            $row = $this->conn->fetchOne($stmt);

            return $row !== null && RequestSignals::campaignAllows($row['identity_signals'] ?? '0');
        });
    }

    /** @return array{user_id: int, public_id: string}|null */
    private function publisher(int $ownerUserId, ?string $publicId): ?array
    {
        return $publicId === null ? null : $this->once(
            "publisher:$ownerUserId:$publicId",
            fn (): ?array => (new PublisherCredit($this->conn))->forClick($ownerUserId, $publicId)
        );
    }

    /**
     * The visits each address of the chunk is remembered by (202_last_ips).
     *
     * @param array<int, array<string, mixed>> $drafts
     * @return array<string, list<int>>
     */
    private function seen(MysqlLookupBatch $lookups, array $drafts): array
    {
        $pairs = [];
        foreach ($drafts as $draft) {
            try {
                $ipId = $lookups->address($draft['storedIp']);
            } catch (\RuntimeException | \InvalidArgumentException) {
                // visit() asks again for this click alone, and answers for it.
                continue;
            }
            $pairs[$draft['userId'] . ':' . $ipId] = [$draft['userId'], $ipId];
        }
        $seen = [];
        foreach (array_chunk($pairs, 500) as $chunk) {
            $stmt = $this->conn->prepareWrite(
                'SELECT user_id, ip_id, time FROM 202_last_ips WHERE (user_id, ip_id) IN ('
                    . implode(', ', array_fill(0, count($chunk), '(?, ?)')) . ')'
            );
            $this->conn->bind($stmt, str_repeat('ii', count($chunk)), array_merge(...$chunk));
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $seen[(int) $row['user_id'] . ':' . (int) $row['ip_id']][] = (int) $row['time'];
            }
        }

        return $seen;
    }

    private function once(#[\SensitiveParameter] string $question, \Closure $answer): mixed
    {
        if (!array_key_exists($question, $this->known)) {
            $this->known[$question] = $answer();
        }

        return $this->known[$question];
    }
}
