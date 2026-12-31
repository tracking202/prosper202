<?php

declare(strict_types=1);

namespace Prosper202\OfflineConversion;

/**
 * What a Google Ads file states for its Ad User Data and Ad Personalization
 * columns: Granted or Denied, the two values Google lists, or nothing (the
 * columns left empty, which Google reads as not set). The account states it,
 * per file, for visitors placed outside Europe; a line of a visitor who may
 * be in Europe states their own recorded yes (Prosper202\Consent\RecordedYes).
 * It is never inferred from a click having an id.
 */
enum Consent: string
{
    case GRANTED = 'granted';
    case DENIED = 'denied';

    /** The value as Google's file spells it. */
    public function cell(): string
    {
        return match ($this) {
            self::GRANTED => 'Granted',
            self::DENIED => 'Denied',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
