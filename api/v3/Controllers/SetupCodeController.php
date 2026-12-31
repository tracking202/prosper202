<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Support\LookupOptions;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\LandingPageCheckLimit;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TrackingBaseLookup;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;
use Prosper202\Setup\LandingPageCheck;
use Prosper202\Setup\LandingPageCheckResult;
use Prosper202\Setup\LandingPageCheckStore;
use Prosper202\Setup\LandingPageCode;
use Prosper202\Setup\PostbackCode;

/**
 * The code the Setup section hands out, as REST:
 *
 * - GET /landing-pages/{id}/code — Setup › Get LP Code: the loader script
 *   and the ways out to the offer, for a simple page, or for each offer of
 *   an advanced one (`?offers=campaign:12,rotator:3`);
 * - POST /landing-pages/{id}/check — its "Check my page": whether the page
 *   at the saved URL carries that code;
 * - GET /conversions/postback-code — Setup › Postback / Pixel: the simple,
 *   advanced and universal pixels and postback URLs, filled with the amount,
 *   sub id and campaign given.
 *
 * Every snippet is built by the class the pages build theirs with
 * (Prosper202\Setup\LandingPageCode, PostbackCode), on the base the
 * tracker link uses (TrackingBaseLookup). What the pages refuse is refused
 * here, by the pages' sentences where they have one, and what the pages
 * could not be asked for (a malformed offer, a value that would break the
 * snippet, a parameter nobody reads) is refused too rather than ignored
 * (CLAUDE.md #4): every query value is read as sent, before any cast.
 *
 * The routes ask for the Setup pages' role permission,
 * access_to_setup_section, in their group middleware (index.php).
 */
final class SetupCodeController
{
    public const TOKEN_WITHHELD = 'These URLs leave out p202_token: this API key may read conversions but not write them,'
        . ' and once the account requires its token, the token records and reverses them.'
        . ' Use a key with conversions:write, or copy the URLs from'
        . ' Setup › Postback / Pixel.';

    use StatementHelpers;
    use TrackingBaseLookup;

    /** The most offers one advanced page's code is built for at once. */
    public const MAX_OFFERS = 100;

    private const LANDING_PAGE_TYPES = [0 => 'simple', 1 => 'advanced'];

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /**
     * GET /landing-pages/{id}/code.
     *
     * @param array<string, mixed> $query the query string, as sent
     * @param array<string, mixed>|null $server the request ($_SERVER)
     * @return array{data: array<string, mixed>}
     */
    public function landingPageCode(int $id, array $query, ?array $server = null, ?int $now = null): array
    {
        self::refuseUnknown($query, ['offers'], 'GET /landing-pages/{id}/code takes offers (an advanced page\'s campaigns and redirectors) and nothing else');
        $now ??= time();

        // A page the API created before public ids were assigned has none,
        // and every snippet carries it: give it one first, as a read of
        // the page through the API does.
        $skip = LookupOptions::skipInitialization($server);
        if (!$skip) {
            (new LandingPagesController($this->db, $this->userId))->repairMissingPublicIds();
        }
        $page = $this->landingPage($id, $skip);

        $type = (int) $page['landing_page_type'];
        if (!isset(self::LANDING_PAGE_TYPES[$type])) {
            throw new ValidationException('This landing page has no code', [
                'landing_page_type' => "Landing page $id has type $type; Get LP Code makes code for a simple page (0) or an advanced one (1). Set its landing_page_type first.",
            ]);
        }
        $base = LandingPageCode::protocolRelative($this->trackingBaseUrl($server));
        $publicId = (string) $page['landing_page_id_public'];
        $url = (string) $page['landing_page_url'];

        $data = [
            'landing_page_id' => (int) $page['landing_page_id'],
            'landing_page_id_public' => (int) $page['landing_page_id_public'],
            'landing_page_type' => self::LANDING_PAGE_TYPES[$type],
            'landing_page_nickname' => (string) $page['landing_page_nickname'],
            'landing_page_url' => $url,
            'base_url' => $base,
            'loader' => LandingPageCode::loader($base, $publicId),
            'loader_deferred_pixel' => LandingPageCode::loader($base, $publicId, true),
        ];

        if ($type === 0) {
            if (array_key_exists('offers', $query)) {
                throw new ValidationException('A simple landing page has no offers to choose', [
                    'offers' => "Landing page $id is a simple page: it links out to its own campaign. Offers are for an advanced page (landing_page_type 1); drop offers.",
                ]);
            }
            $campaignUrl = $this->requireLiveCampaign($page);
            $data += [
                'aff_campaign_id' => (int) $page['aff_campaign_id'],
                'purlink' => LandingPageCode::simplePurLink($campaignUrl),
                'outbound_link' => LandingPageCode::simpleOutboundLink($base, $publicId),
                'outbound_php' => LandingPageCode::simpleOutboundPhp($base, $publicId, $url, $now),
                'outbound_javascript' => LandingPageCode::simpleOutboundJavascript($base, $publicId),
            ];
        } else {
            $offers = [];
            foreach ($this->offers($query) as $position => [$offerType, $offerId]) {
                $offers[] = $offerType === 'campaign'
                    ? $this->campaignOffer($position, $offerId, $base, $url, $now, $skip)
                    : $this->rotatorOffer($position, $offerId, $base, $url, $now);
            }
            $data['offers'] = $offers;
        }
        $data['segments'] = LandingPageCode::SEGMENTS;

        return ['data' => $data];
    }

    /**
     * POST /landing-pages/{id}/check: "Check my page" (Setup › Get LP Code).
     * Fetches the page's saved URL as the page's button does
     * (LandingPageCheck: public addresses only, each redirect checked),
     * keeps the answer for Setup › Landing Pages (LandingPageCheckStore) and
     * returns it. A page that could not be fetched is an answer too
     * (`status: error`, `found: false`), not a failed request.
     *
     * A page checked less than LandingPageCheckLimit::COOLDOWN seconds ago,
     * for the URL it has now, is answered from that check (`fetched: false`)
     * with nothing fetched or counted. Otherwise the fetch is taken from the
     * key's limit first ($limit), and refused with a 429 past it.
     * Restricted lookups only return recent results and never start a fetch.
     *
     * @param array<string, mixed> $query the query string, as sent
     * @param array<array-key, mixed> $payload the body, as decoded
     * @param array<string, mixed>|null $server the request ($_SERVER)
     * @return array{data: array<string, mixed>}
     */
    public function landingPageCheck(
        int $id,
        array $query,
        array $payload,
        LandingPageCheckLimit $limit,
        ?array $server = null,
        ?LandingPageCheck $checker = null,
        ?int $now = null
    ): array {
        self::refuseUnknown($query, [], 'POST /landing-pages/{id}/check takes no parameters');
        PayloadKeys::refuseUnknown($payload, [], 'a landing page check');
        $clock = $now === null ? static fn (): int => time() : static fn (): int => $now;

        $skip = LookupOptions::skipInitialization($server);
        if (!$skip) {
            (new LandingPagesController($this->db, $this->userId))->repairMissingPublicIds();
        }
        $page = $this->landingPage($id, $skip);
        $store = new LandingPageCheckStore(new Connection($this->db), $checker, $clock);
        try {
            $last = $store->forPage($this->userId, $id);
            $age = $last === null ? null : $clock() - $last['checked_at'];
            if ($last !== null && $age >= 0 && $age < LandingPageCheckLimit::COOLDOWN) {
                $result = new LandingPageCheckResult(
                    $last['status'],
                    $last['message'],
                    LandingPageCheck::otherIdsNamedIn($last['status'], $last['message'])
                );
                $checkedAt = $last['checked_at'];
                $fetchAgainIn = LandingPageCheckLimit::COOLDOWN - $age;
            } elseif ($skip) {
                throw new ValidationException(
                    'No recent result. Run a new landing page check in Setup first.',
                    ['check' => 'A fresh check saves a result. Restricted lookups can only read a recent check.']
                );
            } else {
                $limit->take();
                $host = LandingPageCheckStore::hostOf($this->trackingBaseUrl($server));
                $result = $store->run($this->userId, $id, $host);
                $checkedAt = $clock();
                $fetchAgainIn = null;
            }
        } catch (\Api\V3\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new DatabaseException('Landing page check: ' . $e->getMessage(), $e);
        }
        if ($result === null) {
            throw new NotFoundException("Landing page $id not found");
        }

        $data = [
            'landing_page_id' => (int) $page['landing_page_id'],
            'landing_page_id_public' => (int) $page['landing_page_id_public'],
            'landing_page_url' => (string) $page['landing_page_url'],
            'status' => $result->status,
            'found' => in_array($result->status, [LandingPageCheckResult::PRESENT, LandingPageCheckResult::LEGACY], true),
            'message' => str_replace('the code above', 'the code from GET /landing-pages/' . $id . '/code', $result->message),
            'other_landing_page_ids_public' => $result->otherIds,
            'checked_at' => $checkedAt,
            'fetched' => $fetchAgainIn === null,
        ];
        if ($fetchAgainIn !== null) {
            $data['fetch_again_in_seconds'] = $fetchAgainIn;
            $seconds = static fn (int $n): string => $n . ($n === 1 ? ' second' : ' seconds');
            $data['note'] = $skip
                ? 'Showing the recent result. Run a new check in Setup when the cooldown ends.'
                : 'This page was checked ' . $seconds($clock() - $checkedAt) . ' ago,'
                . ' and that check is the answer:'
                . ' a page is fetched at most once every ' . LandingPageCheckLimit::COOLDOWN . ' seconds. Ask again in '
                . $seconds($fetchAgainIn) . ' to have it fetched now.';
        }

        return ['data' => $data];
    }

    /**
     * GET /conversions/postback-code.
     *
     * The URLs carry the account's postback token only for a caller that may
     * write conversions ($withToken: index.php passes whether the key has
     * conversions:write), since once the account requires it the token records and
     * reverses them.
     * For any other the URLs leave it out and postback_token_withheld says
     * why; nothing is minted or opened for it. postback_id builds them for a
     * saved postback, with its id and its own token.
     *
     * @param array<string, mixed> $query the query string, as sent
     * @param array<string, mixed>|null $server the request ($_SERVER)
     * @return array{data: array<string, mixed>}
     */
    public function postbackCode(array $query, ?array $server = null, bool $withToken = false): array
    {
        self::refuseUnknown($query, ['amount', 'subid', 'campaign_id', 'scheme', 'postback_id'], 'GET /conversions/postback-code takes amount, subid, campaign_id, scheme and postback_id');
        $errors = [];
        $values = [];
        foreach (['amount', 'subid'] as $key) {
            $value = $query[$key] ?? '';
            if (!is_string($value)) {
                $errors[$key] = 'Must be a single value';
                continue;
            }
            $problem = PostbackCode::problem($value);
            if ($problem !== null) {
                $errors[$key] = $problem;
                continue;
            }
            $values[$key] = $value;
        }

        $scheme = $query['scheme'] ?? null;
        if ($scheme !== null && !in_array($scheme, ['http', 'https'], true)) {
            $errors['scheme'] = 'Must be http or https (omit it to use the scheme the tracking domain is reached on)';
        }

        $campaignId = null;
        $rawCampaign = $query['campaign_id'] ?? null;
        if ($rawCampaign !== null) {
            $campaignId = is_string($rawCampaign) ? self::positiveId($rawCampaign) : null;
            if ($campaignId === null) {
                $errors['campaign_id'] = 'Must be a campaign id (a whole number from `p202 campaign list`)';
            } elseif ($this->liveCampaign($campaignId) === null) {
                $errors['campaign_id'] = "Campaign $campaignId is not yours, or it was removed";
            }
        }
        $skip = LookupOptions::skipInitialization($server);
        $postback = null;
        if (array_key_exists('postback_id', $query)) {
            $postbackId = is_string($query['postback_id']) ? self::positiveId($query['postback_id']) : null;
            if ($postbackId !== null && $withToken) {
                $postback = $skip
                    ? $this->savedPostbacks()->findStored($this->userId, $postbackId)
                    : $this->savedPostbacks()->find($this->userId, $postbackId);
            }
            if ($postback === null) {
                $errors['postback_id'] = $withToken
                    ? 'Must be one of your saved postbacks (a whole number from `p202 conversion saved-postback list`)'
                    : 'Needs a key with conversions:write, as the saved postbacks do';
            }
        }
        if ($errors !== []) {
            throw new ValidationException('Invalid postback code request', $errors);
        }

        $base = $this->trackingBaseUrl($server);
        if (is_string($scheme)) {
            $base = $scheme . substr($base, (int) strpos($base, '://'));
        }
        $root = $base . 'tracking202/static/';
        // Every URL carries the account's postback token, minted the first
        // time one is handed out (Prosper202\Conversion\PostbackAuth), for a
        // caller that may write conversions; a saved postback's carry its id
        // and its own token.
        $auth = null;
        if ($postback !== null) {
            $mode = $postback->mode;
            $token = $this->savedPostbacks()->shown($postback, time())['settings']->token;
            if ($token === null) {
                throw new ValidationException('Invalid postback code request', ['postback_id' => 'The token of saved postback ' . $postback->id
                    . ' cannot be opened; make a new one: POST /conversions/postbacks/' . $postback->id . '/rotate']);
            }
        } else {
            $store = new PostbackAuthStore(new Connection($this->db));
            $auth = $withToken && !$skip ? $store->ensureCredentials($this->userId, time()) : null;
            $mode = $auth?->mode ?? ($skip ? $store->storedMode($this->userId) : $store->mode($this->userId));
            $token = $auth === null ? null : (string) $auth->token;
        }
        $snippets = PostbackCode::snippets($root, $values['amount'], $campaignId === null ? '' : (string) $campaignId, $values['subid'],
            (string) $token, $postback === null ? '' : $postback->publicId);

        return ['data' => [
            'scheme' => substr($base, 0, (int) strpos($base, '://')),
            'base_url' => $root,
            'amount' => $values['amount'],
            'subid' => $values['subid'],
            'campaign_id' => $campaignId,
            // The saved postback the URLs name; null for the account's own.
            'postback_id' => $postback?->id,
            'postback_name' => $postback?->name,
            'postback_token' => $token,
            'postback_token_withheld' => match (true) {
                $token !== null => null,
                $skip && $withToken => 'This lookup skipped initialization. Use Setup › Postback / Pixel for a complete URL.',
                default => self::TOKEN_WITHHELD,
            },
            'postback_auth_mode' => $mode->value,
            'postback_auth_recovered' => $auth?->recoveryNotice(),
        ] + $snippets];
    }

    private function savedPostbacks(): SavedPostbackStore
    {
        return new SavedPostbackStore(new Connection($this->db));
    }

    /**
     * Parameters this endpoint does not read are refused by name: a
     * misspelled `offer=` would otherwise answer as if no offer were asked
     * for.
     *
     * @param array<string, mixed> $query
     * @param list<string> $known
     */
    private static function refuseUnknown(array $query, array $known, string $takes): void
    {
        $unknown = array_diff(array_map('strval', array_keys($query)), $known);
        if ($unknown !== []) {
            $errors = [];
            foreach ($unknown as $key) {
                $errors[$key] = 'Unknown parameter; ' . $takes;
            }
            throw new ValidationException('Unknown parameter(s): ' . implode(', ', $unknown), $errors);
        }
    }

    /** A whole number id as sent ("12", never "12.0", "1e3" or "012"), or null. */
    private static function positiveId(string $raw): ?int
    {
        return preg_match('/^[1-9]\d{0,9}$/D', $raw) === 1 && (int) $raw <= 4294967295 ? (int) $raw : null;
    }

    /**
     * An advanced page's offers, in order: `campaign:<id>` or
     * `rotator:<id>`, comma separated, numbered 1… as the page numbers them.
     * The page refuses a page with no offer chosen; so does this.
     *
     * @param array<string, mixed> $query
     * @return array<int, array{string, int}> position => [type, id]
     */
    private function offers(array $query): array
    {
        $how = 'Give each offer as campaign:<id> (`p202 campaign list`) or rotator:<id> (`p202 rotator list`), comma separated, e.g. offers=campaign:12,rotator:3';
        if (!array_key_exists('offers', $query)) {
            throw new ValidationException('Please select a campaign or rotator', [
                'offers' => 'An advanced landing page links out to one or more offers. ' . $how,
            ]);
        }
        $raw = $query['offers'];
        if (!is_string($raw) || trim($raw) === '') {
            throw new ValidationException('Please select a campaign or rotator', ['offers' => $how]);
        }
        $items = explode(',', $raw);
        if (count($items) > self::MAX_OFFERS) {
            throw new ValidationException('Too many offers', ['offers' => 'At most ' . self::MAX_OFFERS . ' offers at once']);
        }
        $offers = [];
        $errors = [];
        foreach ($items as $index => $item) {
            $position = $index + 1;
            if (preg_match('/^(campaign|rotator):([1-9]\d{0,9})$/D', $item, $m) !== 1 || (int) $m[2] > 4294967295) {
                $errors["offers[$position]"] = "Offer $position (" . json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ') is not an offer. ' . $how;
                continue;
            }
            $offers[$position] = [$m[1], (int) $m[2]];
        }
        if ($errors !== []) {
            throw new ValidationException('Invalid offers', $errors);
        }

        return $offers;
    }

    /** @return array<string, mixed> */
    private function campaignOffer(int $position, int $campaignId, string $base, string $landingPageUrl, int $now, bool $skip): array
    {
        $campaign = $this->liveCampaign($campaignId);
        if ($campaign === null) {
            throw new ValidationException('Invalid offers', ["offers[$position]" => "Offer $position: that campaign is not yours, or it was removed."]);
        }
        if (in_array($campaign['aff_campaign_id_public'], [null, 0], true)) {
            // A campaign with no public id (NULL, or 0) cannot be carried by
            // acip=: give it one, the repair every API read of campaigns
            // runs (CampaignsController::repairMissingPublicIds()).
            if ($skip) {
                throw new ValidationException("Campaign $campaignId has no public ID, and this lookup may not give it one. Run `p202 campaign list` once without --staged or --read-only, then ask again.");
            }
            (new CampaignsController($this->db, $this->userId))->repairMissingPublicIds();
            $campaign = $this->liveCampaign($campaignId);
            if ($campaign === null || in_array($campaign['aff_campaign_id_public'], [null, 0], true)) {
                throw new DatabaseException("Campaign $campaignId has no public id");
            }
        }
        $publicId = (string) $campaign['aff_campaign_id_public'];
        $name = (string) $campaign['aff_campaign_name'];

        return [
            'position' => $position,
            'type' => 'campaign',
            'id' => $campaignId,
            'public_id' => (int) $publicId,
            'name' => $name,
            'purlink' => LandingPageCode::campaignPurLink((string) $campaign['aff_campaign_url'], $publicId),
            'outbound_link' => LandingPageCode::campaignOutboundLink($base, $publicId),
            'outbound_php' => LandingPageCode::campaignOutboundPhp($base, $publicId, $name, $landingPageUrl, $now),
        ];
    }

    /** @return array<string, mixed> */
    private function rotatorOffer(int $position, int $rotatorId, string $base, string $landingPageUrl, int $now): array
    {
        $stmt = $this->prepare('SELECT id, public_id, name FROM 202_rotators WHERE id = ? AND user_id = ? LIMIT 1');
        $this->bind($stmt, 'ii', $rotatorId, $this->userId);
        $rotator = $this->fetchOne($stmt, 'Redirector lookup failed');
        if ($rotator === null) {
            throw new ValidationException('Invalid offers', ["offers[$position]" => "Offer $position: that redirector is not yours, or it was removed."]);
        }
        $publicId = (string) $rotator['public_id'];
        $name = (string) $rotator['name'];

        return [
            'position' => $position,
            'type' => 'rotator',
            'id' => $rotatorId,
            'public_id' => (int) $publicId,
            'name' => $name,
            'outbound_link' => LandingPageCode::rotatorOutboundLink($base, $publicId),
            'outbound_php' => LandingPageCode::rotatorOutboundPhp($base, $publicId, $name, $landingPageUrl, $now),
        ];
    }

    /** @return array<string, mixed> */
    private function landingPage(int $id, bool $skip): array
    {
        $stmt = $this->prepare(
            'SELECT landing_page_id, landing_page_id_public, landing_page_type, landing_page_url, landing_page_nickname, aff_campaign_id
             FROM 202_landing_pages
             WHERE landing_page_id = ? AND user_id = ? AND landing_page_deleted = 0
             LIMIT 1'
        );
        $this->bind($stmt, 'ii', $id, $this->userId);
        $page = $this->fetchOne($stmt, 'Landing page lookup failed');
        if ($page === null) {
            throw new NotFoundException("Landing page $id not found");
        }
        if (in_array($page['landing_page_id_public'], [null, 0], true)) {
            if ($skip) {
                throw new ValidationException("Landing page $id has no public ID, and this lookup may not give it one. Run `p202 landing-page list` once without --staged or --read-only, then ask again.");
            }
            // repairMissingPublicIds() ran first, so this is not a page it
            // missed: a snippet with an empty lpip= tracks nothing.
            throw new DatabaseException("Landing page $id has no public id");
        }

        return $page;
    }

    /**
     * A simple page's campaign must be live, as the page's list of simple
     * pages only offers pages whose campaign is (get_simple_landing_code.php).
     *
     * @param array<string, mixed> $page
     */
    private function requireLiveCampaign(array $page): string
    {
        $stmt = $this->prepare('SELECT aff_campaign_url FROM 202_aff_campaigns WHERE aff_campaign_id = ? AND user_id = ? AND aff_campaign_deleted = 0 LIMIT 1');
        $campaignId = (int) $page['aff_campaign_id'];
        $this->bind($stmt, 'ii', $campaignId, $this->userId);
        $campaign = $this->fetchOne($stmt, 'Campaign lookup failed');
        if ($campaign === null) {
            throw new ValidationException('This landing page\'s campaign was removed', [
                'aff_campaign_id' => 'Landing page ' . (int) $page['landing_page_id'] . " promotes campaign $campaignId, which is not yours or was removed: Get LP Code does not offer its code. Point it at a live campaign first (`p202 landing-page update " . (int) $page['landing_page_id'] . ' --aff-campaign-id <id>`).',
            ]);
        }

        return (string) $campaign['aff_campaign_url'];
    }

    /**
     * One of the account's live campaigns, in a live category of its own: the
     * ones the pages' campaign lists offer (p202_setup_campaign_options()).
     *
     * @return array<string, mixed>|null
     */
    private function liveCampaign(int $campaignId): ?array
    {
        $stmt = $this->prepare(
            'SELECT ac.aff_campaign_id, ac.aff_campaign_id_public, ac.aff_campaign_name, ac.aff_campaign_url
             FROM 202_aff_campaigns ac
             INNER JOIN 202_aff_networks an ON an.aff_network_id = ac.aff_network_id AND an.user_id = ac.user_id
             WHERE ac.aff_campaign_id = ? AND ac.user_id = ? AND ac.aff_campaign_deleted = 0 AND an.aff_network_deleted = 0
             LIMIT 1'
        );
        $this->bind($stmt, 'ii', $campaignId, $this->userId);

        return $this->fetchOne($stmt, 'Campaign lookup failed');
    }

    /**
     * The statement's one row, or null when there is none. A failed read
     * throws: read as "no row", it would refuse a valid id as not found.
     *
     * @return array<string, mixed>|null
     */
    private function fetchOne(\mysqli_stmt $stmt, string $message): ?array
    {
        $this->execute($stmt, $message);
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new DatabaseException($message);
        }
        $row = $result->fetch_assoc();
        $stmt->close();

        return $row ?? null;
    }
}
