<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * The code the setup wizard asks for when the database settings do not show
 * whose server this is: a database on another server can be anyone's, and one
 * that takes no password lets anyone in. It is in a file beside
 * 202-config-sample.php, which takes the server's files to read.
 */
final readonly class SetupCode
{
    public const string FILE = '202-set-up-code.php';
    /** No 0, O, 1, I or L: it is read off a screen and typed. */
    private const string LETTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const int LENGTH = 12;

    private string $path;

    public function __construct(string $root)
    {
        $this->path = rtrim($root, '/') . '/' . self::FILE;
    }

    /** Whether settings typed into the wizard leave the owner unproven, asked before anything is connected to. */
    public static function neededFor(DatabaseTarget $target): bool
    {
        return $target->pass === '' || !$target->isOnThisServer();
    }

    /** Whether the file is there with a code in it, made now when it was not. */
    public function isReady(): bool
    {
        if ($this->stored() !== null) {
            return true;
        }
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
        }
        // Served as a page, the file answers nothing: the code is in a comment.
        $content = "<?php\n// Prosper202 set-up code: " . implode('-', str_split($code, 4))
            . "\n// Type it on the set-up page. This file is deleted once that is done.\n";
        $temp = $this->path . '.' . bin2hex(random_bytes(8)) . '.php';
        $written = @file_put_contents($temp, $content, LOCK_EX) === strlen($content)
            // The person reading it over FTP is often another user than PHP's.
            && chmod($temp, 0644)
            && rename($temp, $this->path);
        if (!$written && is_file($temp)) {
            @unlink($temp);
        }

        // Read back: another request may have put its own there meanwhile.
        return $written && $this->stored() !== null;
    }

    public function accepts(#[\SensitiveParameter] string $typed): bool
    {
        $code = $this->stored();

        return $code !== null
            && hash_equals($code, (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($typed)));
    }

    /** Used: the configuration is written, and whoever wrote it owns the install. */
    public function discard(): void
    {
        if (is_file($this->path) && !@unlink($this->path)) {
            error_log(
                'Prosper202 install: ' . self::FILE . ' could not be removed; it is of no use once 202-config.php exists'
            );
        }
    }

    private function stored(): ?string
    {
        $source = is_file($this->path) ? @file_get_contents($this->path) : false;
        $pattern = '/^\/\/ Prosper202 set-up code: ([' . self::LETTERS . ']{4}(?:-[' . self::LETTERS . ']{4}){2})$/m';

        return is_string($source) && preg_match($pattern, $source, $found) === 1 ? str_replace('-', '', $found[1]) : null;
    }
}
