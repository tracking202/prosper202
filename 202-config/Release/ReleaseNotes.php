<?php

declare(strict_types=1);

namespace Prosper202\Release;

/**
 * The release notes this install ships (202-config/changelogs.json), newest
 * version first. A file that cannot be read whole throws: "no notes" is an
 * answer, and a damaged file is not that.
 */
final class ReleaseNotes
{
    /** Three or four numbers, as 1.9.76 or 1.8.3.1, and version.php's -suffix. */
    private const VERSION = '/^\d+(?:\.\d+){2,3}(?:-[a-zA-Z0-9]+)?$/D';

    /** @param array<string, list<string>> $notes version => its notes, newest version first */
    private function __construct(private readonly array $notes)
    {
    }

    /** @throws \RuntimeException naming what is wrong with the file */
    public static function read(string $file = __DIR__ . '/../changelogs.json'): self
    {
        $json = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
        if ($json === false) {
            throw new \RuntimeException("The release notes file $file cannot be read");
        }
        $entries = json_decode($json, true);
        if (!is_array($entries)) {
            throw new \RuntimeException("The release notes file $file is not JSON: " . json_last_error_msg());
        }
        $notes = [];
        foreach ($entries as $version => $entry) {
            $version = (string) $version;
            $logs = is_array($entry) ? ($entry['logs'] ?? null) : null;
            if (!self::isVersion($version) || !is_array($logs) || !array_is_list($logs) || array_filter($logs, is_string(...)) !== $logs) {
                throw new \RuntimeException("The release notes file $file has an entry that is not a version and its notes: $version");
            }
            $notes[$version] = $logs;
        }
        uksort($notes, static fn (string $a, string $b): int => version_compare($b, $a));

        return new self($notes);
    }

    public static function isVersion(string $value): bool
    {
        return preg_match(self::VERSION, $value) === 1;
    }

    /** @return array<string, list<string>> newest version first */
    public function all(): array
    {
        return $this->notes;
    }

    /** @return list<string>|null null when the file has no entry for the version */
    public function of(string $version): ?array
    {
        return $this->notes[$version] ?? null;
    }

    /** @return array<string, list<string>> every version after this one, newest first */
    public function since(string $version): array
    {
        return array_filter(
            $this->notes,
            static fn (string $noted): bool => version_compare($noted, $version, '>'),
            ARRAY_FILTER_USE_KEY
        );
    }

    /** The newest version the file has notes for; null for an empty file. */
    public function latest(): ?string
    {
        return array_key_first($this->notes);
    }
}
