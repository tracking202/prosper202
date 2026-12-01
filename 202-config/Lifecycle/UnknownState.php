<?php

declare(strict_types=1);

namespace Prosper202\Lifecycle;

/** A stored state value no case of the lifecycle names. */
final class UnknownState extends \UnexpectedValueException
{
    /**
     * @param string|int|float|bool|null $stored the stored value as an answer can carry it: a
     *        scalar or null as it is (text cut to 40 characters), else its type
     */
    private function __construct(string $message, public readonly string|int|float|bool|null $stored)
    {
        parent::__construct($message);
    }

    /** @param class-string $lifecycle */
    public static function of(string $lifecycle, mixed $value, string $where): self
    {
        $shown = is_scalar($value) ? '"' . mb_substr((string) $value, 0, 40) . '"' : get_debug_type($value);

        return new self($where . ' holds the state ' . $shown . ', which ' . $lifecycle . ' does not name.', match (true) {
            is_string($value) => mb_substr($value, 0, 40),
            is_scalar($value), $value === null => $value,
            default => get_debug_type($value),
        });
    }
}
