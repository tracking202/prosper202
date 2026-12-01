<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AdClickIdColumns;

/**
 * A URL's [[token]] for one of the ad click ids. What reads as the window
 * before the upgrades that add them is AdClickIdColumnsMissingIntegrationTest's.
 */
final class AdClickIdColumnsTest extends TestCase
{
    public function testATokenForOneOfThemIsNamedInAUrl(): void
    {
        self::assertTrue(AdClickIdColumns::namedIn('https://o.example/?t=[[TTCLID]]'));
        self::assertTrue(AdClickIdColumns::namedIn('https://o.example/?g=[[gbraid]]&w=[[wbraid]]'));
        self::assertTrue(AdClickIdColumns::namedIn('https://o.example/?m=[[msclkid]]'));
        self::assertTrue(AdClickIdColumns::namedIn('https://o.example/?f=[[FBCLID]]'));
        self::assertTrue(AdClickIdColumns::namedIn('https://o.example/?o=[[oppref]]'));
        self::assertFalse(AdClickIdColumns::namedIn('https://o.example/?g=[[gclid]]&s=[[subid]]'));
        self::assertFalse(AdClickIdColumns::namedIn('https://o.example/?ttclid=x'));
    }
}
