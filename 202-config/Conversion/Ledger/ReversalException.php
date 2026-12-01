<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

/**
 * A reversal that cannot be recorded. The message is written for the caller
 * (a network's postback, an API client): it names the transaction and, for a
 * conflict, the reversal already on file.
 *
 * $kind says how a caller answers (no such sale, or a conflict with what is
 * on file); $reason, when set, says which refusal it is, for an answer's
 * stable code (the v3 API's `code`).
 */
final class ReversalException extends \RuntimeException
{
    public const NO_TARGET = 'no_target';
    public const CONFLICT = 'conflict';

    /** The transaction id names a row below 0, a correction: there is no sale to reverse. */
    public const NOT_A_SALE = 'reversal_not_a_sale';
    /** The reversal states more than is left of its sale (ReversalLimit). */
    public const EXCEEDS_SALE = 'reversal_exceeds_sale';

    /**
     * @param string|null $remaining for EXCEEDS_SALE, what is left of the sale, as decimal text
     */
    public function __construct(
        string $message,
        public readonly string $kind,
        public readonly ?string $reason = null,
        public readonly ?string $remaining = null,
    ) {
        parent::__construct($message);
    }
}
