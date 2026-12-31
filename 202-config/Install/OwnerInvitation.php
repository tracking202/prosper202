<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * The one-time invitation to create an install's first account, printed
 * where the install was run (a terminal, the container's log). Only its hash
 * is kept, in a file beside the code: there may be no tables yet, and none
 * are needed once an account exists. A new invitation replaces the last.
 */
final readonly class OwnerInvitation
{
    private const string DIRECTORY = '202-config';
    private const string FILE = 'install-invitation.php';
    public const int DEFAULT_HOURS = 72;
    private const string PREFIX = 'p202own_';
    /** Served as a page, the file answers nothing. */
    private const string GUARD = "<?php http_response_code(404); exit; ?>\n";

    private string $path;

    public function __construct(string $root)
    {
        $this->path = rtrim($root, '/') . '/' . self::DIRECTORY . '/' . self::FILE;
    }

    /** @return string the code; it is not kept anywhere */
    public function issue(WebUser $owner, int $now, int $hours = self::DEFAULT_HOURS): string
    {
        if ($hours < 1 || $hours > 24 * 30) {
            throw new InstallProblem('invitation', 'An invitation lasts from 1 hour to 30 days.');
        }
        $code = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $record = json_encode(
            ['hash' => hash('sha256', $code), 'expires' => $now + $hours * 3600],
            JSON_THROW_ON_ERROR
        );
        $temp = $this->path . '.' . bin2hex(random_bytes(8)) . '.php';
        try {
            $handle = @fopen($temp, 'x');
            if ($handle === false) {
                throw new InstallProblem('invitation', 'The invitation could not be written in 202-config/.');
            }
            $content = self::GUARD . $record;
            $written = chmod($temp, 0640) && fwrite($handle, $content) === strlen($content);
            $written = fclose($handle) && $written;
            $owner->own($temp);
            if (!$written || !rename($temp, $this->path)) {
                throw new InstallProblem('invitation', 'The invitation could not be written in 202-config/.');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }

        return $code;
    }

    /** Whether $code is the outstanding invitation. False for one that is absent, expired or unreadable. */
    public function accepts(#[\SensitiveParameter] string $code, int $now): bool
    {
        $record = $this->stored();

        return $record !== null
            && $now < $record['expires']
            && str_starts_with($code, self::PREFIX)
            && hash_equals($record['hash'], hash('sha256', $code));
    }

    public function isOutstanding(int $now): bool
    {
        $record = $this->stored();

        return $record !== null && $now < $record['expires'];
    }

    /** Used, or no longer wanted. What stops a second use is the account, which every reader asks for first. */
    public function discard(): void
    {
        if (is_file($this->path) && !@unlink($this->path)) {
            error_log(
                'Prosper202 install: ' . self::FILE . ' could not be removed; it is of no use once an account exists'
            );
        }
    }

    /** @return array{hash: string, expires: int}|null */
    private function stored(): ?array
    {
        $source = is_file($this->path) ? @file_get_contents($this->path) : false;
        if (!is_string($source) || !str_starts_with($source, self::GUARD)) {
            return null;
        }
        $record = json_decode(substr($source, strlen(self::GUARD)), true);
        if (
            !is_array($record) || !is_string($record['hash'] ?? null) || strlen($record['hash']) !== 64
            || !is_int($record['expires'] ?? null)
        ) {
            return null;
        }

        return ['hash' => $record['hash'], 'expires' => $record['expires']];
    }
}
