<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

enum Direction: string
{
    /** The provider calls this install (Inbound says where). */
    case INBOUND = 'inbound';
    /** This install calls the provider. */
    case OUTBOUND = 'outbound';
}
