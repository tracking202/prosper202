<?php

declare(strict_types=1);

namespace P202Build;

/**
 * The release's software bill of materials, CycloneDX 1.6 JSON, read from what
 * the tree ships rather than from what it asks for: vendor/composer/installed.json,
 * the module list inside each Go binary, 202-config/assets.php and BUNDLED.
 * A third-party file none of them names stops the build.
 */
final class Sbom
{
    /** Third-party files with no manifest of their own: pattern => component. */
    private const array BUNDLED = [
        '202-config/geo/*.mmdb' => ['GeoLite2 City', 'data', 'MaxMind'],
        '202-config/geo/GeoLite.dat' => ['GeoLite City (legacy, IPv4)', 'data', 'MaxMind'],
        '202-config/geo/GeoLitev6.dat' => ['GeoLite City (legacy, IPv6)', 'data', 'MaxMind'],
        '202-css/fonts/lato/*' => ['Lato', 'file', 'Lukasz Dziedzic'],
    ];

    /** What a file of someone else's looks like; every match must be a component's. */
    private const string THIRD_PARTY =
        '~(/vendor/|\.min\.(js|css)$|\.(dat|mmdb|ttf|otf|eot|woff2?|jar|aar|phar|so|dll|dylib|exe|wasm)$)~i';

    private const string GO_BINARIES = 'go-cli/dist/';

    /**
     * @param array<string, string> $zips file name => SHA-256
     * @param callable(string): string $goModules `go version -m` of one binary
     * @return array<string, mixed>
     */
    public static function document(string $tree, string $version, array $zips, callable $goModules, int $now): array
    {
        $components = array_merge(
            self::composerPackages($tree),
            self::goModules($tree, $goModules),
            self::committedFiles($tree)
        );
        $refs = array_column($components, 'bom-ref');
        if (count($refs) !== count(array_unique($refs))) {
            throw new \RuntimeException('two components share a bom-ref');
        }

        $root = 'pkg:github/tracking202/prosper202@v' . $version;
        $release = 'https://github.com/tracking202/prosper202/releases/download/v' . $version . '/';
        $downloads = [];
        foreach ($zips as $name => $sha256) {
            $downloads[] = [
                'type' => 'distribution',
                'url' => $release . $name,
                'hashes' => [['alg' => 'SHA-256', 'content' => $sha256]],
            ];
        }
        $id = bin2hex(random_bytes(16));

        return [
            '$schema' => 'http://cyclonedx.org/schema/bom-1.6.schema.json',
            'bomFormat' => 'CycloneDX',
            'specVersion' => '1.6',
            'serialNumber' => sprintf(
                'urn:uuid:%s-%s-4%s-8%s-%s',
                substr($id, 0, 8),
                substr($id, 8, 4),
                substr($id, 13, 3),
                substr($id, 17, 3),
                substr($id, 20)
            ),
            'version' => 1,
            'metadata' => [
                'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $now),
                'tools' => ['components' => [
                    ['type' => 'application', 'name' => 'prosper202 build/scripts/release-sbom.php'],
                ]],
                'component' => [
                    'type' => 'application',
                    'bom-ref' => $root,
                    'name' => 'prosper202',
                    'version' => $version,
                    'licenses' => [['expression' => 'BUSL-1.1']],
                    'purl' => $root,
                    'externalReferences' => $downloads,
                ],
            ],
            'components' => $components,
            'dependencies' => [['ref' => $root, 'dependsOn' => $refs]],
        ];
    }

    /**
     * The third-party files the repository itself holds.
     *
     * @param (callable(string): bool)|null $ships whether a tree-relative path is in the release
     * @return list<array<string, mixed>>
     */
    public static function committedFiles(string $tree, ?callable $ships = null): array
    {
        $covered = [];
        $components = array_merge(self::frontEndAssets($tree, $covered), self::bundledFiles($tree, $covered));
        $files = self::thirdPartyFiles($tree);
        $unnamed = array_diff($ships === null ? $files : array_filter($files, $ships), $covered);
        if ($unnamed !== []) {
            throw new \RuntimeException(
                'third-party files in no component of the SBOM: ' . implode(', ', $unnamed)
                . ' (list them in 202-config/assets.php or in Sbom::BUNDLED)'
            );
        }

        return $components;
    }

    /** @return list<array<string, mixed>> */
    private static function composerPackages(string $tree): array
    {
        $installed = self::json($tree . '/vendor/composer/installed.json');
        $packages = $installed['packages'] ?? null;
        if (!is_array($packages) || $packages === []) {
            throw new \RuntimeException('vendor/composer/installed.json lists no packages');
        }
        $components = [];
        foreach ($packages as $package) {
            $name = is_array($package) ? ($package['name'] ?? null) : null;
            $version = is_array($package) ? ($package['version'] ?? null) : null;
            if (!is_string($name) || $name === '' || !is_string($version) || $version === '') {
                throw new \RuntimeException('a package in installed.json has no name or version');
            }
            $purl = 'pkg:composer/' . $name . '@' . $version;
            $component = [
                'type' => 'library',
                'bom-ref' => $purl,
                'name' => $name,
                'version' => $version,
                'purl' => $purl,
            ];
            $licences = array_values(array_filter((array) ($package['license'] ?? []), 'is_string'));
            // Composer reads several licences as a choice; "proprietary" is its word, not an SPDX one.
            if (in_array('proprietary', $licences, true)) {
                $component['licenses'] = [['license' => ['name' => 'proprietary']]];
            } elseif ($licences !== []) {
                $component['licenses'] = [['expression' => implode(' OR ', $licences)]];
            }
            $commit = $package['dist']['reference'] ?? $package['source']['reference'] ?? null;
            if (is_string($commit) && $commit !== '') {
                $component['properties'] = [['name' => 'composer:reference', 'value' => $commit]];
            }
            $components[] = $component;
        }

        return $components;
    }

    /**
     * @param callable(string): string $goModules
     * @return list<array<string, mixed>>
     */
    private static function goModules(string $tree, callable $goModules): array
    {
        $binaries = glob($tree . '/' . self::GO_BINARIES . '*/p202{,.exe}', GLOB_BRACE);
        if ($binaries === false || $binaries === []) {
            throw new \RuntimeException('no Go binary under ' . self::GO_BINARIES);
        }
        $modules = [];
        foreach ($binaries as $binary) {
            $lines = explode("\n", $goModules($binary));
            if (preg_match('/: go(\d+\.\S+)$/', $lines[0], $go) !== 1) {
                throw new \RuntimeException("{$binary} does not say which Go built it");
            }
            $found = ['stdlib@' . $go[1] => ['stdlib', $go[1], null]];
            foreach ($lines as $line) {
                $fields = explode("\t", $line);
                // A "=>" line replaces the module of the line above it.
                if (!in_array($fields[1] ?? '', ['dep', '=>'], true)) {
                    continue;
                }
                if (!isset($fields[3]) || $fields[2] === '' || $fields[3] === '') {
                    throw new \RuntimeException("{$binary}: unreadable module line: " . trim($line));
                }
                if ($fields[1] === '=>') {
                    array_pop($found);
                }
                $found[$fields[2] . '@' . $fields[3]] = [$fields[2], $fields[3], $fields[4] ?? null];
            }
            if (count($found) < 2) {
                throw new \RuntimeException("{$binary} lists no modules");
            }
            $modules += $found;
        }
        ksort($modules);
        $components = [];
        foreach ($modules as [$path, $version, $sum]) {
            $purl = 'pkg:golang/' . $path . '@' . str_replace('+', '%2B', $version);
            $component = [
                'type' => 'library',
                'bom-ref' => $purl,
                'name' => $path,
                'version' => $version,
                'purl' => $purl,
            ];
            if (is_string($sum) && $sum !== '') {
                // go.sum's own form: a hash of the module's file list, not of one file.
                $component['properties'] = [['name' => 'go:sum', 'value' => trim($sum)]];
            }
            $components[] = $component;
        }

        return $components;
    }

    /**
     * One component per upstream package; the ids of assets.php are
     * <npm package>.<file type>.
     *
     * @param list<string> $covered
     * @return list<array<string, mixed>>
     */
    private static function frontEndAssets(string $tree, array &$covered): array
    {
        $assets = require $tree . '/202-config/assets.php';
        if (!is_array($assets) || $assets === []) {
            throw new \RuntimeException('202-config/assets.php lists no asset');
        }
        $components = [];
        foreach ($assets as $id => $asset) {
            $name = preg_replace('/\.(js|css|woff2?)$/', '', (string) $id, 1, $suffixes);
            if (!is_string($name) || $suffixes !== 1 || !is_array($asset) || !is_string($asset['version'] ?? null)) {
                throw new \RuntimeException("202-config/assets.php: cannot read '{$id}'");
            }
            $purl = 'pkg:npm/' . $name . '@' . $asset['version'];
            $components[$purl] ??= [
                'type' => 'library',
                'bom-ref' => $purl,
                'name' => $name,
                'version' => $asset['version'],
                'purl' => $purl,
            ];
            if (isset($asset['patched'])) {
                $components[$purl]['pedigree'] = ['notes' => 'Not the upstream bytes: ' . $asset['patched']];
            }
            if (isset($asset['url'])) {
                // Loaded by the browser from its vendor's host; not in the zip.
                $components[$purl]['externalReferences'][] = ['type' => 'distribution', 'url' => $asset['url']];
                continue;
            }
            $path = (string) ($asset['path'] ?? '');
            $sha384 = self::hash('sha384', $tree . '/' . $path);
            if (base64_encode((string) hex2bin($sha384)) !== ($asset['sha384'] ?? null)) {
                throw new \RuntimeException("{$path} is not the file 202-config/assets.php names");
            }
            $components[$purl]['components'][] = [
                'type' => 'file',
                'bom-ref' => 'file:' . $path,
                'name' => $path,
                'hashes' => [['alg' => 'SHA-384', 'content' => $sha384]],
            ];
            $covered[] = $path;
        }

        return array_values($components);
    }

    /**
     * @param list<string> $covered
     * @return list<array<string, mixed>>
     */
    private static function bundledFiles(string $tree, array &$covered): array
    {
        $components = [];
        foreach (self::BUNDLED as $pattern => [$name, $type, $supplier]) {
            $files = glob($tree . '/' . $pattern);
            if ($files === false || $files === []) {
                throw new \RuntimeException("Sbom::BUNDLED names {$pattern}, which the release does not ship");
            }
            $parts = [];
            foreach ($files as $file) {
                $path = substr($file, strlen($tree) + 1);
                $parts[] = [
                    'type' => 'file',
                    'bom-ref' => 'file:' . $path,
                    'name' => $path,
                    'hashes' => [['alg' => 'SHA-256', 'content' => self::hash('sha256', $file)]],
                ];
                $covered[] = $path;
            }
            $components[] = [
                'type' => $type,
                'bom-ref' => 'bundled:' . $name,
                'supplier' => ['name' => $supplier],
                'name' => $name,
                'components' => $parts,
            ];
        }

        return $components;
    }

    /** @return list<string> tree-relative */
    private static function thirdPartyFiles(string $tree): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $file): bool => $file->getPathname() !== $tree . '/vendor'
            )
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($tree) + 1);
            if (
                preg_match(self::THIRD_PARTY, '/' . $path) === 1
                && !str_starts_with($path, self::GO_BINARIES)
            ) {
                $files[] = $path;
            }
        }
        sort($files);

        return $files;
    }

    private static function hash(string $algorithm, string $file): string
    {
        $hash = is_file($file) ? hash_file($algorithm, $file) : false;
        if ($hash === false) {
            throw new \RuntimeException("cannot read {$file}");
        }

        return $hash;
    }

    /** @return array<mixed> */
    private static function json(string $file): array
    {
        $text = file_get_contents($file);
        if ($text === false) {
            throw new \RuntimeException("cannot read {$file}");
        }
        $value = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new \RuntimeException("{$file} holds no object");
        }

        return $value;
    }

    private static function goVersion(string $binary): string
    {
        exec('go version -m ' . escapeshellarg($binary) . ' 2>&1', $lines, $status);
        if ($status !== 0) {
            throw new \RuntimeException("go version -m {$binary} failed: " . implode("\n", $lines));
        }

        return implode("\n", $lines);
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        [, $tree, $version, $output] = $argv + ['', '', '', ''];
        $zips = array_slice($argv, 4);
        $tree = rtrim($tree, '/');
        if (!is_dir($tree) || $version === '' || $output === '' || $zips === []) {
            fwrite(STDERR, "usage: release-sbom.php <release tree> <version> <output file> <zip>...\n");
            return 2;
        }
        try {
            $hashes = [];
            foreach ($zips as $zip) {
                $hashes[basename($zip)] = self::hash('sha256', $zip);
            }
            $document = self::document($tree, $version, $hashes, self::goVersion(...), time());
            $json = json_encode(
                $document,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
            if (file_put_contents($output, $json . "\n") !== strlen($json) + 1) {
                throw new \RuntimeException("cannot write {$output}");
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'sbom: ' . $e->getMessage() . "\n");
            return 1;
        }
        echo 'sbom: ' . count($document['components']) . " components\n";

        return 0;
    }
}
