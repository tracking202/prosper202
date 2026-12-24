<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

enum SecretStorage
{
    /** Sealed, in Prosper202\Security\IntegrationSecretStore: a new integration's, which needs no column. */
    case SEALED;
    /** In plaintext, in the 202_users_pref column of the secret's name: the integrations from before 1.9.81. */
    case COLUMN;
}
