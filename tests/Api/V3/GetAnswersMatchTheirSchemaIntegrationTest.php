<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controller;
use Api\V3\Controllers as C;
use PHPUnit\Framework\TestCase;
use Tests\Support\OpenApiBlocks;

/**
 * The record a GET answers is the record docs/openapi.yaml describes for that
 * GET (documentation/invariants/api.md, API-16), for each CRUD resource: one
 * record read by id and the same record as a list row.
 *
 * Each field answered is in the schema, with the schema's JSON type (an
 * integer where it says number is a number); a null only where the schema
 * allows one; and each field of the schema is answered. A client generated
 * from the spec decodes what the server sends, and reads no field the server
 * never sends. The records are made with every nullable field null and then
 * again with each set, so both shapes of a field are read.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); writes
 * user 7108's rows.
 *
 * @group integration
 */
final class GetAnswersMatchTheirSchemaIntegrationTest extends TestCase
{
    use CrudResourceFixtures;

    private const USER = 7108;

    /** Each resource's path and the values that fill its nullable fields. */
    private const PATHS = [
        C\AffNetworksController::class => ['/aff-networks', []],
        C\CampaignsController::class => ['/campaigns', [
            'aff_campaign_url_2' => 'https://two.example/', 'aff_campaign_url_3' => 'https://three.example/',
            'aff_campaign_url_4' => 'https://four.example/', 'aff_campaign_url_5' => 'https://five.example/',
        ]],
        C\PpcNetworksController::class => ['/ppc-networks', []],
        C\PpcAccountsController::class => ['/ppc-accounts', []],
        C\LandingPagesController::class => ['/landing-pages', []],
        C\TextAdsController::class => ['/text-ads', []],
        C\TrackersController::class => ['/trackers', ['click_cpc' => 0.5]],
        C\ForecastEventsController::class => ['/forecast-events', [
            'tags' => 'launch', 'notes' => 'a note', 'end_date' => '2026-01-02', 'expected_impact_pct' => 12.5,
        ]],
        C\AppRegistrationsController::class => ['/apps', []],
    ];

    private const JSON_TYPE = ['int' => 'integer', 'float' => 'number', 'string' => 'string', 'bool' => 'boolean', 'array' => 'array'];

    private string $stateDir = '';
    private string|false $savedStateDir = false;

    public static function setUpBeforeClass(): void
    {
        self::connectCrudDatabase();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clearCrudRows();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::clearCrudRows();
        $this->savedStateDir = getenv('P202_SERVER_STATE_DIR');
        $this->stateDir = sys_get_temp_dir() . '/p202-schema-test-' . bin2hex(random_bytes(4));
        mkdir($this->stateDir, 0700, true);
        putenv('P202_SERVER_STATE_DIR=' . $this->stateDir);
    }

    protected function tearDown(): void
    {
        putenv($this->savedStateDir === false ? 'P202_SERVER_STATE_DIR' : 'P202_SERVER_STATE_DIR=' . $this->savedStateDir);
        if ($this->stateDir !== '' && is_dir($this->stateDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->stateDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->stateDir);
        }
    }

    public function testEveryGetAnswerIsTheRecordItsSchemaDescribes(): void
    {
        $spec = new OpenApiBlocks();
        $problems = [];
        $read = 0;
        foreach (self::crudResources() as $class => [$controller, $body]) {
            [$path, $filled] = self::PATHS[$class];
            $pk = (string) self::ask($controller, 'primaryKey');
            $byId = $spec->responseDataProperties('GET', "$path/{id}", '200');
            $asRow = $spec->responseListItemProperties('GET', $path, '200');
            foreach ([$body, $filled + $body] as $i => $sent) {
                if ($class === C\AppRegistrationsController::class) {
                    $sent['app_key'] .= '.n' . $i;
                }
                $id = (int) $controller->create($sent)['data'][$pk];
                $record = $controller->get($id)['data'];
                $row = null;
                foreach ($controller->list(['limit' => '500'])['data'] as $listed) {
                    if ($listed[$pk] === $id) {
                        $row = $listed;
                    }
                }
                self::assertNotNull($row, "$path lists the record");
                foreach (["GET $path/{id}" => [$record, $byId], "GET $path" => [$row, $asRow]] as $where => [$answer, $properties]) {
                    $problems = [...$problems, ...self::differences($spec, $where, $answer, $properties)];
                    $read++;
                }
            }
        }

        self::assertSame(36, $read, 'each resource read by id and listed, empty and filled');
        self::assertSame([], array_values(array_unique($problems)), implode("\n", array_unique($problems)));
    }

    /**
     * @param array<string, mixed> $answer
     * @param array<string, array{line: int, text: string}> $properties
     * @return list<string>
     */
    private static function differences(OpenApiBlocks $spec, string $where, array $answer, array $properties): array
    {
        $out = [];
        foreach ($answer as $field => $value) {
            if (!isset($properties[$field])) {
                $out[] = "$where $field: answered, not in the schema";
                continue;
            }
            $declared = $spec->typeOf($properties[$field]);
            if ($value === null) {
                if (!$declared['nullable']) {
                    $out[] = "$where $field: answered null, the schema says {$declared['type']} and not nullable";
                }
                continue;
            }
            $served = self::JSON_TYPE[get_debug_type($value)] ?? get_debug_type($value);
            if ($served !== $declared['type'] && !($served === 'integer' && $declared['type'] === 'number')) {
                $out[] = "$where $field: answered $served " . json_encode($value) . ", the schema says {$declared['type']}";
            }
        }
        foreach (array_keys($properties) as $field) {
            if (!array_key_exists($field, $answer)) {
                $out[] = "$where $field: in the schema, never answered";
            }
        }

        return $out;
    }

    /** The reader the test leans on refuses what it cannot read rather than answering "no differences". */
    public function testTheSpecReaderFindsTheResourcesSchemas(): void
    {
        $spec = new OpenApiBlocks();
        foreach (self::PATHS as [$path]) {
            self::assertNotSame([], $spec->responseDataProperties('GET', "$path/{id}", '200'), $path);
            self::assertNotSame([], $spec->responseListItemProperties('GET', $path, '200'), $path);
        }
        self::assertSame(Controller::class, get_parent_class(C\AffNetworksController::class));
    }
}
