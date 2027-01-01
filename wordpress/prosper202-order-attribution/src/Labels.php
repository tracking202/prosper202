<?php

namespace Prosper202\OrderAttribution;

use Prosper202\OrderAttribution\Report\Csv;
use Prosper202\OrderAttribution\Report\Query;

defined('ABSPATH') || exit;

/** Readable names for the numbers ad platforms put in links. */
final class Labels
{
    const KINDS = array('campaign', 'adgroup', 'ad');
    const PLATFORMS = array('google', 'microsoft', 'meta', 'tiktok', 'pinterest', 'x', 'linkedin', 'snapchat', 'reddit', 'other');
    const ID_MAX = 64;
    const NAME_MAX = 190;
    const FILE_LINES_MAX = 20000;

    /** @return string '' when it has no name */
    public static function name(string $platform, string $kind, string $id): string
    {
        return self::names($platform, $kind, array($id))[$id] ?? '';
    }

    /**
     * @param string[] $ids
     * @return array<string, string> id to name, for the ids that have one
     * @throws \RuntimeException when the read failed
     */
    public static function names(string $platform, string $kind, array $ids): array
    {
        global $wpdb;
        $names = array();
        foreach (array_chunk(array_values(array_unique(array_map('strval', $ids))), 500) as $some) {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT external_id, name FROM %i WHERE platform = %s AND kind = %s AND external_id IN (' . implode(', ', array_fill(0, count($some), '%s')) . ')',
                array_merge(array(Schema::table('labels'), $platform, $kind), $some)
            ), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) {
                throw new \RuntimeException('reading the names failed: ' . $wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
            }
            foreach ($rows as $row) {
                $names[$row['external_id']] = $row['name'];
            }
        }
        return $names;
    }

    /**
     * Gives an id a name, or takes its name away when the name is ''.
     *
     * @return string '' when saved, else why not, in words for the store's owner
     * @throws \RuntimeException when the write failed
     */
    public static function save(string $platform, string $kind, string $id, string $name, string $writtenBy = 'hand'): string
    {
        global $wpdb;
        $id = trim($id);
        $name = trim($name);
        $refused = self::refuse($platform, $kind, $id, $name);
        if ($refused !== '') {
            return $refused;
        }
        if ($name === '') {
            $done = $wpdb->delete(Schema::table('labels'), array('platform' => $platform, 'kind' => $kind, 'external_id' => $id), '%s');
        } else {
            $done = $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (platform, kind, external_id, name, written_by, updated_gmt) VALUES (%s, %s, %s, %s, %s, %s)
                ON DUPLICATE KEY UPDATE name = VALUES(name), written_by = VALUES(written_by), updated_gmt = VALUES(updated_gmt)',
                Schema::table('labels'),
                $platform,
                $kind,
                $id,
                $name,
                $writtenBy,
                gmdate('Y-m-d H:i:s')
            ));
        }
        if ($done === false) {
            throw new \RuntimeException('saving a name failed: ' . $wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
        }
        return '';
    }

    /**
     * Saves names read from an ad platform. A name the owner wrote by hand stays; one too long is cut.
     *
     * @param array<int|string, string> $names id to name, up to 1,000
     * @return int how many were written
     * @throws \RuntimeException when a read or a write failed
     */
    public static function saveRead(string $platform, string $kind, array $names, string $writtenBy): int
    {
        global $wpdb;
        if (!in_array($platform, self::PLATFORMS, true) || !in_array($kind, self::KINDS, true) || $writtenBy === 'hand') {
            throw new \InvalidArgumentException('no such platform, level or writer: ' . $platform . ', ' . $kind . ', ' . $writtenBy); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
        }
        $known = self::names($platform, $kind, array_keys($names));
        $values = array();
        $now = gmdate('Y-m-d H:i:s');
        foreach ($names as $id => $name) {
            $id = trim((string) $id);
            $name = mb_substr(trim((string) $name), 0, self::NAME_MAX);
            if ($id !== '' && $name !== '' && mb_strlen($id) <= self::ID_MAX && ($known[$id] ?? '') !== $name) {
                array_push($values, $platform, $kind, $id, $name, $writtenBy, $now);
            }
        }
        $written = 0;
        foreach (array_chunk($values, 6 * 200) as $some) {
            $marks = implode(', ', array_fill(0, intdiv(count($some), 6), '(%s, %s, %s, %s, %s, %s)'));
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $marks is only %s.
            $done = $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (platform, kind, external_id, name, written_by, updated_gmt) VALUES $marks
                ON DUPLICATE KEY UPDATE name = CASE WHEN written_by = 'hand' THEN name ELSE VALUES(name) END,
                updated_gmt = CASE WHEN written_by = 'hand' THEN updated_gmt ELSE VALUES(updated_gmt) END,
                written_by = CASE WHEN written_by = 'hand' THEN written_by ELSE VALUES(written_by) END",
                array_merge(array(Schema::table('labels')), $some)
            ));
            // phpcs:enable
            if ($done === false) {
                throw new \RuntimeException('saving names failed: ' . $wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
            }
            // MySQL counts a changed row as two and one left alone as none, so read what stands instead.
            $ids = array_column(array_chunk($some, 6), 2);
            $stands = self::names($platform, $kind, $ids);
            foreach (array_chunk($some, 6) as $row) {
                $written += ($stands[$row[2]] ?? '') === $row[3] ? 1 : 0;
            }
        }
        return $written;
    }

    private static function refuse(string $platform, string $kind, string $id, string $name): string
    {
        if (!in_array($platform, self::PLATFORMS, true)) {
            /* translators: %s: list of words */
            return sprintf(__('The platform must be one of: %s.', 'prosper202-order-attribution'), implode(', ', self::PLATFORMS));
        }
        if (!in_array($kind, self::KINDS, true)) {
            /* translators: %s: list of words */
            return sprintf(__('The level must be one of: %s.', 'prosper202-order-attribution'), implode(', ', self::KINDS));
        }
        if ($id === '') {
            return __('The id is missing.', 'prosper202-order-attribution');
        }
        if (preg_match('/^\d+([.,]\d+)?E\+?\d+$/i', $id)) {
            /* translators: %s: a number such as 1.2E+17 */
            return sprintf(__('The id reads %s: a spreadsheet has shortened it. Format that column as text, paste the ids again, and save the file.', 'prosper202-order-attribution'), $id);
        }
        if (mb_strlen($id) > self::ID_MAX) {
            /* translators: %d: number of characters */
            return sprintf(__('The id is longer than %d characters.', 'prosper202-order-attribution'), self::ID_MAX);
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            /* translators: %d: number of characters */
            return sprintf(__('The name is longer than %d characters.', 'prosper202-order-attribution'), self::NAME_MAX);
        }
        return '';
    }

    /**
     * Saves a file of names. Nothing is saved when any line is refused, so a file is either in or not.
     *
     * @return array{saved: int, blank: int, errors: string[]}
     * @throws \RuntimeException when a write failed
     */
    public static function import(string $file): array
    {
        $read = self::readText(is_readable($file) ? (string) file_get_contents($file) : '');
        if ($read['errors']) {
            return array('saved' => 0, 'blank' => 0, 'errors' => $read['errors']);
        }
        foreach ($read['rows'] as $row) {
            self::save($row[0], $row[1], $row[2], $row[3]);
        }
        return array('saved' => count($read['rows']), 'blank' => $read['blank'], 'errors' => array());
    }

    /**
     * @return array{rows: array<int, string[]>, blank: int, errors: string[]} rows of platform, kind, id, name
     */
    public static function readText(string $text): array
    {
        $rows = array();
        $errors = array();
        $blank = 0;
        if (strncmp($text, "\xFF\xFE", 2) === 0) {
            // Excel's "Unicode text". Not every host has mbstring; without it the next check refuses the file.
            $text = function_exists('mb_convert_encoding') ? (string) mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE') : $text;
        }
        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (trim($text) === '') {
            return array('rows' => array(), 'blank' => 0, 'errors' => array(__('The file is empty.', 'prosper202-order-attribution')));
        }
        if (!preg_match('//u', $text)) {
            return array('rows' => array(), 'blank' => 0, 'errors' => array(__('The file is not in UTF-8. In your spreadsheet, choose "CSV UTF-8" when you save it.', 'prosper202-order-attribution')));
        }
        $first = substr($text, 0, strcspn($text, "\r\n"));
        $mark = ',';
        foreach (array(';', "\t") as $other) {
            if (substr_count($first, $other) > substr_count($first, $mark)) {
                $mark = $other;
            }
        }
        $at = null;
        foreach (Csv::parse($text, $mark) as $line => $cells) {
            if (trim(implode('', $cells)) === '') {
                continue;
            }
            if ($at === null) {
                $at = array_flip(array_map(static function ($cell) {
                    return strtolower(trim($cell));
                }, $cells));
                $missing = array_diff(array('platform', 'level', 'id', 'name'), array_keys($at));
                if ($missing) {
                    /* translators: %s: list of column names */
                    $errors[] = sprintf(__('The first line must name the columns platform, level, id and name. Missing: %s.', 'prosper202-order-attribution'), implode(', ', $missing));
                    break;
                }
                continue;
            }
            if (count($rows) + $blank >= self::FILE_LINES_MAX) {
                /* translators: %d: number of lines */
                $errors[] = sprintf(__('The file has more than %d lines. Split it in two.', 'prosper202-order-attribution'), self::FILE_LINES_MAX);
                break;
            }
            $row = array();
            foreach (array('platform', 'level', 'id', 'name') as $column) {
                // Our own file puts ' before text that a spreadsheet would change; it is not part of the value.
                $row[] = (string) preg_replace('/^\'(?=[=+\-@|%\d])/', '', trim($cells[$at[$column]] ?? ''));
            }
            $row[0] = strtolower($row[0]);
            $row[1] = strtolower($row[1]);
            $refused = self::refuse($row[0], $row[1], $row[2], $row[3]);
            if ($refused !== '') {
                /* translators: 1: line number, 2: what is wrong */
                $errors[] = sprintf(__('Line %1$d: %2$s', 'prosper202-order-attribution'), $line, $refused);
                if (count($errors) === 20) {
                    $errors[] = __('There may be more: the rest of the file was not checked.', 'prosper202-order-attribution');
                    break;
                }
                continue;
            }
            if ($row[3] === '') {
                $blank++;
                continue;
            }
            $rows[] = $row;
        }
        return array('rows' => $rows, 'blank' => $blank, 'errors' => $errors);
    }

    /**
     * Every id seen in an ad's link, with the name it has: a file to fill in and bring back.
     *
     * @return \Generator<int, string[]>
     * @throws \RuntimeException when the read failed
     */
    public static function lines(): \Generator
    {
        global $wpdb;
        yield array('platform', 'level', 'id', 'name');
        foreach (self::KINDS as $kind) {
            $id = Query::idSql($kind);
            $seen = Query::seenSql($kind);
            $tables = array_filter(array(Schema::table('touches'), Query::foundTable()));
            $join = count($tables) === 2 ? 'LEFT JOIN %i f ON f.touch_id = t.touch_id' : '';
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed SQL of Report\Query.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT t.platform AS platform, $id AS id, $seen AS seen FROM %i t $join WHERE t.is_ad > 0 AND $id <> '' GROUP BY t.platform, id ORDER BY t.platform, COUNT(*) DESC LIMIT 5000", $tables), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) {
                throw new \RuntimeException('reading the ids failed: ' . $wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
            }
            $ids = array();
            foreach ($rows as $row) {
                $ids[$row['platform']][] = $row['id'];
            }
            $names = array();
            foreach ($ids as $platform => $of) {
                $names[$platform] = self::names((string) $platform, $kind, $of);
            }
            foreach ($rows as $row) {
                $name = $names[$row['platform']][$row['id']] ?? '';
                // Spreadsheets round numbers of more than 15 digits, and Meta's ids have 17 or more.
                yield array($row['platform'], $kind, (strlen($row['id']) > 15 ? "'" : '') . $row['id'], $name !== '' ? $name : $row['seen']);
            }
        }
    }
}
