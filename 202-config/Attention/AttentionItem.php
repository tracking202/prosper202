<?php

declare(strict_types=1);

namespace Prosper202\Attention;

/**
 * One thing on an account that needs attention, as Home shows it and GET
 * /dashboard/attention lists it. The id names what was shown: an alert by
 * its log row, a losing campaign by the campaign, a standing problem by the
 * incident it belongs to, so an id read before the problem ended and began
 * again no longer names it.
 */
final class AttentionItem
{
    /**
     * @param string $signal which of AttentionSignals::SIGNALS found it
     * @param string $kind what it is, within the signal
     * @param int $number the id's number: the alert's row, the campaign, or the incident
     * @param int $incident what a dismissal holds for (Dismissals)
     * @param bool $active still going on; false for an alert whose problem has ended
     * @param string $page the page that shows the problem, from the install's root
     * @param list<array<string, mixed>> $actions what can be done about it (an alert's)
     * @param array<string, int|float|string|null> $figures the numbers the message says
     * @param ?int $dismissedUntil when a dismissal ends; null while it is not dismissed, and for an alert's,
     *        which holds for that alert
     */
    public function __construct(
        public readonly string $signal,
        public readonly string $kind,
        public readonly int $number,
        public readonly int $incident,
        public readonly string $title,
        public readonly string $message,
        public readonly bool $active,
        public readonly int $campaignId,
        public readonly string $page,
        public readonly string $pageLabel,
        public readonly ?int $firstSeenAt = null,
        public readonly ?int $lastSeenAt = null,
        public readonly array $actions = [],
        public readonly array $figures = [],
        public readonly ?int $dismissedAt = null,
        public readonly ?int $dismissedUntil = null,
    ) {
    }

    public function id(): string
    {
        return ($this->signal === AttentionSignals::ALERTS ? 'alert' : $this->kind) . '-' . $this->number;
    }

    public function dismissed(?int $at, ?int $until): self
    {
        return new self(
            $this->signal,
            $this->kind,
            $this->number,
            $this->incident,
            $this->title,
            $this->message,
            $this->active,
            $this->campaignId,
            $this->page,
            $this->pageLabel,
            $this->firstSeenAt,
            $this->lastSeenAt,
            $this->actions,
            $this->figures,
            $at,
            $until,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'signal' => $this->signal,
            'kind' => $this->kind,
            'title' => $this->title,
            'message' => $this->message,
            'active' => $this->active,
            'campaign_id' => $this->campaignId > 0 ? $this->campaignId : null,
            'first_seen_at' => $this->firstSeenAt,
            'last_seen_at' => $this->lastSeenAt,
            'page' => $this->page,
            'page_label' => $this->pageLabel,
            'actions' => $this->actions,
            'figures' => $this->figures === [] ? null : $this->figures,
            'dismissed' => $this->dismissedAt !== null,
            'dismissed_at' => $this->dismissedAt,
            'dismissed_until' => $this->dismissedUntil,
        ];
    }
}
