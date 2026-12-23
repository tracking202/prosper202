<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** The signed documents that arrive together: from the portal, or in the licence file it shows for an offline host. */
final readonly class Bundle
{
    /** The licence file's `p202_licence`: the version of its shape. */
    public const int FILE_VERSION = 1;
    public const array FILE_FIELDS = ['p202_licence', 'entitlement', 'key_document', 'revocations'];
    /** Longer than any file its three documents can make. */
    public const int MAX_FILE_BYTES = 300000;

    public function __construct(
        public ?string $entitlement,
        public ?string $keyDocument,
        public ?string $revocations,
        public ?int $renewAfter = null,
    ) {
    }

    /**
     * The licence file as pasted.
     *
     * @throws \InvalidArgumentException a sentence saying what is wrong, which never repeats the file
     */
    public static function fromText(string $text): self
    {
        $text = trim($text, " \t\r\n\u{FEFF}");
        if ($text === '') {
            throw new \InvalidArgumentException('Paste the licence file first.');
        }
        if (strlen($text) > self::MAX_FILE_BYTES) {
            throw new \InvalidArgumentException('That is too long to be a licence file.');
        }
        $file = json_decode($text, true, 8);
        if (!is_array($file) || array_is_list($file)) {
            throw new \InvalidArgumentException('That is not a licence file: it is one block that starts with { and ends'
                . ' with }. Copy the whole of it from my.tracking202.com.');
        }
        $errors = self::fileErrors($file);
        if ($errors !== []) {
            throw new \InvalidArgumentException('That licence file cannot be read: ' . array_key_first($errors) . ' '
                . reset($errors) . '. Copy the whole of it from my.tracking202.com again.');
        }

        return self::fromFile($file);
    }

    /**
     * What is wrong with a licence file, by field; [] when it can be taken.
     *
     * @param array<mixed> $file
     * @return array<string, string>
     */
    public static function fileErrors(array $file): array
    {
        $errors = [];
        foreach (array_diff(array_map(strval(...), array_keys($file)), self::FILE_FIELDS) as $unknown) {
            $errors[mb_substr($unknown, 0, 60)] = 'is not a field of a licence file';
        }
        if (($file['p202_licence'] ?? null) !== self::FILE_VERSION) {
            $errors['p202_licence'] = 'must be ' . self::FILE_VERSION . ' (another number is for another version of Prosper202)';
        }
        foreach (['entitlement', 'key_document'] as $field) {
            if (!is_string($file[$field] ?? null) || trim($file[$field]) === '') {
                $errors[$field] = 'must be the signed text from the file';
            }
        }
        if (!array_key_exists('revocations', $file) || ($file['revocations'] !== null && !is_string($file['revocations']))) {
            $errors['revocations'] = 'must be the signed text from the file, or null';
        }

        return $errors;
    }

    /** @param array<mixed> $file one fileErrors() passes */
    public static function fromFile(array $file): self
    {
        $text = static fn (mixed $value): ?string => is_string($value) ? trim($value) : null;

        return new self($text($file['entitlement'] ?? null), $text($file['key_document'] ?? null), $text($file['revocations'] ?? null));
    }
}
