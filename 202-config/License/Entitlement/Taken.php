<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** What became of the documents offered to this install. */
final readonly class Taken
{
    public const string INSTALLED = 'installed';
    public const string SAME = 'same';
    /** No licence was offered: the key document and the withdrawn list alone. */
    public const string DOCUMENTS = 'documents';
    public const string REFUSED = 'refused';

    public function __construct(public Held $held, public string $outcome, public string $message)
    {
    }

    public function refused(): bool
    {
        return $this->outcome === self::REFUSED;
    }
}
