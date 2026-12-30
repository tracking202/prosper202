<?php

declare(strict_types=1);

namespace Tests\Update;

use P202Build\ReleaseTree;
use PHPUnit\Framework\TestCase;
use Prosper202\Install\InstallCheck;
use Prosper202\Install\InstallReport;
use Prosper202\Update\ReleaseFileList;
use Tests\Support\ScratchDir;

require_once __DIR__ . '/../../build/scripts/ReleaseTree.php';

/** What an install says of its own files beside the release's list of them. */
final class ReleaseFileListTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/p202-release-files-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        foreach (
            [
                'index.php', 'robots.txt', 'README.md', 'api/v3/.htaccess',
                '202-config/connect.php', '202-config/a b.php',
                '202-config/geo/GeoLite2-City.mmdb', 'vendor/autoload.php', 'sdk/a.swift',
                'bin/p202', 'tracking202/notes.txt',
            ] as $file
        ) {
            $this->write($file, "the release's {$file}");
        }
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->root);
    }

    private function write(string $file, string $text): void
    {
        $path = "{$this->root}/{$file}";
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        self::assertSame(strlen($text), file_put_contents($path, $text));
    }

    private function packaged(): void
    {
        ob_start();
        try {
            self::assertSame(0, ReleaseTree::main(['release-tree.php', 'list', $this->root]));
        } finally {
            ob_end_clean();
        }
    }

    public function testTheListIsWhatSha256sumReads(): void
    {
        $this->packaged();
        exec(
            'cd ' . escapeshellarg($this->root) . ' && sha256sum -c --strict ' . ReleaseFileList::PATH . ' 2>&1',
            $said,
            $status
        );
        self::assertSame(0, $status, implode("\n", $said));
        self::assertCount(11, $said, 'every file, and not the list itself');
    }

    public function testAReleaseThatNobodyTouchedHasNoChanges(): void
    {
        $this->packaged();
        self::assertSame([], ReleaseFileList::changed($this->root));
    }

    public function testAChangedAndADeletedFileOfTheCoreAreNamedAndTheOwnersOwnAreNot(): void
    {
        $this->packaged();
        foreach (
            [
            'robots.txt',
            'README.md',
            'api/v3/.htaccess',
            '202-config/geo/GeoLite2-City.mmdb',
            'sdk/a.swift',
            ] as $file
        ) {
            $this->write($file, 'mine');
        }
        $this->write('202-config.php', 'not in a release');
        self::assertSame([], ReleaseFileList::changed($this->root));

        $this->write('202-config/a b.php', 'mine');
        $this->write('tracking202/notes.txt', 'mine');
        unlink("{$this->root}/vendor/autoload.php");
        unlink("{$this->root}/bin/p202");
        self::assertSame(
            ['202-config/a b.php', 'bin/p202', 'tracking202/notes.txt', 'vendor/autoload.php'],
            ReleaseFileList::changed($this->root)
        );
    }

    /** @return array<string, array{?string}> */
    public static function unreadable(): array
    {
        return [
            'none' => [null],
            'empty' => [''],
            'cut short' => [str_repeat('a', 64) . "  index.php\nabc"],
            'a page' => ['<html>'],
        ];
    }

    /** @dataProvider unreadable */
    public function testAnInstallThatDoesNotSayWhatWasReleasedIsNotCalledUnchanged(?string $list): void
    {
        if ($list !== null) {
            $this->write(ReleaseFileList::PATH, $list);
        }
        self::assertNull(ReleaseFileList::changed($this->root));
        $report = new InstallReport();
        (new InstallCheck($this->root, $report))->releaseFiles();
        self::assertSame(['ok' => true, 'complete' => true, 'steps' => []], $report->jsonSerialize());
    }

    public function testTheCheckCountsThemAndNamesAFew(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->write("api/{$i}.php", 'the release\'s');
        }
        $this->packaged();
        $check = function (): array {
            $report = new InstallReport();
            (new InstallCheck($this->root, $report))->releaseFiles();

            return $report->jsonSerialize();
        };
        $untouched = $check();
        self::assertSame([0, 'done'], [$untouched['core_files_changed'], $untouched['steps'][0]['status']]);
        for ($i = 1; $i <= 7; $i++) {
            $this->write("api/{$i}.php", 'mine');
        }
        $changed = $check();
        self::assertSame([7, true, false], [$changed['core_files_changed'], $changed['ok'], $changed['complete']]);
        self::assertStringContainsString(
            'api/1.php, api/2.php, api/3.php, api/4.php, api/5.php and 2 more',
            $changed['steps'][0]['detail']
        );
    }

    public function testThePackagedTreeIsRefusedWithoutItsOwnList(): void
    {
        $tree = new ReleaseTree([
            'ship' => ['*', '.*'], 'exclude' => [], 'keep_only' => [],
            'exclude_nested' => [], 'go_binaries' => [], 'known_unresolved' => [],
        ]);
        $about = fn (): array => array_values(preg_grep('/release-files/', $tree->verify($this->root)) ?: []);
        self::assertCount(1, $about(), 'none yet');
        $this->packaged();
        self::assertSame([], $about());
        $this->write('202-config/late.php', '<?php');
        self::assertCount(1, $about(), 'a file came after it');
    }
}
