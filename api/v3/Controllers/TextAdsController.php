<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Controller;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Prosper202\AdCopy\AdCopyCheck;

class TextAdsController extends Controller
{
    protected function tableName(): string { return '202_text_ads'; }
    protected function primaryKey(): string { return 'text_ad_id'; }

    #[\Override]
    protected function libraryResource(): ?string
    {
        return 'text-ads';
    }

    #[\Override]
    protected function listSearchColumns(): array
    {
        return ['text_ad_name'];
    }

    #[\Override]
    protected function listSortFields(): array
    {
        return [
            'text_ad_id' => 'text_ad_id',
            'text_ad_name' => 'text_ad_name',
            'aff_campaign_id' => 'aff_campaign_id',
            'landing_page_id' => 'landing_page_id',
        ];
    }

    protected function deletedColumn(): ?string { return 'text_ad_deleted'; }

    protected function fields(): array
    {
        return [
            'text_ad_name'        => ['type' => 's', 'required' => true, 'max_length' => 100],
            'text_ad_headline'    => ['type' => 's', 'required' => true, 'max_length' => 100],
            'text_ad_description' => ['type' => 's', 'required' => true, 'max_length' => 100],
            'text_ad_display_url' => ['type' => 's', 'required' => true, 'max_length' => 100],
            'aff_campaign_id'     => ['type' => 'i', 'default' => 0, 'range' => self::MEDIUMINT_UNSIGNED],
            'landing_page_id'     => ['type' => 'i', 'default' => 0, 'range' => self::MEDIUMINT_UNSIGNED],
            'text_ad_type'        => ['type' => 'i', 'default' => 0, 'range' => self::TINYINT],
        ];
    }

    /**
     * A campaign's ad (text_ad_type 0) names its campaign and an advanced
     * landing page's ad (type 1) an advanced page, as Setup › Text Ads
     * requires: Get Links offers an ad only through the record it names, so
     * one naming none, or a simple page, was stored with a 201 and never
     * offered. An ad stored before this was checked is not refused for being
     * re-sent as it is.
     */
    #[\Override]
    protected function assertLinksOwned(array $clean, ?array $current = null): void
    {
        parent::assertLinksOwned($clean, $current);

        $type = (int) (array_key_exists('text_ad_type', $clean) ? $clean['text_ad_type'] : ($current['text_ad_type'] ?? 0));
        if ($type === 0 || $type === 1) {
            $field = $type === 1 ? 'landing_page_id' : 'aff_campaign_id';
            $link = (int) (array_key_exists($field, $clean) ? $clean[$field] : ($current[$field] ?? 0));
            $heldAsIs = $current !== null && (int) ($current['text_ad_type'] ?? 0) === $type && (int) ($current[$field] ?? 0) === 0;
            if ($link === 0 && !$heldAsIs) {
                throw new ValidationException('Validation failed', [
                    $field => $type === 1
                        ? "an advanced landing page's text ad (text_ad_type 1) names the advanced landing page whose links offer it: give landing_page_id, a page with landing_page_type 1 (GET /landing-pages lists them). A campaign's ad is text_ad_type 0 with aff_campaign_id"
                        : "a campaign's text ad (text_ad_type 0, the default) names the campaign whose links offer it: give aff_campaign_id (GET /campaigns lists them). An advanced landing page's ad is text_ad_type 1 with landing_page_id",
                ]);
            }
        }

        $page = (int) (array_key_exists('landing_page_id', $clean) ? $clean['landing_page_id'] : ($current['landing_page_id'] ?? 0));
        if ($type !== 1 || $page === 0) {
            return;
        }
        if ($current !== null && (int) ($current['text_ad_type'] ?? 0) === 1 && (int) ($current['landing_page_id'] ?? 0) === $page) {
            return;
        }

        $stmt = $this->prepare('SELECT landing_page_type FROM 202_landing_pages WHERE landing_page_id = ? AND user_id = ? AND COALESCE(landing_page_deleted, 0) = 0 LIMIT 1');
        $this->bind($stmt, 'ii', $page, $this->userId);
        $this->execute($stmt, 'Landing page lookup failed');
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new DatabaseException('Landing page lookup failed');
        }
        $row = $result->fetch_row();
        $stmt->close();

        if ($row === null) {
            throw new ValidationException('Validation failed', [
                'landing_page_id' => "landing page $page is not one of yours, or it was removed (GET /landing-pages lists them)",
            ]);
        }
        if ((int) $row[0] !== 1) {
            throw new ValidationException('Validation failed', [
                'landing_page_id' => "landing page $page is a simple landing page: an ad with text_ad_type 1 is offered on an advanced landing page's links, so it names a page with landing_page_type 1 (GET /landing-pages lists them). A campaign's ad is text_ad_type 0 with aff_campaign_id",
            ]);
        }
    }

    /**
     * Setup › Check Ad Copy: pasted copy, or the account's saved text ads,
     * checked against each platform's limits and its style and policy rules
     * (AdCopyCheck). Stores nothing, so a read-scoped key may ask.
     *
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function checkCopy(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['copy', 'text_ad_ids', 'all_text_ads', 'platforms', 'keywords', 'unlabeled_as'], 'an ad copy check');
        PayloadKeys::refuse(
            PayloadKeys::valueListErrors($payload, 'platforms', implode(', ', array_keys(AdCopyCheck::PLATFORMS)), AdCopyCheck::platformError(...))
            + PayloadKeys::valueListErrors($payload, 'keywords', 'keywords', AdCopyCheck::keywordError(...))
        );

        $errors = [];
        $sources = [];
        if (array_key_exists('copy', $payload)) {
            $sources[] = 'copy';
            if (!is_string($payload['copy'])) {
                $errors['copy'] = 'must be text: headlines and descriptions, one per line, or an ad export';
            } elseif (strlen($payload['copy']) > AdCopyCheck::MAX_COPY_BYTES) {
                $errors['copy'] = 'at most ' . AdCopyCheck::MAX_COPY_BYTES . ' bytes, ' . strlen($payload['copy']) . ' given';
            }
        }
        if (array_key_exists('text_ad_ids', $payload)) {
            $sources[] = 'text_ad_ids';
            $ids = $payload['text_ad_ids'];
            if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > AdCopyCheck::MAX_ADS) {
                $errors['text_ad_ids'] = 'must be a list of 1 to ' . AdCopyCheck::MAX_ADS . ' text ad ids';
            } else {
                $errors += PayloadKeys::valueListErrors($payload, 'text_ad_ids', 'text ad ids', static fn (mixed $id): ?string => is_int($id) && $id >= 1 && $id <= self::MEDIUMINT_UNSIGNED[1]
                    ? null
                    : 'must be a text ad id, a whole number from 1 to ' . self::MEDIUMINT_UNSIGNED[1] . ' (GET /text-ads lists them)');
            }
        }
        if (array_key_exists('all_text_ads', $payload)) {
            if ($payload['all_text_ads'] === true) {
                $sources[] = 'all_text_ads';
            } elseif ($payload['all_text_ads'] !== false) {
                $errors['all_text_ads'] = 'must be true or false';
            }
        }
        if (count($sources) !== 1 && !isset($errors['all_text_ads'])) {
            $errors[$sources === [] ? 'copy' : $sources[1]] = $sources === []
                ? 'give the copy to check, text_ad_ids, or all_text_ads: true'
                : 'give one of copy, text_ad_ids or all_text_ads, not ' . implode(' and ', $sources);
        }
        // A key sent as null is malformed, not absent (CLAUDE.md #4).
        $platforms = array_key_exists('platforms', $payload) ? $payload['platforms'] : [];
        $keywords = array_key_exists('keywords', $payload) ? $payload['keywords'] : [];
        $unlabeledAs = array_key_exists('unlabeled_as', $payload) ? $payload['unlabeled_as'] : 'auto';
        if (!is_array($platforms)) {
            $errors['platforms'] = 'must be a list of ' . implode(', ', array_keys(AdCopyCheck::PLATFORMS));
            $platforms = [];
        }
        if (!is_array($keywords)) {
            $errors['keywords'] = 'must be a list of at most ' . AdCopyCheck::MAX_KEYWORDS . ' keywords';
            $keywords = [];
        }
        if (!is_string($unlabeledAs)) {
            $errors['unlabeled_as'] = 'must be one of ' . implode(', ', AdCopyCheck::UNLABELED_AS);
            $unlabeledAs = 'auto';
        }
        if (array_key_exists('unlabeled_as', $payload) && !array_key_exists('copy', $payload)) {
            $errors['unlabeled_as'] = 'applies to pasted copy only: saved text ads have a headline and a description';
        }
        $errors += AdCopyCheck::inputErrors($platforms, $keywords, $unlabeledAs);
        PayloadKeys::refuse($errors);

        /** @var list<string> $platforms */
        /** @var list<string> $keywords */
        if ($sources === ['copy']) {
            try {
                return ['data' => AdCopyCheck::checkCopy($payload['copy'], $platforms, $keywords, $unlabeledAs)];
            } catch (\InvalidArgumentException $e) {
                throw new ValidationException('Invalid copy', ['copy' => $e->getMessage()]);
            }
        }

        [$rows, $notRead] = $sources === ['text_ad_ids'] ? $this->savedAds($payload['text_ad_ids']) : $this->allSavedAds();

        return ['data' => AdCopyCheck::checkTextAds($rows, $platforms, $keywords, $notRead)];
    }

    /**
     * @param list<int> $ids
     * @return array{list<array{text_ad_id: int, text_ad_name: string, text_ad_headline: string, text_ad_description: string, text_ad_display_url: string}>, int}
     */
    private function savedAds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->readAds(
            "SELECT text_ad_id, text_ad_name, text_ad_headline, text_ad_description, text_ad_display_url FROM 202_text_ads WHERE user_id = ? AND COALESCE(text_ad_deleted, 0) = 0 AND text_ad_id IN ($marks) ORDER BY text_ad_id",
            'i' . str_repeat('i', count($ids)),
            [$this->userId, ...$ids]
        );
        $found = array_column($rows, 'text_ad_id');
        $missing = array_values(array_diff($ids, $found));
        if ($missing !== []) {
            throw new ValidationException('Unknown text ads', [
                'text_ad_ids' => 'text ad ' . implode(', ', $missing) . (count($missing) === 1 ? ' is' : ' are') . ' not one of yours, or was removed (GET /text-ads lists them)',
            ]);
        }

        return [$rows, 0];
    }

    /**
     * The first MAX_ADS of the account's text ads, and how many more there are.
     *
     * @return array{list<array{text_ad_id: int, text_ad_name: string, text_ad_headline: string, text_ad_description: string, text_ad_display_url: string}>, int}
     */
    private function allSavedAds(): array
    {
        $rows = $this->readAds(
            'SELECT text_ad_id, text_ad_name, text_ad_headline, text_ad_description, text_ad_display_url FROM 202_text_ads WHERE user_id = ? AND COALESCE(text_ad_deleted, 0) = 0 ORDER BY text_ad_id LIMIT ?',
            'ii',
            [$this->userId, AdCopyCheck::MAX_ADS]
        );
        $notRead = 0;
        if (count($rows) === AdCopyCheck::MAX_ADS) {
            $stmt = $this->prepare('SELECT COUNT(*) FROM 202_text_ads WHERE user_id = ? AND COALESCE(text_ad_deleted, 0) = 0');
            $this->bind($stmt, 'i', $this->userId);
            $this->execute($stmt, 'Text ad count failed');
            $row = $this->resultOf($stmt, 'Text ad count failed')->fetch_row();
            $stmt->close();
            if ($row === null) {
                throw new DatabaseException('Text ad count failed');
            }
            $notRead = max(0, (int) $row[0] - AdCopyCheck::MAX_ADS);
        }

        return [$rows, $notRead];
    }

    /**
     * @param list<int> $values
     * @return list<array{text_ad_id: int, text_ad_name: string, text_ad_headline: string, text_ad_description: string, text_ad_display_url: string}>
     */
    private function readAds(string $sql, string $types, array $values): array
    {
        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$values);
        $this->execute($stmt, 'Text ad lookup failed');
        $result = $this->resultOf($stmt, 'Text ad lookup failed');
        $rows = [];
        while (is_array($row = $result->fetch_assoc())) {
            $rows[] = [
                'text_ad_id' => (int) $row['text_ad_id'],
                'text_ad_name' => (string) $row['text_ad_name'],
                'text_ad_headline' => (string) $row['text_ad_headline'],
                'text_ad_description' => (string) $row['text_ad_description'],
                'text_ad_display_url' => (string) $row['text_ad_display_url'],
            ];
        }
        $stmt->close();

        return $rows;
    }

    #[\Override]
    protected function beforeCreate(array $payload): array
    {
        return [
            'text_ad_time' => ['type' => 'i', 'value' => time()],
        ];
    }
}
