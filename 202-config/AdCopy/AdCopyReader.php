<?php

declare(strict_types=1);

namespace Prosper202\AdCopy;

/**
 * Reads pasted ad copy into ads: labelled lines (H:, D:, Path:, Primary:,
 * Link description:, Intro:, Ad text:, with [pin N] and a line such as ---
 * or "Ad 2" starting the next ad), or a table exported from Google Ads
 * Editor, Microsoft Advertising bulk, Meta, TikTok or LinkedIn, as it comes.
 *
 * An ad is {label, url, assets: list<{role, index, text, pin, guessed}>}.
 * Text is kept as written, spaces included, so the checks can see them.
 *
 * @phpstan-type Read array{ads: list<array<string, mixed>>, format: 'lines'|'table', skipped: list<string>,
 *     offered: int, not_checked: int}
 */
final class AdCopyReader
{
    public const array ROLES = ['headline', 'description', 'path', 'primary_text', 'link_description', 'intro_text', 'ad_text'];

    /** @var list<array{0: string, 1: string}> label patterns, tried in order */
    private const array PREFIX = [
        ['/^(?:h|headline|hl|title)\s*([0-9]{1,2})?\s*[:=]\s*/iu', 'headline'],
        ['/^(?:d|desc|description)\s*([0-9])?\s*[:=]\s*/iu', 'description'],
        ['/^(?:p|path)\s*([12])?\s*[:=]\s*/iu', 'path'],
        ['/^(?:primary(?:\s*text)?|body)\s*[:=]\s*/iu', 'primary_text'],
        ['/^(?:link\s*description|meta\s*description)\s*[:=]\s*/iu', 'link_description'],
        ['/^(?:intro(?:ductory)?(?:\s*text)?|linkedin)\s*[:=]\s*/iu', 'intro_text'],
        ['/^(?:ad\s*text|caption|tiktok)\s*[:=]\s*/iu', 'ad_text'],
    ];
    private const string PIN = '/\s*[\[(]\s*pin(?:ned)?(?:\s*to)?\s*(?:position\s*)?(?:h|d|headline|description)?\s*([0-9])\s*[\])]\s*/iu';
    private const string SEPARATOR = '/^(?:-{3,}|={3,})$|^#*\s*ad(?:\s*group)?(?:\s*[0-9]+)?\s*[:\-–]\s*.{0,50}$|^#*\s*ad\s*[0-9]+$/iuD';

    /**
     * Ads past AdCopyBudget's limits are counted, not held: `offered` is
     * every ad read, `not_checked` those past MAX_ADS or MAX_LINES, and an
     * ad of too many lines is named in `skipped` with no lines kept.
     *
     * @param 'auto'|'headline'|'description'|'primary_text' $unlabeledAs
     * @return Read
     */
    public static function read(string $text, string $unlabeledAs = 'auto'): array
    {
        if (preg_match('/[\t,;]/', $text) === 1 && count(self::nonBlankLines($text, 2)) > 1) {
            $table = self::readTable($text);
            if ($table !== null) {
                return $table;
            }
        }

        return self::readLines($text, $unlabeledAs);
    }

    /**
     * @param 'auto'|'headline'|'description'|'primary_text' $unlabeledAs
     * @return Read
     */
    public static function readLines(string $text, string $unlabeledAs = 'auto'): array
    {
        $budget = new AdCopyBudget();
        $out = [];
        $skipped = [];
        $ad = null;
        $count = 0;
        $finish = static function (?array $ad, int $count) use ($budget, &$out, &$skipped): void {
            if ($ad === null || $count === 0) {
                return;
            }
            $took = $budget->admit($count);
            if ($took === 'too_long') {
                $skipped[] = AdCopyBudget::tooLong($ad['label'], $count);
            }
            if ($took !== 'check') {
                return;
            }
            $seen = [];
            foreach ($ad['assets'] as $i => $asset) {
                $seen[$asset['role']] = ($seen[$asset['role']] ?? 0) + 1;
                if ($asset['index'] === null) {
                    $ad['assets'][$i]['index'] = $seen[$asset['role']];
                }
            }
            $out[] = $ad;
        };
        $made = 0;
        foreach (AdCopyText::eachLine($text) as $raw) {
            $line = AdCopyText::replace('/\r+$/D', '', $raw);
            $trimmed = AdCopyText::trim($line);
            if ($trimmed === '') {
                continue;
            }
            $prefix = null;
            $prefixMatch = [];
            foreach (self::PREFIX as [$pattern, $role]) {
                if (preg_match($pattern, $trimmed, $prefixMatch) === 1) {
                    $prefix = $role;
                    break;
                }
            }
            if ($prefix === null && preg_match(self::SEPARATOR, $trimmed) === 1) {
                $finish($ad, $count);
                $label = AdCopyText::replace('/^[-=#\s]+|[-=\s:]+$/uD', '', $trimmed);
                $made++;
                $ad = ['label' => $label !== '' ? $label : 'Ad ' . $made, 'url' => '', 'assets' => []];
                $count = 0;
                continue;
            }
            if ($ad === null) {
                $made++;
                $ad = ['label' => 'Your ad', 'url' => '', 'assets' => []];
            }

            $index = null;
            $assetText = $line;
            if ($prefix !== null) {
                $index = isset($prefixMatch[1]) && $prefixMatch[1] !== '' ? (int) $prefixMatch[1] : null;
                preg_match('/\s*$/uD', $line, $trail);
                $assetText = substr($trimmed, strlen($prefixMatch[0])) . ($trail[0] ?? '');
            }
            $pin = null;
            if (preg_match(self::PIN, $assetText, $pm) === 1) {
                $pin = (int) $pm[1];
                $assetText = AdCopyText::replace(self::PIN, ' ', $assetText, 1);
                $assetText = AdCopyText::replace('/^ (?=\S)| (?= *$)/uD', '', $assetText);
            }
            if (AdCopyText::trim($assetText) === '') {
                continue;
            }
            $count++;
            if ($count > AdCopyCheck::MAX_LINES_PER_AD || $budget->full()) {
                // Counted only: this ad will not be checked.
                $ad['assets'] = [];
                continue;
            }
            $role = $prefix;
            if ($role === null) {
                $role = $unlabeledAs !== 'auto'
                    ? $unlabeledAs
                    : (AdCopyText::count(AdCopyText::resolveDynamic(AdCopyText::trim($assetText))['text'], 'plain') <= 30 ? 'headline' : 'description');
            }
            $ad['assets'][] = ['role' => $role, 'index' => $index, 'text' => $assetText, 'pin' => $pin, 'guessed' => $prefix === null];
        }
        $finish($ad, $count);

        return ['ads' => $out, 'format' => 'lines', 'skipped' => $skipped,
            'offered' => $budget->offered(), 'not_checked' => $budget->notChecked()];
    }

    /**
     * @return Read|null
     *         null when no row of the first lines names an ad text column, or no row under it holds ad text
     */
    public static function readTable(string $text): ?array
    {
        $head = implode("\n", self::nonBlankLines($text, 20));
        $best = null;
        $bestCount = 0;
        foreach (["\t", ',', ';'] as $delimiter) {
            $r = 0;
            foreach (self::rows($head, $delimiter) as $row) {
                if ($r++ >= 15) {
                    break;
                }
                $assets = self::assetColumnCount($row);
                if ($assets > $bestCount && count($row) >= 2) {
                    $bestCount = $assets;
                    $best = $delimiter;
                }
            }
        }
        if ($best === null) {
            return null;
        }

        $budget = new AdCopyBudget();
        $kinds = null;
        $headerAt = 0;
        $ads = [];
        $skipped = [];
        $r = -1;
        foreach (self::rows($text, $best) as $row) {
            if (array_filter($row, static fn (string $c): bool => $c !== '') === []) {
                continue;
            }
            $r++;
            if ($kinds === null) {
                if (self::assetColumnCount($row) === $bestCount) {
                    // One kind per distinct heading, shared, so a header of many columns stays small.
                    $byHeading = [];
                    $kinds = array_map(static function (string $h) use (&$byHeading): ?array {
                        if (!array_key_exists($h, $byHeading)) {
                            $byHeading[$h] = self::columnKind($h);
                        }

                        return $byHeading[$h];
                    }, $row);
                    unset($byHeading);
                    $headerAt = $r;
                }
                continue;
            }
            if (array_filter($row, static fn (string $c): bool => $c !== '' && $c !== '--') === []) {
                continue;
            }
            if (preg_match('/^(total|totals|grand total)\b/iu', $row[0] ?? '') === 1 || preg_match('/^total:/iu', implode(' ', $row)) === 1) {
                $skipped[] = 'totals row';
                continue;
            }
            $ad = ['label' => '', 'url' => '', 'assets' => []];
            $count = 0;
            $hold = !$budget->full();
            $add = static function (?array $asset, int $lines = 1) use (&$ad, &$count, &$hold): void {
                $count += $lines;
                if ($count > AdCopyCheck::MAX_LINES_PER_AD) {
                    $hold = false;
                    $ad['assets'] = [];
                }
                if ($hold && $asset !== null) {
                    $ad['assets'][] = $asset;
                }
            };
            $pins = [];
            $campaign = $group = $name = '';
            foreach ($kinds as $c => $kind) {
                if ($kind === null) {
                    continue;
                }
                $v = AdCopyText::trim($row[$c] ?? '');
                match ($kind['kind']) {
                    'pin' => $pins[$kind['role'] . $kind['index']] = self::readPin($v),
                    'campaign' => $campaign = $v,
                    'group' => $group = $v,
                    'adname' => $name = $v,
                    'url' => $ad['url'] = self::firstUrl($v),
                    default => null,
                };
            }
            foreach ($kinds as $c => $kind) {
                if ($kind === null || $kind['kind'] !== 'asset') {
                    continue;
                }
                $v = AdCopyText::trim($row[$c] ?? '');
                if ($v === '' || $v === '--') {
                    continue;
                }
                if (preg_match('/^\[\s*[{"]/u', $v) === 1) {
                    $list = self::readJsonList($v, AdCopyCheck::MAX_LINES_PER_AD + 1);
                    if ($list !== null) {
                        foreach ($list['items'] as $j => $item) {
                            $add(['role' => $kind['role'], 'index' => $j + 1, 'text' => $item['text'], 'pin' => $item['pin'], 'guessed' => false]);
                        }
                        $add(null, $list['count'] - count($list['items']));
                        continue;
                    }
                }
                $add([
                    'role' => $kind['role'],
                    'index' => $kind['index'] > 0 ? $kind['index'] : 1,
                    'text' => $v,
                    'pin' => $pins[$kind['role'] . $kind['index']] ?? null,
                    'guessed' => false,
                ]);
            }
            if ($count === 0) {
                $skipped[] = 'row with no ad text';
                continue;
            }
            $place = implode(', ', array_filter([$campaign, $group], static fn (string $s): bool => $s !== ''));
            $ad['label'] = $name !== '' ? $name : ($place !== '' ? $place : 'Row ' . ($r - $headerAt));
            $took = $budget->admit($count);
            if ($took === 'check') {
                $ads[] = $ad;
            } elseif ($took === 'too_long') {
                $skipped[] = AdCopyBudget::tooLong($ad['label'], $count);
            }
        }
        if ($budget->offered() === 0) {
            return null;
        }

        return ['ads' => $ads, 'format' => 'table', 'skipped' => $skipped,
            'offered' => $budget->offered(), 'not_checked' => $budget->notChecked()];
    }

    /**
     * Up to $limit non-blank lines from the top of $text.
     *
     * @return list<string>
     */
    private static function nonBlankLines(string $text, int $limit): array
    {
        $out = [];
        foreach (AdCopyText::eachLine($text) as $line) {
            if (AdCopyText::trim($line) === '') {
                continue;
            }
            $out[] = $line;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Comma, tab or semicolon separated values, quotes as spreadsheets write
     * them, a row at a time and each cell trimmed. Every delimiter is one
     * ASCII byte, which no byte of a multi-byte UTF-8 character can be, so
     * reading bytes is reading characters here.
     *
     * A quote opens a cell only while the cell so far is blank. Each byte
     * is read for that once: what was read is remembered, not trimmed again
     * at every quote, so a cell of many quotes costs its length.
     *
     * @return \Generator<int, list<string>>
     */
    private static function rows(string $text, string $delimiter): \Generator
    {
        $row = [];
        $cell = '';
        $blank = true;
        $read = 0;
        $quoted = false;
        $n = strlen($text);
        for ($i = 0; $i < $n;) {
            $c = $text[$i];
            if ($quoted) {
                if ($c === '"') {
                    if ($i + 1 < $n && $text[$i + 1] === '"') {
                        $cell .= '"';
                        $i += 2;
                        continue;
                    }
                    $quoted = false;
                    $i++;
                    continue;
                }
                $cell .= $c;
                $i++;
                continue;
            }
            if ($c === '"') {
                if ($blank) {
                    // Only what came after the last quote is new; it ends before this ASCII byte, on a character.
                    $blank = AdCopyText::trim(substr($cell, $read)) === '';
                    $read = strlen($cell);
                }
                if ($blank) {
                    $quoted = true;
                    $cell = '';
                    $read = 0;
                    $i++;
                    continue;
                }
            }
            if ($c === $delimiter) {
                $row[] = AdCopyText::trim($cell);
                $cell = '';
                $blank = true;
                $read = 0;
                $i++;
                continue;
            }
            if ($c === "\r") {
                $i++;
                continue;
            }
            if ($c === "\n") {
                $row[] = AdCopyText::trim($cell);
                yield $row;
                $row = [];
                $cell = '';
                $blank = true;
                $read = 0;
                $i++;
                continue;
            }
            $cell .= $c;
            $i++;
        }
        if ($cell !== '' || $row !== []) {
            $row[] = AdCopyText::trim($cell);
            yield $row;
        }
    }

    /**
     * @param list<string> $row
     */
    private static function assetColumnCount(array $row): int
    {
        $n = 0;
        foreach ($row as $cell) {
            $kind = self::columnKind($cell);
            if ($kind !== null && $kind['kind'] === 'asset') {
                $n++;
            }
        }

        return $n;
    }

    /**
     * @return array{kind: string, role: string, index: int}|null
     */
    private static function columnKind(string $header): ?array
    {
        $h = AdCopyText::trim(AdCopyText::replace('/\s+/u', ' ', AdCopyText::replace('/[ _]/u', ' ', AdCopyText::lower($header))));
        $m = [];
        $kind = static fn (string $kind, string $role = '', int $index = 0): array => ['kind' => $kind, 'role' => $role, 'index' => $index];
        if (preg_match('/^(?:headline|title)\s*([0-9]{1,2})\s*(?:position|pin|pinned|pinning)/u', $h, $m) === 1) {
            return $kind('pin', 'headline', (int) $m[1]);
        }
        if (preg_match('/^description\s*(?:line\s*)?([0-9])\s*(?:position|pin|pinned|pinning)/u', $h, $m) === 1) {
            return $kind('pin', 'description', (int) $m[1]);
        }
        if (preg_match('/^headline\s*([0-9]{1,2})$/uD', $h, $m) === 1) {
            return $kind('asset', 'headline', (int) $m[1]);
        }
        if (preg_match('/^description\s*(?:line\s*)?([0-9])$/uD', $h, $m) === 1) {
            return $kind('asset', 'description', (int) $m[1]);
        }
        if (preg_match('/^(?:display url )?path\s*([12])$/uD', $h, $m) === 1) {
            return $kind('asset', 'path', (int) $m[1]);
        }
        $named = [
            '/^headlines?$/uD' => ['asset', 'headline'],
            '/^descriptions?$/uD' => ['asset', 'description'],
            '/^(title|ad headline)$/uD' => ['asset', 'headline'],
            '/^(body|primary text|message|ad body)$/uD' => ['asset', 'primary_text'],
            '/^(link description|news feed link description)$/uD' => ['asset', 'link_description'],
            '/^(introductory text|intro text|introduction text|commentary)$/uD' => ['asset', 'intro_text'],
            '/^(ad text|text|caption)$/uD' => ['asset', 'ad_text'],
            '/^(campaign|campaign name)$/uD' => ['campaign', ''],
            '/^(ad group|ad group name|ad set|ad set name|adgroup)$/uD' => ['group', ''],
            '/^(ad name)$/uD' => ['adname', ''],
            '/^(final url|final urls|website url|destination url|landing page url|url)$/uD' => ['url', ''],
        ];
        foreach ($named as $pattern => [$k, $role]) {
            if (preg_match($pattern, $h) === 1) {
                return $kind($k, $role);
            }
        }

        return null;
    }

    private static function readPin(string $value): ?int
    {
        $s = AdCopyText::trim($value);
        if ($s === '' || $s === '--' || preg_match('/^(none|unpinned|-|0)$/iuD', $s) === 1) {
            return null;
        }
        if (preg_match('/([0-9])/', $s, $m) !== 1) {
            return null;
        }
        $pin = (int) $m[1];

        return $pin >= 1 ? $pin : null;
    }

    private static function firstUrl(string $value): string
    {
        $v = AdCopyText::replace('/^"|"$/uD', '', AdCopyText::replace('/^\[|\]$/uD', '', $value));
        $parts = preg_split('/[;\s]/u', $v);
        if ($parts === false) {
            throw new \InvalidArgumentException('Ad text could not be read: ' . preg_last_error_msg());
        }

        return $parts[0];
    }

    /**
     * Microsoft Advertising bulk files put an ad's headlines in one cell as
     * JSON: [{"text": "..", "pinnedField": "Headline1"}].
     *
     * @return array{items: list<array{text: string, pin: ?int}>, count: int}|null the first $keep
     *         items with text and how many there are; null when the cell is not a JSON list
     */
    private static function readJsonList(string $cell, int $keep): ?array
    {
        try {
            $list = json_decode($cell, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($list)) {
            return null;
        }
        $out = [];
        $count = 0;
        foreach ($list as $item) {
            if ($item instanceof \stdClass) {
                $text = $item->text ?? $item->Text ?? '';
                $pinned = $item->pinnedField ?? $item->PinnedField ?? '';
                $entry = ['text' => self::scalarText($text), 'pin' => self::readPin(self::scalarText($pinned))];
            } else {
                $entry = ['text' => self::scalarText($item), 'pin' => null];
            }
            if (AdCopyText::trim($entry['text']) !== '') {
                $count++;
                if ($count <= $keep) {
                    $out[] = $entry;
                }
            }
        }

        return ['items' => $out, 'count' => $count];
    }

    private static function scalarText(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            default => '',
        };
    }
}
