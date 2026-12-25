<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/** Reads what SealedWriter wrote. Nothing is passed on before it is authenticated. */
final class SealedReader
{
    private const MAX_HEADER = 65536;
    /** Compressed bytes inflated at a time, which bounds what one step expands to. */
    private const STEP = 8192;

    /**
     * What the file says about itself, before any of it is authenticated:
     * enough to say which key it needs, never a fact about its contents.
     *
     * @return array<string, mixed>
     */
    public static function about(string $path): array
    {
        $file = self::open($path);
        try {
            return self::header($file, $path)[1];
        } finally {
            fclose($file);
        }
    }

    /**
     * Passes the dump to $sink in order.
     *
     * @param \Closure(string): void $sink
     * @throws BackupFailed at the first byte that is not as it was written, or
     *         when the file ends early; what reached $sink by then is genuine
     *         but not the whole backup
     */
    public static function read(string $path, BackupKey $key, \Closure $sink): void
    {
        $file = self::open($path);
        try {
            [$header, $about] = self::header($file, $path);
            if (($about['key_id'] ?? null) !== $key->id()) {
                throw new BackupFailed('This backup was made with the key ' . self::shown($about['key_id'] ?? null)
                    . ', and the key in ' . $key->source . ' is ' . $key->id() . '. Give the key it was made with.');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(
                substr($header, -SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES),
                $key->streamKey()
            );
            $inflate = inflate_init(ZLIB_ENCODING_GZIP);
            if ($inflate === false) {
                throw new BackupFailed('PHP could not start reading the backup.');
            }
            do {
                $length = unpack('N', self::take($file, 4, $path))[1] ?? 0;
                $extra = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
                if ($length < $extra || $length > SealedWriter::CHUNK + $extra) {
                    throw self::damaged($path);
                }
                $sealed = self::take($file, $length, $path);
                $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed, $header);
                if ($opened === false) {
                    throw self::damaged($path);
                }
                $header = '';
                [$chunk, $tag] = $opened;
                foreach ($chunk === '' ? [] : str_split($chunk, self::STEP) as $step) {
                    $text = inflate_add($inflate, $step);
                    if ($text === false) {
                        throw self::damaged($path);
                    }
                    if ($text !== '') {
                        $sink($text);
                    }
                }
            } while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            if (inflate_get_status($inflate) !== ZLIB_STREAM_END || fread($file, 1) !== '' || !feof($file)) {
                throw self::damaged($path);
            }
        } finally {
            fclose($file);
        }
    }

    /** @return resource */
    private static function open(string $path)
    {
        $file = is_file($path) ? @fopen($path, 'rb') : false;
        if ($file === false) {
            throw new BackupFailed('The backup ' . $path . ' is not there or cannot be read.');
        }

        return $file;
    }

    /**
     * @param resource $file
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function header($file, string $path): array
    {
        $magic = fread($file, strlen(SealedWriter::MAGIC));
        if ($magic !== SealedWriter::MAGIC) {
            throw new BackupFailed($path . ' is not a Prosper202 backup.');
        }
        $size = self::take($file, 4, $path);
        $length = unpack('N', $size)[1] ?? 0;
        if ($length < 2 || $length > self::MAX_HEADER) {
            throw self::damaged($path);
        }
        $json = self::take($file, $length, $path);
        $about = json_decode($json, true);
        if (!is_array($about) || ($about['format'] ?? null) !== 1) {
            throw new BackupFailed($path . ' is a backup in a format this version cannot read; use the version that'
                . ' made it.');
        }
        $stream = self::take($file, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES, $path);

        return [$magic . $size . $json . $stream, $about];
    }

    /** @param resource $file */
    private static function take($file, int $bytes, string $path): string
    {
        $read = '';
        while (strlen($read) < $bytes) {
            $more = fread($file, max(1, $bytes - strlen($read)));
            if ($more === false || $more === '') {
                throw self::damaged($path);
            }
            $read .= $more;
        }

        return $read;
    }

    private static function damaged(string $path): BackupFailed
    {
        return new BackupFailed('The backup ' . $path . ' is damaged or incomplete: it is not as it was written.');
    }

    private static function shown(mixed $id): string
    {
        return is_string($id) && preg_match('/^[0-9a-f]{16}$/D', $id) === 1 ? $id : '(unreadable)';
    }
}
