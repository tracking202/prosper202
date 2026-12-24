<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

/** What the account's secret does for an integration, in the words the docs' table uses. */
enum AuthMethod: string
{
    case API_KEY = 'sent to the provider with each request';
    case SECRET_URL = 'the address each message is sent to';
    case SIGNATURE = 'verifies the signature of each notification';
    case ENCRYPTION = 'decrypts each notification';
}
