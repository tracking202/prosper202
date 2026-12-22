<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackAuth;

/**
 * Which saved postback a request says it is for: its URL's `p202_postback`.
 *
 * It is a claim. It chooses which settings the request is held to, among
 * those of the account whose click or campaign it names, and nothing else;
 * the credentials are what show the claim is true. So a request that names
 * one badly is never read as naming none, which would hold it to the
 * account's setting instead: an empty value, one of another shape, one sent
 * twice, a name PHP would read as p202_postback (`p202.postback`,
 * `p202_postback[]`), and one sent in a form's body instead of the URL are
 * each a problem, and the gate refuses it.
 */
final class PostbackReference
{
    public const PARAMETER = 'p202_postback';
    private const SHAPE = '/\A[0-9a-f]{24}\z/D';

    private function __construct(
        public readonly ?string $publicId,
        public readonly ?string $problem,
    ) {
    }

    /** 96 random bits, so a postback set to need no credentials is not found by counting. */
    public static function generate(): string
    {
        return bin2hex(random_bytes(12));
    }

    /**
     * @param array<array-key, mixed> $read the request as the endpoint read it,
     *        when that is more than its query: gpb.php adds a form's fields,
     *        which no signature covers
     */
    public static function fromRequest(string $query, array $read = []): self
    {
        $sent = [];
        $misnamed = false;
        foreach (explode('&', $query) as $piece) {
            [$name, $value] = explode('=', $piece, 2) + [1 => ''];
            $name = urldecode($name);
            if (strtolower($name) === self::PARAMETER) {
                $sent[] = urldecode($value);
            } elseif (self::phpReadsAsParameter($name)) {
                $misnamed = true;
            }
        }
        if ($misnamed) {
            return new self(null, 'The saved postback is named by ' . self::PARAMETER . ', written exactly so and once: copy the URL again.');
        }
        if ($sent === []) {
            foreach (array_keys($read) as $name) {
                if (self::phpReadsAsParameter((string) $name)) {
                    return new self(null, self::PARAMETER . ' belongs in the URL, not in the form body.');
                }
            }

            return new self(null, null);
        }
        if (count($sent) > 1) {
            return new self(null, self::PARAMETER . ' is sent ' . count($sent) . ' times; send it once.');
        }
        if (preg_match(self::SHAPE, $sent[0]) !== 1) {
            return new self(null, self::PARAMETER . ' is not a saved postback\'s id (24 characters, 0-9 and a-f): copy the URL again from'
                . ' Setup › Postback / Pixel.');
        }

        return new self($sent[0], null);
    }

    /** Whether the request names a saved postback at all, well or badly. */
    public function isNamed(): bool
    {
        return $this->publicId !== null || $this->problem !== null;
    }

    /** The URL query part that names $publicId, `&p202_postback=…`, or '' for none. */
    public static function queryPart(string $publicId): string
    {
        return $publicId === '' ? '' : '&' . self::PARAMETER . '=' . $publicId;
    }

    /**
     * As PHP's own parse names it: leading spaces go, a space or dot is _,
     * and it ends at a NUL or an array's bracket, or a lone bracket is _.
     */
    private static function phpReadsAsParameter(string $name): bool
    {
        $name = strtolower(strtr(ltrim($name, ' '), ' .', '__'));
        $name = substr($name, 0, strcspn($name, "\0"));

        return substr($name, 0, strcspn($name, '[')) === self::PARAMETER || strtr($name, '[', '_') === self::PARAMETER;
    }
}
