<?php

declare(strict_types=1);

namespace Prosper202\Links;

/** One address the account sends visitors to: a campaign's offer URL, a landing page, or a URL a redirector holds itself. */
final class WatchedLink
{
    public const OFFER = 'offer';
    public const LANDING_PAGE = 'landing_page';
    /** A redirector's default URL: its id is the redirector's. */
    public const REDIRECTOR_DEFAULT = 'redirector_default';
    /** A URL a redirector's rule sends to: its id is the destination's. */
    public const REDIRECTOR_RULE = 'redirector_rule';

    /**
     * @param int $slot 1 to 5 for a rotating campaign's offer URLs, else 1
     * @param string $label how a message names it: "offer Shoes (campaign #5)"
     */
    public function __construct(
        public readonly string $kind,
        public readonly int $id,
        public readonly int $slot,
        public readonly string $url,
        public readonly string $label,
        public readonly int $campaignId = 0,
    ) {
    }

    public function key(): string
    {
        return self::keyOf($this->kind, $this->id, $this->slot);
    }

    public static function keyOf(string $kind, int $id, int $slot): string
    {
        return $kind . ':' . $id . ':' . $slot;
    }
}
