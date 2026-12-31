<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/**
 * Compresses and encrypts what it is given and passes it on, so neither the
 * dump nor the compressed dump is ever on a disk.
 *
 * The file: "P202BAK1", the length of a JSON header (4 bytes, big-endian) and
 * the header, a 24-byte libsodium secretstream header, then chunks, each its
 * length (4 bytes) and its ciphertext. The first chunk authenticates all that
 * is before it, and the last is tagged final, so a file cut short, reordered
 * or changed anywhere does not open.
 */
final class SealedWriter
{
    public const MAGIC = 'P202BAK1';
    public const CHUNK = 262144;

    private string $state;
    private \DeflateContext $deflate;
    private string $pending = '';
    private string $header;
    private bool $first = true;

    /**
     * @param \Closure(string): void $sink
     * @param array<string, scalar> $about shown without the key: nothing secret
     */
    public function __construct(BackupKey $key, private readonly \Closure $sink, array $about)
    {
        $json = json_encode(['format' => 1, 'key_id' => $key->id()] + $about, JSON_THROW_ON_ERROR);
        [$this->state, $stream] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key->streamKey());
        $this->header = self::MAGIC . pack('N', strlen($json)) . $json . $stream;
        $deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        if ($deflate === false) {
            throw new BackupFailed('PHP could not start compressing the backup.');
        }
        $this->deflate = $deflate;
        ($this->sink)($this->header);
    }

    public function write(string $text): void
    {
        $this->compress($text, ZLIB_NO_FLUSH);
        while (strlen($this->pending) > self::CHUNK) {
            $this->seal(substr($this->pending, 0, self::CHUNK), false);
            $this->pending = substr($this->pending, self::CHUNK);
        }
    }

    public function finish(): void
    {
        $this->compress('', ZLIB_FINISH);
        while (strlen($this->pending) > self::CHUNK) {
            $this->seal(substr($this->pending, 0, self::CHUNK), false);
            $this->pending = substr($this->pending, self::CHUNK);
        }
        $this->seal($this->pending, true);
        $this->pending = '';
    }

    private function compress(string $text, int $flush): void
    {
        $out = deflate_add($this->deflate, $text, $flush);
        if ($out === false) {
            throw new BackupFailed('PHP could not compress the backup.');
        }
        $this->pending .= $out;
    }

    private function seal(string $chunk, bool $final): void
    {
        $sealed = sodium_crypto_secretstream_xchacha20poly1305_push(
            $this->state,
            $chunk,
            $this->first ? $this->header : '',
            $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE
        );
        $this->first = false;
        ($this->sink)(pack('N', strlen($sealed)) . $sealed);
    }
}
