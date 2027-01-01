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
     * A link's text is anyone's to write, and a spreadsheet runs what begins like a formula. A ' before it makes it
     * text, also inside a cell: a program that splits on semicolons or tabs begins a new one there, as at a line break.
     * A number that a spreadsheet would round or shorten gets the same mark. Plain amounts keep their sign.
     */
    public static function harmless(string $cell): string
    {
        $cell = preg_match('//u', $cell) ? $cell : self::replaced('/[\x80-\xFF]/', '?', $cell);
        return preg_match('/^[+-]?(0|[1-9]\d{0,14})(\.\d+)?$/D', $cell) ? $cell : self::replaced(self::risky(''), "'", $cell);
    }

    /** What harmless() was given, for a file of ours that comes back. */
    public static function plain(string $cell): string
    {
        return self::replaced(self::risky("'"), '', $cell);
    }

    /** Finds the places that need a mark, or those that have one. What counts must count behind a ' too, or plain() is no inverse. */
    private static function risky(string $mark): string
    {
        $sign = '[\s\p{Z}\p{C}\p{M}"\']*+[=+\-@|%\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]';
        $number = '(?:0\d+|\d{16,}|\d+(?:\.\d+)?E[+-]?\d+)$';
        return "/^$mark(?='*+(?:[\\t\\r\\n]|$number)|$sign)|(?<=[;\\t\\r\\n])$mark(?=$sign)/uiD";
    }

    private static function replaced(string $pattern, string $with, string $text): string
    {
        $done = preg_replace($pattern, $with, $text);
        if ($done === null) {
            throw new \RuntimeException('a cell could not be read: PCRE error ' . preg_last_error()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a number, for the log.
        }
        return $done;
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
