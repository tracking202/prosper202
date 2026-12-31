<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use InvalidArgumentException;

/**
 * What a learned value is about inside one account: the account itself
 * (kind "account", id 0) or one of its records, such as a traffic source.
 */
final class Subject
{
    public const array KINDS = ['account', 'ppc_network', 'ppc_account', 'aff_campaign', 'landing_page'];

    public function __construct(public readonly string $kind, public readonly int $id)
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Subject kind must be one of ' . implode(', ', self::KINDS) . ", got '{$kind}'");
        }
        if ($kind === 'account' ? $id !== 0 : $id < 1) {
            throw new InvalidArgumentException("Subject id {$id} is not valid for kind '{$kind}'");
        }
    }

    public static function account(): self
    {
        return new self('account', 0);
    }

    public function equals(self $other): bool
    {
        return $this->kind === $other->kind && $this->id === $other->id;
    }
}
