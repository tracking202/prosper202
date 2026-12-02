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
            "/'reports'\\s*=>\\s*'\\/reports\\/\\{([a-z|]+)\\}'/",
            $source,
            $catalog
        ), 'The root catalog has no reports line in the shape this test reads.');
        $listed = explode('|', $catalog[1]);

        $start = strpos($source, "\$router->group('/reports',");
        self::assertNotFalse($start, 'The reports group was not found.');
        $end = strpos($source, "\n        \$router->", $start + 1);
        self::assertNotFalse($end, 'The end of the reports group was not found.');
        preg_match_all("/\\\$r->get\\('\\/([a-z]+)'/", substr($source, $start, $end - $start), $grouped);
        preg_match_all("/\\\$router->get\\('\\/reports\\/([a-z]+)'/", $source, $direct);
        $registered = array_values(array_unique(array_merge($grouped[1], $direct[1])));

        self::assertContains('summary', $registered, 'The scan read no route from the reports group.');
        self::assertContains('payback', $registered, 'The scan read no route registered outside the group.');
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
