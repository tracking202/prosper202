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
     * @param 'auto'|'headline'|'description'|'primary_text' $unlabeledAs
     * @return array{ads: list<array<string, mixed>>, format: 'lines'|'table', skipped: list<string>}
     */
    public static function read(string $text, string $unlabeledAs = 'auto'): array
    {
        $nonBlank = array_values(array_filter(
            AdCopyText::lines($text),
            static fn (string $l): bool => AdCopyText::trim($l) !== ''
        ));
        if (preg_match('/[\t,;]/', $text) === 1 && count($nonBlank) > 1) {
            $table = self::readTable($text);
            if ($table !== null && $table['ads'] !== []) {
                return $table;
            }
        }

        return self::readLines($text, $unlabeledAs);
    }

    /**
     * @param 'auto'|'headline'|'description'|'primary_text' $unlabeledAs
     * @return array{ads: list<array<string, mixed>>, format: 'lines', skipped: list<string>}
     */
    public static function readLines(string $text, string $unlabeledAs = 'auto'): array
    {
        $ads = [];
        $current = -1;
        foreach (AdCopyText::lines($text) as $raw) {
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
                $label = AdCopyText::replace('/^[-=#\s]+|[-=\s:]+$/uD', '', $trimmed);
                $ads[] = ['label' => $label !== '' ? $label : 'Ad ' . (count($ads) + 1), 'url' => '', 'assets' => []];
                $current = count($ads) - 1;
                continue;
            }
            if ($current < 0) {
                $ads[] = ['label' => 'Your ad', 'url' => '', 'assets' => []];
                $current = 0;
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
            $role = $prefix;
            if ($role === null) {
                $role = $unlabeledAs !== 'auto'
                    ? $unlabeledAs
                    : (AdCopyText::count(AdCopyText::resolveDynamic(AdCopyText::trim($assetText))['text'], 'plain') <= 30 ? 'headline' : 'description');
            }
            $ads[$current]['assets'][] = ['role' => $role, 'index' => $index, 'text' => $assetText, 'pin' => $pin, 'guessed' => $prefix === null];
        }

        $out = [];
        foreach ($ads as $ad) {
            if ($ad['assets'] === []) {
                continue;
            }
            $seen = [];
            foreach ($ad['assets'] as $i => $asset) {
                $seen[$asset['role']] = ($seen[$asset['role']] ?? 0) + 1;
                if ($asset['index'] === null) {
                    $ad['assets'][$i]['index'] = $seen[$asset['role']];
                }
            }
            $out[] = $ad;
        }

        return ['ads' => $out, 'format' => 'lines', 'skipped' => []];
    }

    /**
     * @return array{ads: list<array<string, mixed>>, format: 'table', skipped: list<string>}|null
     *         null when no row of the first lines names an ad text column
     */
    public static function readTable(string $text): ?array
    {
        $lines = array_values(array_filter(
            AdCopyText::lines($text),
            static fn (string $l): bool => AdCopyText::trim($l) !== ''
        ));
        $head = implode("\n", array_slice($lines, 0, 20));
        $best = null;
        $bestCount = 0;
        foreach (["\t", ',', ';'] as $delimiter) {
            $rows = self::parseCsv($head, $delimiter);
            for ($r = 0, $n = min(count($rows), 15); $r < $n; $r++) {
                $assets = self::assetColumnCount($rows[$r]);
                if ($assets > $bestCount && count($rows[$r]) >= 2) {
                    $bestCount = $assets;
                    $best = $delimiter;
                }
            }
        }
        if ($best === null) {
            return null;
        }

        $all = array_values(array_filter(
            self::parseCsv($text, $best),
            static fn (array $row): bool => array_filter($row, static fn (string $c): bool => $c !== '') !== []
        ));
        $headerAt = null;
        foreach ($all as $r => $row) {
            if (self::assetColumnCount($row) === $bestCount) {
                $headerAt = $r;
                break;
            }
        }
        if ($headerAt === null) {
            return null;
        }
        $kinds = array_map(self::columnKind(...), $all[$headerAt]);
        $ads = [];
        $skipped = [];
        for ($r = $headerAt + 1, $n = count($all); $r < $n; $r++) {
            $row = $all[$r];
            if (array_filter($row, static fn (string $c): bool => $c !== '' && $c !== '--') === []) {
                continue;
            }
            if (preg_match('/^(total|totals|grand total)\b/iu', $row[0] ?? '') === 1 || preg_match('/^total:/iu', implode(' ', $row)) === 1) {
                $skipped[] = 'totals row';
                continue;
            }
            $ad = ['label' => '', 'url' => '', 'assets' => []];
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
                    $list = self::readJsonList($v);
                    if ($list !== null) {
                        foreach ($list as $j => $item) {
                            $ad['assets'][] = ['role' => $kind['role'], 'index' => $j + 1, 'text' => $item['text'], 'pin' => $item['pin'], 'guessed' => false];
                        }
                        continue;
                    }
                }
                $ad['assets'][] = [
                    'role' => $kind['role'],
                    'index' => $kind['index'] > 0 ? $kind['index'] : 1,
                    'text' => $v,
                    'pin' => $pins[$kind['role'] . $kind['index']] ?? null,
                    'guessed' => false,
                ];
            }
            if ($ad['assets'] === []) {
                $skipped[] = 'row with no ad text';
                continue;
            }
            $place = implode(', ', array_filter([$campaign, $group], static fn (string $s): bool => $s !== ''));
            $ad['label'] = $name !== '' ? $name : ($place !== '' ? $place : 'Row ' . ($r - $headerAt));
            $ads[] = $ad;
        }

        return ['ads' => $ads, 'format' => 'table', 'skipped' => $skipped];
    }

    /**
     * Comma, tab or semicolon separated values, quotes as spreadsheets write
     * them. Every delimiter is one ASCII byte, which no byte of a multi-byte
     * UTF-8 character can be, so reading bytes is reading characters here.
     *
     * @return list<list<string>>
     */
    public static function parseCsv(string $text, string $delimiter): array
    {
        $rows = [];
        $row = [];
        $cell = '';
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
            if ($c === '"' && AdCopyText::trim($cell) === '') {
                $quoted = true;
                $cell = '';
                $i++;
                continue;
            }
            if ($c === $delimiter) {
                $row[] = $cell;
                $cell = '';
                $i++;
                continue;
            }
            if ($c === "\r") {
                $i++;
                continue;
            }
            if ($c === "\n") {
                $row[] = $cell;
                $rows[] = $row;
                $row = [];
                $cell = '';
                $i++;
                continue;
            }
            $cell .= $c;
            $i++;
        }
        if ($cell !== '' || $row !== []) {
            $row[] = $cell;
            $rows[] = $row;
        }

        return array_map(static fn (array $r): array => array_map(AdCopyText::trim(...), $r), $rows);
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
     * @return list<array{text: string, pin: ?int}>|null null when the cell is not a JSON list
     */
    private static function readJsonList(string $cell): ?array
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
        foreach ($list as $item) {
            if ($item instanceof \stdClass) {
                $text = $item->text ?? $item->Text ?? '';
                $pinned = $item->pinnedField ?? $item->PinnedField ?? '';
                $entry = ['text' => self::scalarText($text), 'pin' => self::readPin(self::scalarText($pinned))];
            } else {
                $entry = ['text' => self::scalarText($item), 'pin' => null];
            }
            if (AdCopyText::trim($entry['text']) !== '') {
                $out[] = $entry;
            }
        }

        return $out;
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
