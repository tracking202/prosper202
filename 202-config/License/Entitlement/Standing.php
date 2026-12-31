<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** What the held licence is worth now. */
enum Standing: string
{
    /** This release has no root key (or this PHP cannot check signatures): signed licences are not used. */
    case Unavailable = 'unavailable';
    case None = 'none';
    /** What is held could not be read. Never an answer about the licence. */
    case Unreadable = 'unreadable';
    case Refused = 'refused';
    case NotThisInstall = 'not_this_install';
    case Revoked = 'revoked';
    case Licensed = 'licensed';
    case Grace = 'grace';
    case Expired = 'expired';
}
