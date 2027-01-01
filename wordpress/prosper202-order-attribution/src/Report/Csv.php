<?php

namespace Prosper202\OrderAttribution\Report;

defined('ABSPATH') || exit;

/** CSV for spreadsheets, as RFC 4180. */
final class Csv
{
    /**
     * @param array<int, string|int|null> $cells
     */
    public static function line(array $cells): string
    {
        $line = array();
        foreach ($cells as $cell) {
            $cell = self::harmless((string) $cell);
            $line[] = strpbrk($cell, ",\"\r\n;\t") === false ? $cell : '"' . str_replace('"', '""', $cell) . '"';
        }
        return implode(',', $line) . "\r\n";
    }

    /**
     * A link's text is anyone's to write, and a spreadsheet runs a cell that begins like a formula.
     * A leading ' makes it text; plain numbers keep their sign.
     */
    public static function harmless(string $cell): string
    {
        if (preg_match('/^[+-]?\d+(\.\d+)?$/D', $cell)) {
            return $cell;
        }
        // The full-width forms count: some spreadsheets read them as the plain ones.
        return preg_match('/^[\s\x00-\x1F]*([=+\-@|%]|\x{FF1D}|\x{FF0B}|\x{FF0D}|\x{FF20})|^[\t\r\n]/u', $cell) ? "'" . $cell : $cell;
    }

    /**
     * Sends a file line by line, holding none of it.
     *
     * @param iterable<int, array<int, string|int|null>> $lines
     */
    public static function send(string $name, iterable $lines): void
    {
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        // Excel reads UTF-8 only when the file says so.
        echo "\xEF\xBB\xBF";
        $count = 0;
        foreach ($lines as $line) {
            echo self::line($line); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV download, not a page; line() quotes and disarms each cell.
            if (++$count % 500 === 0) {
                flush();
            }
        }
    }

    /**
     * @return \Generator<int, string[]> line number in the file to its cells
     */
    public static function parse(string $text, string $mark): \Generator
    {
        $cells = array();
        $cell = '';
        $quoted = false;
        $line = $start = 1;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($quoted) {
                if ($char === '"') {
                    if ($i + 1 < $length && $text[$i + 1] === '"') {
                        $cell .= '"';
                        $i++;
                    } else {
                        $quoted = false;
                    }
                    continue;
                }
                $cell .= $char;
                $line += $char === "\n" ? 1 : 0;
            } elseif ($char === '"' && $cell === '') {
                $quoted = true;
            } elseif ($char === $mark) {
                $cells[] = $cell;
                $cell = '';
            } elseif ($char === "\n" || $char === "\r") {
                if ($char === "\r" && $i + 1 < $length && $text[$i + 1] === "\n") {
                    $i++;
                }
                $cells[] = $cell;
                yield $start => $cells;
                $cells = array();
                $cell = '';
                $start = ++$line;
            } else {
                $cell .= $char;
            }
        }
        if ($cell !== '' || $cells) {
            $cells[] = $cell;
            yield $start => $cells;
        }
    }
}
