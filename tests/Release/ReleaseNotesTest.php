<?php

declare(strict_types=1);

namespace Tests\Release;

use Api\V3\Controllers\AdministrationController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Release\ReleaseNotes;

/** GET /system/release-notes and the file it reads. */
final class ReleaseNotesTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);
        $this->files = [];
    }

    private function file(string $json): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'p202-notes-');
        $this->files[] = $file;
        self::assertSame(strlen($json), file_put_contents($file, $json));

        return $file;
    }

    /** @param array<string, list<string>> $notes */
    private function notes(array $notes): string
    {
        $entries = [];
        foreach ($notes as $version => $logs) {
            $entries[$version] = ['version' => $version, 'logs' => $logs];
        }

        return $this->file((string) json_encode($entries));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function ask(array $params, ?string $file = null, ?string $installed = null): array
    {
        $db = (new \ReflectionClass(\mysqli::class))->newInstanceWithoutConstructor();

        return (new AdministrationController($db, 1))->releaseNotes($params, $file, $installed)['data'];
    }

    public function testTheShippedFileReadsWhole(): void
    {
        $file = dirname(__DIR__, 2) . '/202-config/changelogs.json';
        $entries = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($entries);
        $notes = ReleaseNotes::read();
        self::assertCount(count($entries), $notes->since('0.0.0'));
        foreach ($entries as $version => $entry) {
            self::assertSame($entry['logs'], $notes->of((string) $version));
        }
    }

    public function testTheInstalledVersionsNotes(): void
    {
        $file = $this->notes(['1.9.9' => ['New: nine.'], '1.9.10' => ['New: ten.', 'Fixed: ten too.']]);
        self::assertSame([
            'installed_version' => '1.9.10',
            'installed_version_has_notes' => true,
            'latest_version_with_notes' => '1.9.10',
            'since' => null,
            'releases' => [['version' => '1.9.10', 'installed' => true, 'notes' => ['New: ten.', 'Fixed: ten too.']]],
        ], self::ask([], $file, '1.9.10'));
    }

    /** Between releases version.php is ahead of the file: said, never another version's notes in its place. */
    public function testAnInstalledVersionWithoutNotesIsSaid(): void
    {
        $file = $this->notes(['1.9.9' => ['New: nine.']]);
        $answer = self::ask([], $file, '1.9.10');
        self::assertFalse($answer['installed_version_has_notes']);
        self::assertSame('1.9.9', $answer['latest_version_with_notes']);
        self::assertSame([], $answer['releases']);
    }

    public function testSinceComparesVersionsNotText(): void
    {
        $file = $this->notes(['1.9.9' => ['a'], '1.9.10' => ['b'], '1.8.3.1' => ['c'], '1.9.8' => ['d']]);
        $versions = static fn (string $since): array => array_column(self::ask(['since' => $since], $file, '1.9.10')['releases'], 'version');
        self::assertSame(['1.9.10', '1.9.9'], $versions('1.9.8'), 'after it, not with it; newest first');
        self::assertSame(['1.9.10', '1.9.9', '1.9.8'], $versions('1.8.3.1'));
        self::assertSame(['1.9.10', '1.9.9', '1.9.8', '1.8.3.1'], $versions('1.8.3'));
        self::assertSame([], $versions('1.9.10'));
        self::assertSame('1.9.8', self::ask(['since' => '1.9.8'], $file, '1.9.10')['since']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function refusedParams(): array
    {
        return [
            'empty' => [['since' => ''], 'since'],
            'a word' => [['since' => 'latest'], 'since'],
            'a tag' => [['since' => 'v1.9.8'], 'since'],
            'two numbers' => [['since' => '1.9'], 'since'],
            'five numbers' => [['since' => '1.2.3.4.5'], 'since'],
            'a trailing newline' => [['since' => "1.9.8\n"], 'since'],
            'a list' => [['since' => ['1.9.8']], 'since'],
            'another name' => [['from' => '1.9.8'], 'from'],
        ];
    }

    /**
     * @dataProvider refusedParams
     * @param array<string, mixed> $params
     */
    public function testAMalformedParameterIsRefusedByName(array $params, string $field): void
    {
        try {
            self::ask($params, $this->notes(['1.9.9' => ['a']]), '1.9.9');
            self::fail('accepted');
        } catch (ValidationException $e) {
            self::assertSame([$field], array_keys($e->getFieldErrors()));
        }
    }

    /** @return array<string, array{0: string}> */
    public static function damagedFiles(): array
    {
        return [
            'not JSON' => ['{"1.9.9": {'],
            'null' => ['null'],
            'no logs' => ['{"1.9.9": {"version": "1.9.9"}}'],
            'logs not a list' => ['{"1.9.9": {"version": "1.9.9", "logs": {"a": "b"}}}'],
            'a note not text' => ['{"1.9.9": {"version": "1.9.9", "logs": [1]}}'],
            'a key not a version' => ['{"next": {"version": "next", "logs": []}}'],
        ];
    }

    /** @dataProvider damagedFiles */
    public function testADamagedFileIsAnErrorNotNoNotes(string $json): void
    {
        $file = $this->file($json);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($file);
        self::ask([], $file, '1.9.9');
    }

    public function testAMissingFileIsAnErrorNotNoNotes(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot be read');
        self::ask([], sys_get_temp_dir() . '/p202-no-such-notes.json', '1.9.9');
    }
}
