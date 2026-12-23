<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/**
 * Asks for this install's licence, from the cron job when it is time, and when
 * an administrator asks: my.tracking202.com, or for a partner's tenant the
 * service that issued the licence it holds. Never on the click
 * path and never while a page waits, save the page the person asked on.
 *
 * Nothing that goes wrong here ends a held licence: no answer, an error page
 * and a refusal all leave what is held as it is. While failing it asks at
 * most once an hour.
 */
final class Renewal
{
    public const int WHILE_FAILING = 3600;
    /** How often the withdrawn list, and a refusal or a free licence, is asked about again. */
    public const int DAILY = 86400;

    public const string RENEWED = 'renewed';
    public const string CHECKED = 'checked';
    public const string REFUSED = PortalAnswer::REFUSED;
    public const string NO_ANSWER = PortalAnswer::NO_ANSWER;
    public const string NOT_ASKED = 'not_asked';

    private const string NO_KEY = 'There is no ClickServer API key on this install to ask with. Save it in Personal Settings.';
    private const string TENANTS = 'The company that hosts this install gives it its first licence, and none of theirs is installed, so there'
        . ' was nobody to ask.';

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param \Closure(): LicenceState $state what is held, read when asked
     * @param \Closure(): string $key the install's ClickServer API key, '' when it has none
     * @param \Closure(Bundle): Taken $take
     */
    public function __construct(
        private readonly EntitlementStore $store,
        private readonly LicencePortal $portal,
        private readonly \Closure $state,
        private readonly \Closure $key,
        private readonly \Closure $take,
        private readonly string $version,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    /**
     * The cron job's call: null when there is nothing to ask, or it is not time.
     *
     * @return array{outcome: string, message: string}|null
     */
    public function runIfDue(): ?array
    {
        $state = ($this->state)();
        [$ask] = $this->question($state);
        if ($ask === null) {
            return null;
        }
        // The last answer was a good licence and there is none now (the
        // tracking domain was changed, the licence withdrawn): not a day's wait.
        $urgent = !$state->admits() && in_array($state->held->lastOutcome, [self::RENEWED, self::CHECKED], true);

        return $this->store->claimAttempt(($this->clock)(), self::WHILE_FAILING, $urgent) ? $this->ask($ask, $state) : null;
    }

    /**
     * An administrator's own request, whatever the time.
     *
     * @return array{outcome: string, message: string}
     */
    public function runNow(): array
    {
        $state = ($this->state)();
        [$ask, $why] = $this->question($state, true);
        if ($ask === null) {
            return ['outcome' => self::NOT_ASKED, 'message' => $why];
        }
        $this->store->claimAttempt(($this->clock)(), self::WHILE_FAILING, asked: true);

        return $this->ask($ask, $state);
    }

    /**
     * What there is to ask: for a licence ('issue', or 'renew' of a
     * partner's tenant), for the public documents alone, or nothing, and
     * then why.
     *
     * @return array{'issue'|'renew'|'documents'|null, string}
     */
    private function question(LicenceState $state, bool $asked = false): array
    {
        if ($state->identity === null) {
            return [null, $state->problem ?? 'This version of Prosper202 does not use signed licences yet.'];
        }
        if ($state->identity->isTenant()) {
            if ($state->tenantIssuer() === null) {
                return [null, self::TENANTS];
            }
            if ($state->identity->problem !== null) {
                return ['documents', $state->identity->problem];
            }
            $settled = $state->admits() && $state->now < (int) $state->renewAfter();

            return [$settled && !$asked ? 'documents' : 'renew', ''];
        }
        $holds = $state->held->entitlement !== null;
        $why = match (true) {
            $state->identity->problem !== null => $state->identity->problem,
            ($this->key)() === '' => self::NO_KEY,
            default => null,
        };
        if ($why !== null) {
            return [$holds ? 'documents' : null, $why];
        }
        // A free licence is asked about daily: the customer may have bought
        // Pro since, and the portal answers with the same one until then.
        $settled = $state->isPro() && $state->now < (int) $state->renewAfter();

        return [$settled && !$asked ? 'documents' : 'issue', ''];
    }

    /**
     * @param 'issue'|'renew'|'documents' $ask
     * @return array{outcome: string, message: string}
     */
    private function ask(string $ask, LicenceState $state): array
    {
        $key = $ask === 'issue' ? ($this->key)() : '';
        $issuer = $state->tenantIssuer();
        $answer = match (true) {
            $ask === 'issue' => $this->portal->issue(
                $key,
                (string) $state->identity?->subject,
                (string) $state->identity?->trackingDomain,
                $this->version,
                $state->endedByTheClock()
            ),
            $ask === 'renew' && $issuer !== null => $this->portal->renew($issuer, (string) $state->held->entitlement),
            default => $this->portal->documents($issuer),
        };
        $clock = ($this->clock)();
        $daily = self::untilDaily((string) $state->identity?->subject, $clock);
        if ($answer->bundle === null) {
            $refused = $answer->kind === PortalAnswer::REFUSED;
            // The portal's words are its own: they may repeat the key.
            $message = $key === '' ? $answer->message : str_replace($key, '[key]', $answer->message);
            if ($refused && $state->held->entitlement !== null) {
                // No next licence: the held one may be on the withdrawn list, which nothing else would now read.
                $documents = $this->portal->documents($issuer);
                if ($documents->bundle !== null) {
                    ($this->take)($documents->bundle);
                }
            }

            return $this->done($answer->kind, $message, $clock + ($refused ? $daily : self::WHILE_FAILING));
        }
        $taken = ($this->take)($answer->bundle);
        if ($taken->refused()) {
            return $this->done(self::NO_ANSWER, $taken->message, $clock + self::WHILE_FAILING);
        }
        if ($ask === 'documents') {
            return $this->done(self::CHECKED, $taken->message, $clock + $daily);
        }
        $after = ($this->state)();
        $wait = $after->renewAfter() === null ? $daily : $after->renewAfter() - $after->now;

        return $this->done(self::RENEWED, $taken->message, $clock + max(self::WHILE_FAILING, min($daily, $wait)));
    }

    /**
     * Seconds until this install's own time of day, at least an hour off: a
     * daily request goes at a time drawn from the install's id, so that not
     * every install asks at once.
     */
    public static function untilDaily(string $subject, int $clock): int
    {
        $own = (int) hexdec(substr(hash('sha256', 'p202-licence-daily:' . $subject), 0, 8)) % self::DAILY;
        $wait = (($own - $clock) % self::DAILY + self::DAILY) % self::DAILY;

        return $wait < self::WHILE_FAILING ? $wait + self::DAILY : $wait;
    }

    /** @return array{outcome: string, message: string} */
    private function done(string $outcome, string $message, int $next): array
    {
        if ($outcome === self::NO_ANSWER || $outcome === self::REFUSED) {
            error_log('p202: the licence was not renewed: ' . $message);
        }
        $this->store->recordOutcome($outcome, $message, $next);

        return ['outcome' => $outcome, 'message' => $message];
    }
}
