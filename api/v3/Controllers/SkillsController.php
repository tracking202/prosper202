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

/**
 * GET /reports/skills, GET /reports/skills/{id} and POST /reports/skills/check:
 * the media buyer skills (Prosper202\Skills\SkillBundle) written for the
 * account's settings, and the SKILL.md format check.
 *
 * A skill is instructions for an AI assistant: it holds the settings sent
 * and the account's currency, never a figure from the account's data. The
 * assistant reads the data itself with the report tools, through its own
 * connection's access.
 */
final class SkillsController
{
    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /** @param array<string, mixed> $params */
    public function list(array $params): array
    {
        $settings = $this->settings($params);
        $bundle = SkillBundle::load();

        return ['data' => [
            'settings' => $settings->toArray(),
            'skills' => $bundle->list(),
        ]];
    }

    /** @param array<string, mixed> $params */
    public function show(string $id, array $params): array
    {
        $settings = $this->settings($params);
        $bundle = SkillBundle::load();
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

    /** @param array<string, mixed> $params */
    private function settings(array $params): SkillSettings
    {
        $currency = SkillAccount::currency(new Connection($this->db), $this->userId);
        try {
            return SkillSettings::read($params, $currency);
        } catch (InvalidSkillSettings $e) {
            throw new ValidationException('Invalid skill settings', $e->errors, $e);
        }
    }
}
