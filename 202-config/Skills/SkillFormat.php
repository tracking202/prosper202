<?php

declare(strict_types=1);

namespace Prosper202\Skills;

/**
 * Checks a SKILL.md against the Agent Skills format and what claude.ai
 * accepts in an upload: the frontmatter between two lines of ---, a name
 * that is the folder's, a description that says when to use the skill, and
 * instructions under it.
 *
 * The frontmatter reader is deliberately small: top-level keys, a quoted or
 * folded value, and indented lines under a key. A line it cannot read is
 * reported as one it does not understand, never skipped (CLAUDE.md #20).
 */
final class SkillFormat
{
    public const ALLOWED_FIELDS = ['name', 'description', 'license', 'compatibility', 'metadata', 'allowed-tools'];
    public const MAX_NAME = 64;
    public const MAX_DESCRIPTION = 1024;
    public const MAX_COMPATIBILITY = 500;
    public const MAX_BODY_LINES = 500;
    /** The most a SKILL.md sent to be checked may hold. */
    public const MAX_BYTES = 200_000;

    private function __construct()
    {
    }

    /**
     * What is wrong with $markdown as a skill's SKILL.md, in words a person
     * can act on; empty when nothing is.
     *
     * @return list<string>
     */
    public static function problems(string $markdown, ?string $folder = null): array
    {
        if (strlen($markdown) > self::MAX_BYTES) {
            return ['SKILL.md is ' . number_format(strlen($markdown)) . ' bytes; keep it under ' . number_format(self::MAX_BYTES) . ' and move detail into separate files.'];
        }
        if (!mb_check_encoding($markdown, 'UTF-8')) {
            return ['SKILL.md is not UTF-8 text.'];
        }
        $parsed = self::frontmatter($markdown);
        if ($parsed === null) {
            return ['SKILL.md must start with a line of three hyphens (---), then the name and description, then another line of three hyphens.'];
        }
        [$fields, $unread, $body] = $parsed;
        $problems = [];
        foreach ($unread as $line) {
            $problems[] = 'This frontmatter line is not understood: ' . mb_substr(trim($line), 0, 50);
        }
        foreach (array_keys($fields) as $key) {
            if (!in_array($key, self::ALLOWED_FIELDS, true)) {
                $problems[] = 'The field ' . $key . ' is not allowed in a skill uploaded to claude.ai (Claude Code accepts some extra fields).';
            }
        }

        $name = self::unquote($fields['name'] ?? '');
        if ($name === '') {
            $problems[] = 'name is missing.';
        } else {
            if (mb_strlen($name) > self::MAX_NAME) {
                $problems[] = 'name is over ' . self::MAX_NAME . ' characters.';
            }
            if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $name) !== 1) {
                $problems[] = 'name may use only lower-case letters, numbers and single hyphens, with no hyphen at the start or end.';
            }
            if ($folder !== null && $folder !== '' && $name !== $folder) {
                $problems[] = 'name must be the folder\'s name (' . mb_substr($folder, 0, self::MAX_NAME) . ').';
            }
            if (preg_match('/anthropic|claude/', $name) === 1) {
                $problems[] = 'name cannot contain the words anthropic or claude.';
            }
        }

        $raw = $fields['description'] ?? '';
        $description = self::unquote($raw);
        if ($description === '') {
            $problems[] = 'description is missing.';
        } else {
            $length = mb_strlen($description);
            if ($length > self::MAX_DESCRIPTION) {
                $problems[] = 'description is ' . number_format($length) . ' characters; the limit is ' . number_format(self::MAX_DESCRIPTION) . '.';
            }
            if (preg_match('#<[a-zA-Z/]#', $description) === 1) {
                $problems[] = 'description cannot contain tags like <this>.';
            }
            if ($raw === $description && str_contains($description, ': ')) {
                $problems[] = 'description has a colon followed by a space, which breaks the frontmatter. Put the whole description in double quotes.';
            }
            if ($raw === $description && str_contains($description, ' #')) {
                $problems[] = 'description has a space followed by #, which starts a comment. Put the whole description in double quotes.';
            }
            if ($length < 40) {
                $problems[] = 'description is very short. Say what the skill does and when to use it, so the assistant knows when to pick it.';
            }
        }
        if (isset($fields['compatibility']) && mb_strlen(self::unquote($fields['compatibility'])) > self::MAX_COMPATIBILITY) {
            $problems[] = 'compatibility is over ' . self::MAX_COMPATIBILITY . ' characters.';
        }

        $lines = count(explode("\n", $body));
        if ($lines > self::MAX_BODY_LINES) {
            $problems[] = 'The instructions run to ' . $lines . ' lines; keep SKILL.md under ' . self::MAX_BODY_LINES . ' and move detail into separate files.';
        }
        if (trim($body) === '') {
            $problems[] = 'There are no instructions under the frontmatter.';
        }

        return $problems;
    }

    /**
     * The frontmatter's fields, the lines it could not read, and the body;
     * null when the text does not open with a frontmatter block.
     *
     * @return array{0: array<string, string>, 1: list<string>, 2: string}|null
     */
    public static function frontmatter(string $markdown): ?array
    {
        $text = str_replace(["\r\n", "\r"], "\n", preg_replace('/^\x{FEFF}/u', '', $markdown) ?? $markdown);
        if (preg_match('/^---[ \t]*\n(.*?)\n---[ \t]*(\n|$)/s', $text, $m) !== 1) {
            return null;
        }
        $fields = [];
        $unread = [];
        $current = null;
        $folded = false;
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^([A-Za-z][A-Za-z0-9_-]*):[ \t]*(.*)$/D', $line, $k) === 1) {
                $current = $k[1];
                $value = trim($k[2]);
                $folded = preg_match('/^[>|][+-]?$/D', $value) === 1;
                $fields[$current] = $folded ? '' : $value;
                continue;
            }
            if ($current !== null && preg_match('/^\s+\S/', $line) === 1) {
                if ($folded) {
                    $fields[$current] = ($fields[$current] !== '' ? $fields[$current] . ' ' : '') . trim($line);
                } elseif ($fields[$current] === '' || $current === 'metadata') {
                    $fields[$current] .= ($fields[$current] !== '' ? "\n" : '') . trim($line);
                } else {
                    $unread[] = $line;
                }
                continue;
            }
            if (trim($line) !== '' && preg_match('/^\s*#/', $line) !== 1) {
                $unread[] = $line;
            }
        }

        return [$fields, $unread, substr($text, strlen($m[0]))];
    }

    private static function unquote(string $value): string
    {
        return preg_match('/^(["\'])(.*)\1$/sD', $value, $m) === 1 ? $m[2] : $value;
    }
}
