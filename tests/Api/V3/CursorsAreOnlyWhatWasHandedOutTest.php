<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controller;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Tests\Support\Property;

/**
 * A page cursor is opaque, so the only cursors are the ones the API handed
 * out: decoding one gives back the position it was made for, and any other
 * text is a 422 naming `cursor` (documentation/invariants/api.md, API-08 and
 * API-09); so is one the change feed has outrun.
 *
 * Both decoders read the position as `(int) ($decoded[...] ?? 0)` clamped to
 * the start, so `e30` (the JSON `{}`), a negative or a non-numeric position
 * each answered page one, and a pager handed a damaged cursor started again
 * from the top. The change feed's also answered a malformed or expired
 * cursor with a 500, as though the server had failed.
 */
final class CursorsAreOnlyWhatWasHandedOutTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/p202-cursor-test-' . bin2hex(random_bytes(4));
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

    private static function controller(): Controller
    {
        return (new \ReflectionClass(StrictReaderFields::class))->newInstanceWithoutConstructor();
    }

    private static function encode(int $offset, int $expiresAt): string
    {
        return (new \ReflectionMethod(Controller::class, 'encodeOffsetCursor'))->invoke(self::controller(), $offset, $expiresAt);
    }

    private static function decode(string $cursor): int
    {
        return (new \ReflectionMethod(Controller::class, 'decodeOffsetCursor'))->invoke(self::controller(), $cursor);
    }

    private static function cursorOf(string $json): string
    {
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    public function testAnOffsetCursorDecodesToTheOffsetItWasMadeFor(): void
    {
        $later = time() + 3600;
        foreach ([0, 1, 49, 50, 500, 2 ** 31, 2 ** 53 + 1, 999999999999999999 + 500, PHP_INT_MAX] as $offset) {
            self::assertSame($offset, self::decode(self::encode($offset, $later)));
        }
        Property::forAll(
            'decodeOffsetCursor(encodeOffsetCursor(o, e)) = o for every offset o >= 0 and expiry e not yet passed',
            static fn (\Random\Randomizer $r): array => [$r->getInt(0, PHP_INT_MAX), time() + $r->getInt(60, 86400)],
            static function (array $case): void {
                self::assertSame($case[0], self::decode(self::encode($case[0], $case[1])));
            },
            500
        );
    }

    /** @return iterable<string, array{string}> */
    public static function notCursors(): iterable
    {
        $later = time() + 3600;
        yield 'the empty object' => ['{}'];
        yield 'the empty list' => ['[]'];
        yield 'a number' => ['7'];
        yield 'a string' => ['"7"'];
        yield 'null' => ['null'];
        yield 'not JSON' => ['offset=7'];
        yield 'no offset' => ['{"expires_at":' . $later . '}'];
        yield 'no expiry' => ['{"offset":50}'];
        yield 'a negative offset' => ['{"offset":-50,"expires_at":' . $later . '}'];
        yield 'an offset in text' => ['{"offset":"50","expires_at":' . $later . '}'];
        yield 'an offset with a tail' => ['{"offset":"50abc","expires_at":' . $later . '}'];
        yield 'a fractional offset' => ['{"offset":50.5,"expires_at":' . $later . '}'];
        yield 'an offset past the integers' => ['{"offset":1e30,"expires_at":' . $later . '}'];
        yield 'a null offset' => ['{"offset":null,"expires_at":' . $later . '}'];
        yield 'a list for an offset' => ['{"offset":[50],"expires_at":' . $later . '}'];
        yield 'an expiry in text' => ['{"offset":50,"expires_at":"' . $later . '"}'];
        yield 'an expiry of zero is no "never"' => ['{"offset":50,"expires_at":0}'];
        yield 'a key it never wrote' => ['{"offset":50,"expires_at":' . $later . ',"limit":5}'];
        yield 'the change feed\'s cursor' => ['{"next_seq":50,"expires_at":' . $later . '}'];
    }

    /** @dataProvider notCursors */
    public function testAnOffsetCursorNobodyHandedOutIsRefused(string $json): void
    {
        try {
            $offset = self::decode(self::cursorOf($json));
        } catch (ValidationException $e) {
            self::assertArrayHasKey('cursor', $e->getFieldErrors());

            return;
        }
        self::fail("the cursor $json was read as offset $offset");
    }

    public function testTextThatIsNotBase64IsRefused(): void
    {
        foreach (['0', 'abc', '!!!!', ' ', 'e30=', "e30\n", 'e3 0', '%7B%7D', 'Array'] as $text) {
            try {
                $read = self::decode($text);
            } catch (ValidationException $e) {
                self::assertArrayHasKey('cursor', $e->getFieldErrors());
                continue;
            }
            self::fail(var_export($text, true) . " was read as offset $read");
        }
    }

    public function testAnExpiredOffsetCursorSaysSo(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Cursor expired');
        self::decode(self::encode(50, time() - 1));
    }

    private function feedOf(int $changes): ServerStateStore
    {
        $store = new ServerStateStore($this->dir);
        for ($i = 1; $i <= $changes; $i++) {
            $store->recordChange('campaigns', 'update', ['aff_campaign_id' => $i], 1);
        }

        return $store;
    }

    /** @return list<int> */
    private static function seqs(array $page): array
    {
        return array_map(static fn (array $item): int => (int) $item['seq'], $page['data']);
    }

    /**
     * Every feed length up to 7 and every page size up to 8: the pages a
     * walk reads hold each change once, in order, and a cursor comes with a
     * page exactly when a change follows it.
     */
    public function testAWalkOfTheChangeFeedYieldsEveryChangeOnce(): void
    {
        $store = $this->feedOf(0);
        for ($n = 0; $n <= 7; $n++) {
            if ($n > 0) {
                $store->recordChange('campaigns', 'update', ['aff_campaign_id' => $n], 1);
            }
            for ($limit = 1; $limit <= 8; $limit++) {
                $seen = [];
                $cursor = null;
                for ($pages = 0; $pages <= $n; $pages++) {
                    $page = $store->listChanges('campaigns', $cursor, $limit, 3600);
                    $seen = [...$seen, ...self::seqs($page)];
                    $cursor = $page['cursor'];
                    self::assertSame(count($seen) < $n, $cursor !== null, "$n changes, pages of $limit: a cursor exactly when a change follows");
                    if ($cursor === null) {
                        break;
                    }
                }
                self::assertSame($n === 0 ? [] : range(1, $n), $seen, "$n changes, pages of $limit");
            }
        }
    }

    public function testAChangeWrittenBetweenTwoPagesIsOnALaterPageOnce(): void
    {
        $store = $this->feedOf(3);
        $first = $store->listChanges('campaigns', null, 2, 3600);
        $store->recordChange('campaigns', 'create', ['aff_campaign_id' => 4], 1);
        $second = $store->listChanges('campaigns', $first['cursor'], 2, 3600);
        self::assertSame([1, 2, 3, 4], [...self::seqs($first), ...self::seqs($second)]);
    }

    /**
     * A walk that resumes after the feed dropped changes it never read is
     * told so (API-09c): the feed keeps the last 5,000 changes, and a cursor
     * that resumes before the oldest kept one answered the changes after the
     * gap as though there were none. Now it is a 422 `changes_pruned`
     * naming `cursor`, and every page says which change is the oldest kept.
     * Held for every resume point from 1 to 12 and around the end.
     */
    public function testAWalkTheFeedOutranIsToldToReadTheListAgain(): void
    {
        $store = $this->feedOf(3);
        $first = $store->listChanges('campaigns', null, 2, 3600);
        self::assertSame(1, $first['oldest_seq']);

        // 5,001 more changes while the reader is away: 4,998 written into the
        // file in the shape recordChange() writes, three through the store.
        $file = $this->dir . '/changes/campaigns.json';
        $state = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $template = $state['items'][2];
        for ($seq = 4; $seq <= 5001; $seq++) {
            $state['items'][] = ['seq' => $seq, 'record' => ['aff_campaign_id' => $seq]] + $template;
        }
        $state['next_seq'] = 5002;
        file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR));
        foreach ([5002, 5003, 5004] as $id) {
            $store->recordChange('campaigns', 'update', ['aff_campaign_id' => $id], 1);
        }

        try {
            $store->listChanges('campaigns', $first['cursor'], 2, 3600);
            self::fail('a cursor resuming at change 3, after changes 3 and 4 were dropped, was answered');
        } catch (ValidationException $e) {
            self::assertSame(422, $e->getHttpStatus());
            self::assertSame(\Api\V3\ErrorCode::CHANGES_PRUNED, $e->errorCode());
            self::assertStringContainsString('changes 3 to 4 are gone', $e->getFieldErrors()['cursor']);
        }

        $later = time() + 3600;
        foreach ([...range(1, 12), 5003, 5004, 5005] as $resume) {
            $cursor = self::cursorOf('{"next_seq":' . $resume . ',"expires_at":' . $later . '}');
            try {
                $page = $store->listChanges('campaigns', $cursor, 2, 3600);
            } catch (ValidationException $e) {
                self::assertLessThan(5, $resume, "a cursor resuming at kept change $resume was refused");
                self::assertSame(\Api\V3\ErrorCode::CHANGES_PRUNED, $e->errorCode());
                continue;
            }
            self::assertGreaterThanOrEqual(5, $resume, "a cursor resuming at dropped change $resume was answered");
            self::assertSame(5, $page['oldest_seq']);
            self::assertSame(array_values(array_filter([$resume, $resume + 1], static fn (int $s): bool => $s <= 5004)), self::seqs($page));
        }
        self::assertSame(5, $store->listChanges('campaigns', null, 2, 3600)['oldest_seq']);
    }

    /** @dataProvider notChangeCursors */
    public function testAChangeFeedCursorNobodyHandedOutIsRefusedAsTheRequestsFault(string $cursor): void
    {
        $store = $this->feedOf(3);
        try {
            $page = $store->listChanges('campaigns', $cursor, 2, 3600);
        } catch (ValidationException $e) {
            self::assertSame(422, $e->getHttpStatus());
            self::assertArrayHasKey('cursor', $e->getFieldErrors());

            return;
        }
        self::fail('the cursor was read, and answered changes ' . implode(',', self::seqs($page)));
    }

    /** @return iterable<string, array{string}> */
    public static function notChangeCursors(): iterable
    {
        $later = time() + 3600;
        yield 'not base64' => ['!!!!'];
        yield 'not JSON' => [self::cursorOf('next_seq=2')];
        yield 'the empty object' => [self::cursorOf('{}')];
        yield 'no expiry' => [self::cursorOf('{"next_seq":2}')];
        yield 'a position in text' => [self::cursorOf('{"next_seq":"2","expires_at":' . $later . '}')];
        yield 'a position before the first' => [self::cursorOf('{"next_seq":0,"expires_at":' . $later . '}')];
        yield 'a list\'s cursor' => [self::cursorOf('{"offset":2,"expires_at":' . $later . '}')];
        yield 'expired' => [self::cursorOf('{"next_seq":2,"expires_at":' . (time() - 1) . '}')];
    }
}
