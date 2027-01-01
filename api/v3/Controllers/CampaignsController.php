<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Support\LookupOptions;
use Api\V3\Controller;
use Prosper202\Database\Connection;
use Prosper202\Rotator\RuleSplitTime;

class CampaignsController extends Controller
{
    protected function tableName(): string { return '202_aff_campaigns'; }
    protected function primaryKey(): string { return 'aff_campaign_id'; }

    #[\Override]
    protected function libraryResource(): ?string
    {
        return 'campaigns';
    }

    #[\Override]
    protected function listSearchColumns(): array
    {
        return ['aff_campaign_name'];
    }

    #[\Override]
    protected function listSortFields(): array
    {
        return [
            'aff_campaign_id' => 'aff_campaign_id',
            'aff_campaign_name' => 'aff_campaign_name',
            'aff_campaign_payout' => 'aff_campaign_payout',
            'aff_network_id' => 'aff_network_id',
        ];
    }

    protected function deletedColumn(): ?string { return 'aff_campaign_deleted'; }

    /** What the overview takes from the list, and from the reports. */
    private const array OVERVIEW_PARAMS = ['q', 'filter', 'sort', 'sort_dir', 'limit', 'offset', 'time_from', 'time_to', 'period', 'show'];

    /**
     * GET /campaigns/overview: the campaigns the list answers for the same
     * `q` and `filter[...]`, each with its figures for the window as the
     * campaign breakdown computes them, all 0 for one with no clicks in it.
     * It sorts by the list's fields and by any figure.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function overview(array $params): array
    {
        // filter[...] is a list, which rejectUnknown() refuses; listConditions() reads it.
        \Api\V3\Support\ReportFilter::rejectUnknown(array_diff_key($params, ['filter' => 1]), self::OVERVIEW_PARAMS);
        $limit = \Api\V3\Support\QueryInt::param($params, 'limit', 50, 1, 500, 'rows per page');
        $offset = \Api\V3\Support\QueryInt::param($params, 'offset', 0, 0, PHP_INT_MAX, 'rows to skip');
        [$where, $binds, $types] = $this->listConditions($params);
        $sortable = $this->listSortFields();
        foreach (ReportsController::metricFields() as $metric) {
            // A campaign with no clicks has no row of figures: it sorts as the 0 it answers.
            $sortable[$metric] = "COALESCE($metric, 0)";
        }
        $orderBy = \Api\V3\Support\ListQuery::orderBy($params, $sortable, $this->primaryKey()) ?? $this->listOrderBy();
        // It writes, so before the snapshot, which holds what it locks until the report is read.
        $this->beforeListRead();

        return (new \Prosper202\Database\Connection($this->db))->atOneMoment(
            fn (): array => $this->overviewNow($params, $where, $binds, $types, $orderBy, $limit, $offset)
        );
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return array<string, mixed>
     */
    private function overviewNow(array $params, array $where, array $binds, string $types, string $orderBy, int $limit, int $offset): array
    {
        $figures = (new ReportsController($this->db, $this->userId))
            ->campaignFigures(array_intersect_key($params, array_flip(['time_from', 'time_to', 'period', 'show'])));
        if ($figures['others'] !== [] && in_array($params['sort'] ?? '', ReportsController::metricFields(), true)) {
            // A figure another currency's money leaves unknown sorts last either way, as the breakdown's.
            $orderBy = "(figures_campaign_id IS NOT NULL AND {$params['sort']} IS NULL), $orderBy";
        }

        $whereClause = implode(' AND ', $where);
        $stmt = $this->prepare("SELECT COUNT(*) AS total FROM 202_aff_campaigns WHERE $whereClause");
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Campaign count failed');
        $total = (int) ($this->resultOf($stmt, 'Campaign count failed')->fetch_assoc()['total']
            ?? throw new \Api\V3\Exception\DatabaseException('Campaign count returned no row'));
        $stmt->close();

        $columns = implode(', ', $this->selectColumns());
        $stmt = $this->prepare("SELECT $columns, " . implode(', ', [...ReportsController::metricFields(), ...$figures['others']]) . "
            FROM 202_aff_campaigns
            LEFT JOIN ({$figures['sql']}) figures ON figures.figures_campaign_id = aff_campaign_id
            WHERE $whereClause
            ORDER BY $orderBy
            LIMIT ? OFFSET ?");
        $this->bind($stmt, $figures['types'] . $types . 'ii', ...[...$figures['binds'], ...$binds, \Api\V3\Support\PageRows::fetchLimit($limit), $offset]);
        $this->execute($stmt, 'Campaign overview failed');
        $result = $this->resultOf($stmt, 'Campaign overview failed');
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $metrics = $figures['row']($row);
            $rows[] = $this->withVersionMetadata(array_diff_key(\Prosper202\DataEngine\ClickCurrencies::withoutColumns($row), $metrics)) + $metrics;
        }
        $stmt->close();
        [$rows, $truncated] = \Api\V3\Support\PageRows::cut($rows, $limit);

        return [
            'data' => $rows,
            'truncated' => $truncated,
            'pagination' => ['total' => $total, 'limit' => $limit, 'offset' => $offset],
        ] + $figures['answer'];
    }

    protected function fields(): array
    {
        return [
            'aff_campaign_name'            => ['type' => 's', 'required' => true, 'max_length' => 50],
            'aff_campaign_url'             => ['type' => 's', 'required' => true, 'max_length' => 2048],
            'aff_campaign_url_2'           => ['type' => 's', 'nullable' => true, 'max_length' => 2048],
            'aff_campaign_url_3'           => ['type' => 's', 'nullable' => true, 'max_length' => 2048],
            'aff_campaign_url_4'           => ['type' => 's', 'nullable' => true, 'max_length' => 2048],
            'aff_campaign_url_5'           => ['type' => 's', 'nullable' => true, 'max_length' => 2048],
            'aff_campaign_payout'          => ['type' => 'd', 'scale' => 2, 'required' => true, 'range' => [-999999.99, 999999.99]],
            'aff_campaign_currency'        => ['type' => 's', 'max_length' => 3],
            'aff_campaign_foreign_payout'  => ['type' => 'd', 'scale' => 2, 'default' => 0, 'range' => [-999999.99, 999999.99]],
            'aff_network_id'               => ['type' => 'i', 'required' => true, 'range' => self::MEDIUMINT_UNSIGNED],
            'aff_campaign_cloaking'        => ['type' => 'i', 'range' => self::TINYINT],
            'aff_campaign_rotate'          => ['type' => 'i', 'range' => self::TINYINT],
            // How a click's conversions roll up into its value: the latest
            // one's payout (replace) or their sum (accumulate).
            'payout_mode'                  => ['type' => 's', 'allowed' => ['replace', 'accumulate']],
            // Whether this campaign's clicks carry identity signals (the
            // p202vid cookie, p202lpid, signed customer ids). Compared as the
            // exact string before any cast, so 1.5 or "1e0" is refused rather
            // than read as 1 (CLAUDE.md #18).
            'identity_signals'             => ['type' => 's', 'allowed' => ['0', '1']],
            // The Android app this campaign's store links install (plan
            // §5.4): an install of another app on its click is
            // foreign_click. Written only through create()/update() below,
            // which read the raw value; null or 0 unlinks.
            'app_registration_id'          => ['type' => 'i', 'readonly' => true],
            // The campaign's attribution model, overriding the account's
            // default (Setup > Campaigns > Attribution model): one of the
            // caller's own models, or null/0 for the default. Written, like
            // the app link, only through create()/update() below.
            'attribution_model_id'         => ['type' => 'i', 'readonly' => true],
            // The id advanced landing-page code and go.php carry (acip=…),
            // set by afterCreate() the way the setup page sets it.
            'aff_campaign_id_public'       => ['type' => 'i', 'readonly' => true],
        ];
    }

    #[\Override]
    protected function handledKeys(): array
    {
        return ['app_registration_id', 'attribution_model_id'];
    }

    /**
     * The validated links a create or an update is carrying to
     * beforeCreate()/beforeUpdate(): column => id, or null to unlink.
     *
     * @var array<string, ?int>
     */
    private array $pendingLinks = [];

    /**
     * The links in a payload, each read from its raw value and checked.
     *
     * @param array<string, mixed> $payload
     * @return array<string, ?int>
     */
    private function linksIn(array $payload): array
    {
        $links = [];
        if (array_key_exists('app_registration_id', $payload)) {
            $links['app_registration_id'] = $this->registrationLink($payload['app_registration_id']);
        }
        if (array_key_exists('attribution_model_id', $payload)) {
            $links['attribution_model_id'] = $this->attributionModelLink($payload['attribution_model_id']);
        }

        return $links;
    }

    /** @inheritDoc */
    #[\Override]
    public function planned(array $payload, int|string|null $id = null): array
    {
        $this->pendingLinks = $this->linksIn($payload);
        try {
            return parent::planned(array_diff_key($payload, $this->pendingLinks), $id);
        } catch (\Api\V3\Exception\NothingToUpdateException $e) {
            if ($this->pendingLinks === []) {
                throw $e;
            }

            return $this->pendingLinks;
        } finally {
            $this->pendingLinks = [];
        }
    }

    #[\Override]
    public function create(array $payload): array
    {
        return $this->withLinksPending($payload, parent::create(...));
    }

    #[\Override]
    protected function createPreview(array $payload): array
    {
        $record = $this->withLinksPending($payload, parent::createPreview(...));
        // A TINYINT column a body writes as '0' or '1': the record answers a number.
        if (isset($record['identity_signals'])) {
            $record['identity_signals'] = (int) $record['identity_signals'];
        }

        return $record;
    }

    /**
     * The links are read here and written through beforeCreate(); $create
     * sees only the fields the base writes, so it refuses any other key (a
     * read-only one included) rather than this controller having to.
     *
     * @param array<string, mixed> $payload
     * @param callable(array<string, mixed>): array<string, mixed> $create
     * @return array<string, mixed>
     */
    private function withLinksPending(array $payload, callable $create): array
    {
        $this->pendingLinks = $this->linksIn($payload);
        try {
            return $create(array_diff_key($payload, $this->pendingLinks));
        } finally {
            $this->pendingLinks = [];
        }
    }

    /** What a clone's name ends with when the request gives none. */
    private const string CLONE_SUFFIX = ' (Clone)';

    private const array CLONE_KEYS = ['aff_campaign_name', 'source_version'];

    /**
     * POST /campaigns/{id}/clone: a new campaign with every setting of
     * this one that a create can write, under the name in the body or the
     * source's name with " (Clone)" after it, cut to fit the name's limit.
     * The clicks, trackers, landing pages, goals and unit economics stay
     * with the source. The source is read and the clone written in one
     * transaction. A body with the source_version of a preview is a clone of
     * that version, and a 409 once the source has another.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function cloneCampaign(int $id, array $payload, bool $dryRun): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, self::CLONE_KEYS, 'a campaign clone');
        self::refuseUnreadableVersion($payload);
        if ($dryRun) {
            $source = $this->cloneSource($id);

            return ['data' => [
                'dry_run' => true,
                'action' => 'clone',
                'resource' => 'campaigns',
                'source_id' => $id,
                'source_version' => $source['version'],
                'record' => $this->createPreview($this->clonePayload($source, $payload)),
            ]];
        }

        // The repair is an UPDATE over every campaign of the account; in the
        // transaction it would wait on, and deadlock with, another clone's row.
        $this->publicIdsRepaired = true;
        try {
            return $this->allOrNothing(fn (): array => $this->create($this->clonePayload($this->cloneSource($id), $payload)));
        } finally {
            $this->publicIdsRepaired = false;
        }
    }

    /**
     * A clone's body as a proposal keeps it: naming the version of the
     * source it was made from, so that applying it later copies what was
     * proposed or nothing. A version the body already names is kept.
     *
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    public function pinnedClone(int $id, array $payload): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, self::CLONE_KEYS, 'a campaign clone');
        self::refuseUnreadableVersion($payload);

        return $payload + ['source_version' => $this->cloneSource($id)['version']];
    }

    /** @param array<array-key, mixed> $payload */
    private static function refuseUnreadableVersion(array $payload): void
    {
        if (
            array_key_exists('source_version', $payload)
            && (!is_string($payload['source_version']) || preg_match('/^[0-9a-f]{40}$/D', $payload['source_version']) !== 1)
        ) {
            throw new \Api\V3\Exception\ValidationException('Validation failed', [
                'source_version' => "Field 'source_version' must be the campaign's version as GET /campaigns/{id} or the dry run answers it;"
                    . ' omit it to copy the campaign as it is now',
            ]);
        }
    }

    /**
     * The campaign a clone is made from, with its version. Read as GET reads
     * it: a public id given by a later GET would change the version.
     *
     * @return array<string, mixed>
     */
    private function cloneSource(int $id): array
    {
        try {
            return (array) $this->get($id)['data'];
        } catch (\Api\V3\Exception\NotFoundException) {
            // Named, so a client can tell it from a server without this route.
            throw new \Api\V3\Exception\NotFoundException("Campaign $id not found");
        }
    }

    /**
     * The create body of $source's clone.
     *
     * @param array<string, mixed> $source
     * @param array<array-key, mixed> $payload the request's body
     * @return array<string, mixed>
     */
    private function clonePayload(array $source, array $payload): array
    {
        if (array_key_exists('source_version', $payload) && $payload['source_version'] !== $source['version']) {
            throw (new \Api\V3\Exception\ConflictException(
                "Campaign {$source['aff_campaign_id']} changed after this clone was previewed; nothing was created",
                [
                    'campaign_id' => (int) $source['aff_campaign_id'],
                    'source_version' => $payload['source_version'],
                    'current_version' => $source['version'],
                    'diff_hint' => 'Preview the clone again (dry_run=1) and send that source_version, or stage it again.',
                ]
            ))->coded(\Api\V3\ErrorCode::VERSION_CONFLICT);
        }
        $copied = [...array_keys($this->fields()), ...$this->handledKeys()];
        $body = array_intersect_key($source, array_flip(array_diff($copied, array_diff($this->readOnlyKeys(), $this->handledKeys()))));
        if (array_key_exists('aff_campaign_name', $payload)) {
            if ($payload['aff_campaign_name'] === '') {
                throw new \Api\V3\Exception\ValidationException('Validation failed', [
                    'aff_campaign_name' => "Field 'aff_campaign_name' cannot be empty: send the clone's name, or omit it for the source's name with \""
                        . self::CLONE_SUFFIX . '" after it',
                ]);
            }
            $body['aff_campaign_name'] = $payload['aff_campaign_name'];
        } else {
            $room = $this->fields()['aff_campaign_name']['max_length'] - mb_strlen(self::CLONE_SUFFIX);
            $body['aff_campaign_name'] = rtrim(mb_substr((string) $source['aff_campaign_name'], 0, $room)) . self::CLONE_SUFFIX;
        }

        return $body;
    }

    /** The parts of a campaign setup, in the order they are made: the body's key => [controller, id field, API area]. */
    private const array SETUP_PARTS = [
        'aff_network'  => [AffNetworksController::class, 'aff_network_id', 'aff-networks'],
        'ppc_network'  => [PpcNetworksController::class, 'ppc_network_id', 'ppc-networks'],
        'ppc_account'  => [PpcAccountsController::class, 'ppc_account_id', 'ppc-accounts'],
        'campaign'     => [self::class, 'aff_campaign_id', 'campaigns'],
        'landing_page' => [LandingPagesController::class, 'landing_page_id', 'landing-pages'],
        'tracker'      => [TrackersController::class, 'tracker_id', 'trackers'],
    ];

    /**
     * The API areas a setup of $payload writes: `campaigns`, the route's own,
     * and one for each part it would create. A part `template` fills in
     * counts, whether or not the account has the record already: that is only
     * known once the setup runs. A body setup() would refuse for its shape is
     * refused here.
     *
     * @param array<array-key, mixed> $payload
     * @return list<string>
     */
    public static function setupAreas(array $payload): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, self::setupKeys(), 'a campaign setup');
        $areas = ['campaigns'];
        foreach (self::setupParts($payload)[0] as $name => $part) {
            if (is_array($part)) {
                $areas[] = self::SETUP_PARTS[$name][2];
            }
        }

        return array_values(array_unique($areas));
    }

    /** @return list<string> the keys a setup's body may have */
    private static function setupKeys(): array
    {
        return [...array_keys(self::SETUP_PARTS), 'template'];
    }

    /**
     * POST /campaigns/setup: a category, a traffic source, an account on it,
     * an offer and a landing page, each the id of one of the account's or the
     * body its own POST takes, and the tracker that joins them, with its link.
     * A traffic source's body also takes its `variables`. `template` names a
     * traffic source and a network whose values fill in what is left out
     * (CampaignSetupTemplate).
     * What is new is created in one transaction. The links between the parts
     * are filled in here, so a part that sends one is refused. A dry run
     * creates them and rolls back: a new offer's category is only there to be
     * checked once it is created. The dispatcher holds the request to each
     * area setupAreas() names.
     *
     * @param array<array-key, mixed> $payload
     * @param array<string, mixed>|null $server the request ($_SERVER), for the link's address
     * @return array<string, mixed>
     */
    public function setup(array $payload, bool $dryRun, ?array $server = null): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, self::setupKeys(), 'a campaign setup');
        [$parts, $template] = self::setupParts($payload);
        $makers = [];
        foreach (self::SETUP_PARTS as $name => [$class]) {
            $makers[$name] = $class === self::class ? $this : new $class($this->db, $this->userId);
        }

        // As in a clone: the repair locks every campaign of the account.
        $this->publicIdsRepaired = true;
        $preview = null;
        try {
            return $this->allOrNothing(function () use ($parts, $template, $makers, $dryRun, $server, &$preview): array {
                $answer = $this->setupAnswer($parts, $template, $makers, $server);
                if ($dryRun) {
                    $preview = self::setupPreview($parts, $answer);
                    throw new \RuntimeException('A dry run is rolled back');
                }

                return $answer;
            }, ...array_values(array_filter($makers, fn (Controller $maker): bool => $maker !== $this)));
        } catch (\Throwable $e) {
            // Set by the last statement of the dry run, so nothing but its own throw can follow it.
            if ($preview === null || $e instanceof \Api\V3\Exception\WriteCommittedException) {
                throw $e;
            }

            return $preview;
        } finally {
            $this->publicIdsRepaired = false;
        }
    }

    /**
     * The parts setup() would make, as a proposal's review shows them.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function plannedSetup(array $payload): array
    {
        $made = $this->setup($payload, true);

        return array_intersect_key($made['data'], self::SETUP_PARTS);
    }

    /**
     * The body's parts by name, with what its template fills in: an id, a new
     * record's body, or null for one it leaves out.
     *
     * @param array<array-key, mixed> $payload
     * @return array{array<string, int|array<array-key, mixed>|null>, \Api\V3\Support\CampaignSetupTemplate}
     */
    private static function setupParts(array $payload): array
    {
        $template = \Api\V3\Support\CampaignSetupTemplate::read($payload);
        $errors = [];
        $parts = [];
        foreach (self::SETUP_PARTS as $name => [, $idField]) {
            $value = $payload[$name] ?? null;
            if (is_string($value) && ctype_digit($value)) {
                $value = \Api\V3\Support\QueryInt::param([$name => $value], $name, 0, 0, PHP_INT_MAX, "$idField of one of yours");
            }
            if ($value !== null && !(is_int($value) && $value > 0) && !(is_array($value) && ($value === [] || !array_is_list($value)))) {
                $errors[$name] = "Send the $idField of one of yours, or an object with a new one's fields";
            }
            $parts[$name] = $value;
        }
        $parts['tracker'] ??= [];
        $parts = $template->fill($parts, $errors);
        if (is_int($parts['tracker'])) {
            $errors['tracker'] = 'A setup makes its tracker: send an object with its fields (click_cpc, click_cpa, click_cloaking,'
                . ' text_ad_id), or leave it out. GET /trackers/{id}/url answers the link of one there is';
        }
        if ($parts['campaign'] === null && !isset($errors['campaign'])) {
            $errors['campaign'] = 'Required: the aff_campaign_id of one of yours, or an object with a new campaign\'s fields';
        }
        if (is_array($parts['campaign']) && $parts['aff_network'] === null && !isset($errors['aff_network'])) {
            $errors['aff_network'] = 'Required with a new campaign: the aff_network_id of one of yours, or an object with a new category\'s fields';
        }
        if (is_int($parts['campaign']) && is_array($parts['aff_network'])) {
            $errors['aff_network'] = 'The campaign you named has its category: leave this out, or send a new campaign';
        }
        if (is_array($parts['ppc_network'])) {
            foreach (\Api\V3\Support\CampaignSetupTemplate::variableErrors($parts['ppc_network']) as $field => $message) {
                $errors["ppc_network.$field"] = $message;
            }
            if (is_int($parts['ppc_account'])) {
                $errors['ppc_network'] = 'The account you named has its traffic source: leave this out, or send a new account';
            }
        }
        if ($parts['ppc_network'] !== null && $parts['ppc_account'] === null) {
            $errors['ppc_account'] = 'Required with a traffic source, since the link names an account on it: the ppc_account_id of one of yours,'
                . ' or an object with a new account\'s fields';
        }
        $filled = ['campaign' => ['aff_network_id'], 'landing_page' => ['aff_campaign_id'],
            'ppc_account' => $parts['ppc_network'] === null ? [] : ['ppc_network_id'],
            'tracker' => ['aff_campaign_id', 'ppc_account_id', 'landing_page_id', 'rotator_id']];
        foreach ($filled as $name => $links) {
            foreach (is_array($parts[$name]) ? array_intersect($links, array_keys($parts[$name])) : [] as $link) {
                $errors["$name.$link"] = $link === 'rotator_id'
                    ? 'A setup\'s link goes to its campaign: POST /trackers makes a redirector\'s'
                    : 'Leave this out: a setup fills it in from its other parts';
            }
        }
        if (is_array($parts['landing_page']) && !in_array($parts['landing_page']['landing_page_type'] ?? 0, [0, '0'], true)) {
            $errors['landing_page.landing_page_type'] = 'A setup\'s landing page promotes its campaign (0, the default): an advanced page'
                . ' belongs to none, so make it with POST /landing-pages';
        }
        if ($errors !== []) {
            throw new \Api\V3\Exception\ValidationException('Validation failed', $errors);
        }

        return [$parts, $template];
    }

    /**
     * Each part read or created, in order, and the tracker's link; run in
     * setup()'s transaction.
     *
     * @param array<string, int|array<array-key, mixed>|null> $parts
     * @param array<string, Controller> $makers
     * @param array<string, mixed>|null $server
     * @return array{data: array<string, mixed>}
     */
    private function setupAnswer(array $parts, \Api\V3\Support\CampaignSetupTemplate $template, array $makers, ?array $server): array
    {
        $conn = new \Prosper202\Database\Connection($this->db);
        if (array_filter($parts, static fn (mixed $part, string $name): bool => is_array($part) && $template->looksUp($name), ARRAY_FILTER_USE_BOTH) !== []) {
            $template->lock($conn, $this->userId);
        }
        $ids = array_map(static fn (int|array|null $part): int => is_int($part) ? $part : 0, $parts);
        $data = ['created' => [], 'reused' => []];
        $sourceId = 0;
        foreach ($parts as $name => $part) {
            $idField = self::SETUP_PARTS[$name][1];
            if (is_array($part) && $template->looksUp($name)) {
                $existing = $template->existing($name, $part, $conn, $this->userId, $ids['ppc_network']);
                if ($existing !== null) {
                    $ids[$name] = $part = $existing;
                    $data['reused'][] = $name;
                }
            }
            if ($part === null) {
                $data[$name] = null;
                continue;
            }
            if (is_int($part)) {
                $record = $this->assertSetupPartFits($name, $part, $makers[$name], $ids);
                $data[$name] = [$idField => $part];
                if ($name === 'campaign') {
                    $template->campaignNamed($record);
                }
                $sourceId = (int) ($record['ppc_network_id'] ?? $sourceId);
                continue;
            }
            $variables = [];
            if ($name === 'ppc_network') {
                $variables = $part['variables'] ?? [];
                unset($part['variables']);
            }
            $links = match ($name) {
                'ppc_account' => $ids['ppc_network'] === 0 ? [] : ['ppc_network_id' => $ids['ppc_network']],
                'campaign' => ['aff_network_id' => $ids['aff_network']],
                'landing_page' => ['aff_campaign_id' => $ids['campaign']],
                'tracker' => ['aff_campaign_id' => $ids['campaign'], 'ppc_account_id' => $ids['ppc_account'], 'landing_page_id' => $ids['landing_page']],
                default => [],
            };
            try {
                $made = $makers[$name]->create($part + $links);
            } catch (\Api\V3\Exception\ValidationException $e) {
                $errors = [];
                foreach ($e->getFieldErrors() as $field => $message) {
                    // A link is another part's: aff_network_id is what `aff_network` named.
                    $errors[isset($links[$field]) ? self::setupPartOf($field) : "$name.$field"] = $message;
                }
                throw new \Api\V3\Exception\ValidationException($e->getMessage() . " ($name)", $errors, $e);
            }
            $data[$name] = $made['data'];
            if (isset($made['meta']['normalized'])) {
                $data['normalized'][$name] = $made['meta']['normalized'];
            }
            $data['created'][] = $name;
            $ids[$name] = (int) $made['data'][$idField];
            if ($name === 'ppc_network') {
                $of = new PpcNetworkVariablesController($this->db, $this->userId);
                $data[$name]['variables'] = array_map(static fn (array $variable): array => $of->create($ids[$name], $variable)['data'], $variables);
            } elseif ($name === 'ppc_account' && $ids['ppc_network'] === 0) {
                $sourceId = (int) $made['data']['ppc_network_id'];
            }
        }
        $template->sourceUsed($sourceId, $conn, $this->userId);
        $data['template'] = $template->answer();
        /** @var TrackersController $trackers */
        $trackers = $makers['tracker'];
        $data['link'] = $trackers->getTrackingUrl($ids['tracker'], [], $server)['data'];

        return ['data' => $data];
    }

    /** The part whose id $field holds. */
    private static function setupPartOf(string $field): string
    {
        foreach (self::SETUP_PARTS as $name => [, $idField]) {
            if ($idField === $field) {
                return $name;
            }
        }
        throw new \LogicException("No part of a setup is named by $field");
    }

    /**
     * An id the body names is a live record of the account's, and goes with
     * the parts it is joined to: a campaign is in the category sent beside
     * it, a landing page is one of the campaign's own, and an account is on
     * the traffic source sent beside it.
     *
     * @param array<string, int> $ids
     * @return array<string, mixed> the record
     */
    private function assertSetupPartFits(string $name, int $id, Controller $maker, array $ids): array
    {
        try {
            $record = (array) ($maker === $this ? parent::get($id) : $maker->get($id))['data'];
        } catch (\Api\V3\Exception\NotFoundException) {
            $list = '/' . str_replace('_', '-', $name) . 's';
            throw new \Api\V3\Exception\ValidationException('Validation failed', [$name => "$id is not one of yours, or it was removed (GET $list lists them)"]);
        }
        $error = match (true) {
            $name === 'campaign' && $ids['aff_network'] !== 0 && (int) $record['aff_network_id'] !== $ids['aff_network']
                => ['aff_network', "Campaign $id is in category {$record['aff_network_id']}, not {$ids['aff_network']}: leave aff_network out"],
            $name === 'ppc_account' && $ids['ppc_network'] !== 0 && (int) $record['ppc_network_id'] !== $ids['ppc_network']
                => ['ppc_account', "Account $id is on traffic source {$record['ppc_network_id']}, not {$ids['ppc_network']}: leave ppc_network out"],
            $name === 'landing_page' && (int) $record['landing_page_type'] !== 0
                => ['landing_page', "Landing page $id is advanced: its tracker names no campaign, so make it with POST /trackers"],
            $name === 'landing_page' && (int) $record['aff_campaign_id'] !== $ids['campaign']
                => ['landing_page', "Landing page $id promotes campaign {$record['aff_campaign_id']}, not this setup's: name that campaign, or send a new landing page"],
            default => null,
        };
        if ($error !== null) {
            throw new \Api\V3\Exception\ValidationException('Validation failed', [$error[0] => $error[1]]);
        }

        return $record;
    }

    /**
     * A dry run's answer: the parts as they were made before the rollback,
     * without what a second run would give differently (their ids and the
     * link, null here).
     *
     * @param array<string, int|array<array-key, mixed>|null> $parts
     * @param array{data: array<string, mixed>} $answer
     * @return array{data: array<string, mixed>}
     */
    private static function setupPreview(array $parts, array $answer): array
    {
        $data = $answer['data'];
        $unknown = ['aff_campaign_id_public', 'landing_page_id_public', ...array_map(
            static fn (string $name): string => self::SETUP_PARTS[$name][1],
            $data['created']
        )];
        if (!isset($parts['tracker']['tracker_id_public'])) {
            $unknown[] = 'tracker_id_public';
        }
        foreach ($data['created'] as $name) {
            $record = array_diff_key($data[$name], ['version' => 1, 'etag' => 1]);
            foreach (array_intersect($unknown, array_keys($record)) as $field) {
                // 0 is "none" (a tracker with no landing page), not an id to come.
                $record[$field] = $record[$field] === 0 ? 0 : null;
            }
            if ($name === 'ppc_network') {
                $record['variables'] = array_map(
                    static fn (array $variable): array => ['ppc_variable_id' => null, 'ppc_network_id' => null] + $variable,
                    $record['variables']
                );
            }
            $data[$name] = $record;
        }
        $would = $data['created'];
        unset($data['created']);

        return ['data' => ['dry_run' => true, 'action' => 'setup', 'resource' => 'campaigns', 'would_create' => $would, 'link' => null] + $data];
    }

    /** Set while a clone's or a setup's transaction is open: the reads in it leave the account's other campaigns alone. */
    private bool $publicIdsRepaired = false;

    #[\Override]
    protected function beforeCreate(array $payload): array
    {
        $extras = [
            'aff_campaign_time'      => ['type' => 'i', 'value' => time()],
        ];
        $this->assertPayoutIsInItsCurrency($payload, []);
        // A campaign is in the account's currency unless the request says
        // another: the column's default (USD) is no account's choice
        // (CampaignCurrency::paidIn()).
        if (!array_key_exists('aff_campaign_currency', $payload) || $payload['aff_campaign_currency'] === null || $payload['aff_campaign_currency'] === '') {
            $account = \Prosper202\Conversion\Ledger\RowCurrency::ofAccount(new \Prosper202\Database\Connection($this->db), $this->userId);
            if ($account !== \Prosper202\Conversion\Ledger\RowCurrency::UNKNOWN) {
                $extras['aff_campaign_currency'] = ['type' => 's', 'value' => $account];
            }
        }
        foreach ($this->pendingLinks as $column => $value) {
            $extras[$column] = ['type' => 'i', 'value' => $value];
        }

        return $extras;
    }

    /**
     * The public id: the setup page's rand-id-rand, unique by construction.
     * It was a random 8-digit number, which go.php resolves across every
     * account, so two campaigns could share one.
     */
    #[\Override]
    protected function afterCreate(int $insertId, array $payload): void
    {
        $this->assignPublicId('aff_campaign_id_public', $insertId);
    }

    /** A list repairs the account's id-less rows once its request has been checked. */
    #[\Override]
    protected function beforeListRead(): void
    {
        if (!LookupOptions::skipInitialization()) {
            $this->repairMissingPublicIds();
        }
    }

    #[\Override]
    public function get(int|string $id): array
    {
        if (!LookupOptions::skipInitialization()) {
            $this->repairMissingPublicIds();
        }
        return parent::get($id);
    }

    /**
     * A campaign with no public id cannot be tracked: go.php and the
     * advanced landing-page code carry acip=<public id>, and the offer
     * redirects resolve the campaign by it. The setup page gives a new
     * campaign one with an UPDATE after its INSERT (aff_campaigns.php), so a
     * campaign whose UPDATE failed, or one from before the column was
     * filled, has none — NULL, or 0, which is no id either: 0 is not a
     * rand-id-rand, and every campaign holding it would answer acip=0.
     *
     * The landing-page code endpoint gave such a campaign one when it named
     * it (SetupCodeController), and the API's own reads did not, so the
     * campaign the API listed had no id to put in a link. Like
     * LandingPagesController::repairMissingPublicIds(), every read here gives
     * this account's id-less campaigns the setup page's form first (a random
     * digit, the row id, a random digit — unique by construction — with a
     * leading digit that keeps it inside INT UNSIGNED): one indexed UPDATE, a
     * no-op once every campaign has one. A campaign that has an id is never
     * touched.
     *
     * Public for the landing-page code (SetupCodeController), which writes
     * the campaign's public id into every outbound link it builds.
     */
    public function repairMissingPublicIds(): void
    {
        if ($this->publicIdsRepaired) {
            return;
        }
        $stmt = $this->prepare(
            'UPDATE 202_aff_campaigns
             SET aff_campaign_id_public = CAST(CONCAT(
                 FLOOR(1 + RAND() * IF(aff_campaign_id >= 10000000, 4, 9)), aff_campaign_id, FLOOR(1 + RAND() * 9)
             ) AS UNSIGNED)
             WHERE user_id = ? AND (aff_campaign_id_public IS NULL OR aff_campaign_id_public = 0)'
        );
        $this->bind($stmt, 'i', $this->userId);
        $this->execute($stmt, 'Campaign public id repair failed');
        $stmt->close();
    }

    /** A campaign whose address changed restarts the results of the rules that send to it (RuleSplitTime). */
    #[\Override]
    protected function writeRow(?array $current, array $clean, callable $write): mixed
    {
        if ($current === null || array_intersect_key($clean, array_flip(RuleSplitTime::ADDRESS[RuleSplitTime::CAMPAIGN])) === []) {
            return $write();
        }

        return RuleSplitTime::withAddressWrite(
            new Connection($this->db),
            $this->userId,
            RuleSplitTime::CAMPAIGN,
            [(int) $current['aff_campaign_id']],
            $write
        );
    }

    #[\Override]
    public function update(int|string $id, array $payload): array
    {
        $before = $this->categoryOf($this->get($id));
        $links = $this->linksIn($payload);
        if ($links === []) {
            return $this->queueRollupIfMoved($id, $before, parent::update($id, $payload));
        }
        foreach (array_keys($links) as $column) {
            unset($payload[$column]);
        }

        if ($payload !== []) {
            // One UPDATE: the other fields and the links together, through
            // beforeUpdate(). The base records the change after it, so the
            // change feed's record carries the links as written — a separate
            // link UPDATE after parent::update() left the feed holding the
            // old link for good. A payload the base refuses changes nothing.
            $this->pendingLinks = $links;
            try {
                return $this->queueRollupIfMoved($id, $before, parent::update($id, $payload));
            } catch (\Api\V3\Exception\NothingToUpdateException) {
                // The rest of the body is read-only values the campaign
                // already holds (a GET body sent back with a new link), which
                // the base checked: the links are the whole write.
            } finally {
                $this->pendingLinks = [];
            }
        }

        // The links alone: the base refuses a payload with no writable field,
        // so they are their own UPDATE — with the base's preconditions
        // (ownership, If-Match) and its change record. No transaction of its
        // own: bulk-upsert already wraps this call in one, inside which
        // Connection::transaction() refuses to begin (a nested begin commits
        // the outer, CLAUDE.md #13).
        $current = $this->get($id);
        $this->assertIfMatchSatisfied((array)$current['data']);
        // The column names come from linksIn(), never from the request.
        $sets = implode(', ', array_map(static fn (string $column): string => "$column = ?", array_keys($links)));
        $stmt = $this->prepare("UPDATE 202_aff_campaigns SET $sets WHERE aff_campaign_id = ? AND user_id = ?");
        $campaignId = (int)$id;
        $this->bind($stmt, str_repeat('i', count($links)) . 'ii', ...[...array_values($links), $campaignId, $this->userId]);
        $this->execute($stmt, 'Campaign link failed');
        $stmt->close();

        // As in the base update(): the write has landed, so a later failure
        // must not read as "the update did not happen".
        try {
            $updated = $this->get($id);
            $this->recordChange('update', (array)$updated['data']);
        } catch (\Throwable $e) {
            throw new \Api\V3\Exception\WriteCommittedException('campaign', $e);
        }

        return $this->queueRollupIfMoved($id, $before, $updated);
    }

    /** @param array<string, mixed> $record a get() answer */
    private function categoryOf(array $record): int
    {
        return (int) (((array) $record['data'])['aff_network_id'] ?? 0);
    }

    /**
     * A campaign moved to another category queues its clicks' report rows
     * for the cron job to roll up again: the rows keep the category they
     * were rolled up under, and the readers filter and group by it
     * (Prosper202\DataEngine\RollupRefresh). The update has landed, so a
     * queue that fails is reported as landed (CLAUDE.md #13).
     *
     * @param array<string, mixed> $updated
     * @return array<string, mixed>
     */
    private function queueRollupIfMoved(int|string $id, int $before, array $updated): array
    {
        if ($this->categoryOf($updated) === $before) {
            return $updated;
        }
        try {
            $conn = new \Prosper202\Database\Connection($this->db);
            \Prosper202\DataEngine\RollupRefresh::campaign($conn, $this->userId, (int) $id, time());
        } catch (\Throwable $e) {
            throw new \Api\V3\Exception\WriteCommittedException('campaign', $e);
        }

        return $updated;
    }

    #[\Override]
    protected function beforeUpdate(int|string $id, array $payload): array
    {
        if (array_intersect_key($payload, self::PAYOUT_FIELDS) !== []) {
            $this->assertPayoutIsInItsCurrency($payload, (array) $this->get($id)['data']);
        }
        $extras = [];
        foreach ($this->pendingLinks as $column => $value) {
            $extras[$column] = ['type' => 'i', 'value' => $value];
        }

        return $extras;
    }

    private const array PAYOUT_FIELDS = [
        'aff_campaign_payout' => 0,
        'aff_campaign_currency' => '',
        'aff_campaign_foreign_payout' => 0,
    ];

    /**
     * A body's payout is in the account's currency, and its foreign payout in
     * the campaign's: nothing converts either. So a body that names another
     * currency and gives no payout in it is refused: every reader would take
     * that payout for the account's (CampaignCurrency::paidIn()), and the
     * currency named would say nothing. A payout of 0 needs none: the
     * campaign is paid what its postbacks send, in its currency, as the body
     * says. A campaign already stored so can still be edited in its currency.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $current the stored campaign, [] for a new one
     */
    private function assertPayoutIsInItsCurrency(array $payload, array $current): void
    {
        $currencyOf = static fn (array $row): string
            => strtoupper(trim((string) ($row['aff_campaign_currency'] ?? '')));
        $named = $currencyOf($payload);
        $kept = $named === '' || $named === $currencyOf($current);
        if (!$kept && !in_array($named, UsersController::SUPPORTED_CURRENCIES, true)) {
            throw new \Api\V3\Exception\ValidationException('Not a currency Prosper202 counts in', [
                'aff_campaign_currency' => 'Must be one of ' . implode(', ', UsersController::SUPPORTED_CURRENCIES),
            ]);
        }
        $account = \Prosper202\Conversion\Ledger\RowCurrency::ofAccount(
            new \Prosper202\Database\Connection($this->db),
            $this->userId
        );
        if ($account === \Prosper202\Conversion\Ledger\RowCurrency::UNKNOWN) {
            return;
        }
        $unsaid = static fn (array $row): bool => !in_array($currencyOf($row), ['', $account], true)
            && \Prosper202\Setup\CampaignCurrency::paidIn($row + self::PAYOUT_FIELDS, $account) === null;
        $after = array_intersect_key($payload, self::PAYOUT_FIELDS) + $current;
        if ($unsaid($after) && !($kept && $unsaid($current))) {
            $in = $currencyOf($after);
            throw new \Api\V3\Exception\ValidationException('The payout is not given in the campaign\'s currency', [
                'aff_campaign_foreign_payout' => 'Required with aff_campaign_currency ' . $in . ': the payout in ' . $in
                    . ', with aff_campaign_payout the same amount in ' . $account
                    . ', your account\'s currency (nothing converts them).'
                    . ' For a payout in ' . $account . ', leave aff_campaign_currency out or send ' . $account . '.',
            ]);
        }
    }

    /**
     * Put each campaign's current state in the change feed, for a write that
     * changed it from outside this controller: a registration delete and a
     * user purge unlink every campaign linked to the registrations they
     * remove, with an UPDATE of their own. Call it after that write has
     * committed. A campaign that is deleted, or no longer this user's, is
     * not in the feed and is skipped.
     *
     * @param list<int> $campaignIds
     */
    public function recordLinkChanges(array $campaignIds): void
    {
        foreach ($campaignIds as $campaignId) {
            try {
                $record = (array)$this->get($campaignId)['data'];
            } catch (\Api\V3\Exception\NotFoundException) {
                continue;
            }
            $this->recordChange('update', $record);
        }
    }

    /**
     * The attribution model a campaign may name, read from the RAW value as
     * the setup page reads it: null, 0 or '' is the account's default model;
     * otherwise a canonical positive id naming one of the caller's own
     * models (ModelRepository::row, which the page uses). Anything else is a
     * 422, never a cast to some other id.
     */
    private function attributionModelLink(mixed $raw): ?int
    {
        if ($raw === null || $raw === 0 || $raw === '0' || $raw === '') {
            return null;
        }
        $text = is_int($raw) ? (string)$raw : (is_string($raw) ? $raw : null);
        if ($text === null || preg_match('/^[1-9][0-9]{0,9}$/D', $text) !== 1 || (int)$text > 2147483647) {
            throw new \Api\V3\Exception\ValidationException('Invalid attribution_model_id', [
                'attribution_model_id' => 'must be one of your attribution model ids (GET /attribution/models), or null for the account default',
            ]);
        }
        $modelId = (int)$text;
        $model = (new \Prosper202\Attribution\ModelRepository(new \Prosper202\Database\Connection($this->db)))->row($this->userId, $modelId);
        if ($model === null) {
            throw new \Api\V3\Exception\ValidationException('Unknown attribution model', [
                'attribution_model_id' => 'model ' . $modelId . ' is not one of yours (GET /attribution/models lists them)',
            ]);
        }

        return $modelId;
    }

    /**
     * The registration a campaign may be linked to, read from the RAW value
     * before anything casts it (CLAUDE.md #18): null or 0 unlinks; otherwise
     * a canonical positive id (a JSON integer or its digits) naming one of
     * the caller's own ANDROID registrations. Anything else is a 422, never
     * a cast to some other id.
     */
    private function registrationLink(mixed $raw): ?int
    {
        if ($raw === null || $raw === 0 || $raw === '0') {
            return null;
        }
        $text = is_int($raw) ? (string)$raw : (is_string($raw) ? $raw : null);
        if ($text === null || preg_match('/^[1-9][0-9]{0,9}$/D', $text) !== 1 || (int)$text > 4294967295) {
            throw new \Api\V3\Exception\ValidationException('Invalid app_registration_id', [
                'app_registration_id' => 'must be an Android registration id from GET /apps?platform=android, or null to unlink',
            ]);
        }
        $registrationId = (int)$text;
        $stmt = $this->prepare('SELECT platform FROM 202_app_registrations WHERE registration_id = ? AND user_id = ? LIMIT 1');
        $this->bind($stmt, 'ii', $registrationId, $this->userId);
        $this->execute($stmt, 'Registration lookup failed');
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new \Api\V3\Exception\DatabaseException('Registration lookup failed');
        }
        $row = $result->fetch_assoc();
        $stmt->close();
        if (!is_array($row)) {
            throw new \Api\V3\Exception\ValidationException('Unknown app registration', [
                'app_registration_id' => 'registration ' . $registrationId . ' is not one of yours (GET /apps lists them)',
            ]);
        }
        if ((string)$row['platform'] !== \Api\V3\Apps\AppIdentity::ANDROID) {
            throw new \Api\V3\Exception\ValidationException('Not an Android app', [
                'app_registration_id' => 'registration ' . $registrationId . ' is an iOS app; a campaign links the Android app its store links install',
            ]);
        }

        return $registrationId;
    }
}
