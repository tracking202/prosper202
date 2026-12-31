<?php

declare(strict_types=1);

namespace Prosper202\Edge;

use Prosper202\Click\ClickRecord;

/** An edge click ready to be written: its rows, and what the click path writes beside them. */
final readonly class EdgeVisit
{
    public function __construct(
        public EdgeClick $click,
        public ClickRecord $record,
        /** 202_last_ips: the visit is the first the repeat check saw from its address. */
        public bool $firstFromAddress,
        /** 202_cpa_trackers: the link's t202id when it has a CPA, else 0. */
        public int $cpaTracker,
    ) {
    }
}
