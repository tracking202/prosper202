<?php

declare(strict_types=1);

namespace Prosper202\Edge;

/** An edge click the install will not store, however often it is sent: $reason is one of the codes below. */
final class EdgeClickRefused extends \InvalidArgumentException
{
    /** A field is missing, malformed, or not one the install reads. */
    public const INVALID = 'invalid';
    /** The id is not one the edge gives out. */
    public const ID_RANGE = 'id_out_of_range';
    /** The id is held with other contents. */
    public const CONFLICT = 'conflict';
    /** The tracking link does not exist (or no longer does). */
    public const TRACKER = 'tracker_unknown';
    /** A re-click of a click that was refused, or that has not come within a day. */
    public const CLICK = 'click_unknown';
    /** The campaign, landing page, rotator or rule is not the link's account's. */
    public const NOT_ACCOUNTS = 'not_the_accounts';
    /** The install has deleted its clicks from that time. */
    public const DELETED = 'deleted';
    /** The database refused a value of the click. */
    public const DATABASE = 'value_refused';

    public function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
