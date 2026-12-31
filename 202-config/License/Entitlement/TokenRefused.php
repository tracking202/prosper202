<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** A signed document that is not accepted: which rule refused it, and a sentence that never repeats the document. */
final class TokenRefused extends \RuntimeException
{
    public const string MALFORMED = 'malformed';
    public const string WRONG_TYPE = 'wrong_type';
    public const string UNKNOWN_KEY = 'unknown_key';
    public const string BAD_SIGNATURE = 'bad_signature';
    public const string WRONG_ISSUER = 'wrong_issuer';
    public const string KEY_NOT_CURRENT = 'key_not_current';
    public const string CLASS_NOT_ALLOWED = 'class_not_allowed';
    public const string BAD_CLAIM = 'bad_claim';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
