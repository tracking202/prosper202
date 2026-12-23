<?php

declare(strict_types=1);

namespace Prosper202\Extension;

/**
 * Why something asked of an extension was refused, with nothing changed. A
 * refusal with fields is about what was sent; one without is about the
 * extension's state, or its own service ($kind).
 */
final class ExtensionProblem extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string CONFLICT = 'conflict';
    public const string NOT_FOUND = 'not_found';
    /** The extension's service did not answer, or refused. */
    public const string SERVICE = 'service';

    /**
     * @param array<string, string> $fields
     * @param array<string, mixed> $details
     */
    private function __construct(
        string $message,
        public readonly string $kind,
        public readonly array $fields = [],
        public readonly array $details = []
    ) {
        parent::__construct($message);
    }

    /** @param array<string, string> $fields */
    public static function invalid(string $message, array $fields): self
    {
        return new self($message, self::INVALID, $fields);
    }

    /** @param array<string, mixed> $details */
    public static function conflict(string $message, array $details = []): self
    {
        return new self($message, self::CONFLICT, [], $details);
    }

    public static function notFound(): self
    {
        return new self('Extension not found', self::NOT_FOUND);
    }

    /** @param array<string, mixed> $details */
    public static function service(string $message, array $details = []): self
    {
        return new self($message, self::SERVICE, [], $details);
    }
}
