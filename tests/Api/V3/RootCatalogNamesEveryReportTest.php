<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Tests\TestCase;

/**
 * The API root is how a client finds the reports, so a report route that is
 * registered and left out of its catalog line cannot be found from there.
 */
final class RootCatalogNamesEveryReportTest extends TestCase
{
    public function testEveryReportRouteIsInTheRootCatalog(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/api/v3/index.php');

        self::assertSame(1, preg_match(
            "~'reports'\s*=>\s*('[^'\r\n]*'(?:\s*\.\s*'[^'\r\n]*')*)\s*,~",
            $source,
            $catalog
        ), 'The root catalog has no reports line in the shape this test reads.');
        // A name can carry its own paths in brackets, nested
        // (`review-plans[/suggest|/{id}[/run|/runs]]`);
        // the report is the name before them.
        preg_match_all("~'([^'\r\n]*)'~", $catalog[1], $literals);
        self::assertSame(1, preg_match('~\A/reports/\{(.+)\}\z~', implode('', $literals[1]), $path));
        $names = $path[1];
        do {
            $names = (string) preg_replace('/\\[[^\\[\\]]*\\]/', '', $names, -1, $cut);
        } while ($cut > 0);
        self::assertMatchesRegularExpression(
            '/^[a-z][a-z-]*(\\|[a-z][a-z-]*)*$/',
            $names,
            'The catalog line read as ' . $names
        );
        $listed = explode('|', $names);

        $start = strpos($source, "\$router->group('/reports',");
        self::assertNotFalse($start, 'The reports group was not found.');
        $end = strpos($source, "\n        \$router->", $start + 1);
        self::assertNotFalse($end, 'The end of the reports group was not found.');
        // Any method and any spelling of the first segment: a name the
        // pattern cannot read is refused below, never passed over.
        $verbs = '(?:get|post|put|patch|delete|group)';
        preg_match_all("/\\\$r->$verbs\\('\\/([^'\\/]+)/", substr($source, $start, $end - $start), $grouped);
        preg_match_all("/\\\$router->$verbs\\('\\/reports\\/([^'\\/]+)/", $source, $direct);
        $registered = array_values(array_unique(array_merge($grouped[1], $direct[1])));
        foreach ($registered as $segment) {
            self::assertMatchesRegularExpression('/^[a-z][a-z-]*$/', $segment, 'A report route read as ' . $segment);
        }

        self::assertContains('summary', $registered, 'The scan read no route from the reports group.');
        self::assertContains('payback', $registered, 'The scan read no route registered outside the group.');
        self::assertContains('skills', $registered, 'The scan read no group of its own under /reports.');
        self::assertSame(
            [],
            array_values(array_diff($registered, $listed)),
            'Report routes missing from the root catalog.'
        );
        self::assertSame(
            [],
            array_values(array_diff($listed, $registered)),
            'The root catalog names reports with no route.'
        );
    }
}
