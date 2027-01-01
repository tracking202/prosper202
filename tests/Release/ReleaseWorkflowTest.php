<?php

declare(strict_types=1);

namespace Tests\Release;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchDir;

/**
 * The Release workflow runs for real only on a tag, so what can be held to
 * account before one is: the order of the publish job's steps, its Sigstore
 * step run with a stand-in cosign, and that operators are given the same
 * identity to check. What Sigstore answers is not seen here.
 */
final class ReleaseWorkflowTest extends TestCase
{
    private const string REPO = __DIR__ . '/../..';
    private const string IDENTITY =
        'https://github.com/tracking202/prosper202/.github/workflows/release.yml@refs/tags/v';

    private string $dir = '';

    protected function tearDown(): void
    {
        ScratchDir::remove($this->dir);
    }

    public function testThePublishJobChecksSignsVerifiesThenPublishes(): void
    {
        preg_match_all('/^      - name: (.+)$/m', self::job('publish'), $m);

        self::assertSame([
            'Checkout',
            'Fetch the zips',
            'Check what was fetched against its checksums',
            'Check the CLI archives against their checksums',
            'Sign the release',
            'Install cosign',
            'Sign with Sigstore',
            'Publish GitHub Release',
        ], $m[1]);
    }

    public function testOnlyTheJobsThatSignCanAskForTheWorkflowsIdentity(): void
    {
        self::assertStringNotContainsString('id-token', self::job('release'));
        self::assertStringContainsString('id-token: write', self::job('publish'));
        self::assertStringContainsString('id-token: write', self::job('docker-image'));
        self::assertSame(2, substr_count(self::workflow(), 'id-token:'));
    }

    public function testEveryPublishedFileIsSignedAndItsSignatureCheckedFirst(): void
    {
        [$status, $output, $log] = $this->runSigstoreStep('exit 0');
        self::assertSame(0, $status, $output);

        $expected = [];
        foreach (['-upgrade.zip', '.zip', '.cdx.json'] as $suffix) {
            $expected[] = 'prosper202-1.9.99' . $suffix;
        }
        array_push($expected, 'SHA256SUMS', 'checksums.txt');
        $calls = [];
        foreach ($expected as $file) {
            $calls[] = "sign-blob --yes --bundle {$file}.sigstore.json {$file}";
            $calls[] = "verify-blob {$file} --bundle {$file}.sigstore.json --certificate-identity "
                . self::IDENTITY . '1.9.99 --certificate-oidc-issuer https://token.actions.githubusercontent.com';
        }
        self::assertSame($calls, $log);

        // The .sig files are the upgraders' own signatures.
        preg_match('/files: \|\n((?: {12}\S+\n)+)/', self::job('publish'), $m);
        self::assertSame([
            'dist/prosper202-*.zip',
            'dist/prosper202-*.zip.sig',
            'dist/prosper202-*.cdx.json',
            'dist/SHA256SUMS',
            'dist/p202_*',
            'dist/checksums.txt',
            'dist/*.sigstore.json',
        ], preg_split('/\s+/', trim($m[1] ?? '')));
    }

    public function testASignatureThatDoesNotVerifyStopsTheJob(): void
    {
        [$status, , $log] = $this->runSigstoreStep('[ "$1" != verify-blob ]');

        self::assertSame(1, $status);
        self::assertCount(2, $log, 'nothing is signed after the first refusal');
    }

    public function testOperatorsAreGivenTheIdentityTheWorkflowSignsWith(): void
    {
        $readme = (string) file_get_contents(self::REPO . '/README.md');

        self::assertFileExists(self::REPO . '/.github/workflows/release.yml');
        self::assertStringContainsString(
            '--certificate-identity "' . self::IDENTITY . '${version}"',
            $readme
        );
        self::assertStringContainsString(
            '--certificate-oidc-issuer https://token.actions.githubusercontent.com',
            $readme
        );
        $identity = rtrim(self::IDENTITY, 'v') . '${GITHUB_REF_NAME}';
        self::assertSame(2, substr_count(self::workflow(), '--certificate-identity "' . $identity . '"'));
    }

    /** @return array{int, string, list<string>} exit status, output, cosign's calls */
    private function runSigstoreStep(string $cosign): array
    {
        self::assertSame(
            1,
            preg_match('/- name: Sign with Sigstore\n.*?run: \|\n((?: {10}[^\n]*\n)+)/s', self::job('publish'), $m)
        );
        $this->dir = sys_get_temp_dir() . '/p202-sigstore-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/dist', 0o755, true);
        mkdir($this->dir . '/bin');
        foreach (['.zip', '.zip.sig', '-upgrade.zip', '-upgrade.zip.sig', '.cdx.json'] as $suffix) {
            file_put_contents($this->dir . '/dist/prosper202-1.9.99' . $suffix, 'x');
        }
        file_put_contents($this->dir . '/dist/SHA256SUMS', 'x');
        file_put_contents($this->dir . '/dist/checksums.txt', 'x');
        file_put_contents($this->dir . '/bin/cosign', "#!/bin/sh\necho \"\$*\" >> ../calls\n{$cosign}\n");
        chmod($this->dir . '/bin/cosign', 0o755);
        file_put_contents($this->dir . '/step.sh', $m[1]);

        // LC_ALL: the runner sorts the glob by its locale, the test by bytes.
        exec(
            'cd ' . escapeshellarg($this->dir) . ' && PATH="$PWD/bin:$PATH" LC_ALL=C GITHUB_REF_NAME=v1.9.99'
            . ' bash -e step.sh 2>&1',
            $output,
            $status
        );
        $log = is_file($this->dir . '/calls') ? file($this->dir . '/calls', FILE_IGNORE_NEW_LINES) : [];

        return [$status, implode("\n", $output), $log === false ? [] : $log];
    }

    private static function workflow(): string
    {
        return (string) file_get_contents(self::REPO . '/.github/workflows/release.yml');
    }

    private static function job(string $name): string
    {
        self::assertSame(1, preg_match("/^  {$name}:\n(?: {3,}.*\n|\n|  #.*\n)*/m", self::workflow() . "\n", $m));

        return $m[0];
    }
}
