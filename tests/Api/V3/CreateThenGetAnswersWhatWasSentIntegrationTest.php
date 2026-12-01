<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controller;
use Api\V3\Controllers\AppRegistrationsController;
use Api\V3\Exception\ValidationException;
use Api\V3\RequestContext;
use PHPUnit\Framework\TestCase;

/**
 * A value a create accepts is the value the record answers
 * (documentation/invariants/api.md, API-12 to API-15).
 *
 * ControllerFieldsMatchSchemaTest holds each field's declaration to its
 * column; this runs the write. For every writable field of every CRUD
 * resource it sends the values at the edges of what the declaration allows
 * (both ends of an integer range, a text of exactly max_length characters of
 * one, two, three and four bytes each, leading and trailing space, a NUL, a
 * combining mark, every allowed value, null where the field takes it) and
 * requires one of two outcomes: a 422 naming the field, or a record whose
 * field is the value sent. A third outcome is the defect: a 5xx, or a 201
 * for some other value.
 *
 * The shapes that do not hold are listed in KNOWN with what happens instead;
 * each is a row of the catalogue and the owner's to decide. The list only
 * shrinks.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); writes
 * user 7101's rows.
 *
 * @group integration
 */
final class CreateThenGetAnswersWhatWasSentIntegrationTest extends TestCase
{
    use CrudResourceFixtures;

    private const USER = 7101;

    /**
     * field => why what is answered is not what was sent, for the values the
     * predicate names.
     */
    private const KNOWN = [
        // 0 is "choose one": the tracker is given a public id of its own.
        'tracker_id_public' => 'zero-is-chosen',
    ];

    /** Text fields a rule of their own narrows past max_length (an app's identity, a currency code). */
    private const OWN_FORMAT = ['platform', 'app_key', 'aff_campaign_currency'];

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
    }

    protected function tearDown(): void
    {
        RequestContext::reset();
    }

    /**
     * The values at the edges of a field's declaration.
     *
     * @param array<string, mixed> $def
     * @return list<mixed>
     */
    private static function edgeValues(array $def): array
    {
        $values = [];
        if (isset($def['allowed'])) {
            $values = $def['allowed'];
        } elseif ($def['type'] === 'i') {
            [$min, $max] = $def['range'];
            $values = array_values(array_unique([$min, $max, 0, 1, intdiv($max, 2)]));
        } elseif ($def['type'] === 'd') {
            // Values the column's scale holds exactly, and finer ones, which
            // are refused rather than rounded (API-13), as numbers and as text.
            [$min, $max] = $def['range'];
            $finer = 1 / 10 ** ($def['scale'] + 1);
            $values = [(float) $min, (float) $max, 0.0, 0.01, 1.0, 12.5, 0.07, '12.5', '-0.07',
                $finer, 1 + $finer, (string) (1 + $finer), 0.004, 2.675, 19.999, ' 1.5', '1e1', '.5'];
        } elseif (($def['format'] ?? null) === 'currency') {
            $values = ['USD', 'EUR', 'XYZ', 'usd', 'US', 'USDX', 'US ', ' US', 'a ', '€€€', '', '1.5'];
        } elseif (($def['format'] ?? null) === 'date') {
            $values = ['1000-01-01', '9999-12-31', '2024-02-29', '2026-11-30'];
        } else {
            $prefix = ($def['format'] ?? null) === 'http_url' ? 'https://' : '';
            $length = ($def['max_length'] ?? 20) - strlen($prefix);
            foreach (['a', 'é', '€', '😀'] as $character) {
                $values[] = $prefix . str_repeat($character, $length);
            }
            array_push(
                $values,
                $prefix . ' a',
                $prefix . "a\tb\nc",
                $prefix . "a\0b",
                $prefix . "e\u{301}",
                $prefix . 'İi',
                $prefix . "'\"\\%_",
                $prefix . 'a ',
                '',
                ' ',
                '0'
            );
        }
        if ($def['nullable'] ?? false) {
            $values[] = null;
        }

        return $values;
    }

    private static function knownDrift(string $field, mixed $sent, mixed $answered): bool
    {
        return match (self::KNOWN[$field] ?? '') {
            'trailing-space' => is_string($sent) && is_string($answered) && rtrim($sent, ' ') === $answered && $sent !== $answered,
            'zero-is-chosen' => $sent === 0 && is_int($answered) && $answered > 0,
            default => false,
        };
    }

    public function testEveryWritableFieldAnswersTheValueItAccepted(): void
    {
        $problems = [];
        $stored = 0;
        $refused = 0;
        $known = [];
        $serial = 0;
        foreach (self::crudResources() as $class => [$controller, $body]) {
            /** @var array<string, array<string, mixed>> $fields */
            $fields = self::ask($controller, 'fields');
            foreach ($fields as $field => $def) {
                if ($def['readonly'] ?? false) {
                    continue;
                }
                foreach (self::edgeValues($def) as $sent) {
                    $serial++;
                    $payload = [$field => $sent] + $body;
                    if ($class === AppRegistrationsController::class && $field !== 'app_key') {
                        $payload['app_key'] = 'com.example.edge' . self::USER . 'n' . $serial; // one registration per app
                    }
                    $shown = substr((string) json_encode($sent, JSON_INVALID_UTF8_SUBSTITUTE), 0, 48);
                    try {
                        $record = $controller->create($payload)['data'];
                    } catch (ValidationException $e) {
                        if (!array_key_exists($field, $e->getFieldErrors()) && $e->getFieldErrors() !== []) {
                            $problems[] = "$class.$field = $shown: refused naming " . implode(', ', array_keys($e->getFieldErrors()));
                        }
                        $refused++;
                        // A text of exactly max_length characters fits, whatever their width in bytes.
                        if (is_string($sent) && mb_strlen($sent) === ($def['max_length'] ?? -1) && !in_array($field, self::OWN_FORMAT, true)) {
                            $problems[] = "$class.$field: a text of exactly max_length characters ($shown) was refused: "
                                . implode(' ', $e->getFieldErrors());
                        }
                        continue;
                    } catch (\Throwable $e) {
                        $problems[] = "$class.$field = $shown: " . $e::class . ': ' . $e->getMessage();
                        continue;
                    }
                    $pk = (string) self::ask($controller, 'primaryKey');
                    $answered = $controller->get((int) $record[$pk])['data'][$field] ?? null;
                    if (self::knownDrift($field, $sent, $answered)) {
                        $known[$field] = true;
                        continue;
                    }
                    $expected = $def['type'] === 'd' && $sent !== null ? (float) $sent : $sent;
                    if ($def['type'] === 'd' && is_float($answered) && is_float($expected)
                        && round($expected, (int) $def['scale']) !== $expected) {
                        $problems[] = "$class.$field: $shown has more decimal places than the column and was stored";
                        continue;
                    }
                    if ($answered !== $expected) {
                        $problems[] = "$class.$field: sent $shown, answered "
                            . substr((string) json_encode($answered, JSON_INVALID_UTF8_SUBSTITUTE), 0, 48);
                        continue;
                    }
                    if ($record[$field] !== $answered) {
                        $problems[] = "$class.$field: the create answered one value and the read another";
                    }
                    $stored++;
                }
            }
        }

        self::assertSame([], $problems, implode("\n", $problems));
        // Floors: the walk reached the resources, and both outcomes happened.
        self::assertGreaterThan(300, $stored, 'values stored and answered as sent');
        self::assertGreaterThan(40, $refused, 'values refused by name');
        self::assertSame(array_keys(self::KNOWN), array_keys($known), 'an entry of KNOWN no longer happens: take it off');
    }

    /**
     * The version is a function of the record as answered and of nothing
     * else: two reads of one record carry one tag, a list row carries its
     * record's tag, a write that changes a field changes the tag, and a write
     * that sets a field to the value it holds keeps it.
     */
    public function testTheTagChangesExactlyWhenTheRecordDoes(): void
    {
        $checked = 0;
        foreach (self::crudResources() as $class => [$controller, $body]) {
            $pk = (string) self::ask($controller, 'primaryKey');
            $first = $controller->create($body)['data'];
            $id = (int) $first[$pk];
            $read = $controller->get($id)['data'];
            self::assertSame($first, $read, "$class: the create answers the record a read answers");
            self::assertSame('"' . $read['version'] . '"', $read['etag']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/D', $read['version']);

            $row = null;
            foreach ($controller->list(['limit' => '500'])['data'] as $listed) {
                if ($listed[$pk] === $id) {
                    $row = $listed;
                }
            }
            self::assertNotNull($row, "$class lists the record");
            self::assertSame($read['version'], $row['version'], "$class: a list row carries its record's tag");

            // The record as read, sent back whole (a full PUT, `p202 sync`):
            // accepted, and the same record, tag and all.
            $same = $controller->update($id, $read)['data'];
            self::assertSame($read, $same, "$class: a record sent back as it was read is left as it was");

            // A write that changes one field: another tag; put back, the first tag again.
            $name = null;
            foreach (array_keys($body) as $field) {
                if (preg_match('/_(name|nickname)$/', $field) === 1) {
                    $name = $field;
                    break;
                }
            }
            if ($name === null) {
                continue;
            }
            $changed = $controller->update($id, [$name => $body[$name] . ' 2'])['data'];
            self::assertNotSame($read['version'], $changed['version'], "$class: a changed $name changes the tag");
            self::assertSame([$name, 'version', 'etag'], array_keys(array_diff_assoc(
                array_map('json_encode', $changed),
                array_map('json_encode', $read)
            )), "$class: nothing else changed");
            $back = $controller->update($id, [$name => $body[$name]])['data'];
            self::assertSame($read, $back, "$class: the record put back is the record, tag and all");
            $checked++;
        }
        self::assertSame(8, $checked, 'every resource with a name was walked');
    }
}
