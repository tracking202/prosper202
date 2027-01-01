<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Prosper202\Database\Connection;
use Prosper202\Skills\InvalidSkillSettings;
use Prosper202\Skills\SkillAccount;
use Prosper202\Skills\SkillBundle;
use Prosper202\Skills\SkillFormat;
use Prosper202\Skills\SkillSettings;
use Prosper202\Skills\SkillUpdates;
use Prosper202\Skills\SkillUpdateStore;

/**
 * GET /reports/skills, GET /reports/skills/{id} and POST /reports/skills/check:
 * the media buyer skills (Prosper202\Skills\SkillBundle) written for the
 * account's settings, and the SKILL.md format check. A skill that takes
 * signed updates is served as updated unless `source=bundled` asks for it as
 * shipped; /reports/skills/updates says which is served and why, and lets an
 * admin check now or set a skill's updates to auto, pinned or off.
 *
 * A skill is instructions for an AI assistant: it holds the settings sent
 * and the account's currency, never a figure from the account's data. The
 * assistant reads the data itself with the report tools, through its own
 * connection's access.
 */
final class SkillsController
{
    /** @param \Closure(): SkillUpdates|null $updates the updates as served; the install's when null */
    public function __construct(private readonly \mysqli $db, private readonly int $userId, private readonly ?\Closure $updates = null)
    {
    }

    /** @param array<string, mixed> $params */
    public function list(array $params): array
    {
        $settings = $this->settings($params);
        $bundle = $this->bundle($params);

        return ['data' => [
            'settings' => $settings->toArray(),
            'skills' => $bundle->list(),
        ]];
    }

    /** @param array<string, mixed> $params */
    public function show(string $id, array $params): array
    {
        $settings = $this->settings($params);
        $bundle = $this->bundle($params);
        if (!$bundle->has($id)) {
            throw new NotFoundException('No skill named ' . $id . '. The skills are ' . implode(', ', $bundle->ids()) . '.');
        }

        return ['data' => $bundle->summary($id) + [
            'settings' => $settings->toArray(),
            'skill_md' => $bundle->render($id, $settings),
        ]];
    }

    /**
     * Check a SKILL.md someone wrote or changed. Stores nothing.
     *
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['skill_md', 'folder'], 'a skill check');
        $markdown = $payload['skill_md'] ?? null;
        if (!is_string($markdown) || $markdown === '') {
            throw new ValidationException('Invalid skill_md', ['skill_md' => 'The text of the SKILL.md to check.']);
        }
        $folder = null;
        if (array_key_exists('folder', $payload) && $payload['folder'] !== null) {
            if (!is_string($payload['folder']) || $payload['folder'] === '' || strlen($payload['folder']) > 255) {
                throw new ValidationException('Invalid folder', ['folder' => 'The name of the folder SKILL.md is in, which the skill\'s name must match.']);
            }
            $folder = $payload['folder'];
        }
        $problems = SkillFormat::problems($markdown, $folder);

        return ['data' => ['ok' => $problems === [], 'problems' => $problems]];
    }

    /** Which version of each updatable skill is served, and why. */
    public function updates(): array
    {
        return ['data' => $this->skillUpdates()->status()];
    }

    /**
     * Fetch and verify updates now: every skill in auto mode, or `skill`.
     * The caller is an admin (the route checks).
     *
     * @param array<string, mixed> $payload
     */
    public function checkUpdates(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['skill'], 'a skill update check');
        $only = null;
        if (array_key_exists('skill', $payload) && $payload['skill'] !== null) {
            $only = $this->updatableSkill($payload['skill'], 'skill');
        }
        $updates = $this->skillUpdates();
        $results = $updates->check(time(), $only);
        $status = $updates->status();

        return ['data' => ['ready' => $status['ready'], 'not_ready' => $status['not_ready'], 'results' => $results, 'skills' => $status['skills']]];
    }

    /**
     * Set one skill's updates: auto (fetched and used), pinned (the one in
     * use kept, nothing fetched) or off (served as shipped).
     *
     * @param array<string, mixed> $payload
     */
    public function setUpdateMode(string $id, array $payload): array
    {
        $id = $this->updatableSkill($id, 'id');
        PayloadKeys::refuseUnknown($payload, ['mode'], 'a skill update setting');
        $mode = $payload['mode'] ?? null;
        if (!is_string($mode) || !in_array($mode, SkillUpdateStore::MODES, true)) {
            throw new ValidationException('Invalid mode', ['mode' => 'One of ' . implode(', ', SkillUpdateStore::MODES) . '.']);
        }
        (new SkillUpdateStore(new Connection($this->db)))->setMode($id, $mode);

        return ['data' => $this->skillUpdates()->status()];
    }

    /** @param array<string, mixed> $params */
    private function bundle(array $params): SkillBundle
    {
        $source = $params['source'] ?? null;
        if ($source !== null && $source !== 'bundled' && $source !== 'current') {
            throw new ValidationException('Invalid source', ['source' => 'current (default: a signed update where one is in use) or bundled (as shipped).']);
        }

        return $this->skillUpdates()->bundle($source === 'bundled');
    }

    private function updatableSkill(mixed $id, string $field): string
    {
        $shipped = SkillBundle::load();
        $updatable = array_values(array_filter($shipped->ids(), static fn (string $s): bool => $shipped->version($s) !== null));
        if (!is_string($id) || !in_array($id, $updatable, true)) {
            $message = 'One of the skills that take updates: ' . implode(', ', $updatable) . '.';
            if ($field === 'id') {
                throw new NotFoundException('No skill that takes updates is named ' . (is_string($id) ? $id : '') . '. ' . $message);
            }
            throw new ValidationException('Invalid ' . $field, [$field => $message]);
        }
        return $id;
    }

    private function skillUpdates(): SkillUpdates
    {
        if ($this->updates !== null) {
            return ($this->updates)();
        }
        return SkillUpdates::forInstall(new Connection($this->db));
    }

    /** @param array<string, mixed> $params */
    private function settings(array $params): SkillSettings
    {
        $currency = SkillAccount::currency(new Connection($this->db), $this->userId);
        try {
            return SkillSettings::read($params, $currency, ['source']);
        } catch (InvalidSkillSettings $e) {
            throw new ValidationException('Invalid skill settings', $e->errors, $e);
        }
    }
}
