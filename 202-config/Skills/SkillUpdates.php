<?php

declare(strict_types=1);

namespace Prosper202\Skills;

use Prosper202\Database\Connection;
use Prosper202\Http\VendorFetch;

/**
 * The skills as this install serves them: the bundle as shipped, with each
 * signed update in use put in (bundle()), what each updatable skill runs and
 * why (status()), and the check that fetches updates (check(), by the
 * hourly cron at most once a day, or by an admin).
 *
 * Every stored update is verified again where it is used, so a key a later
 * release stops trusting, or a release that ships a newer version, ends it.
 */
final class SkillUpdates
{
    public const string URL = 'https://my.tracking202.com/api/v3/skill-updates/';
    /** Seconds between the cron's checks of one skill. */
    public const int CHECK_EVERY = 86400;

    /** @var (callable(array<int, mixed>): array{status: int, body: string|null, redirect: string|null, error: string})|null */
    private $hop;

    /**
     * @param (callable(array<int, mixed>): array{status: int, body: string|null, redirect: string|null, error: string})|null $hop
     *        one request (VendorFetch's); the real one when null
     */
    public function __construct(
        private readonly SkillUpdateStore $store,
        private readonly SkillBundle $shipped,
        private readonly SkillUpdate $verifier,
        private readonly string $prosper202,
        ?callable $hop = null
    ) {
        $this->hop = $hop;
    }

    /** This install's: its store, the shipped skills, the release's keys and its version. */
    public static function forInstall(Connection $db): self
    {
        if (!defined('PROSPER202_VERSION')) {
            require_once dirname(__DIR__) . '/version.php';
        }
        if (!defined('PROSPER202_VERSION')) {
            throw new \RuntimeException('PROSPER202_VERSION is not defined, so skill updates cannot be checked against the running version.');
        }

        return new self(new SkillUpdateStore($db), SkillBundle::load(), new SkillUpdate(), (string) constant('PROSPER202_VERSION'));
    }

    /** The bundle to serve: as shipped for `bundled`, else with each verified update in use. */
    public function bundle(bool $bundledOnly = false): SkillBundle
    {
        if ($bundledOnly) {
            return $this->shipped;
        }
        $bundle = $this->shipped;
        foreach ($this->store->rows() as $id => $row) {
            $use = $this->inUse($id, $row);
            if ($use['ok'] === true) {
                $bundle = $bundle->withUpdate($id, $use['skill'], $use['text']);
            }
        }
        return $bundle;
    }

    /**
     * Each skill that takes updates: its mode, the version shipped and the
     * one served, the update stored and whether it is used, and the last
     * check.
     *
     * @return array{ready: bool, not_ready: string|null, skills: list<array<string, mixed>>}
     */
    public function status(): array
    {
        $rows = $this->store->rows();
        $skills = [];
        foreach ($this->shipped->ids() as $id) {
            $shipped = $this->shipped->version($id);
            if ($shipped === null) {
                continue;
            }
            $row = $rows[$id] ?? null;
            $use = $row === null ? null : $this->inUse($id, $row);
            $skills[] = [
                'skill' => $id,
                'mode' => $row['mode'] ?? 'auto',
                'shipped_version' => $shipped,
                'served_version' => $use !== null && $use['ok'] === true ? $use['version'] : $shipped,
                'source' => $use !== null && $use['ok'] === true ? 'update' : 'bundled',
                'stored_version' => $row['version'] ?? null,
                'not_used' => $use !== null && $use['ok'] === false ? $use['problem'] : null,
                'installed_at' => $row['installed_at'] ?? null,
                'checked_at' => $row['checked_at'] ?? null,
                'last_problem' => $row['last_problem'] ?? null,
            ];
        }
        $notReady = $this->verifier->notReady();

        return ['ready' => $notReady === null, 'not_ready' => $notReady, 'skills' => $skills];
    }

    /**
     * Fetch and verify an update of each skill in auto mode ($only: one
     * skill, whatever its last check; $due: only skills not checked for
     * CHECK_EVERY). Nothing is fetched while the verifier is not ready.
     *
     * @return list<array{skill: string, result: string, version?: string, problem?: string}>
     */
    public function check(int $now, ?string $only = null, bool $due = false): array
    {
        if ($only !== null && $this->shipped->version($only) === null) {
            throw new \InvalidArgumentException('The skill ' . $only . ' takes no updates.');
        }
        if ($this->verifier->notReady() !== null) {
            return [];
        }
        $rows = $this->store->rows();
        $results = [];
        foreach ($this->shipped->ids() as $id) {
            $shipped = $this->shipped->version($id);
            if ($shipped === null || ($only !== null && $id !== $only)) {
                continue;
            }
            $row = $rows[$id] ?? null;
            if (($row['mode'] ?? 'auto') !== 'auto') {
                $results[] = ['skill' => $id, 'result' => 'skipped', 'problem' => 'Updates of this skill are ' . $row['mode'] . '.'];
                continue;
            }
            if ($due && $row !== null && $row['checked_at'] !== null && $now - $row['checked_at'] < self::CHECK_EVERY) {
                continue;
            }
            $current = $row === null ? null : $this->inUse($id, $row);
            $after = $current !== null && $current['ok'] === true ? $current['version'] : $shipped;
            $results[] = ['skill' => $id] + $this->checkOne($id, $after, $now, $row);
        }
        return $results;
    }

    /**
     * @param array{envelope: ?string, checked_at: ?int, last_problem: ?string}|null $before
     * @return array{result: string, version?: string, problem?: string}
     */
    private function checkOne(string $id, string $after, int $now, ?array $before): array
    {
        $fetched = $this->fetch($id, $after);
        $update = null;
        $result = ['result' => 'none_newer'];
        if ($fetched['problem'] !== null) {
            $result = ['result' => 'failed', 'problem' => $fetched['problem']];
        } elseif ($fetched['envelope'] !== null) {
            $verified = $this->verifier->verify($fetched['envelope'], $id, $this->shipped, $this->prosper202);
            if ($verified['ok'] === false) {
                $result = ['result' => 'refused', 'problem' => $verified['problem']];
            } elseif (version_compare($verified['version'], $after, '>')) {
                $update = ['version' => $verified['version'], 'envelope' => $fetched['envelope']];
                $result = ['result' => 'installed', 'version' => $verified['version']];
            }
        }
        if (!$this->store->finishCheck($id, $before, $now, $result['problem'] ?? null, $update)) {
            return ['result' => 'skipped', 'problem' => 'The skill or its update settings changed during the check.'];
        }
        return $result;
    }

    /**
     * The newest envelope after version $after, null when there is none.
     *
     * @return array{envelope: string|null, problem: string|null}
     */
    private function fetch(string $id, string $after): array
    {
        $status = 0;
        $real = $this->hop ?? VendorFetch::curlHop(...);
        $hop = static function (array $options) use ($real, &$status): array {
            $answer = $real($options);
            $status = $answer['status'];
            return $answer;
        };
        $url = self::URL . rawurlencode($id) . '?' . http_build_query(['after' => $after, 'prosper202' => $this->prosper202]);
        $body = VendorFetch::fetch($url, 20, 5, null, ['Accept: application/json'], 'Prosper202-SkillUpdates/1.0', $hop);
        if ($body === null) {
            return ['envelope' => null, 'problem' => 'The update service could not be reached.'];
        }
        if ($status === 404) {
            return ['envelope' => null, 'problem' => 'The update service offers no updates of ' . $id . '.'];
        }
        if ($status !== 200) {
            return ['envelope' => null, 'problem' => 'The update service answered HTTP ' . $status . '.'];
        }
        if (strlen($body) > SkillUpdate::MAX_ENVELOPE_BYTES * 2) {
            return ['envelope' => null, 'problem' => 'The update service\'s answer is too large.'];
        }
        try {
            $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['envelope' => null, 'problem' => 'The update service\'s answer is not JSON.'];
        }
        if (
            !is_array($data) || !is_array($data['data'] ?? null) || !array_key_exists('envelope', $data['data'])
            || !($data['data']['envelope'] === null || is_string($data['data']['envelope']))
        ) {
            return ['envelope' => null, 'problem' => 'The update service\'s answer has no envelope field.'];
        }
        return ['envelope' => $data['data']['envelope'], 'problem' => null];
    }

    /**
     * Whether a stored row's update is served: mode is not off, an envelope
     * is stored and it verifies now.
     *
     * @param array{mode: string, version: string|null, envelope: string|null} $row
     * @return array{ok: true, skill: array<string, mixed>, text: string, version: string, published_at: string, notes: string}|array{ok: false, problem: string}
     */
    private function inUse(string $id, array $row): array
    {
        if ($row['mode'] === 'off') {
            return ['ok' => false, 'problem' => 'Updates of this skill are off.'];
        }
        if ($row['envelope'] === null) {
            return ['ok' => false, 'problem' => 'No update is stored.'];
        }
        if (!$this->shipped->has($id)) {
            return ['ok' => false, 'problem' => 'This release ships no skill named ' . $id . '.'];
        }
        $verified = $this->verifier->verify($row['envelope'], $id, $this->shipped, $this->prosper202);
        if ($verified['ok'] === false) {
            error_log('SkillUpdates: the stored update of ' . $id . ' is not used: ' . $verified['problem']);
        }
        return $verified;
    }
}
