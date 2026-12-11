<?php

declare(strict_types=1);

namespace Prosper202\Skills;

/** Skill settings that could not be read, with a message per field. */
final class InvalidSkillSettings extends \InvalidArgumentException
{
    /** @param array<string, string> $errors field => what it must be */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Invalid skill settings: ' . implode(', ', array_keys($errors)));
    }
}
