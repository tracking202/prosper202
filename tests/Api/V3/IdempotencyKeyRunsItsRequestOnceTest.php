<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\PageRows;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Tests\Support\Property;

/**
 * What an Idempotency-Key rests on, run on the real store against a model
 * written from its documentation (documentation/invariants/api.md, API-18):
 * a key is claimed at most once until it is released, a replay is the answer
 * that was recorded, and a different request under a held key is refused in
 * every state. IdempotencyReservationTest holds chosen sequences; this runs
 * every sequence of up to four of the six operations (1,554 of them).
 */
final class IdempotencyKeyRunsItsRequestOnceTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/p202-idem-model-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private const OPERATIONS = ['reserve a', 'reserve b', 'put 1', 'put 2', 'release', 'mark'];

    /** @return \Generator<int, list<string>> */
    private static function sequences(int $maxLength): \Generator
    {
        $level = [[]];
        for ($n = 1; $n <= $maxLength; $n++) {
            $next = [];
            foreach ($level as $prefix) {
                foreach (self::OPERATIONS as $op) {
                    $next[] = [...$prefix, $op];
                    yield [...$prefix, $op];
                }
            }
            $level = $next;
        }
    }

    public function testEverySequenceOfFourOperationsFollowsTheModel(): void
    {
        $store = new ServerStateStore($this->dir);
        $serial = 0;
        $claims = 0;
        $count = Property::exhaust(
            'the store answers every reserve as the model does, and claims a held key never',
            self::sequences(4),
            static function (array $ops) use ($store, &$serial, &$claims): void {
                $key = 'k' . (++$serial);
                // The model: null (free), or [state, fingerprint, response].
                $held = null;
                foreach ($ops as $op) {
                    [$verb, $arg] = explode(' ', $op . ' ');
                    if ($verb === 'reserve') {
                        $expected = match (true) {
                            $held === null => 'claimed',
                            $held[1] !== $arg => 'mismatch',
                            $held[0] === 'done' => 'replay',
                            $held[0] === 'claimed' => 'in_flight',
                            default => 'indeterminate',
                        };
                        $answer = $store->reserveIdempotent('scope', $key, $arg);
                        self::assertSame($expected, $answer['state'], implode(', ', $ops));
                        self::assertSame($expected === 'replay' ? $held[2] : null, $answer['response']);
                        if ($expected === 'claimed') {
                            $held = ['claimed', $arg, null];
                            $claims++;
                        }
                    } elseif ($verb === 'put') {
                        // The fingerprint a claim recorded is kept; a put with no claim records its own.
                        $store->putIdempotent('scope', $key, ['data' => $arg], 'a');
                        $held = ['done', $held[1] ?? 'a', ['data' => $arg]];
                    } elseif ($verb === 'release') {
                        $store->releaseIdempotent('scope', $key);
                        $held = $held !== null && $held[0] === 'done' ? $held : null;
                    } else {
                        $store->markIdempotentIndeterminate('scope', $key);
                        $held = $held !== null && $held[0] === 'claimed' ? ['indeterminate', $held[1], null] : $held;
                    }
                }
                // What a plain lookup says of the state the sequence left.
                $look = $store->lookupIdempotent('scope', $key, 'a');
                $expected = $held === null ? 'miss' : ($held[1] !== 'a' ? 'mismatch' : ($held[0] === 'done' ? 'replay' : 'miss'));
                self::assertSame($expected, $look['state'], implode(', ', $ops));
            }
        );
        self::assertSame(6 + 36 + 216 + 1296, $count);
        self::assertGreaterThan(800, $claims);
    }

    /**
     * The fingerprint of a body is the body's: the same for every order of
     * its keys, at every depth, and different for any two bodies that differ
     * in a key, a value or a value's type (a whole float and its integer
     * are one number).
     */
    public function testAFingerprintIsTheBodysWhateverItsKeyOrder(): void
    {
        $leaves = [null, true, false, 0, 1, -1, 0.0, 1.0, -0.0, 0.1, '', '0', '1', '1.0', 'a', 'A', 'é', ' a', [], [1], ['1'], [1, 2], [2, 1], ['a' => 1]];
        $keys = ['a', 'b', 'A', '1', '01', '10', '9', ''];
        $bodies = [];
        foreach ($keys as $k1) {
            foreach ($leaves as $v1) {
                $bodies[] = [$k1 => $v1];
                foreach (['b', '10'] as $k2) {
                    if ($k2 !== $k1) {
                        foreach ([1, 'a', ['a' => 1, 'b' => [2, 3]]] as $v2) {
                            $bodies[] = [$k1 => $v1, $k2 => $v2];
                        }
                    }
                }
            }
        }
        $seen = [];
        foreach ($bodies as $body) {
            $fingerprint = ServerStateStore::idempotencyFingerprint('create:x', $body);
            self::assertSame($fingerprint, ServerStateStore::idempotencyFingerprint('create:x', array_reverse($body, true)), 'key order');
            self::assertNotSame($fingerprint, ServerStateStore::idempotencyFingerprint('create:y', $body), 'the operation is part of it');
            // The body as PHP holds it, keys in one order: serialize() tells every type apart.
            // A whole float is its integer (JSON's 1.0 and 1 are one number); -0.0 stays itself.
            $ordered = $body;
            array_walk_recursive($ordered, static function (mixed &$v): void {
                if (is_float($v) && floor($v) === $v && !($v === 0.0 && fdiv(1.0, $v) < 0)) {
                    $v = (int) $v;
                }
            });
            ksort($ordered, SORT_STRING);
            $identity = serialize($ordered);
            if (isset($seen[$fingerprint])) {
                self::assertSame($seen[$fingerprint], $identity, 'two different bodies share a fingerprint');
            }
            $seen[$fingerprint] = $identity;
        }
        self::assertCount(count(array_unique($seen)), $seen);
        self::assertGreaterThan(600, count($seen));
    }

    /**
     * PageRows on every list of up to 12 rows and every page size up to 13:
     * the pages of a walk, joined, are the list, and `truncated` is true on
     * exactly the pages a row follows.
     */
    public function testAWalkByPagesIsTheListForEveryLengthAndPageSize(): void
    {
        $walks = 0;
        for ($n = 0; $n <= 12; $n++) {
            $rows = $n === 0 ? [] : range(1, $n);
            for ($limit = 1; $limit <= 13; $limit++) {
                $seen = [];
                for ($offset = 0, $pages = 0; ; $offset += $limit, $pages++) {
                    [$page, $truncated] = PageRows::cut(array_slice($rows, $offset, PageRows::fetchLimit($limit)), $limit);
                    $seen = [...$seen, ...$page];
                    self::assertSame(count($seen) < $n, $truncated, "$n rows, pages of $limit, page $pages");
                    if (!$truncated) {
                        break;
                    }
                    self::assertCount($limit, $page, 'a page a row follows is full');
                }
                self::assertSame($rows, $seen);
                self::assertSame(max(1, (int) ceil($n / $limit)), $pages + 1, 'no empty last page');
                $walks++;
            }
        }
        self::assertSame(13 * 13, $walks);
    }
}
