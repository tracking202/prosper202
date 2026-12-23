<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** What the portal said to a request for a licence, or that it said nothing usable. */
final readonly class PortalAnswer
{
    public const string BUNDLE = 'bundle';
    public const string REFUSED = 'refused';
    public const string NO_ANSWER = 'no_answer';

    private const int MESSAGE_CHARACTERS = 200;

    private function __construct(public string $kind, public string $message, public ?Bundle $bundle = null)
    {
    }

    public static function noAnswer(string $why): self
    {
        return new self(self::NO_ANSWER, $why);
    }

    /**
     * Section 8's answers to a request for a licence, and nothing else: any
     * other status or body is no answer, which changes nothing held. A
     * refusal changes nothing held either; it only says why none came.
     */
    public static function toIssue(int $status, string $body): self
    {
        $data = json_decode($body, true, 8);
        $code = is_array($data) ? ($data['code'] ?? null) : null;
        $msg = is_array($data) ? ($data['msg'] ?? null) : null;
        if (!is_array($data) || !is_int($code) || !is_string($msg)) {
            return self::unusable($status);
        }
        if ($status === 200 && $code === 200) {
            $entitlement = $data['entitlement'] ?? null;
            $renewAfter = $data['renew_after'] ?? null;
            if (is_string($entitlement) && $entitlement !== '' && is_int($renewAfter)) {
                return self::documents($data, $entitlement, $renewAfter) ?? self::unusable($status);
            }

            return self::undecided($data) ?? self::unusable($status);
        }
        $said = self::said($msg);
        if ($status === 404 && in_array($code, [404, 403], true)) {
            return new self(self::REFUSED, 'Tracking202 gives this install\'s ClickServer API key no licence: ' . $said);
        }
        if ($status === 422 && $code === 422) {
            $field = $data['field'] ?? null;

            return new self(self::REFUSED, 'Tracking202 could not make out a licence from what this install sent'
                . (is_string($field) ? ' (' . self::said($field) . ')' : '') . ': ' . $said);
        }

        return self::unusable($status);
    }

    /** The answers to a request for the public documents alone. */
    public static function toDocuments(int $status, string $body): self
    {
        $data = json_decode($body, true, 8);
        if ($status !== 200 || !is_array($data) || ($data['code'] ?? null) !== 200) {
            return self::unusable($status);
        }

        return self::documents($data, null, null) ?? self::undecided($data) ?? self::unusable($status);
    }

    /** @param array<mixed> $data */
    private static function documents(array $data, ?string $entitlement, ?int $renewAfter): ?self
    {
        $document = $data['key_document'] ?? null;
        $revocations = $data['revocations'] ?? null;
        if (
            !is_string($document) || $document === '' || !array_key_exists('revocations', $data)
            || ($revocations !== null && !is_string($revocations))
        ) {
            return null;
        }

        return new self(self::BUNDLE, '', new Bundle($entitlement, $document, $revocations, $renewAfter));
    }

    /** @param array<mixed> $data */
    private static function undecided(array $data): ?self
    {
        return ($data['checked'] ?? null) === false
            ? self::noAnswer('Tracking202 could not check the licence just now.')
            : null;
    }

    private static function unusable(int $status): self
    {
        return self::noAnswer('my.tracking202.com sent an answer that is not a licence (HTTP ' . $status . ').');
    }

    /** The portal's own words, cut short and on one line. */
    private static function said(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($text, 'UTF-8'))), 0, self::MESSAGE_CHARACTERS);
    }
}
