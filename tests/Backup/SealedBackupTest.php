<?php

declare(strict_types=1);

namespace Tests\Backup;

use PHPUnit\Framework\TestCase;
use Prosper202\Backup\BackupFailed;
use Prosper202\Backup\BackupKey;
use Prosper202\Backup\DatabaseRestore;
use Prosper202\Backup\SealedReader;
use Prosper202\Backup\SealedWriter;
use Tests\Support\ScratchDir;

/** The backup file and its key: what is written is encrypted, and only the whole of it, unchanged, opens. */
final class SealedBackupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/p202-backup-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->dir, 0700));
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->dir);
        putenv(BackupKey::ENV_KEY);
        putenv(BackupKey::ENV_FILE);
    }

    /** @return array{0: string, 1: BackupKey, 2: string} the file, its key, and its text */
    private function sealed(int $random = 700000): array
    {
        $key = BackupKey::ensure(true, $this->dir);
        $text = "CREATE TABLE `visitor_secret_marker` (a int);\n" . bin2hex(random_bytes($random))
            . ";\n-- p202-tables: {\"visitor_secret_marker\":0}\n";
        $path = $this->dir . '/one.p202backup';
        $file = fopen($path, 'xb');
        self::assertIsResource($file);
        $writer = new SealedWriter($key, static function (string $bytes) use ($file): void {
            fwrite($file, $bytes);
        }, ['made_at' => 1]);
        foreach (str_split($text, 99991) as $piece) {
            $writer->write($piece);
        }
        $writer->finish();
        fclose($file);

        return [$path, $key, $text];
    }

    private static function opened(string $path, BackupKey $key): string
    {
        $text = '';
        SealedReader::read($path, $key, static function (string $piece) use (&$text): void {
            $text .= $piece;
        });

        return $text;
    }

    public function testABackupOpensAsItWasWrittenAndHoldsNothingReadable(): void
    {
        [$path, $key, $text] = $this->sealed();
        self::assertSame($text, self::opened($path, $key));
        $bytes = (string) file_get_contents($path);
        self::assertGreaterThan(2 * SealedWriter::CHUNK, strlen($bytes), 'the backup has several chunks');
        self::assertStringNotContainsString('visitor_secret_marker', $bytes);
        self::assertStringNotContainsString($key->streamKey(), $bytes);
        self::assertSame($key->id(), SealedReader::about($path)['key_id']);
        self::assertSame(['visitor_secret_marker' => 0], (new DatabaseRestore($key))->verify($path));
    }

    public function testABackupCutShortAnywhereDoesNotOpen(): void
    {
        [$path, $key] = $this->sealed();
        $bytes = (string) file_get_contents($path);
        $header = 8 + 4 + unpack('N', substr($bytes, 8, 4))[1] + 24;
        // Cut at a chunk's edge as well: there every chunk left is genuine.
        $edges = [];
        for ($at = $header; $at < strlen($bytes);) {
            $edges[] = $at;
            $at += 4 + unpack('N', substr($bytes, $at, 4))[1];
        }
        self::assertGreaterThan(2, count($edges));
        foreach ([5, 11, $header - 1, ...$edges, $edges[1] + 2, strlen($bytes) - 1] as $length) {
            file_put_contents($path, substr($bytes, 0, $length));
            $this->assertRefused($path, $key, $length < 8 ? 'is not a Prosper202 backup' : 'is damaged or'
                . ' incomplete', "cut to $length");
        }
        file_put_contents($path, $bytes . 'x');
        $this->assertRefused($path, $key, 'is damaged or incomplete', 'with a byte added');
    }

    public function testAChangedOrReorderedBackupDoesNotOpen(): void
    {
        [$path, $key] = $this->sealed();
        $bytes = (string) file_get_contents($path);
        $header = 8 + 4 + unpack('N', substr($bytes, 8, 4))[1] + 24;
        $chunk = 4 + unpack('N', substr($bytes, $header, 4))[1];
        $changes = [
            'the header' => str_replace('"made_at":1', '"made_at":2', $bytes),
            'the first chunk' => substr_replace($bytes, chr(ord($bytes[$header + 50]) ^ 1), $header + 50, 1),
            'the last byte' => substr_replace($bytes, chr(ord($bytes[-1]) ^ 1), -1, 1),
            'chunks swapped' => substr($bytes, 0, $header) . substr($bytes, $header + $chunk, $chunk)
                . substr($bytes, $header, $chunk) . substr($bytes, $header + 2 * $chunk),
        ];
        foreach ($changes as $what => $changed) {
            self::assertNotSame($bytes, $changed, $what);
            file_put_contents($path, $changed);
            $this->assertRefused($path, $key, 'is damaged or incomplete', $what);
        }
    }

    public function testAnotherKeyIsNamedAndRefused(): void
    {
        [$path, $key] = $this->sealed(1000);
        putenv(BackupKey::ENV_KEY . '=' . str_repeat('ab', 32));
        $other = BackupKey::find($this->dir);
        self::assertNotNull($other);
        self::assertSame(BackupKey::ENV_KEY, $other->source, 'the environment is read before the file');
        $this->assertRefused($path, $other, 'was made with the key ' . $key->id(), 'the wrong key');
    }

    public function testTheKeyIsMadeOnceReadableByItsOwnerAndReadBackFromACopy(): void
    {
        self::assertNull(BackupKey::find($this->dir));
        $key = BackupKey::ensure(true, $this->dir);
        self::assertSame($key->id(), BackupKey::ensure(true, $this->dir)->id());
        $file = $this->dir . '/' . BackupKey::FILE;
        self::assertSame(0600, fileperms($file) & 0777);
        $left = array_values(array_diff((array) scandir($this->dir), ['.', '..']));
        self::assertSame([BackupKey::FILE], $left, 'nothing else is left');
        // Asked for over the web it prints nothing.
        self::assertSame('', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file)));

        copy($file, $this->dir . '/copy.txt');
        self::assertSame($key->id(), BackupKey::fromFile($this->dir . '/copy.txt')->id());
        preg_match("/'([0-9a-f]{64})'/", (string) file_get_contents($file), $m);
        file_put_contents($this->dir . '/bare', $m[1] . "\n");
        self::assertSame($key->id(), BackupKey::fromFile($this->dir . '/bare')->id());
        self::assertStringNotContainsString($m[1], print_r($key, true));
    }

    public function testAKeyThatIsSetAndCannotBeUsedIsNeverReplaced(): void
    {
        $refusals = [];
        $ask = function (string $what) use (&$refusals): void {
            try {
                BackupKey::ensure(true, $this->dir);
                self::fail("$what was accepted");
            } catch (BackupFailed $e) {
                $refusals[$what] = $e->getMessage();
            }
        };
        putenv(BackupKey::ENV_KEY . '=short');
        $ask('a malformed key');
        putenv(BackupKey::ENV_KEY);
        putenv(BackupKey::ENV_FILE . '=' . $this->dir . '/gone');
        $ask('a key file that is not there');
        putenv(BackupKey::ENV_FILE . '=relative/key');
        $ask('a relative path');
        putenv(BackupKey::ENV_KEY . '=' . str_repeat('ab', 32));
        $ask('two keys');
        putenv(BackupKey::ENV_KEY);
        putenv(BackupKey::ENV_FILE);
        self::assertFileDoesNotExist($this->dir . '/' . BackupKey::FILE, 'no key was made in its place');
        file_put_contents($this->dir . '/' . BackupKey::FILE, '<?php');
        $ask('a damaged key file');
        self::assertSame('<?php', file_get_contents($this->dir . '/' . BackupKey::FILE));

        self::assertStringContainsString('does not read as one key', $refusals['a malformed key']);
        self::assertStringNotContainsString('short', $refusals['a malformed key']);
        self::assertStringContainsString('is not there', $refusals['a key file that is not there']);
        self::assertStringContainsString('absolute path', $refusals['a relative path']);
        self::assertStringContainsString('more than one place', $refusals['two keys']);
        self::assertStringContainsString('Put the original back', $refusals['a damaged key file']);
    }

    public function testNoKeyIsMadeWhereItsFileWouldBeLost(): void
    {
        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessage('set ' . BackupKey::ENV_KEY);
        try {
            BackupKey::ensure(false, $this->dir);
        } finally {
            self::assertFileDoesNotExist($this->dir . '/' . BackupKey::FILE);
        }
    }

    private function assertRefused(string $path, BackupKey $key, string $why, string $what): void
    {
        try {
            self::opened($path, $key);
        } catch (BackupFailed $e) {
            self::assertStringContainsString($why, $e->getMessage(), $what);

            return;
        }
        self::fail("A backup $what opened.");
    }
}
