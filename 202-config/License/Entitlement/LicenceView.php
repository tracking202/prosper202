<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/**
 * The held licence as Account › Licence and GET /system/licence show it: the
 * state, when it ends and what to do, in plain words. The signed text itself
 * is never shown.
 */
final class LicenceView
{
    public const string UNAVAILABLE = 'This version of Prosper202 does not use signed licences yet. Your ClickServer API key'
        . ' decides whether this install is licensed, as before. There is nothing to do here.';

    /** @return array<string, mixed> */
    public static function of(LicenceState $state): array
    {
        $entitlement = $state->entitlement;
        $held = $state->held;
        [$headline, $advice] = self::words($state);

        return [
            'state' => $state->standing->value,
            'licensed' => $state->admits(),
            'pro' => $state->isPro(),
            'headline' => $headline,
            'what_to_do' => $advice,
            'license_class' => $entitlement?->class->value,
            'licence_id' => $entitlement?->id,
            'issued_by' => $entitlement?->issuer,
            'issued_at' => $entitlement?->issuedAt,
            'expires_at' => $entitlement?->expiresAt,
            'works_until' => $entitlement?->graceUntil,
            'paid_through' => $entitlement?->paidThrough,
            'install_id' => $state->identity?->subject,
            'tracking_domain' => ($state->identity->trackingDomain ?? '') === '' ? null : $state->identity->trackingDomain,
            'last_asked_at' => $held->lastAttemptAt,
            'last_answer' => $held->lastOutcome,
            'last_message' => $held->lastMessage,
            'next_ask_at' => $held->nextAttemptAt,
        ];
    }

    public static function day(int $time): string
    {
        return gmdate('j F Y', $time);
    }

    /** @return array{string, string} what the licence is, and what to do */
    private static function words(LicenceState $state): array
    {
        $entitlement = $state->entitlement;
        $class = $entitlement?->class->label() ?? '';
        $ends = $entitlement === null ? '' : self::day($entitlement->expiresAt);
        $worksUntil = $entitlement === null ? '' : self::day($entitlement->graceUntil);
        $tenant = $state->identity?->isTenant() ?? false;
        $issuer = $entitlement === null ? '' : PortalAnswer::hostOf($entitlement->issuer);
        $askWho = $tenant ? 'the company that hosts this install' : 'Tracking202 (support@tracking202.com)';
        $getOne = $tenant
            ? 'Ask the company that hosts this install for a new licence.'
            : 'Ask my.tracking202.com for a new one on Account › Licence. If this server cannot reach it, copy the licence'
                . ' file from there and install that.';

        return match ($state->standing) {
            Standing::Unavailable => ['Signed licences are not in use.', self::UNAVAILABLE],
            Standing::Unreadable => ['The licence could not be read.', $state->problem . ' Until it can be, your ClickServer'
                . ' API key decides whether this install is licensed, as before.'],
            Standing::None => ['No signed licence is installed.', $state->identity?->problem ?? ($tenant ? $getOne
                : 'Your ClickServer API key decides whether this install is licensed, as before. The cron job asks for a signed licence by itself.'
                    . ' If this server cannot reach my.tracking202.com, copy the licence file from there and install that.')],
            Standing::Refused => ['The installed licence was refused.', $state->problem . ' ' . $getOne],
            Standing::NotThisInstall => [
                'The installed licence is for another install or tracking domain.',
                $state->identity?->problem ?? 'It is made out to ' . $entitlement?->trackingDomain . ', and this install\'s'
                    . ' tracking domain is ' . $state->identity?->trackingDomain . '. ' . $getOne,
            ],
            Standing::Revoked => ['The licence was withdrawn.', 'It was withdrawn before it ran out. Ask ' . $askWho
                . ' why, or install a new one.'],
            Standing::Licensed => [$class . ', licensed until ' . $ends . '.', $tenant
                ? 'It renews by itself from ' . $issuer . ' while the cron job runs and this server can reach it. Otherwise the'
                    . ' company that hosts this install can send a new one before then.'
                : 'It renews by itself while the cron job runs and this server can reach my.tracking202.com. Otherwise'
                    . ' install a new licence file before then.'],
            Standing::Grace => [$class . '. The licence ran out on ' . $ends . ' and still works until ' . $worksUntil . '.', $tenant
                ? 'The cron job keeps asking ' . $issuer . ' for the next one. If none comes, ask the company that hosts this install.'
                : $getOne],
            Standing::Expired => $state->endedByTheClock() ? [
                'The licence stopped because this server\'s clock was ahead.',
                'It is good until ' . $ends . ', and the clock has already read ' . self::day($state->now) . '. Check that the'
                    . ' clock is right now. ' . ($tenant ? $getOne : 'The cron job then asks my.tracking202.com for a licence to'
                    . ' replace it by itself, or ask on Account › Licence. If this server cannot reach it, ask for a new file on'
                    . ' the licence file page there (my.tracking202.com/customers/licence-file), ticking that the clock ran'
                    . ' ahead, and install that.'),
            ] : ['The licence ran out on ' . $ends . '.', $getOne . ($tenant
                ? ' The cron job keeps asking ' . $issuer . ' for one too.' : '')],
        };
    }
}
