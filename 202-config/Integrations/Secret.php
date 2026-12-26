<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

use Closure;
use InvalidArgumentException;

/**
 * The one secret an account stores for an integration. Its name is the
 * preference PUT /users/{id}/preferences writes, the page's field, the CLIs'
 * flag, and where it is stored; it is served nowhere but as whether one is.
 */
final class Secret
{
    /** The most a secret held to no rule of its provider's may be, in bytes. */
    public const MAX_LENGTH = 250;

    /**
     * @param string $label with the provider's name, one of them where it lists several, to read
     *     after "Your" and "New" ("ClickBank secret key")
     * @param string $help the CLIs' text for the flag, without how it is removed
     * @param string $rule what the API docs say it takes, beside "" to remove it
     * @param int|null $maxLength the most characters it may be, or null when $rule bounds it another way
     * @param (Closure(string): string)|null $parse the value to store for one submitted, trimmed ('' for none);
     *     throws InvalidArgumentException, never repeating the value
     * @param (Closure(string): bool)|null $usable whether the integration can work with a stored value
     * @param (Closure(string): int)|null $count how many secrets a stored value lists
     * @param string|null $verifiedColumn a 202_users_pref flag the provider's test sets, and a new secret resets
     * @param string|null $changed the Slack notice for a changed secret, when it is not "entered a new <label>"
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $help,
        public readonly string $rule = 'at most ' . self::MAX_LENGTH . ' characters',
        public readonly ?int $maxLength = self::MAX_LENGTH,
        public readonly SecretStorage $storage = SecretStorage::SEALED,
        private readonly ?Closure $parse = null,
        private readonly ?Closure $usable = null,
        private readonly ?Closure $count = null,
        public readonly ?string $verifiedColumn = null,
        private readonly ?string $changed = null,
    ) {
        foreach ([$name, $verifiedColumn ?? 'none'] as $column) {
            // Each is a column's name in a statement.
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $column) !== 1) {
                throw new InvalidArgumentException('a secret\'s name is lower-case letters, digits and "_"');
            }
        }
    }

    /**
     * The value to store for one submitted, '' for none.
     *
     * @throws InvalidArgumentException saying why it is refused, never repeating it
     */
    public function parse(#[\SensitiveParameter] string $value): string
    {
        if ($this->parse !== null) {
            return ($this->parse)($value);
        }
        $value = trim($value);
        if ($this->maxLength !== null && strlen($value) > $this->maxLength) {
            throw new InvalidArgumentException('At most ' . $this->maxLength . ' characters');
        }

        return $value;
    }

    public function usable(#[\SensitiveParameter] ?string $stored): bool
    {
        if ($stored === null || trim($stored) === '') {
            return false;
        }

        return $this->usable === null || ($this->usable)($stored);
    }

    /** Whether a stored value lists several secrets, which a new one replaces together. */
    public function isList(): bool
    {
        return $this->count !== null;
    }

    /** How many secrets a stored value lists, or null for an integration that takes one. */
    public function count(#[\SensitiveParameter] ?string $stored): ?int
    {
        return $this->count === null ? null : ($this->count)((string) $stored);
    }

    /** The CLIs' text for its flag. */
    public function flagHelp(): string
    {
        return $this->help . ' ("" removes ' . ($this->count === null ? 'it)' : 'them all)');
    }

    public function isSealed(): bool
    {
        return $this->storage === SecretStorage::SEALED;
    }

    /** The Slack notice for a change of it. */
    public function changedEvent(): string
    {
        return $this->name . '_updated';
    }

    public function changedNotice(): string
    {
        return $this->changed ?? '#[user] entered a new ' . $this->label;
    }
}
