<?php

declare(strict_types=1);

namespace Prosper202\Install;

use Prosper202\Update\ReleaseSignature;

/**
 * Whether a release zip is the one that was meant. Either its Ed25519
 * signature by the release key, once releases are signed (ReleaseSignature's
 * key is a placeholder until then), or the SHA-256 the operator read where
 * the release is published. There is no way to skip both. bin/p202-bootstrap
 * makes the same check with nothing installed.
 */
final class ReleaseCheck
{
    public static function verify(
        string $zipFile,
        ?string $sha256,
        ?string $signature,
        string $publicKey = ReleaseSignature::PUBLIC_KEY
    ): string {
        if ($sha256 === null && $signature === null) {
            throw new InstallProblem(
                'release',
                'The release was not checked: neither its SHA-256 nor its signature was given.',
                'Pass --sha256 with the digest GitHub shows beside the zip on the release page.'
            );
        }
        $zip = @file_get_contents($zipFile);
        if ($zip === false || $zip === '') {
            throw new InstallProblem('release', 'The release zip could not be read.');
        }
        $by = [];
        if ($sha256 !== null) {
            if (preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
                throw new InstallProblem('release', '--sha256 is not 64 lowercase hexadecimal characters.');
            }
            if (!hash_equals($sha256, hash('sha256', $zip))) {
                throw new InstallProblem(
                    'release',
                    'The zip is not the release that was named: its SHA-256 differs. Nothing was installed.',
                    'Download it again from the release page.'
                );
            }
            $by[] = 'its SHA-256';
        }
        if ($signature !== null) {
            $problem = ReleaseSignature::problem($zip, $signature, $publicKey);
            if ($problem !== null) {
                throw new InstallProblem('release', $problem);
            }
            $by[] = "the release key's signature";
        }

        return 'Checked by ' . implode(' and ', $by);
    }
}
