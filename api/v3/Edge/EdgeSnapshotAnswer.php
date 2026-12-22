<?php

declare(strict_types=1);

namespace Api\V3\Edge;

use Api\V3\RequestContext;

/**
 * The edge's configuration as an answer: made whole before a byte is sent,
 * so a failure while reading it is a 500 and never a body cut short, and
 * sent without holding it in memory.
 */
final class EdgeSnapshotAnswer
{
    /** @param resource|null $stream null for a version the edge holds already */
    public function __construct(private readonly string $version, private $stream, private readonly int $bytes)
    {
    }

    public function send(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        header('ETag: "' . $this->version . '"');
        if ($this->stream === null) {
            http_response_code(304);

            return;
        }
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Vary: Accept-Encoding');
        $packs = preg_match('/(?:\A|,)\s*gzip\s*(?:,|;(?!\s*q=0(?:\.0*)?\s*(?:,|\z))|\z)/i', (string) RequestContext::header('accept-encoding', '')) === 1;
        $out = fopen('php://output', 'wb');
        if ($out === false) {
            throw new \RuntimeException('No output stream for the edge\'s configuration');
        }
        // php.ini's own compression would pack it twice.
        if ($packs && !filter_var(ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOL)
            && stream_filter_append($out, 'zlib.deflate', STREAM_FILTER_WRITE, ['window' => 31, 'level' => 6]) !== false) {
            header('Content-Encoding: gzip');
        } else {
            header('Content-Length: ' . $this->bytes);
        }
        if (stream_copy_to_stream($this->stream, $out) !== $this->bytes || !fclose($out)) {
            // The status is sent; a length or a gzip end that is missing tells the edge.
            error_log('Prosper202 edge: the configuration was not sent whole');
        }
        fclose($this->stream);
    }
}
