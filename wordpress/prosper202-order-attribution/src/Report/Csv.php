<?php

namespace Prosper202\OrderAttribution\Report;

use Prosper202\OrderAttribution\Plugin;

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
     * Sends a file whole or not at all: one that a failed read had cut short would look complete. It is written to the
     * disk first, so that memory holds no more than a line of it. What went wrong is said on a page with status 500, and
     * so it is when the lines took more memory or time than the server gives.
     *
     * @param iterable<int, array<int, string|int|null>> $lines
     */
    public static function send(string $name, iterable $lines): void
    {
        $file = null;
        // To what WordPress gives its own admin pages, where the host lets it.
        wp_raise_memory_limit('admin');
        add_filter('wp_php_error_message', static function ($message, $error) {
            return preg_match('/^(Allowed memory size|Maximum execution time)/', (string) ($error['message'] ?? ''))
                ? '<p>' . esc_html__('This is more than your site can put in one file, so nothing was downloaded. Go back and choose fewer days.', 'prosper202-order-attribution') . '</p>' : $message;
        }, 10, 2);
        // A warning that is shown would send the headers, and with them that all is well.
        ob_start();
        try {
            $file = self::temporary();
            // Excel reads UTF-8 only when the file says so.
            self::write($file, "\xEF\xBB\xBF");
            foreach ($lines as $line) {
                self::write($file, self::line($line));
            }
            $size = ftell($file);
            if ($size === false || !rewind($file)) {
                throw new \RuntimeException('the file could not be read back');
            }
        } catch (\Throwable $e) {
            if ($file) {
                fclose($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as in temporary().
            }
            ob_end_clean();
            Plugin::log($name . ' could not be made: ' . $e->getMessage());
            wp_die(esc_html__('The file could not be made, so nothing was downloaded. Go back and try again in a minute. If it stays so, send your host the lines under WooCommerce > Status > Logs > prosper202.', 'prosper202-order-attribution'), '', array('response' => 500, 'back_link' => true));
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        // A browser that got less than this says so.
        header('Content-Length: ' . $size);
        // Another plugin's buffer may be one that cannot be ended. It passes the file on.
        while (ob_get_level() > 0 && @ob_end_clean()) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a shown notice would be in the file.
            continue;
        }
        fpassthru($file);
        fclose($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as in temporary().
    }

    /** @return resource a file that is gone as soon as it is closed, or the process ends in any way */
    private static function temporary()
    {
        // phpcs:disable WordPress.WP.AlternativeFunctions -- WP_Filesystem reads and writes files whole, which can be more than memory holds.
        $path = @tempnam(get_temp_dir(), 'p202'); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a notice when it is in PHP's own folder instead.
        $file = $path ? fopen($path, 'w+b') : false;
        if (!$file) {
            throw new \RuntimeException('no temporary file could be made in ' . get_temp_dir()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log.
        }
        if (!@unlink($path)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Windows refuses while it is open.
            register_shutdown_function('wp_delete_file', $path);
        }
        // phpcs:enable
        return $file;
    }

    /** @param resource $file */
    private static function write($file, string $text): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.NoSilencedErrors -- as in temporary(); the exception says it.
        if (@fwrite($file, $text) !== strlen($text)) {
            throw new \RuntimeException('the disk may be full');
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
