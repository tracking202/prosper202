<?php

declare(strict_types=1);

namespace Prosper202\Links;

/**
 * What is known of one watched link (a 202_link_checks row), and what a new
 * answer makes of it. Pure.
 *
 * Down takes two failed checks: the second an hour later, or a few seconds
 * later for one another hour would only repeat (LinkWatch asks it twice). A
 * route (the hosts a link goes through, and whether the click's values
 * arrive) is a change once two checks in a row found one never seen before,
 * so a network that picks another domain for every click is not reported. A
 * change that was reported is a known route from then on.
 */
final class LinkState
{
    public const OK = 'ok';
    /** Failed once: not down until it fails again. */
    public const FAILING = 'failing';
    public const DOWN = 'down';
    public const UNKNOWN = 'unknown';

    /** Failed checks in a row that make a link down. */
    public const DOWN_AFTER = 2;
    private const ROUTES_KEPT = 10;
    private const DETAIL_LENGTH = 500;

    /**
     * @param list<array{hosts: list<string>, kept: ?bool}> $routes known ones, the last seen last
     * @param ?array{hosts: list<string>, kept: ?bool} $newRoute seen once
     */
    public function __construct(
        public readonly string $url,
        public readonly string $status = self::UNKNOWN,
        public readonly string $detail = '',
        public readonly int $failures = 0,
        public readonly ?int $downSince = null,
        public readonly ?int $httpStatus = null,
        public readonly array $routes = [],
        public readonly ?array $newRoute = null,
        public readonly ?int $changedAt = null,
        public readonly string $change = '',
        public readonly int $checkedAt = 0,
        public readonly int $openedAt = 0,
    ) {
    }

    /**
     * @param int $checks how many checks this answer stands for
     * @param int $downAfter failed checks in a row that make it down this time
     */
    public function after(
        LinkAnswer $answer,
        bool $opened,
        int $now,
        int $checks = 1,
        int $downAfter = self::DOWN_AFTER
    ): self {
        $failures = $answer->status === LinkAnswer::DOWN ? min(65535, $this->failures + $checks) : 0;
        $status = match (true) {
            $failures > 0 && ($failures >= $downAfter || $this->status === self::DOWN) => self::DOWN,
            $failures > 0 => self::FAILING,
            default => $answer->status,
        };
        [$routes, $newRoute, $changedAt, $change] = [$this->routes, $this->newRoute, $this->changedAt, $this->change];
        if ($opened && $answer->status === LinkAnswer::OK) {
            $route = ['hosts' => self::hosts($answer->hosts), 'kept' => $answer->kept];
            $known = array_search($route, $routes, true);
            $was = $routes === [] ? null : $routes[count($routes) - 1];
            if ($was === null || $known !== false || $newRoute === $route) {
                if ($was !== null && $known === false) {
                    [$changedAt, $change] = [$now, mb_substr(self::difference($was, $route), 0, self::DETAIL_LENGTH)];
                }
                if ($known !== false) {
                    unset($routes[$known]);
                }
                $routes = array_slice([...array_values($routes), $route], -self::ROUTES_KEPT);
                $newRoute = null;
            } else {
                $newRoute = $route;
            }
        }

        return new self(
            $this->url,
            $status,
            mb_substr($answer->detail, 0, self::DETAIL_LENGTH),
            $failures,
            $failures > 0 ? ($this->downSince ?? $now) : null,
            $answer->httpStatus,
            $routes,
            $newRoute,
            $changedAt,
            $change,
            $now,
            $opened ? $now : $this->openedAt
        );
    }

    /**
     * @param array{hosts: list<string>, kept: ?bool} $was
     * @param array{hosts: list<string>, kept: ?bool} $is
     */
    private static function difference(array $was, array $is): string
    {
        $said = [];
        if ($was['hosts'] !== $is['hosts']) {
            $said[] = 'now goes ' . implode(' → ', $is['hosts']) . ' (before: ' . implode(' → ', $was['hosts']) . ')';
        }
        if ($was['kept'] !== $is['kept']) {
            $said[] = match ($is['kept']) {
                false => 'no longer carries your click\'s values to the page it ends on',
                true => 'carries your click\'s values to the page it ends on again',
                null => 'no longer has any click values in it',
            };
        }

        return implode(', and ', $said);
    }

    /**
     * The hosts as a route compares them: a www. added or dropped, or a step
     * from http to https on one host, is no change.
     *
     * @param list<string> $hosts
     * @return list<string>
     */
    private static function hosts(array $hosts): array
    {
        $route = [];
        foreach ($hosts as $host) {
            $host = (string) preg_replace('/^www\./', '', strtolower($host));
            if ($route === [] || $route[count($route) - 1] !== $host) {
                $route[] = $host;
            }
        }

        return $route;
    }
}
