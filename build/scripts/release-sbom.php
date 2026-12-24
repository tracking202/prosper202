<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Writes the release's SBOM (CycloneDX 1.6 JSON). See RELEASING.md, "The SBOM".
//   release-sbom.php <release tree> <version> <output file> <zip>...

require_once __DIR__ . '/Sbom.php';

exit(\P202Build\Sbom::main($argv ?? []));
