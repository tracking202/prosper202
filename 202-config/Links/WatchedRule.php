<?php

declare(strict_types=1);

namespace Prosper202\Links;

/** A redirector's rule as RuleFailover reads it: the links each of its destinations sends to, by WatchedLink::key(). */
final class WatchedRule
{
    /**
     * @param list<list<string>> $destinations a rotating campaign's URLs are one destination; an empty list is one
     *        that cannot be checked
     * @param list<string> $default the redirector's default, the same way
     */
    public function __construct(
        public readonly int $id,
        public readonly int $redirectorId,
        public readonly bool $active,
        public readonly array $destinations,
        public readonly array $default,
    ) {
    }
}
