<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\TextAdsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMysqliConnection;

/**
 * POST /text-ads/check-copy's body: each malformed value is a 422 naming its
 * field before anything is read (CLAUDE.md #4), an unknown platform or a
 * sixth keyword included, rather than dropped from the check unseen.
 */
final class TextAdCopyCheckBodyTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function refused(): iterable
    {
        yield 'no source' => [[], ['copy']];
        yield 'all_text_ads false alone' => [['all_text_ads' => false], ['copy']];
        yield 'two sources' => [['copy' => 'H1: Shoes', 'all_text_ads' => true], ['all_text_ads']];
        yield 'unknown key' => [['copy' => 'H1: Shoes', 'text' => 'x'], ['text']];
        yield 'copy not text' => [['copy' => ['H1: Shoes']], ['copy']];
        yield 'copy too large' => [['copy' => str_repeat('a', 1_000_001)], ['copy']];
        yield 'copy invalid utf-8' => [['copy' => "H1: Sh\xC3oes"], ['copy']];
        yield 'copy blank' => [['copy' => "  \n "], ['copy']];
        yield 'ids not a list' => [['text_ad_ids' => 5], ['text_ad_ids']];
        yield 'ids empty' => [['text_ad_ids' => []], ['text_ad_ids']];
        yield 'id a string' => [['text_ad_ids' => [1, '2']], ['text_ad_ids.1']];
        yield 'id zero' => [['text_ad_ids' => [0]], ['text_ad_ids.0']];
        yield 'id past the column' => [['text_ad_ids' => [16777216]], ['text_ad_ids.0']];
        yield 'id fractional' => [['text_ad_ids' => [1.5]], ['text_ad_ids.0']];
        yield 'too many ids' => [['text_ad_ids' => range(1, 301)], ['text_ad_ids']];
        yield 'all_text_ads a string' => [['all_text_ads' => 'true'], ['all_text_ads']];
        yield 'unknown platform' => [['copy' => 'H1: Shoes', 'platforms' => ['google', 'bing']], ['platforms.1']];
        yield 'platforms not a list' => [['copy' => 'H1: Shoes', 'platforms' => 'google'], ['platforms']];
        yield 'six keywords' => [['copy' => 'H1: Shoes', 'keywords' => ['a', 'b', 'c', 'd', 'e', 'f']], ['keywords']];
        yield 'blank keyword' => [['copy' => 'H1: Shoes', 'keywords' => ['shoes', ' ']], ['keywords.1']];
        yield 'long keyword' => [['copy' => 'H1: Shoes', 'keywords' => [str_repeat('k', 81)]], ['keywords.0']];
        yield 'unknown unlabeled_as' => [['copy' => 'Shoes', 'unlabeled_as' => 'path'], ['unlabeled_as']];
        yield 'platforms null' => [['copy' => 'H1: Shoes', 'platforms' => null], ['platforms']];
        yield 'keywords null' => [['copy' => 'H1: Shoes', 'keywords' => null], ['keywords']];
        yield 'unlabeled_as null' => [['copy' => 'Shoes', 'unlabeled_as' => null], ['unlabeled_as']];
        yield 'unlabeled_as on saved ads' => [['all_text_ads' => true, 'unlabeled_as' => 'headline'], ['unlabeled_as']];
    }

    /**
     * @dataProvider refused
     * @param array<string, mixed> $payload
     * @param list<string> $fields
     */
    public function testRefusedNamingTheField(array $payload, array $fields): void
    {
        $conn = new FakeMysqliConnection();
        try {
            (new TextAdsController($conn, 7))->checkCopy($payload);
            self::fail('answered instead of refusing');
        } catch (ValidationException $e) {
            $named = array_keys($e->getFieldErrors());
            sort($named);
            self::assertSame($fields, $named, (string) json_encode($e->getFieldErrors()));
        }
        self::assertSame([], $conn->preparedSql, 'nothing was read');
    }

    public function testPastedCopyIsCheckedWithoutReadingTheDatabase(): void
    {
        $conn = new FakeMysqliConnection();
        $answer = (new TextAdsController($conn, 7))->checkCopy([
            'copy' => "H1: Running Shoes For Every Distance You Plan\nD: Free returns.",
            'platforms' => ['google'],
            'keywords' => ['running shoes'],
        ])['data'];

        self::assertSame([], $conn->preparedSql);
        self::assertSame(['google'], $answer['platforms']);
        self::assertSame(1, $answer['summary']['over_hard_limit']);
        $headline = $answer['ads'][0]['lines'][0];
        self::assertSame('fix', $headline['status']);
        self::assertSame('len', $headline['issues'][0]['code']);
        self::assertSame([['platform' => 'google', 'field' => 'headline', 'count' => 41, 'limit' => 30, 'hard' => true, 'over' => 11]], $headline['counts']);
        self::assertNull($answer['ads'][0]['text_ad_id']);
    }
}
