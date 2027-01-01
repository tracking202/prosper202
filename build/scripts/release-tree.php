<?php

/**
 * Holds the release tree to build/release-manifest.php. The logic is in
 * ReleaseTree.php next to this file.
 *
 *   php build/scripts/release-tree.php check-manifest
 *       Classify the repository's tracked files. Runs on every pull request so
 *       a new top-level path is classified in the PR that adds it.
 *   php build/scripts/release-tree.php check-refs
 *       Resolve the namespaced classes the tracked files that ship import or
 *       name, as verify does on a built tree. Runs on every pull request after
 *       composer install --no-dev, so a wrong class name fails there and not
 *       when a release is tagged.
 *   php build/scripts/release-tree.php prune <stage>
 *       Remove everything the manifest excludes from a staged release tree.
 *       Refuses, before deleting anything, when a path is unclassified.
 *   php build/scripts/release-tree.php list <stage>
 *       Write 202-config/release-files.sha256: what an install compares its
 *       own files with.
 *   php build/scripts/release-tree.php verify <stage>
 *       Check a pruned tree is what a no-terminal host needs: nothing
 *       excluded, vendor/ exactly the locked runtime set, every namespaced
 *       class the shipped PHP imports or names qualified declared in it or
 *       found by the shipped autoloader (unqualified names and class names
 *       in strings are not seen),
 *       every shipped tracked file at its exact path, the Go binaries
 *       present, the list of files right, and no group- or world-writable
 *       file.
 *   php build/scripts/release-tree.php vendor <app directory> <lock file>
 *       Check <app directory>/vendor is exactly the lock file's runtime set,
 *       with no dev package: verify's vendor check on its own. The Docker
 *       Image workflow runs it in the built image against the checkout's
 *       composer.lock.
 *
 * Each command prints its problems and exits 1 when there are any.
 * build/scripts/package-release.sh runs prune, list and verify on every build.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/ReleaseTree.php';

exit(\P202Build\ReleaseTree::main($argv ?? []));
