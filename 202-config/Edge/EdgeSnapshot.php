<?php

declare(strict_types=1);

namespace Prosper202\Edge;

use Prosper202\Click\CampaignUrls;
use Prosper202\Click\ClickCloaking;
use Prosper202\Consent\Signals\SignalPolicy;
use Prosper202\Database\Connection;
use Prosper202\Http\PrivacyRules;
use Prosper202\Http\PrivacySetting;
use Prosper202\Referral\LinkTokens;
use Prosper202\Rotator\Criterion;

/**
 * What an edge needs to redirect a visitor as dl.php and rtr.php would, and
 * nothing else: each column is named here, and no key, token, address or
 * account detail is among them (EdgeConfigIntegrationTest). A record is
 * listed only when a tracking link leads to it, and one another account's
 * record names is listed as naming none, as ClickPathReads reads it. What
 * is not listed is the install's to answer, so nothing here says why. That
 * includes what an edge can't do: sign a referral token (LinkTokens), and
 * read a visitor's consent cookies for an account that reads everyone's.
 *
 * Every table it reads is a source in ConfigChanges.
 */
final class EdgeSnapshot
{
    /** A tracking check's own link belongs to no user (TestAccount): the install answers it, so that the check sees its click. */
    private const TRACKERS = 'SELECT tr.tracker_id_public, tr.user_id, tr.click_cpc, tr.click_cpa, tr.click_cloaking,
                IFNULL(ac.aff_campaign_id, 0) AS campaign_id, ac.aff_campaign_cloaking,
                IFNULL(rt.id, 0) AS redirector_id, IFNULL(ppc.ppc_account_id, 0) AS ppc_account_id
           FROM 202_trackers AS tr
           JOIN 202_users AS u ON u.user_id = tr.user_id
           LEFT JOIN 202_aff_campaigns AS ac ON ac.aff_campaign_id = tr.aff_campaign_id AND ac.user_id = tr.user_id
           LEFT JOIN 202_rotators AS rt ON rt.id = tr.rotator_id AND rt.user_id = tr.user_id
           LEFT JOIN 202_ppc_accounts AS ppc ON ppc.ppc_account_id = tr.ppc_account_id AND ppc.user_id = tr.user_id
          WHERE tr.tracker_id_public > 0
          ORDER BY tr.tracker_id_public, tr.tracker_id';

    private const ACCOUNTS = 'SELECT u.user_id, u.user_public_publisher_id, up.user_id AS has_settings, up.user_pref_privacy,
                up.user_pref_privacy_masking, up.user_pref_privacy_cookies, up.user_pref_privacy_consent,
                up.user_pref_consent_signals, up.user_pref_consent_tools, up.user_pref_visitor_cookie_days,
                up.user_pref_dynamic_bid, up.user_keyword_searched_or_bidded, up.user_pref_referer_data, up.maxmind_isp,
                rs.emit_token
           FROM 202_users AS u
           LEFT JOIN 202_users_pref AS up ON up.user_id = u.user_id
           LEFT JOIN 202_referral_settings AS rs ON rs.user_id = u.user_id
          WHERE EXISTS (SELECT 1 FROM 202_trackers AS tr WHERE tr.user_id = u.user_id)
          ORDER BY u.user_id';

    private const REDIRECTORS = 'SELECT rt.id, rt.user_id, rt.default_url,
                IFNULL(ac.aff_campaign_id, 0) AS campaign_id, IFNULL(lp.landing_page_id, 0) AS landing_page_id
           FROM 202_rotators AS rt
           LEFT JOIN 202_aff_campaigns AS ac ON ac.aff_campaign_id = rt.default_campaign AND ac.user_id = rt.user_id
           LEFT JOIN 202_landing_pages AS lp ON lp.landing_page_id = rt.default_lp AND lp.user_id = rt.user_id
          WHERE EXISTS (SELECT 1 FROM 202_trackers AS tr WHERE tr.rotator_id = rt.id AND tr.user_id = rt.user_id)
          ORDER BY rt.id';

    /** In the order the redirects try them (RuleOrder). */
    private const RULES = "SELECT ru.id, ru.rotator_id FROM 202_rotator_rules AS ru
          WHERE ru.status = '1' ORDER BY ru.rotator_id, ru.position, ru.id";

    private const CRITERIA = 'SELECT cr.rule_id, cr.type, cr.statement, cr.value FROM 202_rotator_rules_criteria AS cr ORDER BY cr.rule_id, cr.id';

    private const REDIRECTS = 'SELECT rur.id, rur.rule_id, rur.weight, rur.redirect_url, rur.redirect_campaign, rur.redirect_lp,
                rur.auto_monetizer, IFNULL(ac.aff_campaign_id, 0) AS campaign_id, IFNULL(lp.landing_page_id, 0) AS landing_page_id
           FROM 202_rotator_rules_redirects AS rur
           JOIN 202_rotator_rules AS ru ON ru.id = rur.rule_id
           JOIN 202_rotators AS rt ON rt.id = ru.rotator_id
           LEFT JOIN 202_aff_campaigns AS ac ON ac.aff_campaign_id = rur.redirect_campaign AND ac.user_id = rt.user_id
           LEFT JOIN 202_landing_pages AS lp ON lp.landing_page_id = rur.redirect_lp AND lp.user_id = rt.user_id
          ORDER BY rur.rule_id, rur.id';

    private const CAMPAIGNS = 'SELECT ac.aff_campaign_id, ac.user_id, ac.aff_campaign_url, ac.aff_campaign_url_2, ac.aff_campaign_url_3,
                ac.aff_campaign_url_4, ac.aff_campaign_url_5, ac.aff_campaign_rotate, ac.aff_campaign_payout,
                ac.aff_campaign_cloaking, ac.identity_signals
           FROM 202_aff_campaigns AS ac ORDER BY ac.aff_campaign_id';

    private const LANDING_PAGES = 'SELECT lp.landing_page_id, lp.user_id, lp.landing_page_url
           FROM 202_landing_pages AS lp ORDER BY lp.landing_page_id';

    private \HashContext $hash;
    /** @var \Closure(string): void */
    private \Closure $out;
    /** @var array<int, true> the campaigns a link leads to */
    private array $campaigns = [];
    /** @var array<int, true> */
    private array $landingPages = [];
    /** @var array<int, true> accounts whose every link is the install's to answer */
    private array $installs = [];
    /** @var array{campaigns: array<int, true>, landing_pages: array<int, true>} those whose URL asks for a referral token */
    private array $signed = ['campaigns' => [], 'landing_pages' => []];

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Hands $out the snapshot's members as JSON, each with a comma before
     * it, in the transaction its caller opened, so that they agree.
     *
     * @param \Closure(string): void $out
     * @return string the SHA-256 of what was handed out
     */
    public function write(\Closure $out): string
    {
        $this->hash = hash_init('sha256');
        $this->out = $out;
        $this->campaigns = $this->landingPages = $this->installs = [];
        $this->signed = ['campaigns' => [], 'landing_pages' => []];
        $this->conn->eachRow($this->conn->prepareWrite(self::CAMPAIGNS), function (array $row): void {
            if (array_filter(CampaignUrls::inRotation($row), LinkTokens::isNamedIn(...)) !== []) {
                $this->signed['campaigns'][(int) $row['aff_campaign_id']] = true;
            }
        });
        $this->conn->eachRow($this->conn->prepareWrite(self::LANDING_PAGES), function (array $row): void {
            if (LinkTokens::isNamedIn($row['landing_page_url'])) {
                $this->signed['landing_pages'][(int) $row['landing_page_id']] = true;
            }
        });

        $this->accounts();
        $this->trackers();
        $this->redirectors();
        $this->rows('campaigns', self::CAMPAIGNS, fn (array $row): ?array => isset($this->campaigns[(int) $row['aff_campaign_id']]) ? [
            'id' => (int) $row['aff_campaign_id'],
            'account_id' => (int) $row['user_id'],
            // One URL, or those taken in turn (CampaignUrls).
            'urls' => array_map(strval(...), CampaignUrls::inRotation($row)),
            'payout' => (string) $row['aff_campaign_payout'],
            'cloaked' => (int) $row['aff_campaign_cloaking'] === 1,
            'identity_signals' => (string) $row['identity_signals'] === '1',
        ] : null);
        $this->rows('landing_pages', self::LANDING_PAGES, fn (array $row): ?array => isset($this->landingPages[(int) $row['landing_page_id']]) ? [
            'id' => (int) $row['landing_page_id'],
            'account_id' => (int) $row['user_id'],
            'url' => (string) $row['landing_page_url'],
        ] : null);

        return hash_final($this->hash);
    }

    private function accounts(): void
    {
        $install = $this->conn->fetchOne($this->conn->prepareWrite(
            'SELECT up.user_pref_privacy, up.user_pref_privacy_masking, up.user_pref_privacy_cookies, up.user_pref_privacy_consent,'
            . ' up.user_pref_consent_signals, up.user_pref_consent_tools, up.user_pref_visitor_cookie_days'
            . ' FROM 202_users_pref AS up WHERE up.user_id = ' . PrivacySetting::INSTALL_USER_ID
        ));
        // No row has set nothing, as PrivacySetting::rules() has it.
        $installs = $install === null ? PrivacyRules::unset() : PrivacyRules::fromRow($install);
        $this->rows('accounts', self::ACCOUNTS, function (array $row) use ($installs): array {
            // The ones in force: the stricter of the install's and the account's.
            $rules = ($row['has_settings'] === null ? PrivacyRules::unset() : PrivacyRules::fromRow($row))->under($installs);
            if ($rules->signals === SignalPolicy::ALL || (int) $row['emit_token'] === 1) {
                $this->installs[(int) $row['user_id']] = true;
            }

            return [
                'id' => (int) $row['user_id'],
                'privacy' => $rules->switches->overall(),
                'cookies' => $rules->switches->cookies,
                'consent' => $rules->switches->consent,
                'visitor_cookie_days' => $rules->cookieDays,
                'dynamic_bid' => (string) $row['user_pref_dynamic_bid'] === '1',
                'keyword' => (string) $row['user_keyword_searched_or_bidded'] === 'bidded' ? 'bidded' : 'searched',
                // Which address a referer rule reads first: the link's t202ref, or the browser's.
                'referer' => (string) $row['user_pref_referer_data'] === 't202ref' ? 't202ref' : 'browser',
                'isp_rules' => (string) $row['maxmind_isp'] === '1',
                'publisher_id' => (string) $row['user_public_publisher_id'],
            ];
        });
    }

    private function trackers(): void
    {
        $before = 0;
        $this->rows('trackers', self::TRACKERS, function (array $row) use (&$before): ?array {
            $id = (int) $row['tracker_id_public'];
            // An id two links share is the first one's, as the redirects read it.
            $first = $id !== $before;
            $before = $id;
            $campaign = (int) $row['campaign_id'];
            $redirector = (int) $row['redirector_id'];
            $installs = isset($this->installs[(int) $row['user_id']]) || isset($this->signed['campaigns'][$campaign]);
            if (!$first || $installs || ($campaign === 0 && $redirector === 0)) {
                return null;
            }
            $this->campaigns[$campaign] = true;

            return [
                'id' => $id,
                'account_id' => (int) $row['user_id'],
                'campaign_id' => $campaign,
                'redirector_id' => $redirector,
                'traffic_source_account_id' => (int) $row['ppc_account_id'],
                'cpc' => $row['click_cpc'] === null ? null : (string) $row['click_cpc'],
                'cpa' => $row['click_cpa'] === null ? null : (string) $row['click_cpa'],
                'cloaked' => ClickCloaking::isOn($row),
            ];
        });
    }

    private function redirectors(): void
    {
        $rules = [];
        $this->conn->eachRow($this->conn->prepareWrite(self::RULES), static function (array $row) use (&$rules): void {
            $rules[(int) $row['id']] = ['redirector' => (int) $row['rotator_id'], 'criteria' => [], 'redirects' => []];
        });
        $this->conn->eachRow($this->conn->prepareWrite(self::CRITERIA), static function (array $row) use (&$rules): void {
            if (isset($rules[(int) $row['rule_id']])) {
                $values = Criterion::values((string) $row['value']);
                $rules[(int) $row['rule_id']]['criteria'][] = [
                    'type' => (string) $row['type'],
                    'statement' => (string) $row['statement'],
                    'values' => Criterion::matchesEveryone($values) ? [Criterion::EVERYONE] : $values,
                ];
            }
        });
        $this->conn->eachRow($this->conn->prepareWrite(self::REDIRECTS), function (array $row) use (&$rules): void {
            $to = $this->destination($row);
            if (isset($rules[(int) $row['rule_id']]) && $to !== null) {
                $rules[(int) $row['rule_id']]['redirects'][] = ['id' => (int) $row['id'], 'weight' => max(0, (int) $row['weight'])] + $to;
            }
        });
        $of = [];
        foreach ($rules as $id => $rule) {
            // With no redirect left it passes every visitor on, as if it were not there.
            if ($rule['redirects'] !== []) {
                $of[$rule['redirector']][] = ['id' => $id, 'criteria' => $rule['criteria'], 'redirects' => $rule['redirects']];
            }
        }
        unset($rules);
        $this->rows('redirectors', self::REDIRECTORS, function (array $row) use (&$of): array {
            $id = (int) $row['id'];
            $default = match (true) {
                (int) $row['campaign_id'] > 0 => self::to('campaign_id', (int) $row['campaign_id']),
                (string) $row['default_url'] !== '' => self::to('url', (string) $row['default_url']),
                (int) $row['landing_page_id'] > 0 => self::to('landing_page_id', (int) $row['landing_page_id']),
                default => null,
            };
            if ($default !== null && $this->isSigned($default)) {
                $default = null;
            }
            $redirector = [
                'id' => $id,
                'account_id' => (int) $row['user_id'],
                'rules' => $of[$id] ?? [],
                'default' => $default,
            ];
            unset($of[$id]);
            foreach ([$default ?? [], ...array_merge(...array_column($redirector['rules'], 'redirects'))] as $to) {
                $this->campaigns[$to['campaign_id'] ?? 0] = true;
                $this->landingPages[$to['landing_page_id'] ?? 0] = true;
            }

            return $redirector;
        });
    }

    /**
     * Where a rule's redirect leads, by rtr.php's precedence: null for one it
     * passes over (p202RuleRedirectIsUsable()), and all three empty for one
     * only the install can send.
     *
     * @param array<string, mixed> $row
     * @return array{campaign_id: int, url: ?string, landing_page_id: int}|null
     */
    private function destination(array $row): ?array
    {
        $to = self::whereTo($row);

        return $to !== null && $this->isSigned($to) ? self::to('campaign_id', 0) : $to;
    }

    /** @param array{campaign_id: int, url: ?string, landing_page_id: int} $to */
    private function isSigned(array $to): bool
    {
        return isset($this->signed['campaigns'][$to['campaign_id']]) || isset($this->signed['landing_pages'][$to['landing_page_id']])
            || LinkTokens::isNamedIn($to['url']);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{campaign_id: int, url: ?string, landing_page_id: int}|null
     */
    private static function whereTo(array $row): ?array
    {
        if (!empty($row['redirect_campaign'])) {
            return (int) $row['campaign_id'] > 0 ? self::to('campaign_id', (int) $row['campaign_id']) : null;
        }
        // Usable asks for the page first; the redirect prefers the URL.
        if (!empty($row['redirect_lp']) && (int) $row['landing_page_id'] === 0) {
            return null;
        }
        if (!empty($row['redirect_url'])) {
            return self::to('url', (string) $row['redirect_url']);
        }
        if (!empty($row['redirect_lp'])) {
            return self::to('landing_page_id', (int) $row['landing_page_id']);
        }

        return $row['auto_monetizer'] != null ? self::to('campaign_id', 0) : null;
    }

    /** @return array{campaign_id: int, url: ?string, landing_page_id: int} */
    private static function to(string $kind, int|string $what): array
    {
        return [$kind => $what] + ['campaign_id' => 0, 'url' => null, 'landing_page_id' => 0];
    }

    /** @param \Closure(array<string, mixed>): ?array<string, mixed> $shape null leaves the row out */
    private function rows(string $name, string $sql, \Closure $shape): void
    {
        $this->put(',"' . $name . '":[');
        $comma = '';
        $this->conn->eachRow($this->conn->prepareWrite($sql), function (array $row) use ($name, $shape, &$comma): void {
            $shaped = $shape($row);
            if ($shaped === null) {
                return;
            }
            $json = json_encode($shaped, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                // Left out, it is the install's to answer; one bad record does not hold up the rest.
                error_log('Prosper202 edge: ' . $name . ' ' . ($shaped['id'] ?? '?') . ' is no JSON (' . json_last_error_msg()
                    . '), so the edge leaves its visitors to the install');

                return;
            }
            $this->put($comma . $json);
            $comma = ',';
        });
        $this->put(']');
    }

    private function put(string $json): void
    {
        hash_update($this->hash, $json);
        ($this->out)($json);
    }
}
