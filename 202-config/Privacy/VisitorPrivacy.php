<?php

declare(strict_types=1);

namespace Prosper202\Privacy;

use Prosper202\Consent\BannerSettings;
use Prosper202\Database\Connection;
use Prosper202\Identity\RequestSignals;
use Prosper202\Identity\VisitorWithdrawal;

/**
 * What a visitor may do for themselves on the tracking domain's privacy page
 * (tracking202/static/privacy.php). The only thing that names them is the
 * p202vid cookie their browser sends, so:
 *  - a copy holds the visits that carried this very cookie, never the
 *    person's other devices, customer record or amounts, which a shared
 *    browser would hand to someone else;
 *  - a deletion is asked for, and the account carries it out
 *    (`p202 privacy delete --request-id`).
 */
final class VisitorPrivacy
{
    /** Visits one copy holds, the newest. */
    public const MAX_VISITS = 500;
    private const QUOTED = 30;
    /** Visits one request to be deleted lists; the operator hears how many more there were. */
    private const MAX_ASKED = 20000;
    public const EXPORT = 'export';
    public const DELETE = 'delete';
    public const OPT_OUT = 'optout';
    public const OPT_IN = 'optin';
    public const ACTIONS = [self::EXPORT, self::DELETE, self::OPT_OUT, self::OPT_IN];
    /** How long a page's buttons work. */
    private const PROOF_LIFE = 7200;
    /** What a visit's copy shows: about the visitor, not the account's campaigns or money. */
    private const VISIT_FIELDS = [
        'click_time', 'ip_address', 'country_name', 'region_name', 'city_name', 'isp_name', 'device_name',
        'browser_name', 'platform_name', 'referer', 'landing', 'keyword',
    ];

    private readonly PersonData $people;
    private readonly PrivacyRequests $requests;

    public function __construct(private readonly \mysqli $db, private readonly Connection $conn)
    {
        $this->people = new PersonData($conn);
        $this->requests = new PrivacyRequests($conn);
    }

    /** What the page's buttons carry: only a page this server gave this browser can post them. */
    public static function proof(#[\SensitiveParameter] string $visitorId, int $now, #[\SensitiveParameter] string $key): string
    {
        $expires = $now + self::PROOF_LIFE;

        return $expires . '.' . hash_hmac('sha256', "prosper202-visitor-page-v1\0" . $expires . "\0" . $visitorId, $key);
    }

    public static function proofHolds(mixed $proof, #[\SensitiveParameter] string $visitorId, int $now, #[\SensitiveParameter] string $key): bool
    {
        if (!is_string($proof) || preg_match('/^([1-9]\d{9,10})\.[0-9a-f]{64}$/D', $proof, $parts) !== 1) {
            return false;
        }
        $expires = (int) $parts[1];

        return $expires > $now && $expires <= $now + self::PROOF_LIFE
            && hash_equals(self::proof($visitorId, $expires - self::PROOF_LIFE, $key), $proof);
    }

    /** Whether another site made the browser post this. */
    public static function fromAnotherSite(array $server, string $origin): bool
    {
        $site = $server['HTTP_SEC_FETCH_SITE'] ?? null;
        if ($site !== null) {
            return $site !== 'same-origin';
        }
        $sent = $server['HTTP_ORIGIN'] ?? null;

        return $sent !== null && (!is_string($sent) || strcasecmp($sent, $origin) !== 0);
    }

    /** @return list<int> the accounts that keep something under this cookie */
    public function accounts(#[\SensitiveParameter] string $visitorId): array
    {
        $found = [];
        foreach ($this->conn->fetchAll($this->conn->prepareWrite('SELECT user_id FROM 202_identity_keys ORDER BY user_id')) as $row) {
            foreach ($this->people->visitorHashes((int) $row['user_id'], $visitorId) as $hash) {
                $stmt = $this->conn->prepareWrite("SELECT 1 AS one FROM 202_identity_signals WHERE user_id = ? AND signal_type = 'vid' AND signal_hash = ?");
                $this->conn->bind($stmt, 'is', [(int) $row['user_id'], $hash]);
                if ($this->conn->fetchOne($stmt) !== null) {
                    $found[] = (int) $row['user_id'];
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * @param list<int> $accounts
     * @return list<string> the privacy policies those accounts name
     */
    public function policies(array $accounts): array
    {
        $links = [];
        foreach ($accounts as $userId) {
            $stmt = $this->conn->prepareRead('SELECT user_consent_policy_url FROM 202_users_pref WHERE user_id = ?');
            $this->conn->bind($stmt, 'i', [$userId]);
            $links[] = BannerSettings::fromRow($this->conn->fetchOne($stmt) ?? [])->policyUrl;
        }

        return array_values(array_unique(array_filter($links, static fn (string $url): bool => $url !== '')));
    }

    /**
     * @param list<int> $accounts
     * @return array<string, mixed>
     */
    public function copy(#[\SensitiveParameter] string $visitorId, array $accounts, int $now): array
    {
        $visits = [];
        $complete = true;
        foreach ($accounts as $userId) {
            $request = $this->requests->start(
                $userId,
                PrivacyRequests::EXPORT,
                'visitor',
                '',
                PersonData::VISITOR_ID,
                $this->requests->subjectHashes($userId, PersonData::VISITOR_ID, $visitorId)[0],
                $now
            );
            $ids = $this->people->clicksOfBrowser($userId, $visitorId);
            rsort($ids);
            $taken = array_slice($ids, 0, self::MAX_VISITS);
            $complete = $complete && $taken === $ids;
            $clicks = new \Api\V3\Controllers\ClicksController($this->db, $userId);
            $answers = $this->answers($userId, $taken);
            foreach ($taken as $id) {
                $click = $clicks->get($id)['data'];
                $visits[] = ['id' => $id, 'time' => gmdate('Y-m-d\TH:i:s\Z', (int) $click['click_time'])]
                    + array_diff_key(array_intersect_key($click, array_flip(self::VISIT_FIELDS)), ['click_time' => true])
                    + ($answers[$id] ?? ['consent_answers' => [], 'conversions' => []]);
            }
            $this->requests->finish(
                $userId,
                $request,
                $taken === $ids ? PrivacyRequests::DONE : PrivacyRequests::PARTIAL,
                ['clicks' => count($taken)],
                $now
            );
        }

        return [
            'visitor_id' => $visitorId,
            'made_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'complete' => $complete,
            'about' => 'The visits this browser made with the visitor id above.'
                . ($complete ? '' : ' There are more; these are the newest ' . self::MAX_VISITS . '.')
                . ' Visits from your other browsers, and a purchase record under your name or email address, are not here:'
                . ' ask the site you visited for those.',
            'visits' => $visits,
        ];
    }

    /**
     * Ask each account to delete the person, with what names them now, since
     * opting out (which follows) takes the links apart.
     *
     * @param list<int> $accounts
     * @return list<int> the accounts whose list of requests is full: they did not take this one
     */
    public function askForDeletion(#[\SensitiveParameter] string $visitorId, array $accounts, int $now): array
    {
        $full = [];
        $people = new PersonData($this->conn, self::MAX_ASKED);
        foreach ($accounts as $userId) {
            $hashes = $this->requests->subjectHashes($userId, PersonData::VISITOR_ID, $visitorId);
            $person = $people->find($userId, PersonData::VISITOR_ID, $visitorId, $this->requests->kept($userId, $hashes));
            $more = $person['complete'] ? 0 : max(1, $people->visitsOfBrowser($userId, $visitorId) - count($person['all']));
            if (!$this->requests->receive($userId, $hashes, $person, $now, $more)) {
                $full[] = $userId;
            }
        }

        return $full;
    }

    /**
     * What a visitor whose request was not taken quotes to the site: the
     * newest of their visits' numbers.
     *
     * @param list<int> $accounts
     * @return list<int>
     */
    public function visitNumbers(#[\SensitiveParameter] string $visitorId, array $accounts): array
    {
        $ids = [];
        foreach ($accounts as $userId) {
            $ids = [...$ids, ...$this->people->clicksOfBrowser($userId, $visitorId)];
        }
        rsort($ids);

        return array_slice($ids, 0, self::QUOTED);
    }

    /** @param list<int> $accounts */
    public function optOut(#[\SensitiveParameter] string $visitorId, array $accounts, int $now): void
    {
        foreach ($accounts as $userId) {
            (new VisitorWithdrawal($this->conn))->ofBrowser($userId, $visitorId, $now);
        }
    }

    /**
     * The names this browser keeps the tracker's cookies under, and where:
     * the click cookies are set for the registrable host (CookieDomain).
     *
     * @param array<array-key, mixed> $cookies
     */
    public static function forgetCookies(array $cookies, bool $secure): void
    {
        RequestSignals::expireVisitorCookie($secure);
        foreach (array_keys($cookies) as $name) {
            if (preg_match('/^tracking202[A-Za-z0-9_-]*$/D', (string) $name) !== 1) {
                continue;
            }
            setcookie((string) $name, '', ['expires' => 1, 'path' => '/', 'domain' => \Prosper202\Http\CookieDomain::fromServer($_SERVER)]);
            setcookie((string) $name, '', ['expires' => 1, 'path' => '/']);
        }
    }

    /**
     * @param list<int> $clicks
     * @return array<int, array{consent_answers: list<array<string, string>>, conversions: list<string>}>
     */
    private function answers(int $userId, array $clicks): array
    {
        if ($clicks === []) {
            return [];
        }
        $in = implode(',', $clicks);
        $found = array_fill_keys($clicks, ['consent_answers' => [], 'conversions' => []]);
        $stmt = $this->conn->prepareRead("SELECT click_id, choice, created_at FROM 202_consent_records WHERE user_id = ? AND click_id IN ($in)"
            . ' ORDER BY consent_record_id');
        $this->conn->bind($stmt, 'i', [$userId]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $found[(int) $row['click_id']]['consent_answers'][] = [
                'answer' => (string) $row['choice'],
                'time' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['created_at']),
            ];
        }
        $stmt = $this->conn->prepareRead('SELECT click_id, conv_time FROM 202_conversion_logs WHERE user_id = ? AND deleted = 0'
            . " AND click_id IN ($in) ORDER BY conv_id");
        $this->conn->bind($stmt, 'i', [$userId]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $found[(int) $row['click_id']]['conversions'][] = gmdate('Y-m-d\TH:i:s\Z', (int) $row['conv_time']);
        }

        return $found;
    }
}
