<?php

declare(strict_types=1);

namespace Tests\Release;

use P202Build\ReleaseTree;
use P202Build\Sbom;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchDir;

/** The release's SBOM names everything of someone else's that the zip carries. */
final class SbomTest extends TestCase
{
    private const string REPO = __DIR__ . '/../..';

    private const string GO = "p202: go1.27.5\n\tpath\tp202\n\tmod\tp202\t(devel)\t\n"
        . "\tdep\tgithub.com/spf13/cobra\tv1.8.1\th1:aaa=\n"
        . "\tdep\texample.org/old\tv1.0.0\n\t=>\texample.org/fork\tv1.0.1+meta\th1:bbb=\n"
        . "\tbuild\t-compiler=gc\n";

    private string $tree = '';

    public static function setUpBeforeClass(): void
    {
        require_once self::REPO . '/build/scripts/ReleaseTree.php';
        require_once self::REPO . '/build/scripts/Sbom.php';
    }

    protected function setUp(): void
    {
        $this->tree = sys_get_temp_dir() . '/p202-sbom-' . bin2hex(random_bytes(6));
        $this->write('vendor/composer/installed.json', json_encode(['packages' => [
            ['name' => 'acme/one', 'version' => 'v1.2.3', 'license' => ['MIT', 'Apache-2.0'],
             'dist' => ['reference' => 'abc123']],
            ['name' => 'acme/two', 'version' => '2.0.0', 'license' => ['proprietary']],
        ]], JSON_THROW_ON_ERROR));
        $this->write('go-cli/dist/linux-amd64/p202', 'binary');
        $this->write('go-cli/dist/windows-amd64/p202.exe', 'binary');
        $this->write('202-js/vendor/jquery-3.7.1.min.js', 'jquery');
        $this->write('202-config/assets.php', '<?php return ' . var_export([
            'jquery.js' => ['path' => '202-js/vendor/jquery-3.7.1.min.js', 'version' => '3.7.1',
                'sha384' => base64_encode(hash('sha384', 'jquery', true))],
            'highcharts.js' => ['url' => 'https://code.highcharts.com/11/highcharts.js', 'version' => '11'],
        ], true) . ';');
        foreach (['GeoLite2-City.mmdb', 'GeoLite.dat', 'GeoLitev6.dat'] as $file) {
            $this->write('202-config/geo/' . $file, $file);
        }
        $this->write('202-css/fonts/lato/lato-black.ttf', 'font');
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->tree);
    }

    public function testEverySourceIsNamed(): void
    {
        $document = $this->document();
        $components = array_column($document['components'], null, 'bom-ref');

        self::assertSame([
            'pkg:composer/acme/one@v1.2.3',
            'pkg:composer/acme/two@2.0.0',
            'pkg:golang/example.org/fork@v1.0.1%2Bmeta',
            'pkg:golang/github.com/spf13/cobra@v1.8.1',
            'pkg:golang/stdlib@1.27.5',
            'pkg:npm/jquery@3.7.1',
            'pkg:npm/highcharts@11',
            'bundled:GeoLite2 City',
            'bundled:GeoLite City (legacy, IPv4)',
            'bundled:GeoLite City (legacy, IPv6)',
            'bundled:Lato',
        ], array_keys($components), 'a replaced Go module is named by its replacement, once for both binaries');
        self::assertSame(
            [['expression' => 'MIT OR Apache-2.0']],
            $components['pkg:composer/acme/one@v1.2.3']['licenses']
        );
        self::assertSame(
            [['license' => ['name' => 'proprietary']]],
            $components['pkg:composer/acme/two@2.0.0']['licenses']
        );
        self::assertSame(
            [['alg' => 'SHA-384', 'content' => hash('sha384', 'jquery')]],
            $components['pkg:npm/jquery@3.7.1']['components'][0]['hashes']
        );
        self::assertArrayNotHasKey('components', $components['pkg:npm/highcharts@11'], 'it is not in the zip');

        self::assertSame('1.9.99', $document['metadata']['component']['version']);
        self::assertSame(
            [['alg' => 'SHA-256', 'content' => str_repeat('a', 64)]],
            $document['metadata']['component']['externalReferences'][0]['hashes']
        );
        self::assertMatchesRegularExpression(
            '/^urn:uuid:[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}$/',
            $document['serialNumber']
        );
    }

    /** @return iterable<string, array{callable(self): void, string}> */
    public static function refusals(): iterable
    {
        yield 'a third-party file nothing names' => [
            static fn (self $t) => $t->write('202-js/vendor/new-1.0.min.js', 'x'),
            'third-party files in no component of the SBOM: 202-js/vendor/new-1.0.min.js',
        ];
        yield 'an asset whose bytes changed' => [
            static fn (self $t) => $t->write('202-js/vendor/jquery-3.7.1.min.js', 'other'),
            '202-js/vendor/jquery-3.7.1.min.js is not the file 202-config/assets.php names',
        ];
        yield 'a font that left the tree' => [
            static fn (self $t) => unlink($t->tree . '/202-css/fonts/lato/lato-black.ttf'),
            'Sbom::BUNDLED names 202-css/fonts/lato/*, which the release does not ship',
        ];
        yield 'an empty vendor' => [
            static fn (self $t) => $t->write('vendor/composer/installed.json', '{"packages": []}'),
            'installed.json lists no packages',
        ];
        yield 'a package with no version' => [
            static fn (self $t) => $t->write('vendor/composer/installed.json', '{"packages": [{"name": "a/b"}]}'),
            'a package in installed.json has no name or version',
        ];
    }

    /**
     * @param callable(self): void $break
     * @dataProvider refusals
     */
    public function testWhatItCannotNameStopsTheBuild(callable $break, string $says): void
    {
        $break($this);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($says);
        $this->document();
    }

    /** @return iterable<string, array{string, string}> */
    public static function goAnswers(): iterable
    {
        yield 'no Go version' => ["not a Go binary\n", 'does not say which Go built it'];
        yield 'no modules' => ["p202: go1.27.5\n\tpath\tp202\n", 'lists no modules'];
        yield 'a module with no version' => ["p202: go1.27.5\n\tdep\texample.org/x\n", 'unreadable module line'];
    }

    /** @dataProvider goAnswers */
    public function testAGoBinaryItCannotReadStopsTheBuild(string $answer, string $says): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($says);
        $this->document($answer);
    }

    public function testEveryThirdPartyFileInTheRepositoryIsNamed(): void
    {
        $release = ReleaseTree::load(self::REPO . '/build/release-manifest.php');

        $names = array_column(Sbom::committedFiles(self::REPO, $release->ships(...)), 'name');
        self::assertContains('jquery', $names);
        self::assertContains('GeoLite2 City', $names);
    }

    /** @return array<string, mixed> */
    private function document(string $go = self::GO): array
    {
        return Sbom::document(
            $this->tree,
            '1.9.99',
            ['prosper202-1.9.99.zip' => str_repeat('a', 64)],
            static fn (string $binary): string => $go,
            1_800_000_000
        );
    }

    private function write(string $path, string $bytes): void
    {
        $file = $this->tree . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o755, true);
        }
        file_put_contents($file, $bytes);
    }
}
